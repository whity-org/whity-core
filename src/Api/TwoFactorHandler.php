<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\CredentialRefusal;
use Whity\Http\JsonBody;
use Whity\Auth\CookieManager;
use Whity\Auth\TotpService;
use Whity\Auth\BackupCodesService;
use Whity\Auth\LoginThrottleService;
use Whity\Auth\TokenValidator;
use Whity\Auth\TotpStepFloor;
use Whity\Auth\TwoFactorSetupKeys;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\RateLimit\ClientIp;
use PDO;
use Whity\Core\Db\DbBool;

/**
 * Two-Factor Authentication API Handler
 *
 * Handles 2FA setup, confirmation, disable, regeneration, and status endpoints.
 * All endpoints require valid access token authentication. Disable and
 * regenerate also require fresh proof, {@see self::refuseWithoutProof()}.
 *
 * Endpoints:
 * - POST /api/auth/2fa/setup - Generate secret and QR code for 2FA setup
 * - POST /api/auth/2fa/confirm - Confirm 2FA setup with TOTP code
 * - POST /api/auth/2fa/disable - Disable 2FA for user
 * - POST /api/auth/2fa/regenerate-codes - Regenerate backup codes
 * - GET /api/auth/2fa/status - Get 2FA status and backup code count
 */
class TwoFactorHandler
{
    private PDO $db;
    private TotpService $totpService;
    private BackupCodesService $backupCodesService;
    private TokenValidator $tokenValidator;

    /**
     * Optional security audit-trail writer (WC-34). When set, 2FA enable/disable
     * are recorded to the audit log. Null in contexts that do not audit.
     */
    private ?AuditLogger $auditLogger;

    /** Counts wrong proofs. Null only in contexts that do not throttle. */
    private ?LoginThrottleService $proofThrottle;

    /**
     * Constructor
     *
     * @param PDO $db Database connection
     * @param TotpService $totpService TOTP service for secret generation and validation
     * @param BackupCodesService $backupCodesService Backup codes service
     * @param TokenValidator $tokenValidator Token validator for access tokens
     * @param AuditLogger|null $auditLogger Optional audit-trail writer (WC-34).
     * @param LoginThrottleService|null $proofThrottle Counts wrong proofs on disable and regenerate.
     */
    public function __construct(
        PDO $db,
        TotpService $totpService,
        BackupCodesService $backupCodesService,
        TokenValidator $tokenValidator,
        ?AuditLogger $auditLogger = null,
        ?LoginThrottleService $proofThrottle = null
    ) {
        $this->db = $db;
        $this->totpService = $totpService;
        $this->backupCodesService = $backupCodesService;
        $this->tokenValidator = $tokenValidator;
        $this->auditLogger = $auditLogger;
        $this->proofThrottle = $proofThrottle;
    }

    /** Keeps one unfinished setup key per sign-in: set at boot. Without it each opening makes a new key. */
    private ?TwoFactorSetupKeys $setupKeys = null;

    public function setSetupKeys(TwoFactorSetupKeys $keys): void
    {
        $this->setupKeys = $keys;
    }

    /** EM.1 `two-step-off`: set at boot once mail is wired. */
    private ?\Whity\Core\Mail\AccountSecurityMailer $securityMailer = null;

    public function setSecurityMailer(\Whity\Core\Mail\AccountSecurityMailer $mailer): void
    {
        $this->securityMailer = $mailer;
    }

