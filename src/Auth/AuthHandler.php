<?php

namespace Whity\Auth;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Api\MeEmailsApiHandler;
use Whity\Core\Audit\AuditAddress;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\PasswordPolicy;
use Whity\Core\PasswordRefused;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimited;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Http\CredentialRefusal;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;
use Whity\Http\Validation\Messages;
use PDO;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTexts;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Db\DbBool;
use PDOStatement;

/**
 * Simple adapter to make PDO compatible with Database interface
 * Used internally for BackupCodesService instantiation
 */
class DatabaseQueryWrapper
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function query(string $sql, array $params = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }

    public function exec(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    public function getPdo(): PDO
    {
        return $this->pdo;
    }
}

/**
 * Authentication handler for login and token endpoints
 *
 * Handles login, token refresh, logout, and session validation endpoints.
 * Uses HTTP-only cookies for token storage and implements token revocation
 * for secure logout.
 */
class AuthHandler
{
    /**
     * The claim a desktop's access token carries: the id of its row in
     * `devices` (whity-desktop ADR 0006, WHIT-1672). Only the device-credential
     * exchange sets it; a person's own sign-in never does.
     */
    public const DEVICE_CLAIM = 'device_id';

    /**
     * The half-finished sign-in (a code or a workspace still to come) is over, so
     * only the first step can help. The same for every reason it is over, so it
     * tells nothing about the account.
     */
    private const SIGN_IN_EXPIRED = ['reason' => 'sign_in_expired'];

    /**
     * A fixed, VALID bcrypt hash used ONLY to burn a constant amount of CPU on
     * the unknown-email login path so it cannot be timed apart from a
     * known-email/wrong-password attempt (email-enumeration side-channel). It is
     * a real cost-12 hash of a random throwaway string — no real password
     * verifies against it, and because it is well-formed, password_verify() does
     * the full bcrypt work (a malformed hash would early-return and defeat this).
     * Cost 12 matches PASSWORD_BCRYPT's default in this runtime, so the dummy
     * verify takes the same ~time as a genuine credential check.
     */
    private const DUMMY_PASSWORD_HASH = '$2y$12$Msv8wMU6LrRUtycJ5F93f.ljsdMU8FOM9dIP1xaHLYgpDuyKS5eVe';

    private PDO $db;
    private JwtParser $jwtParser;
    private TokenValidator $tokenValidator;
    private ?TotpService $totpService = null;
    private ?BackupCodesService $backupCodesService = null;
    private ?object $databaseWrapper = null;

    /**
     * PSR-3 logger for structured audit records (e.g. self-service profile
     * updates). Defaults to a {@see NullLogger} so tests stay output-clean;
     * production wires the application logger.
     */
    private LoggerInterface $logger;

    /**
     * Optional audit-trail writer (WC-34). When set, login success/failure and
     * 2FA-login events are recorded to the security audit log. Null in contexts
     * (most tests) that do not exercise auditing.
     */
    private ?AuditLogger $auditLogger;

    /**
     * Optional brute-force throttle (WC-0abcc29f). When set, failed login
     * attempts are counted per-user and per-IP; exceeding either threshold
     * returns 429. Null in tests that do not exercise throttling.
     */
    private ?LoginThrottleService $loginThrottle;

    /**
     * Optional admin-enforced 2FA policy resolver (WC-525). When set,
     * {@see self::issueSessionForProfile()} checks every applicable policy
     * (tenant-wide, the profile's OU chain, or the profile directly) before
     * minting a session for a profile that has not enrolled in 2FA. Null
     * disables the feature entirely (keeps existing tests untouched).
     */
    private ?TwoFactorPolicyResolver $twoFactorPolicyResolver;

    /**
     * Optional settings service (WC-desktop-ttl). When set, the device-token
     * exchange ({@see self::handleDeviceTokenExchange()}) resolves and enforces
     * the tenant's `auth.desktop_login_max_hours` and echoes the resolved
     * offline-lock window back to the native client. Null disables that
     * enforcement/echo (keeps existing tests and call sites untouched).
     */
    private ?SettingsService $settingsService;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     * @param JwtParser $jwtParser JWT parser for token creation
     * @param TokenValidator|null $tokenValidator Token validator for token validation (optional)
     * @param object|null $databaseWrapper Optional Database wrapper for BackupCodesService (for testing)
     * @param TotpService|null $totpService Shared TOTP service for login-path 2FA validation.
     *     Inject the SAME instance used by the setup/confirm path so the secret-encryption key is
     *     identical end-to-end (see WC-95). When omitted, the key is resolved from the single shared
     *     accessor TotpService::resolveEncryptionKey(), which cannot diverge from the setup path.
     * @param LoggerInterface|null $logger Optional PSR-3 logger for structured audit records
     *     (self-service profile updates, WC-64). Defaults to a NullLogger when omitted.
     * @param AuditLogger|null $auditLogger Optional security audit-trail writer (WC-34). When
     *     omitted, login/2FA events are not audited (keeps existing tests untouched).
     * @param LoginThrottleService|null $loginThrottle Optional brute-force throttle (WC-0abcc29f).
     *     When omitted, throttling is disabled (keeps existing tests untouched).
     * @param TwoFactorPolicyResolver|null $twoFactorPolicyResolver Optional admin-enforced 2FA
     *     policy resolver (WC-525). When omitted, no policy is enforced (keeps existing tests
     *     untouched).
     */
    public function __construct(
        PDO $db,
        JwtParser $jwtParser,
        ?TokenValidator $tokenValidator = null,
        ?object $databaseWrapper = null,
        ?TotpService $totpService = null,
        ?LoggerInterface $logger = null,
        ?AuditLogger $auditLogger = null,
        ?LoginThrottleService $loginThrottle = null,
        ?TwoFactorPolicyResolver $twoFactorPolicyResolver = null,
        ?SettingsService $settingsService = null
    ) {
        $this->db = $db;
        $this->jwtParser = $jwtParser;
        $this->tokenValidator = $tokenValidator ?? new TokenValidator($jwtParser, $db);
        $this->databaseWrapper = $databaseWrapper;
        $this->totpService = $totpService;
        $this->logger = $logger ?? new NullLogger();
        $this->auditLogger = $auditLogger;
        $this->loginThrottle = $loginThrottle;
        $this->twoFactorPolicyResolver = $twoFactorPolicyResolver;
        $this->settingsService = $settingsService;
    }

    /** EM.1 `new-sign-in`: set at boot once mail is wired. */
    private ?\Whity\Core\Mail\AccountSecurityMailer $securityMailer = null;

    public function setSecurityMailer(\Whity\Core\Mail\AccountSecurityMailer $mailer): void
    {
        $this->securityMailer = $mailer;
    }

    /**
     * Counts wrong current passwords on `PATCH /me` (READINESS CE-6). The same
     * budget as the two-step disable and regenerate proofs, and apart from the
     * login throttle: a stolen session guessing here must not lock the owner
     * out of signing in. Null (tests, the CLI): not counted.
     */
    private ?LoginThrottleService $proofThrottle = null;

    public function setProofThrottle(LoginThrottleService $throttle): void
    {
        $this->proofThrottle = $throttle;
    }

    /** Who may still sign in to a workspace that is closing (WHIT-1368). Null: nothing is closing. */
    private ?\Whity\Core\Tenant\WorkspaceLifecycle $lifecycle = null;

    public function useLifecycle(\Whity\Core\Tenant\WorkspaceLifecycle $lifecycle): void
    {
        $this->lifecycle = $lifecycle;
    }

    /** @var null|\Closure(int): array{0: ?string, 1: ?string} A workspace's square logo, light and dark (WHIT-1801). */
    private ?\Closure $workspaceLogo = null;

    /**
     * Where `GET /me` finds each workspace's own logo. Set at boot, once
     * branding is built; without it the switcher shows initials.
     *
     * @param \Closure(int): array{0: ?string, 1: ?string} $logo
     */
    public function useWorkspaceLogo(\Closure $logo): void
    {
        $this->workspaceLogo = $logo;
    }

    /** Sends the confirmation link for a new address (WHIT-1246): set at boot once mail is wired. */
    private ?\Whity\Core\Identity\EmailVerificationProvider $emailVerificationProvider = null;

    public function setEmailVerificationProvider(\Whity\Core\Identity\EmailVerificationProvider $provider): void
    {
        $this->emailVerificationProvider = $provider;
    }