    /**
     * Resolve the caller's access-token claims: cookie first (classic browser
     * flow), then `Authorization: Bearer` (#390) — same precedence as
     * AuthHandler::resolveAccessClaims(), so a token-mode client (no cookie
     * jar) can manage 2FA instead of getting 401 on every call here.
     *
     * Also accepts a 2FA-ENROLLMENT bearer token (WC-525): when an admin-
     * enforced 2FA policy's grace period has expired, login refuses to mint a
     * full session and instead returns this narrowly-typed token so the caller
     * can complete setup()/confirm() without one. Widening this here (rather
     * than only on setup/confirm) is safe: disable()/regenerateCodes() require
     * two_factor_enabled=true (never true yet for an enrollment-token caller)
     * and status() merely reports the (still-false) state.
     *
     * Last, the same token from the cookie the provider callback set
     * (WHIT-2136): only when the request names nobody else.
     *
     * @param Request $request The incoming HTTP request.
     * @return array<string, mixed>|null Decoded claims, or null when no valid token.
     */
    private function resolveAccessClaims(Request $request): ?array
    {
        $fromCookie = $this->tokenValidator->validateAccessToken();
        if ($fromCookie !== null) {
            return $fromCookie;
        }

        $authHeader = $request->getHeader('Authorization');
        if ($authHeader !== null && preg_match('/^Bearer\s+(\S+)$/', $authHeader, $m) === 1) {
            return $this->tokenValidator->validateAccessTokenFromBearer($m[1])
                ?? $this->tokenValidator->validateTwoFactorEnrollmentToken($m[1]);
        }
        $fromSignIn = $authHeader === null ? CookieManager::getTwoFactorEnrollmentToken() : null;

        return $fromSignIn !== null ? $this->tokenValidator->validateTwoFactorEnrollmentToken($fromSignIn) : null;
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
     * Resolve the caller's profile_id from validated access-token claims.
     *
     * Post-cutover (WC-idcut-E): every valid session token carries a positive-int
     * profile_id (ADR 0005 §1); there is no legacy users.id / email fallback. A
     * missing or non-positive claim means the caller has no usable identity and
     * the endpoint answers 401.
     *
     * @param array<string, mixed> $claims Validated access-token claims.
     * @return int|null The positive profile id, or null when absent/invalid.
     */
    private function resolveProfileId(array $claims): ?int
    {
        $profileId = $claims['profile_id'] ?? null;

        return is_int($profileId) && $profileId > 0 ? $profileId : null;
    }

    /**
     * Read 2FA state for a caller from the IDENTITY source (ADR 0005 §1).
     *
     * Post-cutover the authoritative IDENTITY store is `profiles` + `profile_emails`
     * — the same store login challenges against. The legacy `users`-table read is
     * gone (WC-idcut-E).
     *
     * Returns an associative array with:
     *   email                           (string) — from profile_emails (IDENTITY)
     *   two_factor_enabled              (mixed)  — raw column value (use dbTruthy)
     *   two_factor_backup_codes_version (int)
     * or null when the profile cannot be resolved.
     *
     * @param int $profileId The caller's positive profile id.
     * @return array<string, mixed>|null
     */
    private function readIdentityRow(int $profileId): ?array
    {
        // Profiles / profile_emails are sanctioned GLOBAL identity tables (ADR 0005 §1-2)
        $pStmt = $this->db->prepare(
            'SELECT p.two_factor_enabled, p.two_factor_backup_codes_version,
                    pe.email
             FROM profiles p
             JOIN profile_emails pe ON pe.profile_id = p.id AND pe.is_primary = true
             WHERE p.id = ? LIMIT 1'
        );
        $pStmt->execute([$profileId]);
        $row = $pStmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Write a 2FA state change onto the caller's PROFILE row (ADR 0005 §1) so the
     * profile-based login sees it (challenge on login, backup-code version for
     * recovery). This is the authoritative write post-cutover — there is no
     * `users`-table write anymore.
     *
     * @param int         $profileId              The caller's positive profile id.
     * @param string|null $encryptedSecretOrNull  Encrypted secret, or null to clear.
     * @param bool        $enabled                New two_factor_enabled value.
     * @param int|null    $backupCodesVersion     New version, or null to leave unchanged.
     */
    private function writeTwoFactorToProfile(
        int $profileId,
        ?string $encryptedSecretOrNull,
        bool $enabled,
        ?int $backupCodesVersion
    ): void {
        if ($backupCodesVersion !== null) {
            // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
            $this->db->prepare(
                'UPDATE profiles
                 SET two_factor_secret = ?, two_factor_enabled = ?,
                     two_factor_backup_codes_version = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([$encryptedSecretOrNull, $enabled ? 1 : 0, $backupCodesVersion, $profileId]);
        } else {
            // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
            $this->db->prepare(
                'UPDATE profiles
                 SET two_factor_secret = ?, two_factor_enabled = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([$encryptedSecretOrNull, $enabled ? 1 : 0, $profileId]);
        }
    }

    /**
     * Read what a proof is checked against. Kept apart from readIdentityRow() so
     * the secret and the password hash are only loaded when a proof needs them.
     *
     * @return array<string, mixed>|null
     */
    private function readProofRow(int $profileId): ?array
    {
        // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
        $stmt = $this->db->prepare(
            'SELECT two_factor_secret, two_factor_backup_codes_version, password_hash, auth_method
             FROM profiles WHERE id = ? LIMIT 1'
        );
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $row !== [] ? $row : null;
    }

    /**
     * Whether this profile can prove itself with a password. An account signed
     * in through an identity provider has none, and a service principal is not a
     * login, so those can only use a code ({@see AuthMethod}).
     *
     * @param array<string, mixed> $row From readProofRow().
     */
    private static function passwordCanProve(array $row): bool
    {
        return AuthMethod::holdsLocalCredential((string) ($row['auth_method'] ?? ''))
            && (string) ($row['password_hash'] ?? '') !== '';
    }

    /**
     * Check a current code: an authenticator code first, then a backup code, the
     * same order as login. Both are single-use, so a code seen once cannot be
     * replayed here, and a backup code spent here stays spent.
     *
     * @param array<string, mixed> $row From readProofRow().
     */
    private function codeProves(int $profileId, array $row, string $code): bool
    {
        $secret = (string) ($row['two_factor_secret'] ?? '');
        if ($secret !== '') {
            $step = $this->totpService->matchedStep($secret, $code);
            if ($step !== null && TotpStepFloor::advance($this->db, $profileId, $step)) {
                return true;
            }
        }

        $version = (int) ($row['two_factor_backup_codes_version'] ?? 0);

        return $version > 0 && $this->backupCodesService->validateCode($profileId, $code, $version);
    }

    /**
     * Refuse a change that would hand over or remove the second factor unless the
     * caller proves, now, that they are the account holder.
     *
     * A session alone is not enough: it can be borrowed or stolen, and it is
     * exactly what the second factor exists to distrust. Regenerate needs this as
     * much as disable does, because fresh backup codes would otherwise pass this
     * very check. Proof is a current code or backup code, or the password on an
     * account that has one.
     *
     * Wrong answers answer 403, not 401: the web client treats a 401 as an expired
     * session and replays the request, which would spend a second attempt.
     *
     * @return Response|null The refusal, or null when the caller has proved it.
     */
    private function refuseWithoutProof(Request $request, int $profileId): ?Response
    {
        $ip = ClientIp::fromRequest($request);
        if ($this->proofThrottle?->isThrottled($profileId, $ip) === true) {
            return Response::error('Too many attempts', 429, ['reason' => 'throttled']);
        }

        $body = JsonBody::parsed($request);
        $code = is_string($body['code'] ?? null) ? trim($body['code']) : '';
        $password = is_string($body['password'] ?? null) ? $body['password'] : '';

        if ($code === '' && $password === '') {
            return Response::error('A code or your password is required', 403, ['reason' => 'proof_required']);
        }

        $row = $this->readProofRow($profileId) ?? [];
        $proved = $code !== ''
            ? $this->codeProves($profileId, $row, $code)
            : self::passwordCanProve($row) && password_verify($password, (string) $row['password_hash']);

        if (!$proved) {
            $this->proofThrottle?->recordFailure($profileId, $ip);
            $this->audit('auth.2fa.verify_failure', $profileId);

            return Response::error('That code or password is not correct', 403, ['reason' => 'proof_invalid']);
        }

        $this->proofThrottle?->clearUser($profileId);

        return null;
    }

    /**
     * The submitted TOTP secret as stored, or null when it is not one setup()
     * could have issued: Base32 (spaces and padding dropped, any case), 26 to
     * 128 characters, so at least 128 bits (#2196). setup() issues 103.
     */
    private static function normalisedSecret(string $secret): ?string
    {
        $secret = strtoupper((string) preg_replace('/[\s=]+/', '', $secret));

        return preg_match('/^[A-Z2-7]{26,128}$/', $secret) === 1 ? $secret : null;
    }

    /**
     * Record a 2FA audit entry when an audit logger is configured.
     *
     * The 2FA routes run behind tenant isolation, so the tenant, actor and IP are
     * resolved from the request-scoped audit context; the acting principal is the
     * target. No secret/code material is ever included.
     *
     * Post-cutover (WC-idcut-E) the acting identity IS the profile_id — the
     * canonical identity (ADR 0005 §1). The `actor_user_id`/`target_id` audit
     * keys are retained for schema stability and now carry the profile id.
     *
     * @param string $action    The audit action key (e.g. `auth.2fa.enabled`).
     * @param int    $profileId The acting profile id (also the target).
     * @return void
     */
    private function audit(string $action, int $profileId): void
    {
        if ($this->auditLogger === null) {
            return;
        }

        $this->auditLogger->record($action, [
            'actor_user_id' => $profileId,
            'target_type' => 'user',
            'target_id' => $profileId,
        ]);
    }

    /**
     * POST /api/auth/2fa/setup - Generate secret and QR code for 2FA setup
     *
     * Generates a new TOTP secret and returns it with a QR code URL for scanning.
     * User must then confirm with the TOTP code via the confirm endpoint.
     *
     * @param Request $request The incoming request
     * @return Response JSON response with secret and QR code URL
     */
    public function setup(Request $request): Response
    {
        try {
            // Validate access token
            $claims = $this->resolveAccessClaims($request);
            if ($claims === null) {
                return Response::error('Unauthorized', 401);
            }

            $profileId = $this->resolveProfileId($claims);
            if ($profileId === null) {
                return Response::error('Invalid token claims', 401);
            }

            // Get email for QR code. IDENTITY data (email + 2FA state) is read
            // from profiles/profile_emails (ADR 0005 §1-2) via readIdentityRow().
            $user = $this->readIdentityRow($profileId);

            if (!$user) {
                return Response::error('User not found', 404);
            }

            // Check if user already has 2FA enabled. dbTruthy(), NOT a raw bool
            // cast: a BOOLEAN reaches PHP in several spellings depending on the
            // driver and STRINGIFY_FETCHES, and a text-spelled 'false' casts to
            // TRUE — which would wrongly 400 ("already enabled") a user who has
            // 2FA DISABLED and block them from ever enabling it. {@see DbBool}.
            if (self::dbTruthy($user['two_factor_enabled'])) {
                return Response::error('2FA is already enabled for this user', 400);
            }

            // The same unfinished key for one sign-in, so the app never lists the account twice.
            $secret = $this->setupKeys?->current($profileId, $claims) ?? $this->totpService->generateSecret();

            // Generate QR code URL
            $qrCodeUrl = $this->totpService->generateQrCodeUrl($user['email'], $secret);

            return Response::json([
                'secret' => $secret,
                'qrCodeUrl' => $qrCodeUrl
            ], 200);
        } catch (\Exception $e) {
            error_log('[TwoFactorHandler] setup failed: ' . $e->getMessage());
            return Response::error('Failed to setup 2FA', 500);
        }
    }

    /**
     * POST /api/auth/2fa/confirm - Confirm 2FA setup with TOTP code
     *
     * Validates the provided TOTP code against the secret, then:
     * - Encrypts and stores the secret
     * - Generates 15 backup codes
     * - Marks 2FA as enabled
     *
     * @param Request $request The incoming request with code and secret in body
     * @return Response JSON response with backup codes
     */
    public function confirm(Request $request): Response
    {
        try {
            // Validate access token
            $claims = $this->resolveAccessClaims($request);
            if ($claims === null) {
                return Response::error('Unauthorized', 401);
            }

            $profileId = $this->resolveProfileId($claims);
            if ($profileId === null) {
                return Response::error('Invalid token claims', 401);
            }

            // Reject a re-confirm when 2FA is ALREADY enabled. Without this guard
            // a valid-token holder can call confirm() directly (bypassing setup(),
            // which does check) to silently rotate the second factor onto a secret
            // THEY control — a full 2FA takeover — and the unconditional write below
            // would also reset backup_codes_version to 1 and strand the prior code
            // set. Enabling 2FA a second time must go through disable() first (which
            // clears the secret and invalidates the old codes). dbTruthy(), not a
            // raw cast: {@see DbBool} for the spellings a BOOLEAN arrives in.
            $identity = $this->readIdentityRow($profileId);
            if ($identity === null) {
                return Response::error('User not found', 404);
            }
            if (self::dbTruthy($identity['two_factor_enabled'])) {
                return Response::error('2FA is already enabled for this user', 409);
            }

            // Parse request body (envelope validated upstream, WC-189).
            $body = JsonBody::parsed($request);

            // Strings only (#2196): an array here used to throw a TypeError past
            // the catch below and answer 500.
            $code = is_string($body['code'] ?? null) ? trim($body['code']) : '';
            $rawSecret = is_string($body['secret'] ?? null) ? $body['secret'] : '';
            if ($code === '' || $rawSecret === '') {
                return Response::error('Code and secret are required', 400);
            }

            // The secret is the one setup() handed out: Base32 and at least 128
            // bits (#2196). A client-picked short secret ("A" is 5 bits) would
            // make the second factor guessable.
            $secret = self::normalisedSecret($rawSecret);
            if ($secret === null) {
                return Response::error('The secret is not valid. Start two-step setup again.', 400);
            }

            // Wrong codes count, like the other proof checks here (#2196).
            $ip = ClientIp::fromRequest($request);
            if ($this->proofThrottle?->isThrottled($profileId, $ip) === true) {
                return Response::error('Too many attempts', 429, ['reason' => 'throttled']);
            }

            // Validate the code against the plaintext secret the client just submitted.
            if (!$this->totpService->verifyPlainCode($secret, $code)) {
                $this->proofThrottle?->recordFailure($profileId, $ip);
                $this->audit('auth.2fa.verify_failure', $profileId);

                return CredentialRefusal::error('Invalid authentication code');
            }
            $this->proofThrottle?->clearUser($profileId);

            // Encrypt and store the secret.
            $encryptedSecret = $this->totpService->encryptSecret($secret);

            // Enable 2FA + store the secret on the PROFILE (ADR 0005 §1) — the
            // authoritative identity store that login challenges against. This
            // sets two_factor_enabled, the secret, and backup_codes_version = 1.
            $this->writeTwoFactorToProfile($profileId, $encryptedSecret, true, 1);
            $this->setupKeys?->finish($profileId, $claims);

            // Generate 15 backup codes.
            $codes = $this->backupCodesService->generateCodes(15);

            // Hash and store backup codes (keyed on profile_id, migration 038).
            foreach ($codes as $code) {
                $hashedCode = $this->backupCodesService->hashCode($code);
                $insertStmt = $this->db->prepare('
                    INSERT INTO backup_codes (profile_id, code, version, used)
                    VALUES (?, ?, ?, false)
                ');
                $insertStmt->execute([$profileId, $hashedCode, 1]);
            }

            $this->audit('auth.2fa.enabled', $profileId);
            CookieManager::clearTwoFactorEnrollmentToken();

            return Response::json([
                'backup_codes' => $codes,
                'message' => 'Two-factor authentication enabled successfully'
            ], 200);
        } catch (\Exception $e) {
            error_log('[TwoFactorHandler] confirm failed: ' . $e->getMessage());
            return Response::error('Failed to confirm 2FA', 500);
        }
    }

    /**
     * POST /api/auth/2fa/disable - Disable 2FA for user
     *
     * Disables 2FA by setting two_factor_enabled = false and invalidating backup codes.
     * Requires fresh proof, {@see self::refuseWithoutProof()}.
     *
     * @param Request $request The incoming request, with `code` or `password` in the body
     * @return Response JSON response confirming disable
     */
    public function disable(Request $request): Response
    {
        try {
            // Validate access token
            $claims = $this->resolveAccessClaims($request);
            if ($claims === null) {
                return Response::error('Unauthorized', 401);
            }

            $profileId = $this->resolveProfileId($claims);
            if ($profileId === null) {
                return Response::error('Invalid token claims', 401);
            }

            // Get current version before disabling. IDENTITY data is read from
            // profiles (ADR 0005 §1) via readIdentityRow().
            $user = $this->readIdentityRow($profileId);

            if (!$user) {
                return Response::error('User not found', 404);
            }

            if (!self::dbTruthy($user['two_factor_enabled'])) {
                return Response::error('2FA is not enabled for this user', 400);
            }

            $refusal = $this->refuseWithoutProof($request, $profileId);
            if ($refusal !== null) {
                return $refusal;
            }

            if ((int) $user['two_factor_backup_codes_version'] > 0) {
                // Invalidate all backup codes for this version. backup_codes is
                // keyed on profile_id (migration 038). Cast the version to int:
                // under PostgreSQL (and the RealEngine SQLite harness with
                // STRINGIFY_FETCHES) it comes back as a string, but
                // BackupCodesService is strictly int-typed.
                $this->backupCodesService->invalidateOldCodes(
                    $profileId,
                    (int) $user['two_factor_backup_codes_version']
                );
            }

            // Disable 2FA on the PROFILE (ADR 0005 §1): clear the secret, flip
            // enabled off, and reset backup_codes_version to 0 so login stops
            // challenging immediately.
            $this->writeTwoFactorToProfile($profileId, null, false, 0);

            $this->audit('auth.2fa.disabled', $profileId);
            // EM.1 `two-step-off`: a security email, never turned off.
            try {
                // The workspace the person is in, for its branding (#2197).
                // Access tokens carry active_tenant_id, never tenant_id.
                $this->securityMailer?->twoStepTurnedOff($profileId, (int) ($claims['active_tenant_id'] ?? 0));
            } catch (\Throwable) {
            }

            return Response::json([
                'message' => 'Two-factor authentication disabled'
            ], 200);
        } catch (\Exception $e) {
            error_log('[TwoFactorHandler] disable failed: ' . $e->getMessage());
            return Response::error('Failed to disable 2FA', 500);
        }
    }

    /**
     * POST /api/auth/2fa/regenerate-codes - Regenerate backup codes
     *
     * Invalidates all old backup codes and generates 15 new ones.
     * Increments the backup_codes_version to ensure old codes are unusable.
     * Requires fresh proof, {@see self::refuseWithoutProof()}.
     *
     * @param Request $request The incoming request, with `code` or `password` in the body
     * @return Response JSON response with new backup codes
     */
    public function regenerateCodes(Request $request): Response
    {
        try {
            // Validate access token
            $claims = $this->resolveAccessClaims($request);
            if ($claims === null) {
                return Response::error('Unauthorized', 401);
            }

            $profileId = $this->resolveProfileId($claims);
            if ($profileId === null) {
                return Response::error('Invalid token claims', 401);
            }

            // Get 2FA state from profiles (ADR 0005 §1) via readIdentityRow().
            $user = $this->readIdentityRow($profileId);

            if (!$user) {
                return Response::error('User not found', 404);
            }

            // dbTruthy(), NOT a raw cast: on PG "f" is truthy, which would BYPASS
            // this guard and let a user WITHOUT 2FA regenerate/insert backup codes.
            if (!self::dbTruthy($user['two_factor_enabled'])) {
                return Response::error('2FA is not enabled for this user', 400);
            }

            $refusal = $this->refuseWithoutProof($request, $profileId);
            if ($refusal !== null) {
                return $refusal;
            }

            // Get current version.
            $oldVersion = (int) $user['two_factor_backup_codes_version'];
            $newVersion = $oldVersion + 1;

            // Invalidate old codes (backup_codes keyed on profile_id, migration 038).
            $this->backupCodesService->invalidateOldCodes($profileId, $oldVersion);

            // Bump the version on the PROFILE (ADR 0005 §1) so the login
            // backup-code path accepts the NEW codes and rejects the old. Secret
            // and enabled state are unchanged by a regenerate, so only the
            // version is written here (null secret arg is not passed — we call
            // the version-only profile write directly).
            // Profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
            $this->db->prepare(
                'UPDATE profiles
                 SET two_factor_backup_codes_version = ?, updated_at = CURRENT_TIMESTAMP
                 WHERE id = ?'
            )->execute([$newVersion, $profileId]);

            // Generate 15 new codes.
            $codes = $this->backupCodesService->generateCodes(15);

            // Hash and store new backup codes with the new version (keyed on
            // profile_id, migration 038).
            foreach ($codes as $code) {
                $hashedCode = $this->backupCodesService->hashCode($code);
                $insertStmt = $this->db->prepare('
                    INSERT INTO backup_codes (profile_id, code, version, used)
                    VALUES (?, ?, ?, false)
                ');
                $insertStmt->execute([$profileId, $hashedCode, $newVersion]);
            }

            return Response::json([
                'backup_codes' => $codes,
                'message' => 'Backup codes regenerated successfully'
            ], 200);
        } catch (\Exception $e) {
            error_log('[TwoFactorHandler] regenerateBackupCodes failed: ' . $e->getMessage());
            return Response::error('Failed to regenerate backup codes', 500);
        }
    }

    /**
     * GET /api/auth/2fa/status - Get 2FA status and backup code count
     *
     * Returns the current 2FA status and number of available backup codes.
     *
     * @param Request $request The incoming request
     * @return Response JSON response with 2FA status and backup code count
     */
    public function status(Request $request): Response
    {
        try {
            // Validate access token
            $claims = $this->resolveAccessClaims($request);
            if ($claims === null) {
                return Response::error('Unauthorized', 401);
            }

            $profileId = $this->resolveProfileId($claims);
            if ($profileId === null) {
                return Response::error('Invalid token claims', 401);
            }

            // Get 2FA status + backup-codes version from profiles (ADR 0005 §1).
            $user = $this->readIdentityRow($profileId);

            if (!$user) {
                return Response::error('User not found', 404);
            }

            // Get available backup code count for the current version only.
            // backup_codes is keyed on profile_id (migration 038). Cast the
            // version to int: under a real engine it comes back as a string, but
            // BackupCodesService is strictly int-typed.
            $codeCount = (int) $user['two_factor_backup_codes_version'] > 0
                ? $this->backupCodesService->getAvailableCodeCount(
                    $profileId,
                    (int) $user['two_factor_backup_codes_version']
                )
                : 0;

            return Response::json([
                // dbTruthy(), NOT (bool): a text-spelled boolean casts to TRUE in
                // both directions, which would report enabled=true for EVERY user
                // (including those with 2FA disabled). {@see DbBool}.
                'enabled' => self::dbTruthy($user['two_factor_enabled']),
                'backup_codes_available' => $codeCount,
                // Whether the settings page may offer a password as proof.
                'password_available' => self::passwordCanProve($this->readProofRow($profileId) ?? []),
            ], 200);
        } catch (\Exception $e) {
            error_log('[TwoFactorHandler] status failed: ' . $e->getMessage());
            return Response::error('Failed to get 2FA status', 500);
        }
    }
}