    /**
     * Record a security audit entry when an audit logger is configured.
     *
     * The auth path knows the tenant/actor before the request-scoped context is
     * populated (it runs as a public route), so it passes them explicitly. The
     * client IP is derived from the request's forwarding headers. No credential
     * material is ever included in the metadata, and no email address either: a
     * person is their id, an address nobody has is {@see AuditAddress::masked()}.
     *
     * @param string               $action   The audit action key.
     * @param Request               $request  The incoming request (for IP derivation).
     * @param int|null              $tenantId The tenant the action belongs to.
     * @param int|null              $actorId  The acting user id, if known.
     * @param array<string, mixed>  $metadata Action-specific, secret-free metadata.
     * @return void
     */
    private function audit(string $action, Request $request, ?int $tenantId, ?int $actorId, array $metadata = []): void
    {
        if ($this->auditLogger === null) {
            return;
        }

        $this->auditLogger->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actorId,
            'target_type' => 'user',
            'target_id' => $actorId,
            'metadata' => $metadata,
            'ip_address' => $this->clientIp($request),
        ]);
    }

    /**
     * Best-effort client IP extraction from forwarding headers.
     *
     * Reads the trusted, proxy-set client-IP header via {@see ClientIp} — raw
     * client-supplied `X-Forwarded-For` / `X-Real-IP` are NOT trusted (WC-b19ff21a).
     * Returns null when absent (e.g. CLI / no trusted proxy). Never throws.
     *
     * @param Request $request The incoming request.
     * @return string|null The client IP, or null.
     */
    /** A failed sign-in counts against the profile, the address typed and the client (#2190). */
    private function recordLoginFailure(?int $profileId, ?string $ip, string $email): void
    {
        $this->loginThrottle?->recordFailure($profileId, $ip);
        $this->loginThrottle?->recordEmailFailure($email);
    }

    private function clientIp(Request $request): ?string
    {
        return ClientIp::fromRequest($request);
    }

    /**
     * Handle login request (POST /api/login)
     *
     * Authenticates via the profile model (ADR 0005 §6, fixes #181):
     *
     * 1. Look up a VERIFIED profile_email by email — globally unique by schema
     *    (UNIQUE(email) on profile_emails), which structurally eliminates the
     *    cross-tenant login ambiguity described in issue #181.
     * 2. Verify the password_hash on the profiles row (credentials live on the
     *    profile, not duplicated per-tenant).
     * 3. (If 2FA enabled on the profile) issue a short-lived temp token and
     *    return 202 — the 2FA challenge completes login.
     * 4. Resolve active memberships (ADR 0005 §6 step 4):
     *      - Zero active memberships → 403 "no active membership"
     *      - All memberships invited only → 403 "account pending"
     *      - Exactly one active → auto-selected as active_tenant_id
     *      - Multiple active → deterministic default: lowest tenant_id
     *        (the tenant-switcher, a later step, lets the user change it)
     * 5. Issue the post-cutover JWT { profile_id, active_tenant_id, email,
     *    role, token_epoch } — no legacy user_id/tenant_id claims (step E).
     *
     * @param Request $request HTTP request with email and password in JSON body
     * @return Response HTTP response with user data (200), 2FA challenge (202),
     *                  membership error (403), or credential error (401)
     */
    public function handle(Request $request, array $params = []): Response
    {
        // Parse request body (envelope validated upstream, WC-189).
        $body = JsonBody::parsed($request);

        // #2174: the fields are read through the shared validator. Sign-in only
        // refuses a field that was not sent, exactly as before: a badly shaped
        // address or a short password is not refused here, it fails the
        // credential check below like any wrong pair, so the audit trail and
        // the throttles still count it. The password is never trimmed and its
        // length is never checked at sign-in.
        $checked = FieldValidator::check($body, [
            'email' => Field::email()->required(),
            'password' => Field::password()->required(),
        ]);
        $missing = array_filter(['email', 'password'], static fn (string $key): bool => !isset($body[$key]));
        if ($missing !== []) {
            return CredentialRefusal::mark(FieldValidator::refusal(
                'Email and password are required',
                array_intersect_key($checked->problems(), array_flip($missing)),
                [],
                401
            ));
        }

        // Normalize the submitted email BEFORE the lookup. Migration 035 and the
        // seeder store LOWER(TRIM(email)) in profile_emails (email is globally
        // UNIQUE, case-folded). Querying with the raw submitted value would 401 a
        // user who typed a mixed-case/whitespace-padded address that logged in
        // fine pre-rewrite. Normalize identically here so the case-insensitive
        // contract is preserved. The original is retained only for audit display.
        $rawEmail = $body['email'];
        $email    = is_string($rawEmail) ? self::normalizeEmail($rawEmail) : '';
        // A string as sent; a number as its digits; anything else is ''.
        $password = $checked->value('password');
        $ip       = $this->clientIp($request);

        // WC-0abcc29f: check IP throttle before touching the DB — a heavily
        // throttled IP must not learn whether an email is registered.
        if ($this->loginThrottle !== null && $this->loginThrottle->isThrottled(null, $ip)) {
            return RateLimited::response(60);
        }

        // #2190: the per-address limit is checked before the database is read
        // and counts every failure, so it answers a registered address and an
        // unknown one alike. The per-profile check below still guards an account
        // reached through several addresses.
        if ($this->loginThrottle !== null && $this->loginThrottle->isEmailThrottled($email)) {
            return RateLimited::response(60);
        }

        // ── Step 1: resolve profile from the globally-unique verified email ────
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2); UNIQUE(email) makes this unambiguous across all tenants — this is the structural fix for #181
        $peStmt = $this->db->prepare(
            'SELECT pe.profile_id, pe.verified
             FROM profile_emails pe
             WHERE pe.email = ?
             LIMIT 1'
        );
        $peStmt->execute([$email]);
        $profileEmailRow = $peStmt->fetch(PDO::FETCH_ASSOC);

        if ($profileEmailRow === false) {
            // No profile_email row: email is not registered in the profile model.
            //
            // TIMING GUARD (email enumeration): this path returns BEFORE the real
            // password_verify() below. Without compensation, an unknown email
            // responds in ~0ms while a known email + wrong password takes the full
            // bcrypt time (~tens of ms), letting an attacker enumerate registered
            // emails by response latency despite the identical 401 body. Burn one
            // bcrypt verify against a fixed dummy hash so both paths cost the same.
            password_verify($password, self::DUMMY_PASSWORD_HASH);

            $this->audit('auth.login.failure', $request, null, null, [
                'email'  => AuditAddress::masked($email),
                'reason' => 'profile_not_found',
            ]);
            $this->recordLoginFailure(null, $ip, $email);
            return CredentialRefusal::error('Invalid credentials');
        }

        $profileId = (int) $profileEmailRow['profile_id'];

        // Unverified emails must never authenticate (ADR 0005 §2).
        //
        // Use dbTruthy(), NOT (bool)/empty(): a BOOLEAN reaches PHP in several
        // spellings depending on the driver and STRINGIFY_FETCHES, and a
        // text-spelled 'false' casts to TRUE — which would SKIP this guard and
        // let unverified emails in. {@see DbBool} records the measured set.
        //
        // Return a GENERIC 401 "Invalid credentials" (NOT a distinct 403
        // "not verified"): a verification-specific error is a user-enumeration
        // oracle — it reveals that the email is registered but unverified, vs the
        // 401 for an unknown email. The "please verify your email" prompt belongs
        // in the registration/verification flow, not the login error. Throttle is
        // keyed on the resolved profileId (the email IS registered) so repeated
        // probes of a known-but-unverified account are rate-limited per profile.
        if (!self::dbTruthy($profileEmailRow['verified'])) {
            // Same timing guard as the unknown-email path: this also returns
            // before the real password_verify(), so burn one dummy bcrypt to keep
            // the unverified-email response indistinguishable by latency.
            password_verify($password, self::DUMMY_PASSWORD_HASH);

            $this->audit('auth.login.failure', $request, null, $profileId, [
                'reason' => 'email_not_verified',
            ]);
            $this->recordLoginFailure($profileId, $ip, $email);
            return CredentialRefusal::error('Invalid credentials');
        }

        // WC-0abcc29f: throttle check keyed on the profile id.
        if ($this->loginThrottle !== null && $this->loginThrottle->isThrottled($profileId, null)) {
            return RateLimited::response(60);
        }

        // ── Step 2: load the profile and verify credentials ──────────────────
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1), not tenant-owned
        $profStmt = $this->db->prepare(
            'SELECT id, password_hash, two_factor_enabled, two_factor_secret,
                    two_factor_backup_codes_version, token_epoch, status
             FROM profiles
             WHERE id = ?
             LIMIT 1'
        );
        $profStmt->execute([$profileId]);
        $profile = $profStmt->fetch(PDO::FETCH_ASSOC);

        if ($profile === false) {
            // Should not happen: profile_email FK should keep the profile alive.
            $this->audit('auth.login.failure', $request, null, null, [
                'email'  => AuditAddress::masked($email),
                'reason' => 'profile_row_missing',
            ]);
            $this->recordLoginFailure($profileId, $ip, $email);
            return CredentialRefusal::error('Invalid credentials');
        }

        // A deactivated account (WC-user-status, profiles.status = 'inactive')
        // must never authenticate. Return a GENERIC 401 "Invalid credentials"
        // (NOT a distinct "account deactivated" message): a deactivation-specific
        // error is a user-enumeration oracle — it would reveal that the email is
        // registered but deactivated, exactly like the unverified-email guard
        // above. Same timing compensation: burn the dummy bcrypt verify BEFORE
        // the real one so this path costs the same as every other failure.
        if ((string) ($profile['status'] ?? 'active') === 'inactive') {
            password_verify($password, self::DUMMY_PASSWORD_HASH);

            $this->audit('auth.login.failure', $request, null, $profileId, [
                'reason' => 'profile_inactive',
            ]);
            $this->recordLoginFailure($profileId, $ip, $email);
            return CredentialRefusal::error('Invalid credentials');
        }

        if (!password_verify($password, (string) $profile['password_hash'])) {
            $this->audit('auth.login.failure', $request, null, $profileId, [
                'reason' => 'invalid_password',
            ]);
            $this->recordLoginFailure($profileId, $ip, $email);
            return CredentialRefusal::error('Invalid credentials');
        }

        // ── Step 4: resolve active memberships (ADR 0005 §6) ─────────────────
        // Zero → refuse; exactly one → log in directly (INCLUDING a single
        // tenant-0 membership: that is the legitimate system admin, not an
        // escalation); many → prompt for selection (never auto-pick, so tenant 0
        // is never silently preferred over a real tenant).
        $memberships = $this->listActiveMemberships($profileId);

        if ($memberships === []) {
            // Zero active memberships (none, or all suspended/invited). Return a
            // GENERIC 401 rather than a distinct status: a membership-specific
            // error is a user-enumeration oracle.
            //
            // One is told apart: whose access was suspended, and only here,
            // after the right password (WHIT-2106). Otherwise they reset a
            // password that is right. It names no workspace, counts as a wrong
            // try does, and ends here: no second step, no session.
            $this->recordLoginFailure($profileId, $ip, $email);

            return $this->pausedAccess($profileId, $request) ?? CredentialRefusal::error('Invalid credentials');
        }
        // The password is right and there is a way in: earlier wrong tries at
        // this address stop counting.
        $this->loginThrottle?->clearEmail($email);

        // ── Step 3: 2FA challenge (secret lives on the profile) ──────────────
        // dbTruthy(), NOT !empty(): on Postgres two_factor_enabled is the string
        // "f" for false, which !empty() treats as true (same class of bug as the
        // verified guard above). 2FA is resolved BEFORE tenant selection: the
        // second factor proves identity; tenant choice (if multiple) happens after
        // 2FA completes. The temp token carries the pre-selected active_tenant_id
        // ONLY when exactly one membership exists; with multiple, completeTwoFaLogin
        // returns the selection prompt.
        if (self::dbTruthy($profile['two_factor_enabled'] ?? false)) {
            $tempClaims = [
                'profile_id'  => $profileId,
                'email'       => $email,
                // A password change during the 5-minute window voids the
                // pending second step (#2267).
                // The epoch read with the password that was just checked.
                'token_epoch' => (int) ($profile['token_epoch'] ?? 0),
            ];
            if (count($memberships) === 1) {
                $only = $memberships[0]['tenant_id'];
                $tempClaims['active_tenant_id'] = $only;
                $this->audit('auth.login.2fa_required', $request, $only, $profileId);
            } else {
                // Multiple: tenant selection deferred to after 2FA completion.
                $this->audit('auth.login.2fa_required', $request, null, $profileId);
            }

            // Short-lived 'temp' token (5 min) — not epoch-checked (wrong type).
            $tempJwt = $this->jwtParser->create($tempClaims, 300, 'temp');

            // Token mode (#391): a bearer client has no cookie jar to read the
            // temp token back from, so it must travel in the body instead —
            // same "no Set-Cookie in token mode" contract every other
            // issuance endpoint already honors.
            if (self::isTokenMode($request)) {
                return Response::json(['requires_2fa' => true, 'temp_token' => $tempJwt], 202);
            }

            CookieManager::setTempToken($tempJwt, 300);

            return Response::json(['requires_2fa' => true], 202);
        }

        // ── Step 5: single membership → log in directly; multiple → prompt ───
        $tokenMode = self::isTokenMode($request);

        if (count($memberships) > 1) {
            return $this->requireTenantSelection($profileId, $email, $memberships, $tokenMode, (int) ($profile['token_epoch'] ?? 0), $request);
        }

        // Exactly one selectable membership: issue the session directly.
        $activeTenantId = $memberships[0]['tenant_id'];
        $this->loginThrottle?->clearUser($profileId);
        return $this->issueSessionForProfile(
            $profileId,
            $activeTenantId,
            $email,
            (int) ($profile['token_epoch'] ?? 0),
            $request,
            $tokenMode,
            recordNewSession: true
        );
    }

    /**
     * GET /api/auth/select-tenant — the workspaces a pending selection may
     * choose from (WHIT-672).
     *
     * A federated sign-in for somebody with several active memberships sets
     * the short-lived selection cookie and REDIRECTS (a browser cannot follow
     * a JSON body), so the membership list the password login returns inline
     * never reached the client. Without this, an SSO-only person with two
     * workspaces had no way to pick one.
     *
     * Reads ONLY the cookie; mints nothing; does not consume the cookie (the
     * POST completes the choice). Answers that profile's ACTIVE memberships as
     * tenant id, tenant name and role name — the same three fields the inline
     * prompt already returns, and nothing more.
     *
     * @param array<string, string> $params
     */
    public function handlePendingSelection(Request $request, array $params = []): Response
    {
        $token = CookieManager::getTenantSelectionToken();
        if ($token === null) {
            return CredentialRefusal::error('No pending tenant selection');
        }
        $claims = $this->jwtParser->parse($token);
        if ($claims === null
            || ($claims['type'] ?? null) !== 'tenant_select'
            || !isset($claims['profile_id']) || !is_int($claims['profile_id']) || $claims['profile_id'] <= 0
            || !$this->signInStepTokenIsLive($claims)
        ) {
            return CredentialRefusal::error('Invalid or expired selection token');
        }

        // Deactivated during the selection window: nothing to choose.
        if ($this->sessionRefusalReason($claims['profile_id']) !== null) {
            return CredentialRefusal::error('Invalid or expired selection token');
        }
        $memberships = $this->listActiveMemberships($claims['profile_id']);
        if ($memberships === []) {
            // Everything was suspended in the window, or the list could not be
            // read: say so rather than offering an empty choice.
            return Response::error('No active membership', 403);
        }

        return Response::json(['data' => ['memberships' => $memberships]])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    /**
     * POST /api/auth/select-tenant — ADR 0005 §6 tenant selection completion.
     *
     * The login step returns { requires_tenant_selection: true, memberships:[…] }
     * and issues NO session; instead it sets a short-lived selection cookie
     * binding the profile. This endpoint takes the chosen tenant_id, RE-VALIDATES
     * that the caller still holds an ACTIVE membership in that tenant, and only
     * then mints the session JWT. The selection token binds the two calls so a
     * caller can never select a tenant they do not belong to.
     *
     * Tenant 0 is NOT special-cased here: if the caller genuinely HOLDS an active
     * tenant-0 membership (the system admin), selecting it is LEGITIMATE system
     * authority, not an escalation. The escalation the review flagged is a
     * multi-membership user having tenant 0 silently auto-picked — that is closed
     * upstream by NEVER auto-selecting for multi-membership (always prompt); it is
     * not closed by refusing a tenant the caller actually belongs to. The real
     * integrity guard (don't grant tenant-0 memberships to non-admins) lives at
     * membership creation (see MembershipRepository::insert follow-up note).
     *
     * @param Request              $request HTTP request with { tenant_id } in body.
     * @param array<string, mixed> $params  Unused route params.
     * @return Response Session (200) on success, or 400/401 on invalid selection.
     */
    public function handleSelectTenant(Request $request, array $params = []): Response
    {
        $tokenMode = self::isTokenMode($request);

        // In token mode, accept the selection token from the request body field
        // `selection_token` (returned by the login step in token mode).
        // In cookie mode, read it from the tenant_select_token cookie as before.
        if ($tokenMode) {
            $body = JsonBody::parsed($request);
            $rawToken = $body['selection_token'] ?? null;
            $token = is_string($rawToken) ? $rawToken : null;
        } else {
            $token = CookieManager::getTenantSelectionToken();
        }

        if ($token === null) {
            return CredentialRefusal::error('No pending tenant selection', self::SIGN_IN_EXPIRED);
        }

        $claims = $this->jwtParser->parse($token);
        if ($claims === null
            || ($claims['type'] ?? null) !== 'tenant_select'
            || !isset($claims['profile_id']) || !is_int($claims['profile_id']) || $claims['profile_id'] <= 0
        ) {
            return CredentialRefusal::error('Invalid or expired selection token', self::SIGN_IN_EXPIRED);
        }

        $profileId = $claims['profile_id'];
        $email     = isset($claims['email']) && is_string($claims['email']) ? $claims['email'] : '';

        // One selection per token (#2267): a used or epoch-stale token is refused.
        if (!$this->signInStepTokenIsLive($claims)) {
            return CredentialRefusal::error('Invalid or expired selection token', self::SIGN_IN_EXPIRED);
        }

        // A profile deactivated during the 5-minute selection window must not
        // get the session it was about to choose (WHIT-672 review).
        if ($this->sessionRefusalReason($profileId) !== null) {
            return CredentialRefusal::error('Invalid or expired selection token', self::SIGN_IN_EXPIRED);
        }

        $body = JsonBody::parsed($request);
        if (!isset($body['tenant_id']) || !is_numeric($body['tenant_id'])) {
            return Response::error('tenant_id is required', 400);
        }
        $tenantId = (int) $body['tenant_id'];

        // Re-validate: the caller MUST still hold an ACTIVE membership in the
        // selected tenant. This is the authorization gate — never trust the
        // submitted tenant_id alone. It applies uniformly to tenant 0: system
        // authority is grantable here ONLY to a profile that genuinely holds a
        // tenant-0 membership, so a non-system user selecting 0 is rejected (no
        // such membership) — the tenant-0 escalation guard.
        if (!$this->hasActiveMembershipInTenant($profileId, $tenantId)) {
            return CredentialRefusal::error('Invalid tenant selection');
        }

        // The epoch the step was checked at: a password changed since then ends
        // this session too.
        $tokenEpoch = self::claimedEpoch($claims);

        // Spend the token before minting. Losing the race means another request
        // already used it (#2267).
        if (!$this->spendSignInStepToken($claims)) {
            return CredentialRefusal::error('Invalid or expired selection token', self::SIGN_IN_EXPIRED);
        }

        // Cookie mode only: clear the selection cookie after use.
        if (!$tokenMode) {
            CookieManager::clearTenantSelectionToken();
        }
        $this->loginThrottle?->clearUser($profileId);

        return $this->issueSessionForProfile(
            $profileId,
            $tenantId,
            $email,
            $tokenEpoch,
            $request,
            $tokenMode,
            recordNewSession: true
        );
    }

    /**
     * Build the tenant-selection prompt response (ADR 0005 §6, multi-membership).
     *
     * Issues NO session. When in cookie mode, sets a short-lived (5-min) selection
     * cookie binding the profile so POST /api/auth/select-tenant can complete the
     * login. In token mode (WC-ddcd16ad) the selection token is returned in the
     * JSON body instead of a cookie, so non-browser clients can carry it.
     *
     * @param list<array{tenant_id:int, tenant_name:string, role:string}> $memberships
     * @param bool $tokenMode When true, return the selection token in the body.
     */
    private function requireTenantSelection(int $profileId, string $email, array $memberships, bool $tokenMode, int $tokenEpoch, Request $request): Response
    {
        // Core's own page asked who this is (WHIT-2175): the app is asked which workspace, once it has its code.
        if ($request instanceof AppSignInRequest) {
            return $request->prove($profileId, $email, $tokenEpoch);
        }

        $selectionToken = $this->jwtParser->create(
            ['profile_id' => $profileId, 'email' => $email, 'token_epoch' => $tokenEpoch],
            300,
            'tenant_select'
        );

        if ($tokenMode) {
            // In token mode, return the selection token in the body — the client
            // will send it back as X-Selection-Token on the select-tenant endpoint.
            return Response::json([
                'requires_tenant_selection' => true,
                'memberships'               => $memberships,
                'selection_token'           => $selectionToken,
            ], 200);
        }

        CookieManager::setTenantSelectionToken($selectionToken, 300);

        return Response::json([
            'requires_tenant_selection' => true,
            'memberships'               => $memberships,
        ], 200);
    }

    /**
     * Complete a FEDERATED (SSO/OIDC) login for an already-resolved profile
     * (WC-ae16). Called by the SSO callback AFTER the external ID token has been
     * verified and mapped to a local profile (via external_identities). Mirrors
     * the password path's post-authentication step (ADR 0005 §6): resolve active
     * memberships, then single → mint session, multiple → tenant-selection prompt,
     * zero → refuse.
     *
     * Deliberately does NOT re-run local 2FA: the external IdP performed the
     * authentication, and the identity link is the proof of identity. The
     * membership chokepoint inside issueSessionForProfile still fails closed if
     * the caller has no active membership in the target tenant.
     *
     * TRUST-TIER SCOPING (WC-f3b17bd2): a GLOBAL-TRUST (operator) login passes
     * `$restrictToTenantId = null` and gets the person-centric behaviour below —
     * the session may target any tenant the profile belongs to. A TENANT-TRUST
     * (bring-your-own IdP) login passes the flow's tenant id: the session is then
     * confined to THAT tenant (fails closed if the profile is not an active
     * member), so a tenant IdP can never mint a session into another tenant the
     * person happens to belong to.
     *
     * @param int      $profileId          The local profile the verified identity maps to.
     * @param string   $email              The profile's login email (for claims/audit).
     * @param Request  $request            The callback request (for cookies / audit / IP).
     * @param int|null $restrictToTenantId When non-null, confine the session to this
     *                                     tenant (tenant-trust); when null, use the
     *                                     profile's own memberships (global-trust).
     * @param bool     $cookiesOnly        For a step that goes on from a browser's cookie: the
     *                                     session comes back in cookies, whatever the request asks.
     * @param int|null $atEpoch            The `token_epoch` the person said yes at, for a step that
     *                                     came later: a password change since then, or at this very
     *                                     moment, leaves a session nobody can use. Null reads it now.
     * @param bool     $ownSignIn          This server's own sign-in proved who they are, for an app
     *                                     (WHIT-2175), with its second step: recorded as an ordinary
     *                                     sign-in, not as a provider's.
     */
    public function completeFederatedLogin(
        int $profileId,
        string $email,
        Request $request,
        ?int $restrictToTenantId,
        bool $tenantTrust,
        bool $cookiesOnly = false,
        ?int $atEpoch = null,
        bool $ownSignIn = false,
    ): Response {
        $via = $ownSignIn ? 'app' : 'sso';
        $auditAction = $ownSignIn ? 'auth.login.success' : 'auth.login.sso';
        $auditMetadata = $ownSignIn ? ['via' => 'app'] : [];
        // A deactivated account (profiles.status = 'inactive') must never get a
        // session, whichever door it uses. Password login and refresh already
        // refuse it; without this the identity provider's button walked straight
        // past the operator's deny switch. Same generic answer as a missing
        // membership, so the bounce reveals nothing about the account.
        $refusal = $this->sessionRefusalReason($profileId);
        if ($refusal !== null) {
            $this->audit('auth.login.failure', $request, null, $profileId, [
                'reason' => $refusal,
                'via'    => $via,
            ]);
            return Response::error('No active membership', 403);
        }

        if ($tenantTrust && $restrictToTenantId === null) {
            // A workspace's own provider always names its workspace; without one
            // there is nothing to confine the session to, so there is no session.
            return Response::error('No active membership', 403);
        }

        $tokenMode = !$cookiesOnly && self::isTokenMode($request);

        if ($restrictToTenantId !== null) {
            // The session may ONLY target this tenant. For tenant-trust it is
            // also CONFINED there for its whole life (#2249): the confinement
            // rides the signed tokens, so a refresh keeps it, switch-tenant
            // refuses it, and the person's global account stays out of reach.
            if (!$this->hasActiveMembershipInTenant($profileId, $restrictToTenantId)) {
                return $this->pausedAccess($profileId, $request, $restrictToTenantId, $via)
                    ?? Response::error('No active membership', 403);
            }
            return $this->issueSessionForProfile(
                $profileId,
                $restrictToTenantId,
                $email,
                $atEpoch ?? $this->currentProfileTokenEpoch($profileId),
                $request,
                $tokenMode,
                auditAction: $auditAction,
                auditMetadata: $auditMetadata,
                recordNewSession: true,
                confinedTenantId: $tenantTrust ? $restrictToTenantId : null,
            );
        }

        $memberships = $this->listActiveMemberships($profileId);
        if ($memberships === []) {
            // No active membership (none, or all suspended/invited) → cannot mint
            // a session. Generic message (no enumeration of link/membership state),
            // but for whose access was suspended: the provider proved who they are.
            return $this->pausedAccess($profileId, $request, null, $via)
                ?? Response::error('No active membership', 403);
        }

        $tokenEpoch = $atEpoch ?? $this->currentProfileTokenEpoch($profileId);

        if (count($memberships) > 1) {
            return $this->requireTenantSelection($profileId, $email, $memberships, $tokenMode, $tokenEpoch, $request);
        }

        return $this->issueSessionForProfile(
            $profileId,
            $memberships[0]['tenant_id'],
            $email,
            $tokenEpoch,
            $request,
            $tokenMode,
            auditAction: $auditAction,
            auditMetadata: $auditMetadata,
            recordNewSession: true,
        );
    }

    /**
     * Mint the session for somebody who proved their address with an emailed
     * code (WHIT-1617): the password path's steps after the password. A
     * second factor the person set up is still asked for.
     *
     * @param int|null $tenantId The form's workspace, which they go into when
     *                           they belong to it; null lets them choose.
     */
    public function completeEmailCodeLogin(int $profileId, string $email, Request $request, ?int $tenantId): Response
    {
        $refusal = $this->sessionRefusalReason($profileId);
        $memberships = $refusal === null ? $this->listActiveMemberships($profileId) : [];
        if ($tenantId !== null) {
            $memberships = array_values(array_filter($memberships, static fn (array $m): bool => $m['tenant_id'] === $tenantId));
        }
        if ($memberships === []) {
            if ($refusal === null && ($paused = $this->pausedAccess($profileId, $request, $tenantId, 'email_code')) !== null) {
                return $paused;
            }
            $this->audit('auth.login.failure', $request, null, $profileId, [
                'reason' => $refusal ?? 'no_active_membership', 'via' => 'email_code',
            ]);

            return CredentialRefusal::error('Invalid credentials');
        }

        $only = count($memberships) === 1 ? $memberships[0]['tenant_id'] : null;
        $tokenMode = self::isTokenMode($request);
        $epoch = $this->currentProfileTokenEpoch($profileId);

        if (self::dbTruthy($this->profileTwoFactorEnabled($profileId))) {
            $claims = ['profile_id' => $profileId, 'email' => $email, 'token_epoch' => $epoch];
            if ($only !== null) {
                $claims['active_tenant_id'] = $only;
            }
            $this->audit('auth.login.2fa_required', $request, $only, $profileId);
            $tempJwt = $this->jwtParser->create($claims, 300, 'temp');
            if ($tokenMode) {
                return Response::json(['requires_2fa' => true, 'temp_token' => $tempJwt], 202);
            }
            CookieManager::setTempToken($tempJwt, 300);

            return Response::json(['requires_2fa' => true], 202);
        }

        if ($only === null) {
            return $this->requireTenantSelection($profileId, $email, $memberships, $tokenMode, $epoch, $request);
        }

        return $this->issueSessionForProfile(
            $profileId,
            $only,
            $email,
            $epoch,
            $request,
            $tokenMode,
            auditMetadata: ['via' => 'email_code'],
            recordNewSession: true,
        );
    }

    /**
     * The answer for somebody who has proven who they are and has nowhere to go
     * because their access was suspended (WHIT-2106); null for everybody else.
     * Only for after that proof: said earlier it would tell a stranger that the
     * address has an account. It names no workspace.
     *
     * @param int|null $tenantId the one workspace they are signing in to, when there is one
     * @param string|null $via   as in the other failures; a password when null
     */
    public function pausedAccess(int $profileId, Request $request, ?int $tenantId = null, ?string $via = null): ?Response
    {
        if (!$this->accessIsPaused($profileId, $tenantId)) {
            return null;
        }
        $this->audit('auth.login.failure', $request, null, $profileId, [
            'reason' => 'access_paused',
        ] + ($via === null ? [] : ['via' => $via]));

        $words = "Your access is paused. Ask your workspace's administrator.";
        $why = ['reason' => 'access_paused'];

        return in_array($via, ['sso', 'app'], true) ? Response::error($words, 403, $why) : CredentialRefusal::error($words, $why);
    }

    /**
     * Whether they are in no workspace now because somebody suspended them. A
     * registration that was turned down is stored as suspended as well, with
     * `rejected_at`, and is not told apart. Active membership is asked again
     * here, because {@see listActiveMemberships()} answers a failed read with none.
     */
    private function accessIsPaused(int $profileId, ?int $tenantId): bool
    {
        try {
            // Login flow: one profile's memberships in every tenant, or in the one they sign in to (ADR 0005 §6)
            $stmt = $this->db->prepare(
                "SELECT 1 FROM memberships m
                   JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                  WHERE m.profile_id = ? AND m.status = 'suspended' AND m.rejected_at IS NULL"
                . ($tenantId === null
                    ? " AND NOT EXISTS (SELECT 1 FROM memberships o WHERE o.profile_id = m.profile_id AND o.status = 'active')"
                    : ' AND m.tenant_id = ?')
                . ' LIMIT 1'
            );
            $stmt->execute($tenantId === null ? [$profileId] : [$profileId, $tenantId]);

            return $stmt->fetchColumn() !== false;
        } catch (\PDOException) {
            return false;
        }
    }

    /** Who is signed in on this browser, for a public page that greets them; null: nobody. */
    public function signedInProfile(Request $request): ?int
    {
        $profileId = $this->resolveAccessClaims($request)['profile_id'] ?? null;

        return is_int($profileId) && $profileId > 0 ? $profileId : null;
    }

    /**
     * Mint the session for somebody whose account an emailed invitation has just
     * made, with the password they chose a moment ago (WHIT-1980).
     *
     * WHOSE ACCOUNT IT IS, AND THAT IT IS NEW, IS THE CALLER'S TO KNOW
     * ({@see \Whity\Core\Identity\InvitationService::accept()}). Checked again
     * here: a locked account, or one with a second step, never gets in this way,
     * and the workspace's own rule for a second step answers before any session
     * does, as at every sign-in. A client that keeps its own tokens signs in
     * with the password: this is for the page the link opens.
     */
    public function completeInvitationEntry(int $profileId, int $tenantId, string $email, Request $request): Response
    {
        $reason = $this->sessionRefusalReason($profileId)
            ?? (self::dbTruthy($this->profileTwoFactorEnabled($profileId)) ? 'second_step_on' : null)
            ?? (self::isTokenMode($request) ? 'token_client' : null)
            ?? ($this->hasActiveMembershipInTenant($profileId, $tenantId) ? null : 'no_active_membership');
        if ($reason !== null) {
            $this->audit('auth.login.failure', $request, $tenantId, $profileId, ['reason' => $reason, 'via' => 'invitation']);

            return CredentialRefusal::error('Invalid credentials');
        }

        return $this->issueSessionForProfile(
            $profileId,
            $tenantId,
            $email,
            $this->currentProfileTokenEpoch($profileId),
            $request,
            auditMetadata: ['via' => 'invitation'],
            recordNewSession: true,
        );
    }

    /**
     * Whether the workspace's "everyone sets up two-step" policy passes this
     * person over (WHIT-1617): where emailed codes are on, its customers sign
     * in with one each time, so an authenticator app is asked of staff only. A
     * customer who set one up is still asked for it.
     */
    private function usesEmailCodes(int $profileId, int $tenantId): bool
    {
        if (!EmailSignInCodes::allowed($this->settingsService)) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) AS total, SUM(CASE WHEN kind = 'customer' THEN 1 ELSE 0 END) AS customers
               FROM memberships WHERE profile_id = ? AND tenant_id = ? AND status = 'active'"
        );
        $stmt->execute([$profileId, $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row !== false && (int) $row['total'] > 0 && (int) $row['total'] === (int) $row['customers'];
    }

    /**
     * Resolve validated access-token claims from the request.
     *
     * Precedence (WC-ddcd16ad):
     *   1. Cookie `access_token` — browser context; wins when present.
     *   2. Authorization: Bearer header — non-browser token-mode context.
     *
     * Rationale for cookie-first: CSRF attacks exploit AMBIENT (cookie) credentials;
     * an explicit Authorization header set by a native client is not forgeable
     * cross-site (the CORS preflight stops it).  We keep the browser flow identical
     * by never reading the Bearer header when a cookie is already present.  A
     * native client that also inadvertently sends a cookie (e.g. a misconfigured
     * client library) therefore authenticates via the cookie path — this is safe
     * because cookies are always validated with the same rigour.
     *
     * @param Request $request The incoming HTTP request.
     * @return array<string, mixed>|null Decoded claims, or null when no valid token.
     */
    private function resolveAccessClaims(Request $request): ?array
    {
        // Cookie path — classic browser flow.
        $fromCookie = $this->tokenValidator->validateAccessToken();
        if ($fromCookie !== null) {
            return $fromCookie;
        }

        // Bearer fallback — token mode / non-browser client.
        $authHeader = $request->getHeader('Authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $m) === 1) {
            return $this->tokenValidator->validateAccessTokenFromBearer($m[1]);
        }

        return null;
    }

    /**
     * Resolve the short-lived 2FA temp token from the request (#391).
     *
     * Cookie-first (classic browser flow, set by the login step's
     * `requires_2fa` branch), then `Authorization: Bearer`, then a
     * `temp_token` body field — same precedence design as
     * {@see resolveAccessClaims()} and {@see handleRefresh()}'s token
     * resolution, so a token-mode client that received the temp token in the
     * login response body (no cookie jar) can still complete the 2FA step.
     *
     * @param Request $request The incoming HTTP request.
     * @return string|null The raw (unparsed) temp token JWT, or null if absent.
     */
    private function resolveTempToken(Request $request): ?string
    {
        // The page's own second step, never one another tab is in the middle of (WHIT-2175).
        $fromCookie = $request instanceof AppSignInRequest ? null : CookieManager::getTempToken();
        if ($fromCookie !== null) {
            return $fromCookie;
        }

        $authHeader = $request->getHeader('Authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $m) === 1) {
            return $m[1];
        }

        return self::bodyToken($request, 'temp_token');
    }

    /**
     * Determine whether the request opts in to token-body mode (WC-ddcd16ad).
     *
     * Token mode is signalled by the request header `X-Auth-Mode: token` on the
     * issuance endpoints (login, select-tenant, switch-tenant, refresh).  When
     * present, tokens are returned in the JSON body and NO Set-Cookie is emitted.
     * When absent, the classic cookie flow is used (zero regression for browsers).
     *
     * @param Request $request The incoming HTTP request.
     * @return bool True when the caller has opted in to token-body mode.
     */
    private static function isTokenMode(Request $request): bool
    {
        $header = $request->getHeader('X-Auth-Mode');
        return $header !== null && strtolower(trim($header)) === 'token';
    }

    /**
     * Whether a request made with a session gets its new tokens in the body: it
     * asked for that and is not signed in by the browser's cookie. The cookie is
     * out of reach for scripts on the page, so its session never comes back in a
     * body they can read. Ask before the session is ended or renewed.
     */
    private function answersInBody(Request $request): bool
    {
        return self::isTokenMode($request) && $this->tokenValidator->validateAccessToken() === null;
    }

    /**
     * Mint the access + refresh session for a resolved (profile, tenant) pair and
     * either set the auth cookies (browser mode) or return the tokens in the JSON
     * body (token mode, WC-ddcd16ad). Shared by the single-membership login path,
     * the post-2FA completion, and the tenant-selection endpoint.
     *
     * Post-cutover (step E): emits only {profile_id, active_tenant_id, email,
     * role, token_epoch} — no legacy user_id/tenant_id claims. Role is resolved
     * from the active membership (memberships is the canonical role store,
     * ADR 0005 §6). Epoch is always profiles.token_epoch.
     *
     * Callers MUST have already authorised (profile_id, tenantId): this method
     * does not re-check membership.
     *
     * @param int                  $profileId       Authenticated profile.
     * @param int                  $activeTenantId  The resolved (authorised) tenant.
     * @param string               $email           Normalised email for claims/response.
     * @param int                  $profileEpoch    The current profiles.token_epoch.
     * @param Request              $request         For audit context.
     * @param bool                 $tokenMode       When true, return tokens in body (WC-ddcd16ad);
     *                                               when false, set cookies (classic browser flow).
     * @param string               $auditAction     Audit event name to emit for this session
     *                                               issuance. Defaults to the login event; the
     *                                               tenant-switch path passes a distinct event so
     *                                               switches are not indistinguishable from logins
     *                                               in the audit trail (WC-f8164c87).
     * @param array<string, mixed> $auditMetadata   Extra audit metadata to attach to the event.
     * @param array<string, mixed> $extraTokenBody  Extra fields merged into the token-mode JSON
     *                                               body (e.g. the WC-desktop-ttl offline-lock
     *                                               window on a device-token exchange). Ignored in
     *                                               cookie mode.
     */
    private function issueSessionForProfile(
        int $profileId,
        int $activeTenantId,
        string $email,
        int $profileEpoch,
        Request $request,
        bool $tokenMode = false,
        string $auditAction = 'auth.login.success',
        array $auditMetadata = [],
        bool $recordNewSession = false,
        ?string $rotateSessionFromJti = null,
        array $extraTokenBody = [],
        ?int $confinedTenantId = null,
        bool $withRefreshToken = true,
        ?int $deviceId = null
    ): Response
    {
        // A deactivated profile gets no session, whichever path got here (#2227).
        // Login, refresh and tenant selection checked this themselves; the
        // device-credential exchange and the 2FA step did not, so a desktop app
        // holding a device credential kept minting sessions after "Deactivate".
        // Generic wording: a deactivation-specific error is an enumeration oracle.
        $refusalReason = $this->sessionRefusalReason($profileId);
        if ($refusalReason !== null) {
            $this->audit('auth.login.failure', $request, $activeTenantId, $profileId, [
                'reason' => $refusalReason,
            ]);

            return CredentialRefusal::error('Invalid credentials');
        }

        // #2249: a session confined to one workspace is only ever minted INTO
        // that workspace. Every caller already passes the confined tenant as the
        // active one; this is the chokepoint that keeps it so.
        if ($confinedTenantId !== null && $confinedTenantId !== $activeTenantId) {
            return Response::error(TenantConfinement::REFUSAL, 403);
        }

        // WHIT-1368: a workspace that is closing opens for its owners only.
        // Signing in, refreshing, switching and a device all end up here.
        if ($this->lifecycle !== null && !$this->lifecycle->admits($activeTenantId, $profileId)) {
            $told = $this->lifecycle->refusalFor($activeTenantId, $profileId);

            return Response::error($told['message'] ?? 'Invalid credentials', 403, $told['more'] ?? []);
        }

        // Resolve role from the active membership (post-cutover: no legacy users row).
        // Memberships is the canonical role store (ADR 0005 §6)
        $roleName = '';
        $membershipStmt = $this->db->prepare(
            "SELECT r.name AS role, m.ou_id AS ou_id
             FROM memberships m
             LEFT JOIN roles r ON r.id = m.role_id
             WHERE m.profile_id = ? AND m.tenant_id = ? AND m.status = 'active'
             ORDER BY m.is_primary DESC, m.id ASC
             LIMIT 1"
        );
        $membershipStmt->execute([$profileId, $activeTenantId]);
        $membershipRow = $membershipStmt->fetch(PDO::FETCH_ASSOC);
        if ($membershipRow === false) {
            // Fail closed: no ACTIVE membership in the target tenant means it was
            // revoked/suspended (possibly during the 2FA challenge window) or never
            // existed. Never mint a session on a stale claim — the system tenant
            // (0) included, whose cross-tenant authority is the costliest to leave
            // lingering (the per-request guard checks it too since #2229). Every
            // other caller pre-verifies membership; this is the chokepoint that
            // also covers the single-membership 2FA branch, which trusts the
            // temp-token claim.
            return CredentialRefusal::error('No active membership for the requested tenant');
        }
        $roleName = (string) ($membershipRow['role'] ?? '');
        $ouId = ($membershipRow['ou_id'] ?? null) !== null ? (int) $membershipRow['ou_id'] : null;

        // WC-525: admin-enforced 2FA policy gate. Checked at THIS chokepoint —
        // every login-completion path (direct login, post-2FA-verify,
        // post-tenant-selection) converges here — so a single check covers all
        // of them rather than duplicating it per path. Before the deadline,
        // $enrollmentDeadline is non-null but the session still mints (with a
        // nag flag in the response); at/after it, a refusal Response is
        // returned instead of ever reaching the claim-issuing code below.
        $refusal = $this->twoFactorPolicyRefusal($profileId, $activeTenantId, $ouId, $email, $profileEpoch, $request, $confinedTenantId);
        if ($refusal !== null) {
            return $refusal;
        }
        // Every check has passed. Core's own page only asked who this is (WHIT-2175):
        // no token is made here, and the exchange comes through all of this again.
        if ($request instanceof AppSignInRequest) {
            return $request->prove($profileId, $email, $profileEpoch);
        }
        $enrollmentDeadline = $this->twoFactorPolicyNagDeadline($profileId, $activeTenantId, $ouId, $request);

        $claims = [
            'profile_id'       => $profileId,
            'active_tenant_id' => $activeTenantId,
            'email'            => $email,
            'role'             => $roleName,
            'token_epoch'      => $profileEpoch,
        ];
        if ($confinedTenantId !== null) {
            $claims[TenantConfinement::CLAIM] = $confinedTenantId;
        }
        // A desktop's access token names its device (whity-desktop ADR 0006,
        // WHIT-1672), so the remote relay knows a computer from a phone.
        if ($deviceId !== null) {
            $claims[self::DEVICE_CLAIM] = $deviceId;
        }

        $accessTokenStr  = $this->jwtParser->create($claims, 900, 'access');

        // The device-credential exchange gets an access token only (#2265). The
        // device credential IS that client's refresh credential: a 7-day refresh
        // token beside it rotated forever through /auth/refresh, out of reach of
        // device revocation and of auth.desktop_login_max_hours, and listed
        // nowhere. Token mode only; it never sets cookies.
        if (!$withRefreshToken) {
            $this->audit($auditAction, $request, $activeTenantId, $profileId, $auditMetadata);

            return Response::json([
                'access_token' => $accessTokenStr,
                'token_type'   => 'Bearer',
                'expires_in'   => 900,
                'user'         => [
                    'id'        => $profileId,
                    'email'     => $email,
                    'role'      => $roleName,
                    'tenant_id' => $activeTenantId,
                ],
            ] + $extraTokenBody, 200);
        }

        // The refresh token names its session family (#2264): a new family on a
        // new sign-in, the caller's own on a re-mint.
        if ($recordNewSession) {
            $claims['fam'] = $this->sessionFamilyFor(null);
        } elseif ($rotateSessionFromJti !== null) {
            $claims['fam'] = $this->sessionFamilyFor($rotateSessionFromJti);
        }
        $refreshTokenStr = $this->jwtParser->create($claims, 604800, 'refresh');

        // Session registry (WC-f): record a new interactive session on login /
        // tenant selection, or rotate the caller's existing session on a re-mint
        // (switch-tenant / logout-others). Best-effort — a session-table failure
        // must never break auth. Device-token exchanges pass neither flag, so a
        // native client's ephemeral access token is NOT tracked here (it lives in
        // the devices list instead).
        if ($recordNewSession || $rotateSessionFromJti !== null) {
            $recorded = $this->recordSession(
                $accessTokenStr,
                $refreshTokenStr,
                $profileId,
                $activeTenantId,
                $request,
                $recordNewSession,
                $rotateSessionFromJti
            );
            // Another request moved this session on first: only its tokens count.
            if (!$recorded && $auditAction === 'auth.tenant_switch') {
                return self::refreshRetry();
            }
        }

        if ($tokenMode) {
            // Token-body mode (WC-ddcd16ad): return tokens in JSON, set NO cookies.
        } else {
            // Classic browser flow: store tokens in HttpOnly cookies.
            CookieManager::setAccessToken($accessTokenStr, 900);
            CookieManager::setRefreshToken($refreshTokenStr, 604800);
        }

        $this->audit($auditAction, $request, $activeTenantId, $profileId, $auditMetadata);

        $userShape = [
            'id'        => $profileId,
            'email'     => $email,
            'role'      => $roleName,
            'tenant_id' => $activeTenantId,
        ];

        // WC-525: nag fields, present only during an applicable policy's grace
        // period (a hard refusal above never reaches this point).
        $enrollmentNag = $enrollmentDeadline !== null
            ? ['two_factor_enrollment_required' => true, 'two_factor_enrollment_deadline' => $enrollmentDeadline]
            : [];

        if ($tokenMode) {
            return Response::json([
                'access_token'  => $accessTokenStr,
                'refresh_token' => $refreshTokenStr,
                'token_type'    => 'Bearer',
                'expires_in'    => 900,
                'user'          => $userShape,
            ] + $enrollmentNag + $extraTokenBody, 200);
        }

        return Response::json(['user' => $userShape] + $enrollmentNag, 200);
    }

    /**
     * Read `profiles.two_factor_enabled` for the WC-525 policy check. Returns
     * the raw column value (use {@see self::dbTruthy()}), or false when the
     * profile row is missing (should not happen — issueSessionForProfile()
     * only reaches this after a live membership join proved the profile
     * exists — but fails closed rather than throwing).
     *
     * @return mixed
     */
    private function profileTwoFactorEnabled(int $profileId)
    {
        $stmt = $this->db->prepare('SELECT two_factor_enabled FROM profiles WHERE id = ? LIMIT 1');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? false : ($row['two_factor_enabled'] ?? false);
    }

    /**
     * The profile's `ou_id` from its ACTIVE membership in the given tenant, or
     * null when there is no OU assignment (or no active membership at all —
     * callers that need a hard membership guarantee already re-check it via
     * {@see self::issueSessionForProfile()}'s own join).
     */
    private function activeMembershipOuId(int $profileId, int $activeTenantId): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT ou_id FROM memberships
             WHERE profile_id = ? AND tenant_id = ? AND status = 'active'
             ORDER BY is_primary DESC, id ASC
             LIMIT 1"
        );
        $stmt->execute([$profileId, $activeTenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        if ($row === false || ($row['ou_id'] ?? null) === null) {
            return null;
        }

        return (int) $row['ou_id'];
    }

    /**
     * WC-525 refusal check: builds the `requires_2fa_enrollment` gate Response
     * when an applicable admin 2FA policy's grace period has expired for a
     * profile that has not enrolled, or null when the caller may proceed
     * (no policy, already enrolled, or still within grace).
     *
     * Exposed as its OWN method — not inlined into
     * {@see self::issueSessionForProfile()} — so a caller that does
     * DESTRUCTIVE work before re-minting a session (e.g.
     * {@see self::handleLogoutOthers()}, which revokes every other session and
     * bumps the profile's token_epoch) can check this FIRST and skip that work
     * entirely on a refusal, rather than destroying the caller's OWN
     * still-valid session out from under them only to then refuse to replace
     * it.
     */
    private function twoFactorPolicyRefusal(
        int $profileId,
        int $activeTenantId,
        ?int $ouId,
        string $email,
        int $profileEpoch,
        Request $request,
        ?int $confinedTenantId = null
    ): ?Response {
        if ($this->twoFactorPolicyResolver === null) {
            return null;
        }
        if (self::dbTruthy($this->profileTwoFactorEnabled($profileId))) {
            return null;
        }
        if ($this->usesEmailCodes($profileId, $activeTenantId)
            || !$this->twoFactorPolicyResolver->isEnforced($activeTenantId, $profileId, $ouId)) {
            return null;
        }

        $deadline = $this->twoFactorPolicyResolver->enforcementDeadline($activeTenantId, $profileId, $ouId);
        if ($deadline === null || time() < $deadline) {
            return null;
        }

        $this->audit('auth.two_factor_policy.login_refused', $request, $activeTenantId, $profileId);

        $enrollmentClaims = [
            'profile_id'       => $profileId,
            'active_tenant_id' => $activeTenantId,
            'email'            => $email,
            'token_epoch'      => $profileEpoch,
        ];
        if ($confinedTenantId !== null) {
            // #2249: the enrollment step of a confined sign-in stays confined.
            $enrollmentClaims[TenantConfinement::CLAIM] = $confinedTenantId;
        }
        $enrollmentJwt = $this->jwtParser->create($enrollmentClaims, 600, 'two_factor_enrollment');
        // This set-up replaces one somebody else may have left in this browser (WHIT-2136).
        CookieManager::clearTwoFactorEnrollmentToken();

        return Response::json([
            'requires_2fa_enrollment' => true,
            'enrollment_token'        => $enrollmentJwt,
            'enrollment_deadline'     => $deadline,
        ], 202);
    }

    /**
     * Whether a workspace's two-step rule would refuse this person a session
     * there right now ({@see self::twoFactorPolicyRefusal()}): asked by the
     * /api/me/workspaces routes, which act in a workspace without switching
     * into it and must not be a way around its rule (WHIT-1365).
     */
    public function twoStepBlocks(int $profileId, int $tenantId): bool
    {
        if ($this->twoFactorPolicyResolver === null
            || self::dbTruthy($this->profileTwoFactorEnabled($profileId))
            || $this->usesEmailCodes($profileId, $tenantId)) {
            return false;
        }
        $deadline = $this->twoFactorPolicyResolver->enforcementDeadline(
            $tenantId,
            $profileId,
            $this->activeMembershipOuId($profileId, $tenantId)
        );

        return $deadline !== null && time() >= $deadline;
    }

    /**
     * WC-525 grace-period nag: the enrollment deadline to surface in a
     * successful login response (`two_factor_enrollment_required` +
     * `two_factor_enrollment_deadline`), or null when nothing should be
     * surfaced (no policy, already enrolled — {@see self::twoFactorPolicyRefusal()}
     * would already have refused a past-deadline caller before this is ever
     * reached).
     *
     * Also emits the `auth.two_factor_policy.enrollment_required` audit event
     * — once per session issuance, alongside the login/switch/etc. event
     * {@see self::issueSessionForProfile()} already records.
     */
    private function twoFactorPolicyNagDeadline(
        int $profileId,
        int $activeTenantId,
        ?int $ouId,
        Request $request,
        bool $audit = true
    ): ?int {
        if ($this->twoFactorPolicyResolver === null) {
            return null;
        }
        if (self::dbTruthy($this->profileTwoFactorEnabled($profileId))) {
            return null;
        }
        if ($this->usesEmailCodes($profileId, $activeTenantId)
            || !$this->twoFactorPolicyResolver->isEnforced($activeTenantId, $profileId, $ouId)) {
            return null;
        }

        $deadline = $this->twoFactorPolicyResolver->enforcementDeadline($activeTenantId, $profileId, $ouId);
        if ($deadline === null) {
            return null;
        }

        if ($audit) {
            $this->audit('auth.two_factor_policy.enrollment_required', $request, $activeTenantId, $profileId);
        }

        return $deadline;
    }

    /**
     * List the profile's active memberships (ADR 0005 §6).
     *
     * Returns one entry per WORKSPACE with an active membership, each as
     * {tenant_id, tenant_name, role, roles, kind}, ordered by tenant_id ASC for
     * a stable UI. Several rows in one workspace (one per role) fold into one
     * entry: `role` is the primary row's, `roles` lists them all.
     *
     * SYSTEM TENANT (id 0): tenant 0 is the LEGITIMATE home of the system admin
     * (system@whity.local, seeded by migration 036 with its ONLY membership in
     * tenant 0). It is therefore NOT filtered out here — a single tenant-0
     * membership is a valid login that yields correct system authority.
     *
     * The escalation the review flagged is a MULTI-membership profile where a
     * naive "lowest tenant_id" auto-pick would silently prefer 0 over a real
     * tenant. That is closed at the CALL SITE, not here: a profile with >1 active
     * membership is ALWAYS sent through the §6 selection prompt (no auto-pick at
     * all), so tenant 0 can never be silently minted for a multi-membership user.
     * The genuine integrity guard (don't grant tenant-0 memberships to non-admins)
     * belongs at membership CREATION — see the follow-up note on
     * MembershipRepository::insert.
     *
     * Login flow — enumerates all tenant memberships for one profile (ADR 0005 §6)
     *
     * @param int $profileId The profile whose memberships to query.
     * @return list<array{tenant_id:int, tenant_name:string, tenant_name_language:string, tenant_names:array<string, string>|\stdClass, role:string, roles:list<string>, kind:string}>
     */
    public function listActiveMemberships(int $profileId): array
    {
        try {
            // m.* rather than m.kind: schemas from before migration 222 have
            // no column, and every row there is staff (WHIT-915).
            // @tenant-guard-ignore: login flow — enumerates all tenant memberships for one profile (ADR 0005 §6)
            $stmt = $this->db->prepare(
                "SELECT m.*, t.name AS tenant_name, t.name_language AS tenant_name_language, t.slug AS tenant_slug, r.name AS role
                 FROM memberships m
                 JOIN tenants t ON t.id = m.tenant_id
                 LEFT JOIN roles r ON r.id = m.role_id
                 WHERE m.profile_id = ? AND m.status = 'active'
                 ORDER BY m.tenant_id ASC, m.is_primary DESC, m.id ASC"
            );
            $stmt->execute([$profileId]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Each workspace's name in every language it has, so the switcher
            // can show the reader's language (#821). `tenant_name` stays the
            // original.
            // A failed read costs the other languages, never the sign-in.
            try {
                $others = (new LocalizedTexts($this->db))->forTenants(
                    array_map(static fn (array $row): int => (int) $row['tenant_id'], $rows)
                );
            } catch (\Exception) {
                $others = [];
            }

            // ONE entry per workspace. A person may hold several roles in one
            // workspace (#712 §1: one membership row per role, the primary row
            // first); listing each row would show the same workspace once per
            // role in every picker. Permissions there are already the union of
            // all the rows (RoleChecker), so the entry names every role.
            $out = [];
            foreach ($rows as $row) {
                $tenantId = (int) $row['tenant_id'];
                $role = (string) ($row['role'] ?? '');
                // `customer` for a membership from the workspace's own
                // sign-up: the app hides admin and create-workspace surfaces,
                // and RBAC caps it server-side. Any staff row makes the person
                // staff here, as RoleChecker::isCustomerOnly() decides.
                $kind = (string) ($row['kind'] ?? 'member');

                if (isset($out[$tenantId])) {
                    if ($role !== '' && !in_array($role, $out[$tenantId]['roles'], true)) {
                        $out[$tenantId]['roles'][] = $role;
                    }
                    if ($kind !== 'customer') {
                        $out[$tenantId]['kind'] = $kind;
                    }
                    continue;
                }

                $tenantName = (string) ($row['tenant_name'] ?? '');
                $nameLanguage = (string) ($row['tenant_name_language'] ?? '') !== '' ? (string) $row['tenant_name_language'] : 'en';
                $names = LocalizedText::merge($tenantName, $nameLanguage, $others[$tenantId] ?? []);
                $out[$tenantId] = [
                    'tenant_id'   => $tenantId,
                    'tenant_name' => $tenantName,
                    'tenant_name_language' => $nameLanguage,
                    'tenant_names' => $names === [] ? new \stdClass() : $names,
                    // WHIT-1534: the workspace's @handle, so a customer lands in
                    // its customer area (`/@handle`) instead of the staff home.
                    'tenant_slug' => is_string($row['tenant_slug'] ?? null) && $row['tenant_slug'] !== '' ? $row['tenant_slug'] : null,
                    // The primary row's role, kept for older clients.
                    'role'        => $role,
                    // Every role held here, the primary one first.
                    'roles'       => $role === '' ? [] : [$role],
                    'kind'        => $kind,
                    'is_owner'    => false,
                ];
            }

            // Which of these workspaces the person owns (WHIT-1169), so the app
            // can show "Owner" and owner-only actions. Their OWN rows only; a
            // failed read costs the badge, never the sign-in.
            if ($out !== []) {
                try {
                    // @tenant-guard-ignore: the person's own ownership rows across their workspaces, as at sign-in (ADR 0005 §6)
                    $owned = $this->db->prepare('SELECT tenant_id FROM workspace_owners WHERE profile_id = ?');
                    $owned->execute([$profileId]);
                    foreach ($owned->fetchAll(PDO::FETCH_COLUMN) as $ownedTenantId) {
                        if (isset($out[(int) $ownedTenantId])) {
                            $out[(int) $ownedTenantId]['is_owner'] = true;
                        }
                    }
                } catch (\Exception) {
                    // Before migration 300: nobody is recorded as an owner.
                }
            }
            return array_values($out);
        } catch (\Exception) {
            return [];
        }
    }

    /**
     * True when the profile holds an ACTIVE membership in the given tenant.
     *
     * Tenant 0 is allowed here: it is the system admin's legitimate tenant, and
     * this is an existence check for a tenant the caller EXPLICITLY selected (the
     * §6 completion). The multi-membership escalation is prevented by requiring an
     * explicit selection, not by hiding tenant 0.
     *
     * Login flow — membership existence check for one profile (ADR 0005 §6)
     */
    private function hasActiveMembershipInTenant(int $profileId, int $tenantId): bool
    {
        try {
            // Login flow — membership existence check (ADR 0005 §6)
            $stmt = $this->db->prepare(
                "SELECT 1 FROM memberships
                 WHERE profile_id = ? AND tenant_id = ? AND status = 'active'
                 LIMIT 1"
            );
            $stmt->execute([$profileId, $tenantId]);
            return $stmt->fetchColumn() !== false;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Normalize an email to the stored canonical form: LOWER(TRIM()).
     *
     * profile_emails stores case-folded, trimmed addresses (migration 035 +
     * seeder), and email is globally UNIQUE. Login MUST normalize the submitted
     * value the same way or a mixed-case/padded address 401s despite matching a
     * stored profile_email. Kept in one place so the login and any future
     * verification/registration paths agree on the canonical form.
     */
    private static function normalizeEmail(string $email): string
    {
        return \Whity\Core\Identity\EmailAddress::normalise($email);
    }

    /**
     * Coerce a DB boolean column to a real bool.
     *
     * Delegates to the canonical coercion (#891). {@see DbBool} records which
     * spellings each driver actually returns — measured on the PHP this
     * platform ships, not assumed — and why a bare `(bool)` cast is not an
     * equivalent substitute for it.
     */
    private static function dbTruthy(mixed $value): bool
    {
        return DbBool::of($value);
    }

    /**
     * Handle GET /api/me - Get current user session
     *
     * Returns the current authenticated user's data by validating the
     * access token from cookies. Also includes the caller's own active
     * memberships (WC-f8164c87) so the sidenav tenant-switcher can render
     * the available tenants without a separate round-trip.
     *
     * @param Request $request HTTP request
     * @return Response User data on success (200) or 401 on auth failure
     */
    public function handleMe(Request $request, array $params = []): Response
    {
        // Validate access token (cookie first, Bearer fallback for token-mode clients).
        $claims = $this->resolveAccessClaims($request);

        if ($claims === null) {
            return Response::error('Unauthorized', 401);
        }

        // Post-cutover: profile_id is the canonical identity (ADR 0005 §1).
        $profileId = isset($claims['profile_id']) && is_int($claims['profile_id'])
            ? $claims['profile_id']
            : null;

        if ($profileId === null) {
            return Response::error('Unauthorized', 401);
        }

        $activeTenantId = isset($claims['active_tenant_id']) && is_int($claims['active_tenant_id'])
            ? $claims['active_tenant_id']
            : null;

        $email  = isset($claims['email']) ? (string) $claims['email'] : null;
        $role   = isset($claims['role']) ? (string) $claims['role'] : null;

        $memberships = $this->listActiveMemberships($profileId);
        $confinedTenantId = TenantConfinement::of($claims);
        if ($confinedTenantId !== null) {
            // #2249: a confined session sees only its own workspace.
            $memberships = array_values(array_filter(
                $memberships,
                static fn (array $m): bool => $m['tenant_id'] === $confinedTenantId,
            ));
        }

        return Response::json([
            'user' => [
                'id'        => $profileId,
                'email'     => $email,
                // WHIT-872: the home greets a person by name.
                'display_name' => $this->profileDisplayName($profileId),
                // WHIT-1181: the person's own phone, E.164, or null.
                'phone'     => (new \Whity\Core\Identity\PersonalPhone($this->db))->of($profileId),
                'role'      => $role,
                'tenant_id' => $activeTenantId,
                // WHIT-1617: they sign in with emailed codes and may create one.
                'no_password' => (new AuthMethod($this->db))->hasNoWayIn($profileId),
            ],
            'memberships' => $this->withLogoAndLastUse($profileId, $memberships),
            // WHIT-1980: asked once, of somebody nobody has named or whose name
            // somebody else brought. Not of a confined session, which may not answer.
            'name_question' => $confinedTenantId === null ? (new \Whity\Core\Identity\ChosenName($this->db))->question($profileId) : null,
            // The same grace-period reminder sign-in answers with (WC-525), so
            // the app can show it on every page until the authenticator is set
            // up: a Unix time, or null. Read only; sign-in already audits it.
            'two_factor_enrollment_deadline' => $activeTenantId === null
                ? null
                : $this->twoFactorPolicyNagDeadline(
                    $profileId,
                    $activeTenantId,
                    $this->activeMembershipOuId($profileId, $activeTenantId),
                    $request,
                    false
                ),
        ], 200);
    }

    /**
     * What the workspace switcher shows beside each name (WHIT-1801): the
     * workspace's own logo, and when this person last used it, so the ones in
     * use come first on every device. Neither is worth failing `/me` for.
     *
     * @param list<array<string, mixed>> $memberships
     * @return list<array<string, mixed>>
     */
    private function withLogoAndLastUse(int $profileId, array $memberships): array
    {
        $lastUse = [];
        try {
            // @tenant-guard-ignore: the person's own sessions across their workspaces, as at sign-in (ADR 0005 §6)
            $stmt = $this->db->prepare('SELECT tenant_id, MAX(last_seen_at) AS last_used_at FROM sessions WHERE profile_id = ? GROUP BY tenant_id');
            $stmt->execute([$profileId]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $at = strtotime($row['last_used_at'] . ' UTC');
                if ($at !== false) {
                    $lastUse[(int) $row['tenant_id']] = gmdate('Y-m-d\TH:i:s\Z', $at);
                }
            }
        } catch (\Exception $e) {
            $this->logger->warning('Could not read when each workspace was last used', ['profile_id' => $profileId, 'error' => $e->getMessage()]);
        }

        return array_map(function (array $membership) use ($lastUse): array {
            $tenantId = (int) $membership['tenant_id'];
            $logo = [null, null];
            if ($this->workspaceLogo !== null) {
                try {
                    $logo = ($this->workspaceLogo)($tenantId);
                } catch (\Exception $e) {
                    $this->logger->warning('Could not read a workspace logo', ['tenant_id' => $tenantId, 'error' => $e->getMessage()]);
                }
            }

            return $membership + [
                'logo_url'      => $logo[0],
                'logo_dark_url' => $logo[1],
                'last_used_at'  => $lastUse[$tenantId] ?? null,
            ];
        }, $memberships);
    }

    private function profileDisplayName(int $profileId): ?string
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);
        $name = $stmt->fetchColumn();

        return is_string($name) && trim($name) !== '' ? $name : null;
    }

    /**
     * Handle POST /api/auth/switch-tenant — authenticated tenant switch
     * (WC-f8164c87).
     *
     * Lets an ALREADY-LOGGED-IN profile with 2+ active memberships change their
     * active tenant without re-logging in. Security model:
     *
     *  1. Requires a FULL session (access token cookie) — NOT a selection cookie.
     *  2. Takes {tenant_id} in the request body.
     *  3. Re-validates that the caller's profile holds an ACTIVE membership in
     *     the requested tenant (never trust the body alone — 403 otherwise).
     *  4. Re-mints the session JWT with the new active_tenant_id using the same
     *     issueSessionForProfile() path as login, so claim semantics, epoch
     *     handling, and dual-claim invariants are identical.
     *  5. Returns the new session user shape and re-issues both auth cookies.
     *
     * Split-brain invariant: the re-minted token carries ONLY the chosen
     * active_tenant_id. Any prior active_tenant_id is superseded — no two
     * valid session cookies can exist for different active tenants at the same
     * time (both cookies are replaced atomically by CookieManager::set*).
     *
     * @param Request              $request HTTP request with { tenant_id } in body.
     * @param array<string, mixed> $params  Unused route params.
     * @return Response Session (200), 400, 401, or 403.
     */
    public function handleSwitchTenant(Request $request, array $params = []): Response
    {
        // Require a full session (validated access token).
        // In token mode, fall back to Bearer header when the cookie is absent.
        $tokenMode = $this->answersInBody($request);
        $claims = $this->resolveAccessClaims($request);
        if ($claims === null) {
            return Response::error('Unauthorized', 401);
        }

        // Resolve the profile from the token. Post-cutover every session token
        // carries a positive-int profile_id (is_int, never is_numeric).
        $profileId = isset($claims['profile_id']) && is_int($claims['profile_id']) && $claims['profile_id'] > 0
            ? $claims['profile_id']
            : null;

        if ($profileId === null) {
            return Response::error('Tenant switching requires a current-session token', 401);
        }

        $body = JsonBody::parsed($request);
        if (!isset($body['tenant_id']) || !is_numeric($body['tenant_id'])) {
            return Response::error('tenant_id is required', 400);
        }
        $targetTenantId = (int) $body['tenant_id'];

        // #2249: a session from a workspace's own sign-in provider never leaves
        // that workspace.
        if (TenantConfinement::of($claims) !== null) {
            return Response::error(TenantConfinement::REFUSAL, 403);
        }

        // Authorization gate: the profile MUST hold an ACTIVE membership in the
        // target tenant. Never trust the request body alone — this is the
        // security boundary that prevents escalation to any arbitrary tenant.
        if (!$this->hasActiveMembershipInTenant($profileId, $targetTenantId)) {
            return Response::error('Access to the requested tenant is forbidden', 403);
        }

        // Re-read the email from claims for issueSessionForProfile().
        $email = isset($claims['email']) && is_string($claims['email'])
            ? $claims['email']
            : '';

        // Only a session that is still listed moves on. An access token whose
        // session ended, or that never had one (a device's own), is not a way
        // to a new one: the browser refreshes on a 401 and asks again.
        $currentJti = isset($claims['jti']) && is_string($claims['jti']) ? $claims['jti'] : '';
        if ($currentJti === '' || !$this->accessHasLiveSession($currentJti)) {
            $this->audit('auth.tenant_switch.failure', $request, $targetTenantId, $profileId, ['reason' => 'no_live_session']);

            return Response::error('Unauthorized', 401);
        }

        // The epoch this token was checked at, never a newer one: a password
        // changed in the meantime ends the new token as well.
        $profileEpoch = self::claimedEpoch($claims);

        // Mint a new session for the chosen (profile, tenant) pair using the
        // same issueSessionForProfile() as the login path — identical claim
        // model, epoch semantics, dual-claim window behaviour.
        return $this->issueSessionForProfile(
            $profileId,
            $targetTenantId,
            $email,
            $profileEpoch,
            $request,
            $tokenMode,
            'auth.tenant_switch',
            ['to_tenant_id' => $targetTenantId],
            // Same device continuing under a new active tenant → rotate the
            // caller's existing session row (matched by its current access jti).
            rotateSessionFromJti: $currentJti
        );
    }

    /**
     * What becomes of the caller's own session when they leave a workspace
     * (WHIT-1366). Asked before they leave, while their token still counts.
     *
     * A browser session in that workspace moves on to the person's next one, as
     * switch-tenant would, skipping any whose two-step rule refuses them. An
     * app that keeps its own tokens switches itself first, unless it has
     * nowhere to switch to.
     */
    public function sessionWhenLeaving(Request $request, int $tenantId): LeavingSession
    {
        $claims = $this->resolveAccessClaims($request);
        $profileId = $claims['profile_id'] ?? null;
        if ($claims === null || !is_int($profileId) || ($claims['active_tenant_id'] ?? null) !== $tenantId) {
            return new LeavingSession();
        }
        $others = array_values(array_filter(
            array_column($this->listActiveMemberships($profileId), 'tenant_id'),
            static fn (int $id): bool => $id !== $tenantId,
        ));
        if (self::isTokenMode($request) || CookieManager::getAccessToken() === null) {
            return new LeavingSession(isHere: true, mustSwitchFirst: $others !== []);
        }
        // The System workspace is the installation's own, so it comes last.
        usort($others, static fn (int $a, int $b): int => [$a === 0, $a] <=> [$b === 0, $b]);
        $email = is_string($claims['email'] ?? null) ? $claims['email'] : '';
        $jti = is_string($claims['jti'] ?? null) ? $claims['jti'] : null;
        $epoch = self::claimedEpoch($claims);

        return new LeavingSession(isHere: true, move: function () use ($request, $profileId, $others, $email, $jti, $epoch): ?int {
            foreach ($others as $next) {
                if ($this->twoStepBlocks($profileId, $next)) {
                    continue;
                }
                $moved = $this->issueSessionForProfile(
                    $profileId,
                    $next,
                    $email,
                    $epoch,
                    $request,
                    false,
                    'auth.tenant_switch',
                    ['to_tenant_id' => $next],
                    rotateSessionFromJti: $jti,
                );
                if ($moved->getStatusCode() === 200) {
                    return $next;
                }
            }
            CookieManager::clearAccessToken();
            CookieManager::clearRefreshToken();

            return null;
        });
    }

    // MIN_PASSWORD_LENGTH is now the single PasswordPolicy::MIN_LENGTH constant.

    /**
     * Handle PATCH /api/me - Self-service profile update (WC-64).
     *
     * Updates the CURRENTLY AUTHENTICATED user only. The acting user is resolved
     * exclusively from the validated access-token claims (never from the request
     * body), so this endpoint can never edit an arbitrary id and needs no
     * admin/RBAC permission beyond being authenticated.
     *
     * Tenant scoping: `/api/me` is a public route in
     * {@see \Whity\Http\Middleware\EnforceTenantIsolation} (it answers from the
     * token alone and TenantContext is intentionally NOT populated here, exactly
     * like {@see self::handleMe()}). The tenant boundary is therefore enforced
     * directly from the JWT's `tenant_id` claim: every read/uniqueness/write query
     * is scoped to `(id, tenant_id)` from the token, so the update can never reach
     * across tenants.
     *
     * Editable fields:
     *  - `email`    — validated for RFC format and for uniqueness WITHIN the
     *                 caller's tenant (the schema enforces UNIQUE(tenant_id, email)).
     *  - `password` — requires and verifies the CURRENT password before setting a
     *                 new bcrypt hash; the new password must satisfy
     *                 {@see \Whity\Core\PasswordPolicy::MIN_LENGTH}.
     *
     * `current_password` is required whenever a change is requested. The name is
     * changed at {@see \Whity\Api\MyNameApiHandler}; any `name` here is ignored.
     *
     * On a successful change the session is re-issued with the fresh epoch so the
     * (possibly new) email is reflected immediately by a subsequent `GET /api/me`
     * and the caller is not logged out by their own password change. In cookie
     * mode the access + refresh cookies are re-set; in token mode (X-Auth-Mode:
     * token, WC-ddcd16ad) the fresh tokens are returned in the body and NO cookie
     * is set. On a password change the caller's PRESENTED tokens are revoked —
     * the Bearer access + body refresh in token mode, or the two cookies in cookie
     * mode. The updated user is returned via the public shape (id/email/role) and
     * the bcrypt hash is never exposed. A structured audit record is logged.
     *
     * @param Request              $request HTTP request with optional `email`,
     *                                      `password` and required `current_password`.
     * @param array<string, mixed> $params  Unused route params.
     * @return Response Updated user (200) or an error (400/401/409).
     */
    public function handleUpdateMe(Request $request, array $params = []): Response
    {
        // Self-only: the acting user comes from the validated token, never the body.
        $claims = $this->resolveAccessClaims($request);
        if ($claims === null) {
            return Response::error('Unauthorized', 401);
        }

        $tokenMode = $this->answersInBody($request);

        $profileId = isset($claims['profile_id']) && is_int($claims['profile_id'])
            ? $claims['profile_id']
            : null;
        $activeTenantId = isset($claims['active_tenant_id']) && is_int($claims['active_tenant_id'])
            ? $claims['active_tenant_id']
            : null;

        if ($profileId === null || $activeTenantId === null) {
            return Response::error('Unauthorized', 401);
        }

        // #2249: the sign-in email and password belong to the person's global
        // account, which a workspace's own sign-in provider may not change.
        if (TenantConfinement::of($claims) !== null) {
            return Response::error(TenantConfinement::REFUSAL, 403, ['code' => 'workspace_sign_in']);
        }

        $body = JsonBody::parsed($request);

        $emailProvided    = array_key_exists('email', $body) && is_string($body['email']);
        $passwordProvided = isset($body['password']) && is_string($body['password']) && $body['password'] !== '';

        if (!$emailProvided && !$passwordProvided) {
            return Response::error('No changes provided', 400, ['code' => 'no_changes']);
        }

        // WHIT-1168: both changes are proved with the current password, and with
        // password sign-in off the address and the credential live with the
        // identity provider, so neither changes here.
        if (!\Whity\Core\Identity\PasswordSignIn::allowed($this->settingsService)) {
            return \Whity\Core\Identity\PasswordSignIn::refusal();
        }

        // Load the profile row (global identity table).
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $profStmt = $this->db->prepare(
            'SELECT id, password_hash, token_epoch FROM profiles WHERE id = ? LIMIT 1'
        );
        $profStmt->execute([$profileId]);
        $profile = $profStmt->fetch(PDO::FETCH_ASSOC);
        if (!$profile) {
            return Response::error('Unauthorized', 401);
        }

        // Load the primary profile_email row.
        // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
        $peStmt = $this->db->prepare(
            'SELECT id, email FROM profile_emails WHERE profile_id = ? AND is_primary = TRUE LIMIT 1'
        );
        $peStmt->execute([$profileId]);
        $profileEmail = $peStmt->fetch(PDO::FETCH_ASSOC);
        if (!$profileEmail) {
            return Response::error('Unauthorized', 401);
        }

        // #917: an IdP-backed account has no local password, so it can satisfy
        // neither the current-password gate below nor the change it guards.
        // Before this check it still failed — password_verify() against the
        // empty-string hash is false for every input — but it failed by saying
        // "Current password is incorrect", which is not what is wrong and sends
        // the account owner looking for a password that does not exist. Answered
        // plainly here; the caller IS the account, so there is nothing to
        // conceal from them. Refused for ANY change, not only a password one:
        // the gate protects the email change too, and there is no way for this
        // account to pass it.
        if ((new AuthMethod($this->db))->refusesLocalPassword($profileId)) {
            return Response::error(
                'This account signs in through an identity provider and has no local password. '
                . 'Manage its credentials with the provider, or ask an administrator to set a local password.',
                409,
                ['code' => 'no_password_here']
            );
        }

        // The current password must be supplied and verified for ANY change.
        $currentPassword = isset($body['current_password']) && is_string($body['current_password'])
            ? $body['current_password']
            : '';
        $ip = ClientIp::fromRequest($request);
        if ($this->proofThrottle?->isThrottled($profileId, $ip) === true) {
            return Response::error('Too many attempts', 429, ['reason' => 'throttled']);
        }
        if ($currentPassword === '' || !password_verify($currentPassword, (string) $profile['password_hash'])) {
            if ($currentPassword !== '') {
                $this->proofThrottle?->recordFailure($profileId, $ip);
            }

            return CredentialRefusal::error('Current password is incorrect', ['code' => 'password_wrong']);
        }
        $this->proofThrottle?->clearUser($profileId);

        $newEmail          = (string) $profileEmail['email'];
        $pendingEmail      = null;
        $passwordChanged   = false;

        if ($emailProvided) {
            $email = self::normalizeEmail((string) $body['email']);
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return Response::error('Invalid email format', 400, ['code' => 'email_invalid']);
            }

            if ($email !== (string) $profileEmail['email']) {
                // Uniqueness: profile_emails.email is globally UNIQUE.
                // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
                $checkStmt = $this->db->prepare(
                    'SELECT id FROM profile_emails WHERE ' . \Whity\Core\Identity\EmailAddress::MATCH . ' AND profile_id != ? LIMIT 1'
                );
                $checkStmt->execute([$email, $profileId]);
                if ($checkStmt->fetch()) {
                    return Response::error('Email already exists', 409, ['code' => 'email_taken']);
                }

                // WHIT-1246: the new address is ADDED, unconfirmed, beside the
                // current one, and a confirmation link goes to it. Rewriting the
                // primary row in place kept it verified, so anyone could claim an
                // address they do not own as a confirmed one, and a later sign-in
                // through an identity provider that vouches for that address
                // would be linked to their profile. The current password proves
                // who is asking, not who owns the new mailbox. It becomes the
                // sign-in address once confirmed and made primary under Email
                // addresses (MeEmailsApiHandler), as any added address does.
                // Profile_emails is a sanctioned GLOBAL identity table (ADR 0005 §2)
                $ownStmt = $this->db->prepare(
                    'SELECT verified FROM profile_emails WHERE profile_id = ? AND ' . \Whity\Core\Identity\EmailAddress::MATCH . ' LIMIT 1'
                );
                $ownStmt->execute([$profileId, $email]);
                $own = $ownStmt->fetch(PDO::FETCH_ASSOC);
                if (is_array($own) && self::dbTruthy($own['verified'])) {
                    return Response::error(
                        'That address is already confirmed. Make it your main address under Email addresses.',
                        409,
                        ['code' => 'email_yours']
                    );
                }
                if ($own === false) {
                    $countStmt = $this->db->prepare('SELECT COUNT(*) FROM profile_emails WHERE profile_id = ?');
                    $countStmt->execute([$profileId]);
                    if ((int) $countStmt->fetchColumn() >= MeEmailsApiHandler::MAX_EMAILS_PER_PROFILE) {
                        return Response::error('You have reached the maximum number of email addresses', 422, ['code' => 'too_many_emails', 'limit' => MeEmailsApiHandler::MAX_EMAILS_PER_PROFILE]);
                    }
                    $this->db->prepare(
                        'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
                         VALUES (?, ?, FALSE, FALSE, CURRENT_TIMESTAMP)'
                    )->execute([$profileId, $email]);
                }
                // A new address, or one added earlier and not yet confirmed: the
                // link goes (again) either way.
                if ($this->emailVerificationProvider !== null) {
                    try {
                        $this->emailVerificationProvider->sendVerification($profileId, $email);
                    } catch (\Throwable $e) {
                        // The address is recorded; the link can be sent again from
                        // Email addresses (resend-verification).
                        error_log('[update-me] confirmation link not sent: ' . $e->getMessage());
                    }
                }
                $pendingEmail = $email;
            }
        }

        if ($passwordProvided) {
            $newPassword = (string) $body['password'];
            try {
                PasswordPolicy::validate($newPassword);
            } catch (PasswordRefused $e) {
                return Response::error($e->getMessage(), 400, $e->details);
            }

            // Written through AuthMethod, the single writer of
            // profiles.password_hash (#917). It bumps token_epoch with the hash,
            // as this path always has, and refuses an IdP-backed profile a
            // second time in the statement that writes — unreachable here
            // because of the guard above, which is the arrangement intended:
            // the entry point explains, the writer enforces.
            (new AuthMethod($this->db))->setPasswordHash(
                $profileId,
                password_hash($newPassword, PASSWORD_BCRYPT)
            );
            $passwordChanged = true;
        }

        if ($passwordChanged) {
            // Revoke the caller's CURRENT session tokens on password change
            // (WC-185). In token mode the presented tokens are the Bearer access
            // header + the `refresh_token` body field — NOT cookies — so revoke
            // exactly those; in cookie mode revoke the two auth cookies.
            if ($tokenMode) {
                $this->revokeTokens([
                    $this->bearerToken($request),
                    $this->bodyRefreshToken($request),
                ]);
            } else {
                $this->revokeCurrentSessionTokens();
            }
        }

        // Re-issue the session with the fresh epoch so the caller is not logged
        // out by their own password change (the old tokens were just revoked).
        // Counted from the epoch this request was checked at: a second change
        // made meanwhile ends this session too.
        $currentEpoch = self::claimedEpoch($claims) + ($passwordChanged ? 1 : 0);
        $role = isset($claims['role']) ? (string) $claims['role'] : '';

        $newClaims = [
            'profile_id'       => $profileId,
            'active_tenant_id' => $activeTenantId,
            'email'            => $newEmail,
            'role'             => $role,
            'token_epoch'      => $currentEpoch,
        ];

        $currentJti = isset($claims['jti']) && is_string($claims['jti']) ? $claims['jti'] : null;
        $accessToken  = $this->jwtParser->create($newClaims, 900, 'access');
        $refreshToken = $this->jwtParser->create(
            $newClaims + ['fam' => $this->sessionFamilyFor($currentJti)],
            604800,
            'refresh'
        );

        // Rotate the caller's session row to the re-minted jtis (matched by the
        // access jti this request carried) so it stays live/listable after an
        // email or password change. Best-effort.
        if ($currentJti !== null) {
            $this->recordSession($accessToken, $refreshToken, $profileId, $activeTenantId, $request, false, $currentJti);
        }

        $this->logProfileUpdate($activeTenantId, $profileId, $emailProvided, $passwordChanged);
        // READINESS CO-9: a person's own sign-in details changing is on the
        // trail, not only in the process log. Never the password; the new
        // address waits unconfirmed, so it is named by its domain only.
        if ($passwordChanged) {
            $this->audit('auth.password.changed', $request, $activeTenantId, $profileId);
        }
        if ($pendingEmail !== null) {
            $at = strrpos($pendingEmail, '@');
            $this->audit('auth.email.change_requested', $request, $activeTenantId, $profileId, [
                'email_domain' => $at === false ? null : substr($pendingEmail, $at + 1),
            ]);
        }

        if ($tokenMode) {
            // Token-body mode (WC-ddcd16ad): return the fresh tokens in the body,
            // set NO cookies.
            return Response::json([
                'user' => [
                    'id'    => $profileId,
                    'email' => $newEmail,
                    'role'  => $role,
                ],
                'pending_email' => $pendingEmail,
                'access_token'  => $accessToken,
                'refresh_token' => $refreshToken,
                'token_type'    => 'Bearer',
                'expires_in'    => 900,
            ], 200);
        }

        // Cookie mode: re-issue both auth cookies with the fresh epoch.
        CookieManager::setAccessToken($accessToken, 900);
        CookieManager::setRefreshToken($refreshToken, 604800);

        return Response::json(['user' => [
            'id'    => $profileId,
            'email' => $newEmail,
            'role'  => $role,
        ], 'pending_email' => $pendingEmail], 200);
    }

    /**
     * Handle POST /api/v1/me/logout-others — sign out of all OTHER sessions and
     * devices, keeping only the caller's current session (WC-b-logout-others).
     *
     * Mechanism: bump `profiles.token_epoch`, which invalidates EVERY token the
     * profile holds — access, refresh, AND device credentials (all epoch-checked)
     * — across every browser/app/device, then immediately re-mint the CURRENT
     * session at the new epoch so the caller stays signed in here. Same primitive
     * a password change uses (handleUpdateMe), minus the password change. Because
     * revocation is a global epoch bump (sessions are stateless — no per-session
     * table), this is all-other-sessions, not selective; a specific native device
     * is instead revoked individually via DELETE /api/v1/devices/{id}.
     *
     * Self-authenticating (cookie OR Bearer access token) via resolveAccessClaims,
     * like the sibling /me and /auth/refresh endpoints.
     *
     * @param array<string, mixed> $params
     */
    public function handleLogoutOthers(Request $request, array $params = []): Response
    {
        $claims = $this->resolveAccessClaims($request);
        if ($claims === null) {
            return Response::error('Unauthorized', 401);
        }

        // Fail closed (WC-idcut-E): profile_id must be a strict positive int;
        // active_tenant_id may be 0 (system tenant), so require >= 0.
        $profileId      = isset($claims['profile_id']) && is_int($claims['profile_id']) ? $claims['profile_id'] : null;
        $activeTenantId = isset($claims['active_tenant_id']) && is_int($claims['active_tenant_id']) ? $claims['active_tenant_id'] : null;
        if ($profileId === null || $profileId <= 0 || $activeTenantId === null || $activeTenantId < 0) {
            return Response::error('Unauthorized', 401);
        }
        // #2249: signing the person out everywhere reaches every workspace.
        if (TenantConfinement::of($claims) !== null) {
            return Response::error(TenantConfinement::REFUSAL, 403);
        }
        $email = isset($claims['email']) && is_string($claims['email']) ? $claims['email'] : '';
        $currentJti = isset($claims['jti']) && is_string($claims['jti']) ? $claims['jti'] : '';
        $tokenMode = $this->answersInBody($request);

        // WC-525: check the 2FA-policy refusal gate BEFORE any destructive work
        // below. revokeAllExcept() + the epoch bump both take effect
        // immediately and unconditionally — including on the CALLER's own
        // current session — on the assumption that issueSessionForProfile()
        // at the end of this method will always re-mint a fresh session for
        // this device. If the gate would instead refuse (past an enforced
        // policy's deadline), that assumption is false: without this
        // early-exit the caller would have their own live session destroyed
        // and be handed only a narrow enrollment token in its place — a
        // caller who merely wanted to sign OTHER devices out would find
        // THIS device logged out too.
        $ouId = $this->activeMembershipOuId($profileId, $activeTenantId);
        $refusal = $this->twoFactorPolicyRefusal(
            $profileId,
            $activeTenantId,
            $ouId,
            $email,
            self::claimedEpoch($claims),
            $request
        );
        if ($refusal !== null) {
            return $refusal;
        }

        // Bump the epoch → every OTHER token for this profile (access/refresh/device)
        // is now epoch-stale and rejected on next use. Only from the epoch this
        // token was checked at: when the password changed meanwhile, this
        // session is one of those it ended.
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $tokenEpoch = self::claimedEpoch($claims);
        $bump = $this->db->prepare(
            'UPDATE profiles SET token_epoch = token_epoch + 1, updated_at = CURRENT_TIMESTAMP WHERE id = ? AND token_epoch = ?'
        );
        $bump->execute([$profileId, $tokenEpoch]);
        if ($bump->rowCount() !== 1) {
            return Response::error('Unauthorized', 401);
        }

        // Mark every OTHER session row revoked (list accuracy + blacklist), keeping
        // the caller's current one (matched by its access jti). Best-effort.
        if ($currentJti !== '') {
            try {
                $this->sessions()->revokeAllExcept($profileId, $activeTenantId, $currentJti);
            } catch (\Throwable $e) {
                error_log('[sessions] logout-others revokeAllExcept failed: ' . $e->getMessage());
            }
        }

        // Re-mint the CURRENT session at the new epoch so THIS device stays signed
        // in, rotating its session row to the fresh jtis. issueSessionForProfile
        // re-resolves the role from an ACTIVE membership (fails closed if revoked),
        // sets cookies (cookie mode) or returns tokens (token mode), and audits.
        return $this->issueSessionForProfile(
            $profileId,
            $activeTenantId,
            $email,
            $tokenEpoch + 1,
            $request,
            $tokenMode,
            'auth.logout_others',
            [],
            rotateSessionFromJti: $currentJti !== '' ? $currentJti : null
        );
    }

    /**
     * The claims of the browser session this request carries, or null.
     *
     * @return array<string, mixed>|null
     */
    public function browserSession(): ?array
    {
        return $this->tokenValidator->validateAccessToken();
    }

    /**
     * Who is signed in in this browser, for the page that asks whether an app
     * may be too (WHIT-2175); null when somebody has to sign in first. The
     * access cookie lasts minutes, so the refresh cookie counts as well. It is
     * only read here: nothing is renewed.
     *
     * Either way the session must still be listed, as for changing workspace: an
     * access cookie outlives its session by minutes, and is no way to a new one.
     * A desktop's token is a computer's, not a browser's, and is not taken.
     *
     * @return array{profile_id: int, email: string, token_epoch: int, confined_to: ?int, session: int}|null
     */
    public function signedInHere(): ?array
    {
        $claims = $this->tokenValidator->validateAccessToken();
        $session = $claims === null ? null : $this->liveSessionOf($claims);
        if ($claims === null || $session === null) {
            $claims = $this->tokenValidator->validateRefreshToken();
            $session = $claims === null ? null : $this->liveSessionOf($claims);
            if ($claims === null || $session === null) {
                return null;
            }
        }
        $profileId = $claims['profile_id'] ?? null;
        $email = $claims['email'] ?? null;
        $confinedTo = TenantConfinement::of($claims);
        if (!is_int($profileId) || $profileId <= 0 || !is_string($email) || $email === '' || isset($claims[self::DEVICE_CLAIM])
            || ($confinedTo !== null && $confinedTo < 0) || $this->sessionRefusalReason($profileId) !== null
        ) {
            return null;
        }

        return ['profile_id' => $profileId, 'email' => $email, 'token_epoch' => self::claimedEpoch($claims), 'confined_to' => $confinedTo, 'session' => $session];
    }

    /**
     * The listed session a validated token belongs to; fails closed.
     *
     * @param array<string, mixed> $claims
     */
    private function liveSessionOf(array $claims): ?int
    {
        try {
            return is_string($claims['jti'] ?? null) && $claims['jti'] !== '' ? $this->sessions()->liveIdOf($claims['jti']) : null;
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[sessions] live-session check failed', $e);

            return null;
        }
    }

    /**
     * Go on in this browser after every session of the account ended because of
     * something the person signed in here has just done. A new session in place of
     * the one read before, with the same refusals as any sign-in; never throws.
     *
     * @param array<string, mixed> $claims from {@see self::browserSession()}, read before
     */
    public function keepBrowserSession(Request $request, array $claims): void
    {
        $profileId = $claims['profile_id'] ?? null;
        $tenantId = $claims['active_tenant_id'] ?? null;
        if (!is_int($profileId) || $profileId <= 0 || !is_int($tenantId) || $tenantId < 0 || TenantConfinement::of($claims) !== null) {
            return;
        }
        try {
            $this->issueSessionForProfile(
                $profileId,
                $tenantId,
                is_string($claims['email'] ?? null) ? $claims['email'] : '',
                // One more than the epoch it was read at, which is what the fresh start
                // added: a sign-out made in the same moment ends this session too.
                self::claimedEpoch($claims) + 1,
                $request,
                false,
                'auth.session.kept',
                recordNewSession: true
            );
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[auth] keeping the session after a fresh start failed', $e);
        }
    }

    /**
     * Record or rotate the interactive session row for a freshly-minted access +
     * refresh pair (WC-f-sessions-table). Best-effort: it must NEVER throw into
     * the auth path, so any session-table error is logged and swallowed.
     */
    private function recordSession(
        string $accessToken,
        string $refreshToken,
        int $profileId,
        int $activeTenantId,
        Request $request,
        bool $recordNew,
        ?string $rotateFromJti,
        bool $app = false,
    ): bool {
        try {
            $ac = $this->jwtParser->parse($accessToken);
            $rf = $this->jwtParser->parse($refreshToken);
            $accessJti  = is_array($ac) && isset($ac['jti']) ? (string) $ac['jti'] : '';
            $refreshJti = is_array($rf) && isset($rf['jti']) ? (string) $rf['jti'] : '';
            if ($accessJti === '' || $refreshJti === '') {
                return false;
            }
            $family = isset($rf['fam']) && is_string($rf['fam']) ? $rf['fam'] : null;
            $epoch = isset($rf['token_epoch']) && is_int($rf['token_epoch']) ? $rf['token_epoch'] : null;
            $expiresAt = isset($rf['exp'])
                ? date('Y-m-d H:i:s', (int) $rf['exp'])
                : date('Y-m-d H:i:s', time() + 604800);

            $sessions = $this->sessions();
            if ($recordNew) {
                $sessions->start(
                    $profileId,
                    $activeTenantId,
                    $accessJti,
                    $refreshJti,
                    $expiresAt,
                    $request->getHeader('User-Agent'),
                    $this->clientIp($request),
                    $family,
                    $epoch,
                    self::isTokenMode($request),
                );
                // A browser this account hasn't used before gets the new
                // sign-in email. Never lets a mail problem touch the sign-in.
                try {
                    $this->securityMailer?->signedIn(
                        $profileId,
                        $activeTenantId,
                        $request->getHeader('User-Agent'),
                        $this->clientIp($request),
                    );
                } catch (\Throwable) {
                }

                return true;
            }
            if ($rotateFromJti !== null) {
                return $sessions->rotate($rotateFromJti, $accessJti, $refreshJti, $expiresAt, $activeTenantId, $family, $epoch, $app);
            }

            return false;
        } catch (\Throwable $e) {
            error_log('[sessions] record/rotate failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * The session family a refresh token names (#2264): the live session's own
     * when $currentJti matches one that has a family, otherwise a new one.
     */
    private function sessionFamilyFor(?string $currentJti): string
    {
        if ($currentJti !== null && $currentJti !== '') {
            try {
                $family = $this->sessions()->familyOf($currentJti);
                if ($family !== null) {
                    return $family;
                }
            } catch (\Throwable $e) {
                error_log('[sessions] family lookup failed: ' . $e->getMessage());
            }
        }

        return bin2hex(random_bytes(16));
    }

    /**
     * Whether a rotated-away refresh jti's answer was lost (WHIT-1981). Fails
     * closed: an unreadable sessions table makes it an ordinary reuse.
     */
    private function lostAnswerEnds(string $jti, int $tenantId): ?string
    {
        try {
            return $this->sessions()->lostAnswerEnds($jti, $tenantId);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[sessions] lost-answer check failed', $e);

            return null;
        }
    }

    /** The newest lost-answer entries of a workspace read to count a family's day (WHIT-2026). */
    public const LOST_ANSWERS_SCANNED = 500;

    /**
     * Recoveries of this session's family in the last 24 hours, in its own
     * workspace: how many, and whether the count stopped at the newest
     * {@see LOST_ANSWERS_SCANNED} entries of the workspace. Null when it can't
     * be read, so the log never states a number nobody counted (WHIT-2026).
     *
     * @return array{count: int, capped: bool}|null
     */
    private function lostAnswersToday(string $family, ?int $tenantId): ?array
    {
        if ($tenantId === null) {
            return null;
        }
        try {
            // At most the newest few hundred of the day: a workspace with many
            // phones on a bad network never makes a recovery read them all.
            $stmt = $this->db->prepare(
                "SELECT metadata FROM audit_log
                  WHERE tenant_id = ? AND action = 'auth.refresh_answer_lost' AND created_at > ?
                  ORDER BY id DESC LIMIT " . self::LOST_ANSWERS_SCANNED
            );
            $stmt->execute([$tenantId, date('Y-m-d H:i:s', time() - 86400)]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            $count = 0;
            foreach ($rows as $metadata) {
                $m = is_string($metadata) ? json_decode($metadata, true) : null;
                if (is_array($m) && ($m['family'] ?? null) === $family && ($m['outcome'] ?? null) === 'recovered') {
                    $count++;
                }
            }

            return ['count' => $count, 'capped' => count($rows) >= self::LOST_ANSWERS_SCANNED];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The log's "today" for a recovery: this one plus those before it. Left
     * out when they couldn't be counted; `today_at_least` when the count
     * stopped at the cap (WHIT-2026).
     *
     * @param array{count: int, capped: bool}|null $before
     * @return array<string, int|bool>
     */
    public static function todayFields(?array $before): array
    {
        if ($before === null) {
            return [];
        }

        return ['today' => $before['count'] + 1] + ($before['capped'] ? ['today_at_least' => true] : []);
    }

    /**
     * Gives the session of $oldJti the new pair (WHIT-1981). Returns the
     * session's id and how many answers in a row it has now lost, or null when
     * another request won or the session no longer qualifies.
     *
     * @return array{session: int, in_a_row: int}|null
     */
    private function recoverLostAnswer(string $accessToken, string $refreshToken, string $oldJti, int $tenantId): ?array
    {
        try {
            $ac = $this->jwtParser->parse($accessToken);
            $rf = $this->jwtParser->parse($refreshToken);
            $accessJti = is_array($ac) && isset($ac['jti']) ? (string) $ac['jti'] : '';
            $refreshJti = is_array($rf) && isset($rf['jti']) ? (string) $rf['jti'] : '';
            if ($accessJti === '' || $refreshJti === '') {
                return null;
            }
            $epoch = isset($rf['token_epoch']) && is_int($rf['token_epoch']) ? $rf['token_epoch'] : null;
            $sessions = $this->sessions();
            if (!$sessions->recoverLostAnswer($oldJti, $accessJti, $refreshJti, $tenantId, $epoch)) {
                return null;
            }

            return $sessions->lostAnswerState($refreshJti);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[sessions] lost-answer recovery failed', $e);

            return null;
        }
    }

    /** The family of the session whose last rotation replaced $jti. */
    private function sessionFamilyOfPrevious(string $jti): ?string
    {
        try {
            // @tenant-guard-ignore: matched by the caller's own signed refresh jti, unique platform-wide.
            $stmt = $this->db->prepare(
                'SELECT family FROM sessions WHERE previous_refresh_jti = ? AND revoked_at IS NULL LIMIT 1'
            );
            $stmt->execute([$jti]);
            $family = $stmt->fetchColumn();

            return is_string($family) && $family !== '' ? $family : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether a refresh jti is the current one of a live session row. Fails
     * closed: an unreadable sessions table refuses the refresh (#2265).
     */
    private function refreshHasLiveSession(string $refreshJti): bool
    {
        try {
            return $this->sessions()->isLiveRefresh($refreshJti);
        } catch (\Throwable $e) {
            error_log('[sessions] live-session check failed: ' . $e->getMessage());

            return false;
        }
    }

    /** Whether an access jti is the current one of a live session row. Fails closed. */
    private function accessHasLiveSession(string $accessJti): bool
    {
        try {
            return $this->sessions()->isLiveAccess($accessJti);
        } catch (\Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[sessions] live-session check failed', $e);

            return false;
        }
    }

    /**
     * The epoch a validated token carries; one without counts as 0, as the
     * validator reads it.
     *
     * @param array<string, mixed> $claims
     */
    private static function claimedEpoch(array $claims): int
    {
        return is_int($claims['token_epoch'] ?? null) ? $claims['token_epoch'] : 0;
    }

    /** The session registry service (constructed per call; no ctor change). */
    private function sessions(): SessionService
    {
        return new SessionService($this->db);
    }

    /**
     * Read a profile's CURRENT token epoch (WC-d4340daf).
     *
     * Epoch source for post-cutover tokens that carry {profile_id,
     * active_tenant_id} but no legacy user_id/tenant_id. `profiles` is a
     * global identity table (ADR 0005 §1) — no tenant predicate applies.
     * Returns 0 when the row or the column cannot be read, matching the
     * validator's missing-claim=0 convention.
     *
     * @param int $profileId The profile id (0 when the claim was absent).
     * @return int The stored token epoch (0 when unavailable).
     */
    private function currentProfileTokenEpoch(int $profileId): int
    {
        if ($profileId <= 0) {
            return 0;
        }

        try {
            // Profiles is a global identity table (ADR 0005 §1), not tenant-owned.
            $stmt = $this->db->prepare(
                'SELECT token_epoch FROM profiles WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$profileId]);
            $epoch = $stmt->fetchColumn();

            return $epoch === false ? 0 : (int) $epoch;
        } catch (\Exception) {
            return 0;
        }
    }

    /**
     * Why this profile may no longer hold a session, or null when it may.
     *
     * IT RETURNS THE REASON RATHER THAN A BOOLEAN because the caller audits
     * the refusal, and a boolean would force that audit to pick one label for
     * three different situations — writing `profile_inactive` against a
     * database outage. An audit trail that names the wrong cause is worse than
     * one that says nothing, because it is believed.
     *
     * Kept separate from {@see currentProfileTokenEpoch()} rather than folded
     * into its query to save a lookup: that method has eleven callers, and
     * widening it for one of them would put a status read on ten paths that do
     * not want one. This is a primary-key lookup on a table every request
     * already touches.
     *
     * FAILS CLOSED AT BOTH ENDS, which is the opposite of the epoch read above
     * and is deliberate:
     *
     *  - **No row.** The profile was deleted. This is NOT closing a live gap:
     *    `TokenValidator::isProfileEpochCurrent()` already refuses a missing
     *    row, so the token never reaches here — verified by removing this
     *    method's caller and watching the deleted-profile test still pass.
     *    It returns false anyway because the alternative is a method named
     *    "may hold a session" answering yes about a profile that does not
     *    exist, on the strength of a guard in another class.
     *  - **Unreadable.** `Database` already health-checks and reconnects before
     *    it throws, so reaching the catch means the database is genuinely gone
     *    — every other request is failing too, and this endpoint would fail a
     *    few lines later at `recordSession()` regardless. Refusing costs a user
     *    one re-login during an outage; the alternative is minting a fresh
     *    access token off a question we could not ask.
     */
    private function sessionRefusalReason(int $profileId): ?string
    {
        if ($profileId <= 0) {
            return 'profile_missing';
        }

        try {
            // Profiles is a global identity table (ADR 0005 §1), not tenant-owned.
            $stmt = $this->db->prepare('SELECT status FROM profiles WHERE id = ? LIMIT 1');
            $stmt->execute([$profileId]);
            $status = $stmt->fetchColumn();

            if ($status === false) {
                return 'profile_missing';
            }

            // Mirrors handleLogin: only 'inactive' is a refusal. An unknown
            // status is treated as active there, and disagreeing here would
            // mean a status somebody adds later silently ends every session
            // instead of silently allowing them — the same bug, but one that
            // logs the whole tenant out before anybody notices.
            return (string) $status === 'inactive' ? 'profile_inactive' : null;
        } catch (\Exception) {
            return 'profile_unreadable';
        }
    }

    /**
     * Revoke the caller's CURRENT access and refresh jtis (WC-185).
     *
     * Reads both auth cookies, parses each, and records its jti in the global
     * revoked_tokens table. Used on a password change so the in-flight session's
     * tokens are killed immediately. Idempotent and best-effort: a missing or
     * unparseable cookie is simply skipped.
     *
     * @return void
     */
    private function revokeCurrentSessionTokens(): void
    {
        $this->revokeTokens([
            CookieManager::getAccessToken(),
            CookieManager::getRefreshToken(),
        ]);
    }

    /**
     * Revoke a set of raw JWT strings by recording each one's jti in the global
     * revoked_tokens table (WC-185). Nulls and unparseable tokens are skipped.
     * Used to kill the caller's presented tokens on a password change, from
     * EITHER auth mode (cookies, or Bearer access + body refresh in token mode).
     *
     * @param array<int, string|null> $tokens Raw JWT strings (nulls skipped).
     * @return void
     */
    private function revokeTokens(array $tokens): void
    {
        foreach ($tokens as $token) {
            if ($token === null) {
                continue;
            }

            $claims = $this->jwtParser->parse($token);
            if ($claims === null) {
                continue;
            }

            $jti = $claims['jti'] ?? null;
            $exp = $claims['exp'] ?? null;
            if ($jti !== null && $exp !== null) {
                $this->revokeJti((string) $jti, (int) $exp);
            }
        }
    }

    /**
     * Record a single jti in the global revoked_tokens table (WC-185).
     *
     * revoked_tokens is the sanctioned GLOBAL (non-tenant-scoped) revocation
     * table — a jti is unique platform-wide, so there is no tenant predicate.
     * The expiry is written as a portable 'Y-m-d H:i:s' literal (accepted by both
     * PostgreSQL and SQLite, and the format the cleanup job compares against),
     * derived from the token's own exp so the row self-prunes once the token is
     * dead anyway. Inserts are de-duplicated on the UNIQUE jti so a double logout
     * / repeated revoke stays idempotent. Failure is swallowed: a best-effort
     * revoke must never break logout/profile-update, and the epoch check is the
     * authoritative backstop.
     *
     * @param string $jti The JWT ID to revoke.
     * @param int    $exp The token's expiry as a Unix timestamp.
     * @return void
     */
    private function revokeJti(string $jti, int $exp): void
    {
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?)
                 ON CONFLICT (jti) DO NOTHING'
            );
            $stmt->execute([$jti, date('Y-m-d H:i:s', $exp)]);
        } catch (\Exception) {
            // Best-effort: never let a revocation failure break the caller.
        }
    }

    /**
     * Emit a structured audit record for a self-service profile update.
     *
     * Always includes the tenant id and the acting user id; never includes the
     * new email or any credential material.
     *
     * @param int  $tenantId       The acting tenant id.
     * @param int  $userId         The acting user id.
     * @param bool $emailChanged   Whether the email was changed.
     * @param bool $passwordChanged Whether the password was changed.
     * @return void
     */
    private function logProfileUpdate(int $tenantId, int $userId, bool $emailChanged, bool $passwordChanged): void
    {
        $this->logger->info('Self-service profile updated', [
            'event' => 'auth.me.update',
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'email_changed' => $emailChanged,
            'password_changed' => $passwordChanged,
        ]);
    }

    /**
     * A refresh that lost a race the session survives (#2264): the grace case
     * and a rotation another request won. 409, not 401, so the browser tries
     * once more with the cookie it now holds instead of signing out.
     */
    private static function refreshRetry(): Response
    {
        return Response::json(['error' => 'Another request renewed this session first. Try again.', 'retry' => true], 409);
    }

    /**
     * Handle POST /api/auth/refresh - Refresh access token
     *
     * Issues a new access token when the refresh token is valid and not revoked.
     * Validates the refresh token from cookies and creates a new access token.
     *
     * @param Request $request HTTP request
     * @return Response Success response with new access token set in cookie (200) or 401 on failure
     */
    public function handleRefresh(Request $request, array $params = []): Response
    {
        $ip = $this->clientIp($request);

        // WC-0abcc29f: check IP throttle before touching the token.
        if ($this->loginThrottle !== null && $this->loginThrottle->isThrottled(null, $ip)) {
            return RateLimited::response(60);
        }

        $tokenMode = self::isTokenMode($request);

        // Resolve the refresh token:
        //  - Cookie mode: read from the refresh_token cookie (classic browser flow).
        //  - Token mode (WC-ddcd16ad): read from Authorization: Bearer header or
        //    the body field "refresh_token". Never from the cookie: the answer
        //    is in the body, where a script on the page could read it.
        $rawToken = null;
        if ($tokenMode) {
            $authHeader = $request->getHeader('Authorization');
            if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $m) === 1) {
                $rawToken = $m[1];
            }
            $rawToken ??= self::bodyToken($request, 'refresh_token');
            $claims = $rawToken !== null
                ? $this->tokenValidator->validateRefreshTokenFromString($rawToken)
                : null;
        } else {
            $rawToken = CookieManager::getRefreshToken();
            $claims = $this->tokenValidator->validateRefreshToken();
        }

        // WHIT-1981: a phone (token mode only) whose last refresh reached core
        // but whose answer was lost comes back with the token core just rotated
        // away. While its successor was never used, that is a lost answer, not
        // a theft: it gets a new pair below, with every check a refresh has.
        // Browsers keep the grace and its 409 (#2264).
        $lostAnswer = false;
        $lostAnswerEnds = null;
        if ($claims === null && $tokenMode && $rawToken !== null) {
            // An expired token is refused by the parser: it recovers only
            // until its own normal end.
            $rotated = $this->tokenValidator->validateRotatedRefreshToken($rawToken);
            $rotatedJti = is_array($rotated) && is_string($rotated['jti'] ?? null) ? $rotated['jti'] : '';
            $rotatedTenant = is_array($rotated) && is_int($rotated['active_tenant_id'] ?? null) ? $rotated['active_tenant_id'] : 0;
            $lostAnswerEnds = $rotatedJti !== '' && $rotatedTenant > 0 ? $this->lostAnswerEnds($rotatedJti, $rotatedTenant) : null;
            if ($lostAnswerEnds !== null) {
                $claims = $rotated;
                $lostAnswer = true;
            }
        }

        if ($claims === null) {
            // WC-refresh-reuse: detect reuse attempts by checking if the token's jti
            // is already in revoked_tokens. If so, it means we've already issued a new
            // token for this refresh, and this is a reuse attempt → log security event.
            if ($rawToken !== null) {
                $parsedToken = $this->jwtParser->parse($rawToken);
                if ($parsedToken !== null && isset($parsedToken['jti'], $parsedToken['profile_id'], $parsedToken['active_tenant_id'])) {
                    $jti = $parsedToken['jti'];
                    $profileId = $parsedToken['profile_id'];
                    $activeTenantId = $parsedToken['active_tenant_id'];
                    if (is_string($jti) && is_int($profileId) && is_int($activeTenantId)) {
                        if ($this->isJtiRevoked($jti)) {
                            // A refresh token that was already used came back
                            // (#2264). Within 30 s of its rotation it is two tabs
                            // racing; any other reuse ends the whole session, the
                            // thief's copy and the person's alike.
                            $family = isset($parsedToken['fam']) && is_string($parsedToken['fam']) ? $parsedToken['fam'] : null;
                            try {
                                $outcome = ($parsedToken['type'] ?? null) === 'refresh'
                                    ? $this->sessions()->onRefreshReuse($jti, $family)
                                    : 'unknown';
                            } catch (\Throwable $e) {
                                error_log('[sessions] reuse handling failed: ' . $e->getMessage());
                                $outcome = 'unknown';
                            }
                            if ($outcome === 'ended') {
                                $this->audit('auth.refresh.failure', $request, $activeTenantId, $profileId, [
                                    'reason' => 'session_ended',
                                ]);
                            } else {
                                $this->audit('auth.refresh_token_reuse_detected', $request, $activeTenantId, $profileId, [
                                    'outcome' => $outcome,
                                ]);
                            }
                            if ($outcome === 'grace') {
                                // Two tabs raced and the session carries on:
                                // the browser should try again with the cookie
                                // the other request was given, not sign out.
                                return self::refreshRetry();
                            }
                        } elseif (($parsedToken['type'] ?? null) === 'refresh'
                            && $this->sessionRefusalReason($profileId) === 'profile_inactive'
                        ) {
                            // The membership guard now refuses a deactivated
                            // profile before we get here (#2227); keep the
                            // record that a deactivated person tried to stay in.
                            $this->audit('auth.refresh.failure', $request, $activeTenantId, $profileId, [
                                'reason' => 'profile_inactive',
                            ]);
                        }
                    }
                }
            }
            return Response::error('Unauthorized', 401);
        }

        // The new tokens carry the epoch this one was checked at. Reading it
        // again would let a refresh that is under way during a password change
        // come out with the new epoch, and so outlive the change.
        //
        // FAIL CLOSED (WC-idcut-E): profile_id and active_tenant_id MUST both be
        // present as strict positive ints. Defaulting a missing/mistyped claim to
        // 0 would mint a session with profile_id=0/active_tenant_id=0 — i.e.
        // SYSTEM-TENANT authority — a privilege escalation. Use is_int (never
        // is_numeric): a numeric string must not be silently coerced here.
        // active_tenant_id 0 is the real system tenant and is accepted (>= 0).
        $profileId      = $claims['profile_id'] ?? null;
        $activeTenantId = $claims['active_tenant_id'] ?? null;
        // active_tenant_id 0 is the system tenant (WHIT-1601): valid, so >= 0.
        if (!is_int($profileId) || $profileId <= 0
            || !is_int($activeTenantId) || $activeTenantId < 0
        ) {
            return Response::error('Unauthorized', 401);
        }

        // #2249: a confined session stays confined across every refresh, and
        // only ever in its own workspace.
        $confinedTenantId = TenantConfinement::of($claims);
        if ($confinedTenantId !== null && $confinedTenantId !== $activeTenantId) {
            return Response::error('Unauthorized', 401);
        }

        $tokenEpoch = self::claimedEpoch($claims);
        $email = isset($claims['email']) && is_string($claims['email']) ? $claims['email'] : '';

        // A DEACTIVATED PROFILE MUST NOT BE ABLE TO REFRESH, for exactly the
        // reason WC-525 gives below about the 2FA policy: a refresh is how a
        // session outlives a decision taken after it was minted. The login gate
        // (handleLogin, `profiles.status = 'inactive'`) runs ONCE. A refresh
        // token rotates indefinitely.
        //
        // So without this, "Deactivate" meant "cannot log in again", never "is
        // out": a leaver's open browser tab kept working for as long as it kept
        // refreshing, while the audit log recorded a successful deactivation and
        // nothing recorded that they were still inside. That gap is invisible
        // from every screen an operator can look at, and it is widest in the one
        // case the feature exists for — somebody leaving under bad terms.
        $refusalReason = $this->sessionRefusalReason($profileId);
        if ($refusalReason !== null) {
            $this->audit('auth.refresh.failure', $request, $activeTenantId, $profileId, [
                'reason' => $refusalReason,
            ]);

            return Response::error('Unauthorized', 401);
        }

        // A refresh token rotates only inside a live session row (#2265). Every
        // interactive sign-in records one; the device-credential exchange used
        // to mint refresh tokens with none, which then rotated forever, past
        // device revocation and desktop_login_max_hours, listed nowhere. A
        // revoked or missing row ends the chain here.
        $presentedJti = isset($claims['jti']) && is_string($claims['jti']) ? $claims['jti'] : '';
        if ($presentedJti === '' || (!$lostAnswer && !$this->refreshHasLiveSession($presentedJti))) {
            $this->audit('auth.refresh.failure', $request, $activeTenantId, $profileId, [
                'reason' => 'no_live_session',
            ]);

            return Response::error('Unauthorized', 401);
        }

        // WC-525: a refresh is how a session PERSISTS across the deadline of an
        // admin-enforced 2FA policy that took effect (or whose grace period
        // elapsed) after this session was minted — without this check here,
        // the login-time gate would be enforced exactly once and then never
        // again for the lifetime of the refresh token (up to 7 days, rotating
        // indefinitely). Refuse exactly like a fresh login would.
        $ouId = $this->activeMembershipOuId($profileId, $activeTenantId);
        $refusal = $this->twoFactorPolicyRefusal($profileId, $activeTenantId, $ouId, $email, $tokenEpoch, $request, $confinedTenantId);
        if ($refusal !== null) {
            return $refusal;
        }

        // Post-cutover: carry ONLY the new claims — never emit legacy user_id/tenant_id.
        $newClaims = [
            'profile_id'       => $profileId,
            'active_tenant_id' => $activeTenantId,
            'email'       => $claims['email'] ?? '',
            'role'        => $claims['role'] ?? '',
            'token_epoch' => $tokenEpoch,
        ];
        if ($confinedTenantId !== null) {
            $newClaims[TenantConfinement::CLAIM] = $confinedTenantId;
        }
        $family = isset($claims['fam']) && is_string($claims['fam']) && $claims['fam'] !== ''
            ? $claims['fam']
            : $this->sessionFamilyFor($presentedJti);
        if ($lostAnswer && (!isset($claims['fam']) || !is_string($claims['fam']) || $claims['fam'] === '')) {
            // A token from before families: its session is found by the jti
            // it was replaced by, so it keeps that session's family.
            $family = $this->sessionFamilyOfPrevious($presentedJti) ?? $family;
        }

        // A recovered pair ends when the session would have (WHIT-1981).
        $refreshTtl = $lostAnswerEnds !== null
            ? max(1, min(604800, (int) strtotime($lostAnswerEnds) - time()))
            : 604800;
        $accessToken     = $this->jwtParser->create($newClaims, min(900, $refreshTtl), 'access');
        $newRefreshToken = $this->jwtParser->create($newClaims + ['fam' => $family], $refreshTtl, 'refresh');

        // Rotate the interactive session row in place, matched by the OLD refresh
        // jti this call presented, so the family stays one row across rotations.
        // The live-session check above proved the presented jti non-empty.
        // The rotation is the claim (#2264): of two requests racing on one
        // refresh token only the first rotates; the other gets a plain 401 and
        // the session carries on with the first one's tokens.
        if ($lostAnswer) {
            // The presented token is already revoked; the unused successor is
            // revoked by the claim itself.
            $recovered = $this->recoverLostAnswer($accessToken, $newRefreshToken, $presentedJti, $activeTenantId);
            if ($recovered === null) {
                $this->audit('auth.refresh_answer_lost', $request, $activeTenantId, $profileId, [
                    'outcome' => 'raced',
                    'family'  => $family,
                ]);

                return self::refreshRetry();
            }
            // Every recovery is written with its session, address and app,
            // and how many there were today, so a pattern shows even when
            // normal refreshes in between start the in-a-row count again.
            $this->audit('auth.refresh_answer_lost', $request, $activeTenantId, $profileId, [
                'outcome'  => 'recovered',
                'family'   => $family,
                'session'  => $recovered['session'],
                'in_a_row' => $recovered['in_a_row'],
            ] + self::todayFields($this->lostAnswersToday($family, $activeTenantId)) + [
                'app'      => substr((string) $request->getHeader('User-Agent'), 0, 255),
            ]);
        } else {
            // A live token from the header or body, not the cookie: the
            // session belongs to an app from now on (WHIT-1981).
            $fromApp = $tokenMode && $rawToken !== null;
            if (!$this->recordSession($accessToken, $newRefreshToken, $profileId, $activeTenantId, $request, false, $presentedJti, $fromApp)) {
                $this->audit('auth.refresh.failure', $request, $activeTenantId, $profileId, [
                    'reason' => 'refresh_raced',
                ]);

                return self::refreshRetry();
            }

            // WC-refresh-reuse: revoke the old refresh token to prevent reuse.
            // On next use of this token, it will be detected as revoked and logged
            // as a security incident (auth.refresh_token_reuse_detected).
            $this->revokeRefreshToken($presentedJti);
        }

        // WC-525: same grace-period nag as issueSessionForProfile() — the
        // refusal check above already means we only reach here when not
        // enforced, already enrolled, or still within grace.
        $enrollmentDeadline = $this->twoFactorPolicyNagDeadline($profileId, $activeTenantId, $ouId, $request);
        $enrollmentNag = $enrollmentDeadline !== null
            ? ['two_factor_enrollment_required' => true, 'two_factor_enrollment_deadline' => $enrollmentDeadline]
            : [];

        if ($tokenMode) {
            // Token-body mode: return new tokens in JSON, set NO cookies.
            return Response::json([
                'access_token'  => $accessToken,
                'refresh_token' => $newRefreshToken,
                'token_type'    => 'Bearer',
                'expires_in'    => 900,
            ] + $enrollmentNag, 200);
        }

        // Cookie mode: set the new access token cookie (classic browser flow).
        // A new refresh token cookie is also issued to rotate it.
        CookieManager::setAccessToken($accessToken, 900);
        CookieManager::setRefreshToken($newRefreshToken, 604800);

        // Return success response
        return Response::json([
            'status' => 'success'
        ] + $enrollmentNag, 200);
    }

    /**
     * Handle POST /api/v1/devices/token — exchange a device credential for a
     * short-lived session (WC-b-device-tokens).
     *
     * The native client presents its long-lived device credential (type='device',
     * issued at enrollment) as `Authorization: Bearer` or in the body field
     * `credential`, and receives a fresh 15-minute access token (token-body mode —
     * device clients never use cookies). No refresh token (#2265): the client
     * exchanges the credential again when the access token expires. This is the "per-device refresh
     * credential" step: the durable, individually-revocable enrollment mints
     * ephemeral sessions on demand.
     *
     * PUBLIC route: the credential self-authenticates (no prior session), exactly
     * like the MCP bearer surface. Two kill switches stop a leaked credential:
     * revoking the device (DELETE /api/v1/devices/{id}) inserts its jti into
     * revoked_tokens; and a password change bumps profiles.token_epoch, which the
     * epoch-checked validateDeviceToken rejects — so a stolen credential cannot be
     * laundered into persistence that survives a password change. Either way no
     * further sessions can be minted, and any already-issued access token dies
     * within its 15-minute TTL.
     *
     * @param array<string, mixed> $params
     */
    public function handleDeviceTokenExchange(Request $request, array $params = []): Response
    {
        $ip = $this->clientIp($request);

        // Throttle by IP before touching the credential (mirrors handleRefresh).
        if ($this->loginThrottle !== null && $this->loginThrottle->isThrottled(null, $ip)) {
            return RateLimited::response(60);
        }

        // Resolve the device credential: Authorization: Bearer, else body field.
        $rawToken = null;
        $authHeader = $request->getHeader('Authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $m) === 1) {
            $rawToken = $m[1];
        }
        if ($rawToken === null) {
            $body = JsonBody::parsed($request);
            $bodyToken = $body['credential'] ?? null;
            $rawToken = is_string($bodyToken) ? $bodyToken : null;
        }

        $claims = $rawToken !== null ? $this->tokenValidator->validateDeviceToken($rawToken) : null;
        if ($claims === null) {
            $this->loginThrottle?->recordFailure(null, $ip);
            return CredentialRefusal::error('Invalid device credential');
        }

        // Fail closed (WC-idcut-E): profile_id must be a strict positive int;
        // active_tenant_id may be 0 (system tenant), so require >= 0. A missing or
        // mistyped claim must never default to 0/system authority.
        $profileId      = $claims['profile_id'] ?? null;
        $activeTenantId = $claims['active_tenant_id'] ?? null;
        if (!is_int($profileId) || $profileId <= 0 || !is_int($activeTenantId) || $activeTenantId < 0) {
            return CredentialRefusal::error('Invalid device credential');
        }
        $email = isset($claims['email']) && is_string($claims['email']) ? $claims['email'] : '';
        $jti   = isset($claims['jti']) && is_string($claims['jti']) ? $claims['jti'] : '';

        // The device the credential belongs to: the access token names it
        // (ADR 0006, WHIT-1672). Unregistered credentials never validate, so
        // a jti here always has its row.
        $deviceId = null;
        if ($jti !== '') {
            // @tenant-guard-ignore: jti is a platform-wide UNIQUE 128-bit handle bound to this validated credential (same as isDeviceRegistered).
            $find = $this->db->prepare('SELECT id FROM devices WHERE jti = ?');
            $find->execute([$jti]);
            $found = $find->fetchColumn();
            $deviceId = $found !== false ? (int) $found : null;
        }

        // Best-effort last-seen bump; a failed touch must not block the exchange.
        if ($jti !== '') {
            try {
                // @tenant-guard-ignore: jti is a platform-wide UNIQUE 128-bit handle bound to this validated credential — a jti-only predicate cannot touch another tenant's device row (same as isDeviceRegistered).
                $touch = $this->db->prepare('UPDATE devices SET last_seen_at = NOW() WHERE jti = ?');
                $touch->execute([$jti]);
            } catch (\Throwable) {
                // ignore — last_seen is telemetry, not a gate
            }
        }

        // The epoch the credential was checked at (as in handleRefresh).
        $tokenEpoch = self::claimedEpoch($claims);

        // WC-desktop-ttl: resolve + enforce the tenant's desktop-login TTL. The
        // credential's baked exp already reflects the policy at issue time
        // (DeviceCredentialService caps it), but re-checking against the
        // credential's age here makes a LATER reduction bite an already-issued,
        // longer-lived credential immediately — the exchange 401s once the age
        // exceeds the current window.
        $maxSeconds = DeviceCredentialService::CREDENTIAL_LIFETIME_SECONDS;
        if ($this->settingsService !== null) {
            $hours = (int) ($this->settingsService->effective($activeTenantId)[SettingsRegistry::AUTH_DESKTOP_LOGIN_MAX_HOURS]
                ?? SettingsRegistry::defaultFor(SettingsRegistry::AUTH_DESKTOP_LOGIN_MAX_HOURS));
            $maxSeconds = min($maxSeconds, max(1, $hours) * 3600);
        }
        $issuedAt = (isset($claims['iat']) && is_int($claims['iat'])) ? $claims['iat'] : time();
        if ((time() - $issuedAt) > $maxSeconds) {
            $this->loginThrottle?->recordFailure(null, $ip);
            return CredentialRefusal::error('Device credential expired under current policy');
        }

        // Native clients always want body tokens — force token mode. Echo the
        // resolved offline-lock window so the client can enforce it locally
        // without needing settings:read.
        return $this->issueSessionForProfile(
            $profileId,
            $activeTenantId,
            $email,
            $tokenEpoch,
            $request,
            true,
            'auth.device.exchange',
            [],    // auditMetadata
            false, // recordNewSession
            null,  // rotateSessionFromJti
            [
                'desktop_login_max_seconds' => $maxSeconds,
                'desktop_login_expires_at'  => date('c', $issuedAt + $maxSeconds),
            ],
            withRefreshToken: false,
            deviceId: $deviceId
        );
    }

    /**
     * Handle POST /api/auth/logout - Logout and revoke tokens
     *
     * Revokes BOTH the access and refresh tokens by adding each one's jti to the
     * global revoked_tokens table, then clears both cookies. Revoking the access
     * jti (WC-185) is what stops a stolen/cached access token from working until
     * its natural expiry after the user logs out — previously only the refresh
     * jti was revoked.
     *
     * This endpoint is idempotent - returns 200 even if no token is present, and a
     * repeated logout re-revokes the same jtis harmlessly (ON CONFLICT DO NOTHING).
     *
     * @param Request $request HTTP request
     * @return Response Logout confirmation (200) on success, even if no token
     */
    public function handleLogout(Request $request, array $params = []): Response
    {
        // Revoke whichever auth tokens are present, from EITHER auth mode
        // (WC-ddcd16ad). Logout is idempotent, so any missing or unparseable
        // token is simply skipped. All jtis are recorded in the global
        // revoked_tokens table.
        //
        // Sources, in order:
        //  1. Cookie access_token + refresh_token — classic browser flow.
        //  2. Authorization: Bearer <access> — a token-mode client keeps its
        //     tokens in memory (no cookies); without this, logout would revoke
        //     NOTHING and the access token would live for up to 15 min and the
        //     refresh token for 7 days (revocation contract broken).
        //  3. `refresh_token` body field — symmetric with handleRefresh's
        //     token-mode input so the refresh jti is revoked too.
        // The cookie branch simply no-ops when no cookies are present, so this
        // handles both modes without a mode flag.
        $tokens = [
            CookieManager::getAccessToken(),
            CookieManager::getRefreshToken(),
            $this->bearerToken($request),
            $this->bodyRefreshToken($request),
        ];

        $signedOut = null;
        foreach ($tokens as $token) {
            if ($token === null) {
                continue;
            }

            $claims = $this->jwtParser->parse($token);
            if ($claims === null) {
                continue;
            }
            $signedOut ??= $claims;

            $jti = $claims['jti'] ?? null;
            $exp = $claims['exp'] ?? null;
            if ($jti !== null && $exp !== null) {
                $this->revokeJti((string) $jti, (int) $exp);
                $this->endSessionOf((string) $jti);
            }
        }

        // READINESS CO-9: who signed out, when there was someone to sign out.
        if ($signedOut !== null && is_int($signedOut['profile_id'] ?? null)) {
            $this->audit(
                'auth.logout',
                $request,
                is_int($signedOut['active_tenant_id'] ?? null) ? $signedOut['active_tenant_id'] : null,
                $signedOut['profile_id'],
            );
        }

        // Clear both cookies (a no-op for token-mode clients that never set them).
        CookieManager::clearAccessToken();
        CookieManager::clearRefreshToken();
        // Nor does an app that was waiting for them go on without them (WHIT-2175).
        CookieManager::clearAppStartToken();
        CookieManager::clearAppSignInToken();

        // Return success response
        // The browser drops the files and answers it kept, so the next person
        // to use it starts without them.
        return Response::json([
            'status' => 'logged out'
        ], 200)->withHeaders(['Clear-Site-Data' => '"cache"']);
    }

    /**
     * End the session a signed-out token belongs to (#2264): its paired access
     * or refresh jti is revoked too, and the row leaves the sessions list.
     * Best-effort, like the rest of sign-out.
     */
    private function endSessionOf(string $jti): void
    {
        try {
            $this->sessions()->revokeByJti($jti);
        } catch (\Throwable $e) {
            error_log('[sessions] sign-out revoke failed: ' . $e->getMessage());
        }
    }

    /**
     * Extract a well-formed `Authorization: Bearer <token>` value, or null.
     *
     * @param Request $request The incoming HTTP request.
     * @return string|null The bearer token, or null when absent/malformed.
     */
    private function bearerToken(Request $request): ?string
    {
        $authHeader = $request->getHeader('Authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $m) === 1) {
            return $m[1];
        }
        return null;
    }

    /**
     * Extract a `refresh_token` string from the request body, or null.
     *
     * @param Request $request The incoming HTTP request.
     * @return string|null The refresh token, or null when absent/non-string.
     */
    private function bodyRefreshToken(Request $request): ?string
    {
        return self::bodyToken($request, 'refresh_token');
    }

    /**
     * A token from the request body, read exactly as sent through the shared
     * field validator (#2174), or null when it is absent, not a string, or only
     * spaces. No token is ever trimmed or changed: an unusable value is null,
     * which every caller already treats as "no token".
     */
    private static function bodyToken(Request $request, string $key): ?string
    {
        $checked = FieldValidator::check(JsonBody::parsed($request), [$key => Field::secret()->required()]);

        return $checked->ok() ? $checked->value($key) : null;
    }

    /**
     * Handle POST /api/login/2fa - Validate 2FA code and complete login
     *
     * Processes the second step of two-factor authentication. The 2FA secret
     * lives on the `profiles` row (migration 035). The temp token MUST carry
     * `profile_id` (enforced post-cutover — step E).
     *
     * Flow:
     * 1. Read the temp token cookie and extract profile_id (required).
     * 2. Load the profile row to get two_factor_secret / backup_codes_version.
     * 3. Validate TOTP code; fall back to backup code validation.
     * 4. On success: call completeTwoFaLogin() to mint the full access/refresh pair.
     *
     * @param Request $request HTTP request with 2FA code in JSON body
     * @return Response User data on success (200) or error (401)
     */
    public function handle2fa(Request $request, array $params = []): Response
    {
        // Cookie-first, then Bearer/body fallback (#391) — mirrors
        // resolveAccessClaims()'s cookie-then-Bearer precedence so a token-mode
        // client (no cookie jar) can complete a 2FA login.
        $tempToken = $this->resolveTempToken($request);

        if ($tempToken === null) {
            return CredentialRefusal::error('Invalid or expired temporary token', self::SIGN_IN_EXPIRED);
        }

        // Parse temp token
        $claims = $this->jwtParser->parse($tempToken);

        // Only the 5-minute token the password step minted (type 'temp') may
        // finish a sign-in here. Every token type shares the signing key, so
        // without this an access, tenant-select or sign-in-flow token carrying a
        // profile_id was accepted as well (WHIT-1248). The TOTP code was still
        // required, but the step should not trust tokens minted for other jobs.
        if ($claims === null || ($claims['type'] ?? null) !== 'temp') {
            return CredentialRefusal::error('Invalid or expired temporary token', self::SIGN_IN_EXPIRED);
        }

        // One sign-in per temp token (#2267): a used one, or one minted before a
        // password change, is refused. A wrong code does not spend it, so a typo
        // does not send the person back to the password step.
        if (!$this->signInStepTokenIsLive($claims)) {
            return CredentialRefusal::error('Invalid or expired temporary token', self::SIGN_IN_EXPIRED);
        }

        // WC-0abcc29f: throttle check keyed on profile_id (post-cutover).
        $throttleId = null;
        if (isset($claims['profile_id']) && is_numeric($claims['profile_id'])) {
            $throttleId = (int) $claims['profile_id'];
        }

        if ($throttleId === null) {
            return CredentialRefusal::error('Invalid temporary token', self::SIGN_IN_EXPIRED);
        }

        $ip = $this->clientIp($request);
        if ($this->loginThrottle !== null && $this->loginThrottle->isThrottled($throttleId, $ip)) {
            return RateLimited::response(60);
        }

        // Parse request body to get 2FA code (envelope validated upstream, WC-189).
        // #2174: the code is read exactly as sent and only a string counts, so a
        // number or a list is "no code" (it reached the TOTP check as a non-string
        // and failed with a 500 before). "0" stays "no code", as empty() had it.
        $body    = JsonBody::parsed($request);
        $checked = FieldValidator::check($body, ['code' => Field::secret()->required()]);
        if (!$checked->ok() || empty($body['code'])) {
            return CredentialRefusal::mark(FieldValidator::refusal(
                '2FA code is required',
                $checked->problems() !== [] ? $checked->problems() : ['code' => Messages::problem(Messages::REQUIRED)],
                [],
                401
            ));
        }

        $code = $checked->value('code');

        // ── Resolve 2FA credentials from the profile ──────────────────────────
        // Post-cutover: profile_id is required in the temp token (ADR 0005 §1)
        // and must be a positive int (is_int, never is_numeric).
        if (!is_int($claims['profile_id']) || $claims['profile_id'] <= 0) {
            return CredentialRefusal::error('Invalid temporary token', self::SIGN_IN_EXPIRED);
        }

        $profileId      = $claims['profile_id'];
        // active_tenant_id present only for the single-membership case.
        $activeTenantId = isset($claims['active_tenant_id']) && is_numeric($claims['active_tenant_id'])
            ? (int) $claims['active_tenant_id']
            : null;
        $auditTenantId  = $activeTenantId;
        $auditActorId   = $profileId;

        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $profStmt = $this->db->prepare(
            'SELECT two_factor_secret, two_factor_backup_codes_version
             FROM profiles WHERE id = ? LIMIT 1'
        );
        $profStmt->execute([$profileId]);
        $profRow = $profStmt->fetch(PDO::FETCH_ASSOC);

        if ($profRow === false) {
            return CredentialRefusal::error('Profile not found');
        }

        $twoFactorSecret    = $profRow['two_factor_secret'];
        $backupCodesVersion = (int) ($profRow['two_factor_backup_codes_version'] ?? 0);

        // backup_codes is keyed on profile_id (migration 038).
        $backupCodesUserId = $profileId;

        // ── Validate TOTP / backup code ──────────────────────────────────────
        $isValid = false;

        if (!empty($twoFactorSecret)) {
            try {
                $totpService = $this->getTotpService();
                $matchedStep = $totpService->matchedStep($twoFactorSecret, $code);
                // Anti-replay (WC-security-audit): a TOTP code stays valid for
                // its whole ~30s period no matter how many separate requests
                // check it, so a captured valid code could otherwise
                // authenticate more than once within that window. Atomically
                // advance the per-profile floor; losing the race (0 rows)
                // means this step was already consumed, so the code is
                // rejected exactly like a replayed backup code.
                if ($matchedStep !== null && $this->consumeTotpStep($profileId, $matchedStep)) {
                    $isValid = true;
                    $this->moveTotpSecretToCurrentKey($totpService, $profileId, (string) $twoFactorSecret);
                }
            } catch (\Exception) {
                // Continue to backup code validation
            }
        }

        // Backup-code fallback. backup_codes is keyed on profile_id after
        // migration 038 ($backupCodesUserId holds the resolved profiles.id).
        // The temp token's profile_id was proved a positive int above, so a
        // profile is always resolved here.
        if (!$isValid && $backupCodesVersion > 0) {
            try {
                $backupCodesService = $this->getBackupCodesService();
                if ($backupCodesService->validateCode($backupCodesUserId, $code, $backupCodesVersion)) {
                    $isValid = true;
                }
            } catch (\Exception) {
                // Both validations failed
            }
        }

        if (!$isValid) {
            $this->audit(
                'auth.2fa.verify_failure',
                $request,
                $auditTenantId,
                $auditActorId,
                ['reason' => 'invalid_2fa_code']
            );
            $this->loginThrottle?->recordFailure($throttleId, $ip ?? null);
            return CredentialRefusal::error('Invalid 2FA code');
        }

        // Spend the temp token now the code is good; losing the race means a
        // parallel request already finished this sign-in with it (#2267).
        if (!$this->spendSignInStepToken($claims)) {
            return CredentialRefusal::error('Invalid or expired temporary token', self::SIGN_IN_EXPIRED);
        }

        // Second factor verified — full login completes.
        $this->loginThrottle?->clearUser($throttleId);
        $this->audit('auth.2fa.verify_success', $request, $auditTenantId, $auditActorId);
        $this->audit('auth.login.success', $request, $auditTenantId, $auditActorId, ['second_factor' => true]);

        // Thread the REAL request so token mode (WC-ddcd16ad) is honoured: a 2FA
        // user sending X-Auth-Mode: token must receive body tokens, not cookies.
        return $this->completeTwoFaLogin($claims, $request);
    }

    /**
     * Complete 2FA login by creating access and refresh tokens.
     *
     * Post-cutover: the temp token always carries profile_id (enforced by
     * handle2fa()). Mints the full access + refresh pair using the same
     * algorithm as the single-factor login path (handle()). Token mode
     * (WC-ddcd16ad) is honoured: X-Auth-Mode: token returns body tokens.
     *
     * @param array<string, mixed> $claims  Token claims from temporary token.
     * @param Request              $request The real /login/2fa request (for token-mode detection).
     * @return Response User data with tokens in cookies OR body (200)
     */
    private function completeTwoFaLogin(array $claims, Request $request): Response
    {
        // Clear temporary token cookie
        if (!$request instanceof AppSignInRequest) {
            CookieManager::clearTempToken();
        }

        $tokenMode = self::isTokenMode($request);

        $email = isset($claims['email']) && is_string($claims['email'])
            ? $claims['email']
            : '';

        $profileId = (int) $claims['profile_id'];

        // active_tenant_id present only for the single-membership case. When
        // absent, the profile has MULTIPLE memberships: 2FA is now satisfied,
        // so hand off to tenant selection (ADR 0005 §6) instead of minting a
        // session for an arbitrary tenant. Re-list to guard against membership
        // changes since the challenge was issued.
        if (!isset($claims['active_tenant_id']) || !is_numeric($claims['active_tenant_id'])) {
            $memberships = $this->listActiveMemberships($profileId);
            if ($memberships === []) {
                return CredentialRefusal::error('Invalid credentials');
            }
            if (count($memberships) === 1) {
                // Collapsed to one since the challenge: issue directly.
                return $this->issueSessionForProfile(
                    $profileId,
                    $memberships[0]['tenant_id'],
                    $email,
                    self::claimedEpoch($claims),
                    $request,
                    $tokenMode,
                    recordNewSession: true
                );
            }
            return $this->requireTenantSelection($profileId, $email, $memberships, $tokenMode, self::claimedEpoch($claims), $request);
        }

        // Single-membership 2FA: active_tenant_id already resolved.
        return $this->issueSessionForProfile(
            $profileId,
            (int) $claims['active_tenant_id'],
            $email,
            self::claimedEpoch($claims),
            $request,
            $tokenMode,
            recordNewSession: true
        );
    }

    /**
     * Move a profile's stored TOTP secret onto the current key of the key ring,
     * after it has just verified a code. Rows still in the older format, or under
     * a retired key, are rewritten here so a rotation finishes without a sweep.
     *
     * Compare-and-set on the old value so a concurrent re-enrolment is never
     * overwritten. Best effort: a failure here never fails the sign-in.
     */
    private function moveTotpSecretToCurrentKey(TotpService $totpService, int $profileId, string $stored): void
    {
        try {
            $rewrapped = $totpService->rewrapForCurrentKey($stored);
            if ($rewrapped === null) {
                return;
            }
            // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1); PK-targeted write of the caller's own profile
            $stmt = $this->db->prepare(
                'UPDATE profiles SET two_factor_secret = ? WHERE id = ? AND two_factor_secret = ?'
            );
            $stmt->execute([$rewrapped, $profileId, $stored]);
        } catch (\Throwable) {
            // Left as it is; it still decrypts, and the next sign-in tries again.
        }
    }

    /**
     * Get the TotpService used for login-path 2FA validation.
     *
     * Prefers the instance injected via the constructor (the same one the setup/confirm path uses).
     * If none was injected, it builds one from the single shared key accessor
     * {@see TotpService::resolveEncryptionKey()} so this path can never diverge from the key used to
     * encrypt the stored secret (the WC-95 root cause).
     *
     * @return TotpService
     */
    private function getTotpService(): TotpService
    {
        if ($this->totpService === null) {
            $this->totpService = TotpService::fromEnv();
        }
        return $this->totpService;
    }

    /**
     * Atomically advance `profiles.two_factor_last_used_step` to $step, but
     * ONLY when it is currently NULL or strictly less than $step
     * (WC-security-audit TOTP anti-replay floor).
     *
     * Mirrors the atomic single-use burn {@see \Whity\Auth\BackupCodesService::validateCode()}
     * already uses for backup codes (`UPDATE ... WHERE used = false`), applied
     * here to TOTP time-steps: the `WHERE` guard means only the request that
     * actually flips the row wins (rowCount 1); a second request presenting a
     * code matching the same or an earlier step flips nothing (rowCount 0) and
     * must be rejected as a replay, even under concurrent FrankenPHP workers.
     *
     * @return bool True when this step was newly accepted; false when the
     *   step (or a later one) was already consumed for this profile.
     */
    private function consumeTotpStep(int $profileId, int $step): bool
    {
        return TotpStepFloor::advance($this->db, $profileId, $step);
    }

    /**
     * Whether a sign-in step token (type temp or tenant_select) may still be
     * used: its jti is not spent, and it was minted at the profile's current
     * epoch (#2267). A token without an epoch claim counts as epoch 0, so one
     * minted before this check shipped still works for a profile whose epoch
     * never moved.
     *
     * @param array<string, mixed> $claims
     */
    private function signInStepTokenIsLive(array $claims): bool
    {
        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '' || $this->isJtiRevoked($jti)) {
            return false;
        }
        $profileId = is_int($claims['profile_id'] ?? null) ? $claims['profile_id'] : 0;
        $tokenEpoch = is_int($claims['token_epoch'] ?? null) ? $claims['token_epoch'] : 0;

        return $tokenEpoch >= $this->currentProfileTokenEpoch($profileId);
    }

    /**
     * Spend a sign-in step token by recording its jti in revoked_tokens, so it
     * mints at most one session even in token mode, where no cookie is cleared
     * (#2267). Atomic: of two parallel requests only the one whose insert lands
     * gets true. Fails closed: an unwritable table refuses the step.
     *
     * @param array<string, mixed> $claims
     */
    private function spendSignInStepToken(array $claims): bool
    {
        $jti = $claims['jti'] ?? null;
        $exp = $claims['exp'] ?? null;
        if (!is_string($jti) || $jti === '' || !is_int($exp)) {
            return false;
        }
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING'
            );
            $stmt->execute([$jti, date('Y-m-d H:i:s', $exp)]);

            return $stmt->rowCount() === 1;
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Check if a JWT ID (jti) has been revoked.
     *
     * Used by the refresh-token reuse detection logic (WC-refresh-reuse) to check
     * if a refresh token has already been used (and thus added to revoked_tokens).
     *
     * @param string $jti The JWT ID to check
     * @return bool True if the jti is in revoked_tokens, false otherwise
     */
    private function isJtiRevoked(string $jti): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT 1 FROM revoked_tokens WHERE jti = ? LIMIT 1');
            $stmt->execute([$jti]);
            return (bool) $stmt->fetchColumn();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Revoke a refresh token by adding its jti to revoked_tokens.
     *
     * Used after a successful refresh to prevent reuse of the old refresh token.
     * On the next presentation of this token, it will be rejected and the incident
     * logged as a security event (WC-refresh-reuse).
     *
     * @param string $jti The JWT ID to revoke
     */
    private function revokeRefreshToken(string $jti): void
    {
        try {
            // Calculate expiration time (604800 seconds = 7 days from now)
            $expiresAt = date('Y-m-d H:i:s', time() + 604800);
            $stmt = $this->db->prepare(
                'INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?) ON CONFLICT (jti) DO NOTHING'
            );
            $stmt->execute([$jti, $expiresAt]);
        } catch (\Exception $e) {
            // Best-effort: if revocation fails, log and continue
            error_log('[refresh-token-revoke] failed: ' . $e->getMessage());
        }
    }

    /**
     * Get or instantiate BackupCodesService
     *
     * @return BackupCodesService
     */
    private function getBackupCodesService(): BackupCodesService
    {
        if ($this->backupCodesService === null) {
            // Use provided database wrapper (for testing) or create a new one from PDO
            $dbWrapper = $this->databaseWrapper ?? new DatabaseQueryWrapper($this->db);
            $this->backupCodesService = new BackupCodesService($dbWrapper);
        }
        return $this->backupCodesService;
    }
}
