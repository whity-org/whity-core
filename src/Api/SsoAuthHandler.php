<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\AuthHandler;
use Whity\Auth\CookieManager;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\OidcEngine;
use Whity\Auth\Oidc\StandardOidcProvider;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Identity\FederatedIdentityLinker;
use Whity\Core\Identity\FederatedProviderContext;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Http\CredentialRefusal;

/**
 * Federated sign-in ("Sign in with Google") over OIDC (WC-ae16).
 *
 * Two PUBLIC, unauthenticated GET routes:
 *   GET /api/v1/auth/sso/{provider}/start    → begin the Authorization Code + PKCE
 *     flow: resolve the tenant by host, load its enabled provider config, mint the
 *     flow-state (state/nonce/PKCE verifier) into a signed short-lived cookie, and
 *     302 to the provider's authorize endpoint.
 *   GET /api/v1/auth/sso/{provider}/callback → complete it: validate the flow-state
 *     cookie + `state` (CSRF/replay), exchange the code, verify the ID token, map
 *     (issuer, subject) → a LINKED local profile, and mint a session.
 *
 * FIRST LOGIN (WC-f3b17bd2): a verified identity with no existing link is resolved
 * by {@see FederatedIdentityLinker} — linked to an existing profile that owns the
 * same VERIFIED email, or used to provision a new passwordless profile. Unverified
 * emails and unverified local-email conflicts are refused (anti-takeover), bounced
 * to /login with a generic marker. Both routes are GET, so the CSRF guard
 * (POST-only) does not apply; `state` is the CSRF defense.
 */
final class SsoAuthHandler
{
    /**
     * Dispatched once per VERIFIED federated sign-in, after the identity has a
     * local profile and BEFORE the session is minted, so whatever a listener
     * applies is already true for the session that follows.
     *
     * A notification: the payload is not read back, and a listener that throws
     * is logged and ignored — it cannot refuse a sign-in. Payload:
     *   profile_id            int
     *   email                 string   the address stamped on the session
     *   provider_key          string
     *   issuer                string   the ID token's `iss`
     *   subject               string   the ID token's `sub`, stable per issuer
     *   global_trust          bool     operator (tenant 0) provider, or a tenant's own
     *   provider_tenant_id    int      0 for global trust
     *   provisioned_tenant_id null     always null since WHIT-994: a sign-in no longer
     *                                  creates a workspace (the "Create your workspace"
     *                                  step does, and announces `tenant.created`)
     *
     * Nothing from the token beyond `iss` and `sub` is passed on: a listener that
     * needs more about the person asks its own source with the subject.
     */
    public const SIGNED_IN_EVENT = 'auth.federated.signed_in';

    /**
     * How long a started sign-in may take, in seconds. Long enough for a new
     * person to create their account at the provider and type the emailed
     * code (#2355); ten minutes sent slow sign-ups back to `expired`.
     */
    private const FLOW_TTL = 1800;

    public function __construct(
        private readonly OidcEngine $engine,
        private readonly IdentityProviderRepository $providers,
        private readonly ProfileEmailRepository $emails,
        private readonly HostResolver $hostResolver,
        private readonly JwtParser $jwtParser,
        private readonly EncryptedSecretStore $secrets,
        private readonly AuthHandler $auth,
        private readonly FederatedIdentityLinker $linker,
        private readonly \Whity\Core\Settings\SettingsService $settings,
        private readonly string $appUrl,
        /**
         * Decides where a global-trust sign-in with no active membership lands
         * (WHIT-994): the "Create your workspace" step, a "your place is
         * waiting" note, or "you need an invitation". Null (tests, and any
         * composition that does not offer it) keeps the old behaviour: such a
         * person bounces with `no_membership`.
         */
        private readonly ?\Whity\Core\Tenant\FederatedWorkspaceProvisioner $workspaces = null,
        /**
         * Announces a verified federated sign-in to plugins (see
         * {@see self::SIGNED_IN_EVENT}). Null in tests that do not watch it.
         */
        private readonly ?\Whity\Core\Hooks\HookManager $hooks = null,
        /**
         * Where the browser lands after the callback. `$appUrl` is the
         * BACKEND's origin (the callback is built on it); the pages live on the
         * frontend, which a headless deployment serves elsewhere. Null derives
         * both from `$appUrl`, the pre-headless behaviour.
         */
        private readonly ?\Whity\Core\Http\FrontendUrls $frontendUrls = null,
        /**
         * Joining a workspace as a customer through a sign-in provider
         * (WHIT-917): `/start?join=<slug>`. Both null (tests that don't
         * exercise it) and the `join` parameter is refused.
         */
        private readonly ?\Whity\Core\Signup\CustomerSignupService $signups = null,
        private readonly ?\Whity\Core\Branding\TenantHostRepository $tenantHosts = null,
        /**
         * Signing again to confirm a signature (WHIT-922): `/start?reauth=sign`
         * from a signed-in person. All three null (tests that don't exercise
         * it) and `reauth` is refused.
         */
        private readonly ?\Whity\Auth\TokenValidator $sessions = null,
        private readonly ?\Whity\Core\Identity\ExternalIdentityRepository $identities = null,
        private readonly ?\Whity\Core\Document\Signing\SigningChallengeRepository $signingChallenges = null,
        // WHIT-1168: accepting an invitation by signing in, for servers that
        // sign people in only through their identity provider.
        private readonly ?\Whity\Core\Identity\InvitationService $invitations = null,
        // WHIT-1181: a verified phone_number from the operator's provider fills
        // the person's own phone, never one they set themselves.
        private readonly ?\Whity\Core\Identity\PersonalPhone $phones = null,
        /**
         * #2355: signing in from a form's public link that asks for it,
         * `/start?form=<public slug>`. The form's workspace and the form page
         * ride the signed flow cookie, so a new person joins that workspace
         * under its open sign-up rules and lands on the form, instead of
         * being offered a workspace of their own. Null refuses `form`.
         */
        private readonly ?\Whity\Core\Form\FormRepository $forms = null,
        /**
         * WHIT-1350: records linking an identity to a signed-in account
         * (`/start?link=1`). Null records nothing.
         */
        private readonly ?\Whity\Core\Audit\AuditLoggerInterface $audit = null,
        /**
         * WHIT-1406: a native app's sign-in return (`/start?mode=native`). The
         * one-time code between the callback and `exchange()`. Null refuses
         * `mode=native` and the exchange.
         */
        private readonly ?\Whity\Auth\NativeSignInCodes $nativeCodes = null,
        /** Slows a guessing client at `exchange()`; null means no throttle (tests). */
        private readonly ?\Whity\Auth\LoginThrottleService $throttle = null,
        /**
         * WHIT-1547: the other proved addresses Whity ID sends in
         * `whity_emails`, kept on the person's profile so a workspace that
         * accepts only some email domains can take them. Null ignores the claim.
         */
        private readonly ?\Whity\Core\Identity\WhityIdEmails $whityIdEmails = null,
        /** WHIT-2117: asks the person before an app gets its code. Null refuses `mode=native`. */
        private readonly ?AppSignInHandler $appSignIn = null,
    ) {
    }

    /**
     * The signed-in person asking to link the operator's identity provider to
     * their own account (WHIT-1350), or null when there is no session, the
     * feature is not wired, or the session is confined to one workspace by a
     * workspace's own provider (that sign-in must never reach the person's
     * global account).
     */
    private function linkTarget(): ?int
    {
        if ($this->sessions === null || $this->identities === null) {
            return null;
        }
        $claims = $this->sessions->validateAccessToken();
        $profileId = $claims['profile_id'] ?? null;
        if (!is_int($profileId) || $profileId <= 0 || isset($claims[\Whity\Auth\TenantConfinement::CLAIM])) {
            return null;
        }

        return $profileId;
    }

    /**
     * The provider being linked, so the page names the right one of several
     * (WHIT-2344). Reset per request: workers keep this object between requests.
     */
    private ?string $linkProvider = null;

    /** Back to Settings › Security with what happened. */
    private function linkOutcome(string $outcome): Response
    {
        $base = rtrim(($this->frontendUrls ?? new \Whity\Core\Http\FrontendUrls(['APP_URL' => $this->appUrl]))->base(), '/');

        return new Response(302, '', ['Location' => $base . '/settings/security?identity_link=' . rawurlencode($outcome)
            . ($this->linkProvider !== null ? '&provider=' . rawurlencode($this->linkProvider) : '')]);
    }

    /**
     * Finish linking (WHIT-1350). The account is the one the session at
     * `/start` named, carried in the signed flow cookie, and the same session
     * must still be here. The provider's answer proves who the person is
     * there, so the addresses need not match: that is the point, since a
     * first sign-in links only by a matching verified address. No session is
     * minted or changed.
     */
    private function completeLink(int $profileId, string $providerKey, int $tenantId, \Whity\Sdk\Auth\ExternalIdentity $identity): Response
    {
        if ($tenantId !== 0 || $this->identities === null || $this->linkTarget() !== $profileId) {
            return $this->linkOutcome('failed');
        }

        $existing = $this->identities->findGlobalByIssuerSubject($identity->issuer, $identity->subject);
        if ($existing !== null) {
            if ((int) $existing['profile_id'] !== $profileId) {
                return $this->linkOutcome('taken');
            }
            // WHIT-2340: made because an address matched, it may have stopped
            // working for AI apps. Now the person has linked it themselves.
            if ($this->identities->linkedByHand((int) $existing['id'], $profileId)) {
                $this->auditLinked($profileId, (int) $existing['id'], $providerKey);
            }

            return $this->linkOutcome('linked');
        }
        foreach ($this->identities->findByProfileId($profileId) as $row) {
            if ($row['provider_id'] === null && (string) $row['provider_key'] === $providerKey) {
                // One account at this provider per person: unlink the old one first.
                return $this->linkOutcome('already_linked');
            }
        }

        try {
            $id = $this->identities->link($profileId, $providerKey, $identity->issuer, $identity->subject, $identity->normalizedEmail());
        } catch (\PDOException) {
            // Somebody linked the same account a moment ago (unique index).
            return $this->linkOutcome('taken');
        }

        $this->auditLinked($profileId, $id, $providerKey);

        return $this->linkOutcome('linked');
    }

    private function auditLinked(int $profileId, int $linkId, string $providerKey): void
    {
        $this->audit?->record('auth.identity.linked', [
            'tenant_id' => 0,
            'actor_user_id' => $profileId,
            'target_type' => 'external_identity',
            'target_id' => $linkId,
            'metadata' => ['provider_key' => $providerKey, 'via' => 'settings'],
        ]);
    }

    /**
     * The signed-in person asking to sign in again before signing (WHIT-922),
     * and the page to come back to. Null when there is no session, the feature
     * is not wired, or the return path is not a plain path on this app.
     *
     * @return array{profile_id: int, tenant_id: int, route_id: int, return_to: string}|null
     */
    private function reauthTarget(): ?array
    {
        if ($this->sessions === null || $this->identities === null || $this->signingChallenges === null) {
            return null;
        }
        $claims = $this->sessions->validateAccessToken();
        $profileId = $claims['profile_id'] ?? null;
        // #2194: sessions carry `active_tenant_id`; `tenant_id` is the claim
        // retired at the identity cut-over, so reading it refused everyone.
        $tenantId = $claims['active_tenant_id'] ?? null;
        $returnTo = (string) ($this->query('return_to') ?? '');
        // The route the signer is signing on: the sign-in counts only there.
        $routeId = (string) ($this->query('route_id') ?? '');
        if (!is_int($profileId) || $profileId <= 0 || !is_int($tenantId) || $tenantId < 0
            || preg_match('/^[1-9]\d{0,18}$/', $routeId) !== 1
            || preg_match('#^/(?!/)[A-Za-z0-9/_\-.~%]{0,500}$#', $returnTo) !== 1
        ) {
            return null;
        }

        return ['profile_id' => $profileId, 'tenant_id' => $tenantId, 'route_id' => (int) $routeId, 'return_to' => $returnTo];
    }

    /**
     * The signed-in person asking to sign in again to confirm a gated approval (WHIT-1147): the
     * approval's purpose ("password-reset:12") and the page to come back to.
     *
     * @return array{profile_id: int, tenant_id: int, purpose: string, return_to: string}|null
     */
    private function reauthGateTarget(): ?array
    {
        if ($this->sessions === null || $this->identities === null || $this->signingChallenges === null) {
            return null;
        }
        $claims = $this->sessions->validateAccessToken();
        $profileId = $claims['profile_id'] ?? null;
        // #2194: sessions carry `active_tenant_id`; `tenant_id` is the claim
        // retired at the identity cut-over, so reading it refused everyone.
        $tenantId = $claims['active_tenant_id'] ?? null;
        $returnTo = (string) ($this->query('return_to') ?? '');
        $purpose = (string) ($this->query('purpose') ?? '');
        // The platform workspace (0) approves too: its break-glass resets are
        // gated approvals like any other.
        if (!is_int($profileId) || $profileId <= 0 || !is_int($tenantId) || $tenantId < 0
            || !\Whity\Core\Security\GatedApproval::isPurpose($purpose)
            || preg_match('#^/(?!/)[A-Za-z0-9/_\-.~%]{0,500}$#', $returnTo) !== 1
        ) {
            return null;
        }

        return ['profile_id' => $profileId, 'tenant_id' => $tenantId, 'purpose' => $purpose, 'return_to' => $returnTo];
    }

    /**
     * Finish a sign-in made to confirm a signature (WHIT-922). No session is
     * minted or changed: the provider's answer only records that this person
     * signed in again, now. It must be the same person, and the provider must
     * say the sign-in happened within the last few minutes.
     *
     * @param array<string, mixed> $flow
     */
    private function completeReauth(array $flow, int $providerId, int $tenantId, \Whity\Sdk\Auth\ExternalIdentity $identity): Response
    {
        $profileId = (int) $flow['reauth_profile_id'];
        $signingTenantId = is_int($flow['reauth_tenant_id'] ?? null) ? $flow['reauth_tenant_id'] : -1;
        $routeId = (int) ($flow['reauth_route_id'] ?? 0);
        $purpose = is_string($flow['reauth_purpose'] ?? null) ? $flow['reauth_purpose'] : null;
        $back = function (string $outcome, ?string $detail = null) use ($flow): Response {
            $this->logReauth($outcome, $flow, $detail);

            return $this->reauthBack($flow, $outcome);
        };

        if ($this->identities === null || $this->signingChallenges === null || $signingTenantId < 0 || ($routeId <= 0 && $purpose === null)) {
            return $back('sign_in_failed', 'not_wired');
        }

        // #2660: a workspace-scoped IdP (tenantId > 0) may only re-authenticate
        // actions for its own workspace, never another workspace or system tenant 0.
        if ($tenantId !== 0 && $tenantId !== $signingTenantId) {
            return $back('sign_in_mismatch', 'cross_tenant_provider');
        }
        if ($tenantId !== 0 && $purpose !== null && \Whity\Core\Security\GatedApproval::needsPlatformSignIn($purpose)) {
            return $back('sign_in_mismatch', 'workspace_provider');
        }

        $link = $tenantId === 0
            ? $this->identities->findGlobalByIssuerSubject($identity->issuer, $identity->subject)
            : $this->identities->findByProviderSubject($providerId, $identity->subject);
        if ($link === null || (int) $link['profile_id'] !== $profileId) {
            return $back('sign_in_mismatch', $link === null ? 'not_linked' : 'other_profile');
        }

        $authTime = $identity->claims['auth_time'] ?? null;
        $now = time();
        if (!is_int($authTime)
            || $authTime > $now + 60
            || $now - $authTime > \Whity\Core\Document\Signing\SigningChallengeRepository::FRESH_SIGN_IN_TTL
        ) {
            return $back('sign_in_not_fresh', is_int($authTime) ? 'auth_time_age=' . ($now - $authTime) : 'no_auth_time');
        }

        if ($purpose !== null) {
            // Kept where the approval's check looks for it, whichever workspace is open now.
            $this->signingChallenges->recordGateFreshSignIn(
                \Whity\Core\Security\IdentityCheck::FRESH_SIGN_IN_TENANT,
                $profileId,
                \Whity\Core\Security\IdentityCheck::key($purpose),
            );
        } else {
            $this->signingChallenges->recordFreshSignIn($signingTenantId, $profileId, $routeId);
        }

        return $back('signed_in');
    }

    /**
     * The workspace a `?join=<slug>` names, when it takes sign-ups and the
     * request's host does not name a different workspace. Null otherwise; the
     * caller answers every case the same way, so slugs can't be probed.
     */
    private function joinTenant(Request $request, string $slug): ?int
    {
        if ($this->signups === null || $this->tenantHosts === null
            || preg_match('/^[a-z0-9][a-z0-9-]{0,254}$/', $slug) !== 1
        ) {
            return null;
        }

        $tenantId = $this->tenantHosts->findIdBySlug($slug);
        if ($tenantId === null || $tenantId === 0) {
            return null;
        }

        $host = \Whity\Core\Http\RequestHost::fromRequest($request);
        $hostTenant = $this->hostResolver->resolveTenantIdByHost($host);
        if ($hostTenant !== null && $hostTenant !== $tenantId) {
            return null;
        }

        \Whity\Core\Tenant\TenantContext::assertOpen($tenantId);

        return $this->signups->isOpen($tenantId) ? $tenantId : null;
    }

    /** Back to the workspace's sign-up page with an outcome the page explains. */
    private function joinOutcome(string $slug, string $outcome, bool $canAddAddress = false): Response
    {
        $base = $this->frontendLink(\Whity\Core\Http\FrontendUrls::SIGNUP_CONFIRM);
        // SIGNUP_CONFIRM is /join/confirm by default; its parent is /join.
        $join = (string) preg_replace('#/confirm/?$#', '', $base);

        return new Response(302, '', ['Location' => rtrim($join, '/') . '/' . rawurlencode($slug) . '?sso=' . rawurlencode($outcome)
            . ($canAddAddress ? '&add=1' : '')]);
    }

    /**
     * Whether a person refused for their email domain can fix it by adding an
     * address to their Whity ID (WHIT-1549): only when the provider sends this
     * installation the person's other addresses. Claims, not configuration:
     * a provider that offers the scope but may not grant it changes nothing.
     */
    private function canAddAddress(string $result, \Whity\Sdk\Auth\ExternalIdentity $identity): bool
    {
        return $result === \Whity\Core\Signup\CustomerSignupService::CONFIRM_DOMAIN
            && $this->whityIdEmails !== null
            && \Whity\Core\Identity\WhityIdEmails::fromClaims($identity->claims, $identity->normalizedEmail()) !== null;
    }

    /**
     * GET /api/auth/sso/email-addresses (WHIT-1549): on to the page of the
     * operator's Whity ID where a person adds and removes their own addresses.
     * A redirect, so no public answer names the provider's address, and the
     * target comes only from the operator's own configuration.
     */
    public function emailAddresses(Request $request): Response
    {
        if (!$this->ssoEnabled()) {
            return $this->fail('sso_disabled');
        }
        foreach ($this->providers->listForTenant(0) as $row) {
            $issuer = rtrim((string) ($row['issuer'] ?? ''), '/');
            if (($row['enabled'] ?? false) !== true || !str_starts_with(strtolower($issuer), 'https://')) {
                continue;
            }
            try {
                $discovery = $this->engine->discover($this->discoveryUrl($row));
            } catch (\Throwable $e) {
                \Whity\Core\Log\ScrubbedErrorLog::failure('[sso] discovery failed for provider ' . (int) $row['id'], $e);
                continue;
            }
            if (in_array(\Whity\Core\Identity\WhityIdEmails::CLAIM, (array) ($discovery['scopes_supported'] ?? []), true)) {
                return new Response(302, '', ['Location' => $issuer . '/email/addresses']);
            }
        }

        return $this->fail('provider_unavailable');
    }

    private function frontendUrls(): \Whity\Core\Http\FrontendUrls
    {
        return $this->frontendUrls ?? new \Whity\Core\Http\FrontendUrls(['APP_URL' => $this->appUrl]);
    }

    private function frontendLink(string $link): string
    {
        // #2386: a sign-in lands on the instance's home page, not always /dashboard.
        $urls = $this->frontendUrls()->withHomePath(\Whity\Core\Navigation\HomeLinks::homePath($this->settings));

        return $urls->linkOrPath($link);
    }

    /**
     * Instance SSO kill-switch (WC-28fb2e19): federated sign-in is available only
     * when the operator has left it enabled globally. Read fresh per request.
     */
    private function ssoEnabled(): bool
    {
        $global = $this->settings->getGlobal();
        return ($global[\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED] ?? 'true') === 'true';
    }

    /**
     * Whether signed-in people may link the operator's provider: always with
     * single sign-on on, and by the operator's choice with it off (WHIT-2339),
     * for AI apps that sign in at that provider. The choice opens linking and
     * nothing else; every other use asks {@see ssoEnabled()}.
     */
    private function linkingAllowed(): bool
    {
        return $this->ssoEnabled()
            || ($this->settings->getGlobal()[\Whity\Core\Settings\SettingsRegistry::SSO_LINK_ONLY] ?? 'false') === 'true';
    }

    /**
     * @param array<string, string> $params
     */
    public function start(Request $request, array $params): Response
    {
        $this->returnTo = $this->askedPage();
        $this->linkProvider = null;
        try {
            return $this->startFlow($request, $params);
        } finally {
            $this->returnTo = null;
            $this->linkProvider = null;
        }
    }

    /**
     * The page to open after an ordinary sign-in (WHIT-2342), from the sign-in
     * page's `?next=`. An invitation, a join, a form, a link, signing in again
     * and a native app each have their own way back, so it is not read there.
     */
    private function askedPage(): ?string
    {
        foreach (['reauth', 'link', 'join', 'form', 'invite', 'mode'] as $other) {
            if (($this->query($other) ?? '') !== '') {
                return null;
            }
        }

        return \Whity\Core\Http\ReturnPath::clean($this->query('next'));
    }

    /**
     * @param array<string, string> $params
     */
    private function startFlow(Request $request, array $params): Response
    {
        // A reauth wins over `link` below, so it is no link request here.
        $asksToLink = $this->query('link') === '1' && !in_array($this->query('reauth'), ['sign', 'gate'], true);
        if (!$this->ssoEnabled() && !($asksToLink && $this->linkingAllowed())) {
            return $this->fail('sso_disabled');
        }
        $providerKey = $this->providerKey($params);
        if ($providerKey === null) {
            return $this->fail('unknown_provider');
        }

        // WHIT-917: "Continue with …" on a workspace's sign-up page. The
        // workspace is checked here and then travels ONLY inside the signed
        // flow cookie, so the callback can't be pointed at another one. Joining
        // uses the operator's global-trust providers: a workspace's own
        // tenant-trust provider only ever signs in its existing members.
        // WHIT-922: signing in again to confirm a signature. Who is asking, and
        // where they come back to, travel only inside the signed flow cookie.
        $reauth = null;
        if ($this->query('reauth') === 'sign') {
            $reauth = $this->reauthTarget();
            if ($reauth === null) {
                $this->logReauth('reauth_unavailable', null, $this->reauthRefusal(), 'sign');
                return $this->fail('reauth_unavailable');
            }
        } elseif ($this->query('reauth') === 'gate') {
            // Confirming a gated approval (WHIT-1147).
            $reauth = $this->reauthGateTarget();
            if ($reauth === null) {
                $this->logReauth('reauth_unavailable', null, $this->reauthRefusal(), 'gate');
                return $this->fail('reauth_unavailable');
            }
        }
        if ($reauth !== null) {
            $this->logReauth('started', [
                'reauth_profile_id' => $reauth['profile_id'],
                'reauth_purpose' => $reauth['purpose'] ?? null,
            ]);
        }

        // WHIT-1350: linking the operator's provider to the signed-in account
        // from Settings › Security. Who is asking travels only in the signed
        // flow cookie, and the same session is checked again at the callback.
        $linkProfileId = null;
        if ($reauth === null && $this->query('link') === '1') {
            $this->linkProvider = $providerKey;
            $linkProfileId = $this->linkTarget();
            if ($linkProfileId === null) {
                return $this->linkOutcome('sign_in_first');
            }
        }

        $joinSlug = $reauth === null && $linkProfileId === null ? strtolower(trim((string) ($this->query('join') ?? ''))) : '';
        $joinTenantId = null;
        if ($joinSlug !== '') {
            $joinTenantId = $this->joinTenant($request, $joinSlug);
            if ($joinTenantId === null) {
                return $this->joinOutcome($joinSlug, 'closed');
            }
        }

        // #2355: sign-in started from a form's public link. The form names its
        // workspace; both travel only inside the signed flow cookie.
        $form = null;
        $formSlug = $reauth === null && $linkProfileId === null && $joinTenantId === null
            ? strtolower(trim((string) ($this->query('form') ?? '')))
            : '';
        if ($formSlug !== '') {
            $form = $this->formTarget($request, $formSlug);
            if ($form === null) {
                return $this->formOutcome($formSlug, 'closed');
            }
        }

        // WHIT-1168: an invitation accepted by signing in. The token rides in
        // the signed flow cookie and is checked at the callback, where the
        // invited address must belong to the person who signed in.
        $inviteToken = $reauth === null && $linkProfileId === null && $joinTenantId === null && $form === null
            ? trim((string) ($this->query('invite') ?? ''))
            : '';
        if ($inviteToken !== '' && ($this->invitations === null || strlen($inviteToken) > 256)) {
            $inviteToken = '';
        }
        // The language the invitation was read in, for an account this makes.
        $inviteLanguage = $inviteToken !== '' ? (string) ($this->query('lang') ?? '') : '';

        // WHIT-1406: a native app (Whity Desktop) asks for its sign-in result
        // on its loopback listener instead of a browser session. Where to
        // return, and the PKCE challenge the exchange must answer, travel only
        // inside the signed flow cookie. A plain sign-in only: never with a
        // reauth, a link, a join, a form or an invitation.
        $native = null;
        if ($this->query('mode') === 'native') {
            if (!$this->takesApps() || $reauth !== null || $linkProfileId !== null
                || $joinTenantId !== null || $form !== null || $inviteToken !== ''
            ) {
                return $this->fail('native_unavailable');
            }
            $native = self::nativeTarget($this->query('port'), $this->query('code_challenge'), $this->query('state'));
            if ($native === null) {
                return $this->fail('native_invalid');
            }
        }

        // Joining (from a sign-up page or a form) uses the operator's
        // global-trust providers only.
        // Linking uses them too: only they speak for the person's own account.
        $tenantId = $joinTenantId !== null || $form !== null || $linkProfileId !== null ? 0 : $this->resolveTenantId($request);
        $config = $this->providers->findEnabledByProviderKey($tenantId, $providerKey);
        if ($config === null && $linkProfileId !== null) {
            return $this->linkOutcome('provider_unavailable');
        }
        if ($config === null) {
            // Not configured for this tenant → generic bounce (no enumeration).
            return $this->startRefused($joinTenantId, $joinSlug, $form, 'provider_unavailable');
        }

        // A refused or unreachable issuer can throw rather than return null;
        // either way the visitor is told the provider is unavailable, not a 500.
        try {
            $discovery = $this->engine->discover($this->discoveryUrl($config));
        } catch (\Throwable $e) {
            error_log('[sso] discovery failed for provider ' . (int) $config['id'] . ': ' . $e->getMessage());
            $discovery = null;
        }
        if ($discovery === null && $linkProfileId !== null) {
            return $this->linkOutcome('provider_unavailable');
        }
        if ($discovery === null) {
            return $this->startRefused($joinTenantId, $joinSlug, $form, 'provider_unavailable');
        }

        $provider = $this->providerFor($config, $tenantId === 0 ? $discovery : null);
        $state = $this->engine->randomToken();
        $nonce = $this->engine->randomToken();
        $pkce  = $this->engine->generatePkce();
        $redirectUri = $this->redirectUri($providerKey);

        // Flow state → a signed, short-lived cookie (HttpOnly/Lax/Secure). Binding
        // the state inside the signed cookie to the state echoed by the provider is
        // the CSRF/replay defense; the verifier never leaves the server unencrypted
        // to the provider (only the S256 challenge does).
        $flowToken = $this->jwtParser->create([
            'state'         => $state,
            'nonce'         => $nonce,
            'code_verifier' => $pkce['verifier'],
            'provider_id'   => (int) $config['id'],
            'tenant_id'     => $tenantId,
            'provider_key'  => $providerKey,
            'join_tenant_id' => $joinTenantId,
            'join_slug'     => $joinTenantId !== null ? $joinSlug : null,
            'invite_token'  => $inviteToken !== '' ? $inviteToken : null,
            'invite_language' => preg_match('/^[A-Za-z-]{2,10}$/', $inviteLanguage) === 1 ? $inviteLanguage : null,
            'form_tenant_id' => $form['tenant_id'] ?? null,
            'form_id'       => $form['form_id'] ?? null,
            'form_slug'     => $form['slug'] ?? null,
            'reauth_profile_id' => $reauth['profile_id'] ?? null,
            'reauth_tenant_id'  => $reauth['tenant_id'] ?? null,
            'reauth_return_to'  => $reauth['return_to'] ?? null,
            'reauth_route_id'   => $reauth['route_id'] ?? null,
            'reauth_purpose'    => $reauth['purpose'] ?? null,
            'link_profile_id'   => $linkProfileId,
            'native_port'       => $native['port'] ?? null,
            'native_challenge'  => $native['challenge'] ?? null,
            'native_state'      => $native['state'] ?? null,
            // WHIT-2342: kept only here, never in the provider's address.
            'return_to'         => $this->returnTo,
        ], self::FLOW_TTL, 'oidc_flow');
        CookieManager::setSsoFlowToken($flowToken, self::FLOW_TTL);

        $authorizeUrl = $this->engine->buildAuthorizationUrl(
            $provider,
            $discovery,
            (string) $config['client_id'],
            $redirectUri,
            $state,
            $nonce,
            $pkce['challenge'],
            // A fresh sign-in: the provider asks again even when it remembers
            // the person, and reports when they signed in.
            // Linking asks too, so the person picks the account they mean.
            $reauth !== null ? ['prompt' => 'login', 'max_age' => '0'] : ($linkProfileId !== null ? ['prompt' => 'login'] : (
                // WHIT-1546: trying again after a form or sign-up page refused
                // the account (its address is not on the workspace's list)
                // asks the provider which account to use. Without it the
                // provider signs the same account straight back in, and the
                // person sees the same refusal with no way to pick another.
                ($form !== null || $joinTenantId !== null) && $this->query('choose') === '1'
                    ? ['prompt' => 'select_account']
                    : []
            )),
        );

        return new Response(302, '', ['Location' => $authorizeUrl]);
    }

    /**
     * @param array<string, string> $params
     */
    public function callback(Request $request, array $params): Response
    {
        $this->reauthCallback = null;
        $this->nativeCallback = null;
        $this->linkCallback = false;
        $this->linkProvider = null;
        $this->returnTo = null;
        try {
            return $this->handleCallback($request, $params);
        } finally {
            $this->returnTo = null;
            $this->reauthCallback = null;
            $this->nativeCallback = null;
            $this->linkCallback = false;
            $this->linkProvider = null;
        }
    }

    /**
     * @param array<string, string> $params
     */
    private function handleCallback(Request $request, array $params): Response
    {
        if (!$this->linkingAllowed()) {
            return $this->fail('sso_disabled');
        }
        $providerKey = $this->providerKey($params);
        if ($providerKey === null) {
            return $this->fail('unknown_provider');
        }

        // The flow-state cookie is single-use — read then clear immediately.
        $flowCookie = CookieManager::getSsoFlowToken();
        CookieManager::clearSsoFlowToken();
        if ($flowCookie === null) {
            return $this->fail('expired');
        }

        $flow = $this->jwtParser->parse($flowCookie);
        if ($flow === null || ($flow['type'] ?? null) !== 'oidc_flow') {
            return $this->fail('expired');
        }
        // WHIT-2342: from the signed cookie, never from this request, and by the same rule again.
        $this->returnTo = \Whity\Core\Http\ReturnPath::clean(is_string($flow['return_to'] ?? null) ? $flow['return_to'] : null);
        // What the flow is for comes only from the signed cookie. With single
        // sign-on off, a link is the one thing that may finish (WHIT-2339).
        $links = is_int($flow['link_profile_id'] ?? null)
            && !is_int($flow['reauth_profile_id'] ?? null) && !is_int($flow['native_port'] ?? null);
        if (!$links && !$this->ssoEnabled()) {
            return $this->fail('sso_disabled');
        }
        $this->linkCallback = $links;
        $this->linkProvider = $links ? $providerKey : null;
        if (is_int($flow['reauth_profile_id'] ?? null)) {
            $this->reauthCallback = $flow;
        }
        if (is_int($flow['native_port'] ?? null) && is_string($flow['native_state'] ?? null)) {
            $this->nativeCallback = $flow;
        }

        // The provider may signal an error (user denied consent, etc.).
        $providerError = $this->query('error');
        if ($providerError !== null) {
            // The provider's error code (e.g. login_required) is logged for a reauth: it says
            // whether the provider refused the fresh sign-in itself.
            return $this->fail(
                $this->reauthCallback !== null && preg_match('/^[a-z_]{1,40}$/', $providerError) === 1
                    ? 'denied:' . $providerError
                    : 'denied'
            );
        }

        // CSRF/replay: the echoed state MUST equal the state minted into the cookie.
        $stateParam = $this->query('state');
        if (!is_string($flow['state'] ?? null) || !is_string($stateParam)
            || !hash_equals((string) $flow['state'], $stateParam)
        ) {
            return $this->fail('state_mismatch');
        }

        $code = $this->query('code');
        if ($code === null || $code === '') {
            return $this->fail('failed');
        }

        // Re-load the provider config by the id + tenant captured at /start (never
        // re-resolved from the callback host, so a different host can't swap config).
        $providerId = (int) ($flow['provider_id'] ?? 0);
        $tenantId   = (int) ($flow['tenant_id'] ?? -1);
        $config = $this->providers->findById($providerId, $tenantId);
        if (
            $config === null
            || (string) $config['provider_key'] !== $providerKey
            || !\Whity\Core\Db\DbBool::of($config['enabled'] ?? false)
        ) {
            return $this->fail('provider_unavailable');
        }

        $discovery = $this->engine->discover($this->discoveryUrl($config));
        if ($discovery === null) {
            return $this->fail('provider_unavailable');
        }

        $ciphertext = $this->providers->findClientSecretCiphertext($providerId, $tenantId);
        $clientSecret = null;
        if ($ciphertext !== null) {
            try {
                $clientSecret = $this->secrets->decrypt($ciphertext);
            } catch (\Throwable $e) {
                error_log('[sso] client-secret decrypt failed for provider ' . $providerId);
                return $this->fail('provider_unavailable');
            }
        }

        $tokens = $this->engine->exchangeCode(
            $discovery,
            (string) $config['client_id'],
            $clientSecret,
            $code,
            $this->redirectUri($providerKey),
            is_string($flow['code_verifier'] ?? null) ? (string) $flow['code_verifier'] : '',
        );
        $idToken = is_array($tokens) && isset($tokens['id_token']) && is_string($tokens['id_token'])
            ? $tokens['id_token'] : null;
        if ($idToken === null) {
            return $this->fail('failed');
        }

        $nonce = is_string($flow['nonce'] ?? null) ? (string) $flow['nonce'] : null;
        $identity = $this->engine->verifyIdToken(
            $idToken,
            $discovery,
            (string) $config['client_id'],
            (string) $config['issuer'],
            $nonce,
            $this->providerFor($config),
        );
        if ($identity === null) {
            return $this->fail('failed');
        }

        // WHIT-922: a sign-in made to confirm a signature. Read from the signed
        // flow cookie only; it never mints a session.
        if (isset($flow['reauth_profile_id']) && is_int($flow['reauth_profile_id'])) {
            return $this->completeReauth($flow, $providerId, $tenantId, $identity);
        }

        // WHIT-1350: linking to the signed-in account. Never mints a session.
        if (isset($flow['link_profile_id']) && is_int($flow['link_profile_id'])) {
            return $this->completeLink($flow['link_profile_id'], $providerKey, $tenantId, $identity);
        }

        // WHIT-917: a join started on a workspace's sign-up page. Read from the
        // signed flow cookie only, never from this request.
        $joinTenantId = isset($flow['join_tenant_id']) && is_int($flow['join_tenant_id']) ? $flow['join_tenant_id'] : null;
        $joinSlug = isset($flow['join_slug']) && is_string($flow['join_slug']) ? $flow['join_slug'] : '';
        if ($joinTenantId !== null) {
            if ($this->signups === null || $tenantId !== 0) {
                return $this->joinOutcome($joinSlug, 'closed');
            }
            // The provider's verified address is what the workspace's domain
            // list is checked against, and what stands in for the emailed link.
            if (!$identity->hasVerifiedEmail()) {
                return $this->joinOutcome($joinSlug, 'email_unverified');
            }
        }

        // #2355: a sign-in started from a form's public link. Read from the
        // signed flow cookie only, never from this request.
        $formFlow = null;
        if (isset($flow['form_tenant_id'], $flow['form_id'], $flow['form_slug'])
            && is_int($flow['form_tenant_id']) && is_int($flow['form_id']) && is_string($flow['form_slug'])
        ) {
            $formFlow = ['tenant_id' => $flow['form_tenant_id'], 'form_id' => $flow['form_id'], 'slug' => $flow['form_slug']];
            if ($tenantId !== 0) {
                return $this->formOutcome($formFlow['slug'], 'closed');
            }
        }

        // Resolve the verified identity to a local profile (WC-f3b17bd2), applying
        // the provider's TRUST TIER: a system-tenant (operator) provider is
        // global-trust; any other tenant's provider is tenant-trust and may only
        // reach its own active members. See FederatedIdentityLinker.
        $ctx = new FederatedProviderContext(
            $providerId,
            $providerKey,
            $tenantId,
        );
        $resolution = $this->linker->resolveForLogin($identity, $ctx);
        switch ($resolution['status']) {
            case 'refused_unverified':
                return $joinTenantId !== null ? $this->joinOutcome($joinSlug, 'email_unverified')
                    : ($formFlow !== null ? $this->formOutcome($formFlow['slug'], 'email_unverified') : $this->fail('email_unverified'));
            case 'refused_conflict':
                return $joinTenantId !== null ? $this->joinOutcome($joinSlug, 'link_conflict')
                    : ($formFlow !== null ? $this->formOutcome($formFlow['slug'], 'link_conflict') : $this->fail('link_conflict'));
            case 'refused_no_account':
                // Tenant-trust IdP with no reachable local account in this tenant.
                return $this->fail('no_account');
            case 'refused_suspended':
                // Asked again there, as for a linked one: a switched-off account is not told apart.
                $paused = $this->auth->pausedAccess((int) ($resolution['profile_id'] ?? 0), $request, $tenantId, 'sso');

                return $this->fail($paused !== null ? 'access_paused' : 'no_membership');
        }

        // Non-refused statuses (existing/linked/provisioned) always carry a profile_id.
        $profileId = $resolution['profile_id'] ?? null;
        if ($profileId === null) {
            return $joinTenantId !== null ? $this->joinOutcome($joinSlug, 'failed')
                : ($formFlow !== null ? $this->formOutcome($formFlow['slug'], 'failed') : $this->fail('failed'));
        }

        // WHIT-1181: only a global-trust (operator) provider speaks for the
        // person's own account; a workspace's own provider never writes to a
        // detail every other workspace sees. A failure here never blocks sign-in.
        if ($this->phones !== null && $ctx->isGlobalTrust()) {
            try {
                $this->phones->fillFromSignIn($profileId, $identity->claims);
            } catch (\Throwable $e) {
                error_log('[SsoAuthHandler] phone from sign-in: ' . $e->getMessage());
            }
        }

        // WHIT-1547: the other proved addresses the operator's Whity ID sends.
        // After the linker decided WHO this is (they never take part in that),
        // and before joining, which may match one of them. A failure here
        // never blocks sign-in.
        if ($this->whityIdEmails !== null && $ctx->isGlobalTrust()) {
            $others = \Whity\Core\Identity\WhityIdEmails::fromClaims($identity->claims, $identity->normalizedEmail());
            if ($others !== null) {
                try {
                    $link = $this->identities?->findGlobalByIssuerSubject($identity->issuer, $identity->subject);
                    $this->whityIdEmails->sync($profileId, $others, $identity->normalizedEmail(), $link === null ? null : (int) $link['id']);
                } catch (\Throwable $e) {
                    \Whity\Core\Log\ScrubbedErrorLog::failure('[SsoAuthHandler] whity_emails', $e);
                }
            }
        }

        if ($joinTenantId !== null) {
            return $this->completeJoin($request, $joinTenantId, $joinSlug, $profileId, $identity, $ctx, $providerKey);
        }
        if ($formFlow !== null) {
            return $this->completeForm($request, $formFlow, $profileId, $identity, $ctx, $providerKey);
        }

        // WHIT-1168: accept the invitation this sign-in was started from, then
        // sign straight into the workspace that sent it.
        $inviteTenantId = null;
        if (is_string($flow['invite_token'] ?? null) && $flow['invite_token'] !== '' && $ctx->isGlobalTrust()) {
            $inviteTenantId = $this->acceptInvitation((string) $flow['invite_token'], $profileId);
            if ($inviteTenantId === null) {
                return $this->fail('invite_invalid');
            }
            if ($inviteTenantId === -1) {
                return $this->fail('invite_other_email');
            }
            if ($resolution['status'] === 'provisioned' && is_string($flow['invite_language'] ?? null)) {
                $this->invitations?->startLanguage($profileId, $flow['invite_language']);
            }
        }
        // last_login_at is stamped inside the linker on the resolved link.
        //
        // NOTE: domain-claim JIT membership (auto-join a tenant whose verified
        // email domain a person's address matches) IS handled inside the linker's
        // tenant-trust path — but ONLY when the tenant's `tenant_email_domains`
        // claim is DNS-ownership-VERIFIED (WC-628738f5) and has auto_provision on.
        // A self-asserted, unverified claim never onboards (the cross-tenant
        // harvesting guard). Tenant-trust also onboarding via explicit invites,
        // JIT-accepted in FederatedIdentityLinker. The JIT-assigned role is
        // validated to belong to the tenant (or be global) before it is granted.

        $email = $this->loginEmailFor($profileId, $identity->normalizedEmail());

        if ($this->hooks !== null) {
            try {
                $this->hooks->dispatch(self::SIGNED_IN_EVENT, [
                    'profile_id'            => $profileId,
                    'email'                 => $email,
                    'provider_key'          => $providerKey,
                    'issuer'                => $identity->issuer,
                    'subject'               => $identity->subject,
                    'global_trust'          => $ctx->isGlobalTrust(),
                    'provider_tenant_id'    => $tenantId,
                    // WHIT-994: a sign-in never creates a workspace any more;
                    // the "Create your workspace" step does, afterwards.
                    'provisioned_tenant_id' => null,
                ]);
            } catch (\Throwable $e) {
                error_log('[sso] ' . self::SIGNED_IN_EVENT . ' listener failed for profile ' . $profileId . ': ' . $e->getMessage());
            }
        }

        // WHIT-1406: a native app gets a one-time code on its loopback
        // listener, once the person said so, and exchanges it for a token-mode
        // session itself. The browser that signed in holds no session.
        if ($this->nativeCallback !== null) {
            return $this->nativeReturn($flow, $profileId, $email, $providerId, $tenantId, $ctx);
        }

        // Mint the session (sets cookies as a side effect). Global-trust logs the
        // person into their own memberships (per-person identity, ADR 0005);
        // tenant-trust CONFINES the session to the configuring tenant so a
        // bring-your-own IdP cannot mint a session into another of the person's
        // tenants. Translate the JSON result into a browser redirect.
        $result = $this->auth->completeFederatedLogin(
            $profileId,
            $email,
            $request,
            $inviteTenantId ?? ($ctx->isGlobalTrust() ? null : $tenantId),
            !$ctx->isGlobalTrust(),
        );
        return $this->redirectForLoginResult($result, $profileId, $email, $ctx);
    }

    /**
     * Accept an invitation for the person who just signed in (WHIT-1168). The
     * invited address must already be one of theirs: the provider verified the
     * address they signed in with, and an invitation sent to an address they
     * don't hold is not theirs to take.
     *
     * @return int|null the workspace joined; -1 when the invitation went to
     *         another address; null when it can't be used.
     */
    private function acceptInvitation(string $token, int $profileId): ?int
    {
        if ($this->invitations === null) {
            return null;
        }

        try {
            $preview = $this->invitations->preview($token);
            if ($preview === null) {
                return null;
            }
            // #2245: only a CONFIRMED address is theirs. An unconfirmed row is a
            // claim anyone signed in can make on any address.
            $owner = $this->emails->findByEmail(strtolower(trim($preview['email'])));
            if ($owner === null
                || ($owner['verified'] ?? false) !== true
                || (int) ($owner['profile_id'] ?? 0) !== $profileId
            ) {
                return -1;
            }

            $accepted = $this->invitations->accept($token, null);
        } catch (\Throwable $e) {
            error_log('[sso] accepting an invitation failed for profile ' . $profileId . ': ' . $e->getMessage());

            return null;
        }

        return in_array($accepted['result'], [
            \Whity\Core\Identity\InvitationService::ACCEPT_JOINED,
            \Whity\Core\Identity\InvitationService::ACCEPT_ALREADY_MEMBER,
        ], true) && is_int($accepted['tenant_id']) ? $accepted['tenant_id'] : null;
    }

    /**
     * Finish a join started on a workspace's sign-up page (WHIT-917): apply the
     * workspace's sign-up rules to the person the provider just verified, then
     * either sign them into that workspace or send them back to its sign-up
     * page to say what happened. Never creates a workspace: the self-service
     * workspace step of an ordinary sign-in does not run here.
     */
    private function completeJoin(
        Request $request,
        int $joinTenantId,
        string $joinSlug,
        int $profileId,
        \Whity\Sdk\Auth\ExternalIdentity $identity,
        FederatedProviderContext $ctx,
        string $providerKey,
    ): Response {
        if ($this->signups === null) {
            return $this->joinOutcome($joinSlug, 'closed');
        }

        try {
            $joined = $this->signups->joinVerified(
                $joinTenantId,
                $profileId,
                (string) $identity->normalizedEmail(),
                (string) ($identity->displayName ?? ''),
            );
        } catch (\Throwable $e) {
            error_log('[sso] join failed for profile ' . $profileId . ': ' . $e->getMessage());

            return $this->joinOutcome($joinSlug, 'failed');
        }

        $result = $joined['result'];
        if ($result !== \Whity\Core\Signup\CustomerSignupService::CONFIRM_JOINED
            && $result !== \Whity\Core\Signup\CustomerSignupService::CONFIRM_ALREADY_MEMBER
        ) {
            return $this->joinOutcome($joinSlug, match ($result) {
                \Whity\Core\Signup\CustomerSignupService::CONFIRM_PENDING => 'pending',
                \Whity\Core\Signup\CustomerSignupService::CONFIRM_DOMAIN => 'domain',
                \Whity\Core\Signup\CustomerSignupService::CONFIRM_REFUSED => 'refused',
                default => 'closed',
            }, $this->canAddAddress($result, $identity));
        }

        $email = $this->loginEmailFor($profileId, $identity->normalizedEmail());

        if ($this->hooks !== null) {
            try {
                $this->hooks->dispatch(self::SIGNED_IN_EVENT, [
                    'profile_id'            => $profileId,
                    'email'                 => $email,
                    'provider_key'          => $providerKey,
                    'issuer'                => $identity->issuer,
                    'subject'               => $identity->subject,
                    'global_trust'          => $ctx->isGlobalTrust(),
                    'provider_tenant_id'    => $ctx->tenantId,
                    'provisioned_tenant_id' => null,
                ]);
            } catch (\Throwable $e) {
                error_log('[sso] ' . self::SIGNED_IN_EVENT . ' listener failed for profile ' . $profileId . ': ' . $e->getMessage());
            }
        }

        // Straight into the workspace they joined.
        $session = $this->auth->completeFederatedLogin($profileId, $email, $request, $joinTenantId, !$ctx->isGlobalTrust());

        return $session->getStatusCode() === 200
            ? new Response(302, '', ['Location' => $this->frontendLink(\Whity\Core\Http\FrontendUrls::SSO_SUCCESS)])
            : $this->codeAppFirst($session, !$ctx->isGlobalTrust()) ?? $this->joinOutcome($joinSlug, 'failed');
    }

    /**
     * Finish a sign-in started from a form's public link (#2355). Somebody
     * already in the form's workspace is signed into it; anybody else joins it
     * under its own sign-up rules (open mode, allowed domains, role), exactly
     * as on its sign-up page. Either way they land on the form. When the
     * workspace can't take them they go back to the form's public page, which
     * says why: a workspace of their own is never offered from here.
     *
     * @param array{tenant_id: int, form_id: int, slug: string} $form
     */
    private function completeForm(
        Request $request,
        array $form,
        int $profileId,
        \Whity\Sdk\Auth\ExternalIdentity $identity,
        FederatedProviderContext $ctx,
        string $providerKey,
    ): Response {
        $email = $this->loginEmailFor($profileId, $identity->normalizedEmail());

        // Already a member: straight into that workspace.
        $session = $this->auth->completeFederatedLogin($profileId, $email, $request, $form['tenant_id'], false);
        $setUp = $this->codeAppFirst($session, false);
        if ($setUp !== null) {
            return $setUp;
        }
        if ($session->getStatusCode() !== 200) {
            if ($this->signups === null || !$this->signups->isOpen($form['tenant_id'])) {
                return $this->formOutcome($form['slug'], 'closed');
            }
            // The provider's verified address is what the domain list is
            // checked against, as on the sign-up page.
            if (!$identity->hasVerifiedEmail()) {
                return $this->formOutcome($form['slug'], 'email_unverified');
            }

            try {
                $joined = $this->signups->joinVerified(
                    $form['tenant_id'],
                    $profileId,
                    (string) $identity->normalizedEmail(),
                    (string) ($identity->displayName ?? ''),
                );
            } catch (\Throwable $e) {
                error_log('[sso] form join failed for profile ' . $profileId . ': ' . $e->getMessage());

                return $this->formOutcome($form['slug'], 'failed');
            }

            $result = $joined['result'];
            if ($result !== \Whity\Core\Signup\CustomerSignupService::CONFIRM_JOINED
                && $result !== \Whity\Core\Signup\CustomerSignupService::CONFIRM_ALREADY_MEMBER
            ) {
                return $this->formOutcome($form['slug'], match ($result) {
                    \Whity\Core\Signup\CustomerSignupService::CONFIRM_PENDING => 'pending',
                    \Whity\Core\Signup\CustomerSignupService::CONFIRM_DOMAIN => 'domain',
                    \Whity\Core\Signup\CustomerSignupService::CONFIRM_REFUSED => 'refused',
                    default => 'closed',
                }, $this->canAddAddress($result, $identity));
            }

            $session = $this->auth->completeFederatedLogin($profileId, $email, $request, $form['tenant_id'], false);
            if ($session->getStatusCode() !== 200) {
                return $this->codeAppFirst($session, false) ?? $this->formOutcome($form['slug'], 'failed');
            }
        }

        if ($this->hooks !== null) {
            try {
                $this->hooks->dispatch(self::SIGNED_IN_EVENT, [
                    'profile_id'            => $profileId,
                    'email'                 => $email,
                    'provider_key'          => $providerKey,
                    'issuer'                => $identity->issuer,
                    'subject'               => $identity->subject,
                    'global_trust'          => $ctx->isGlobalTrust(),
                    'provider_tenant_id'    => $ctx->tenantId,
                    'provisioned_tenant_id' => null,
                ]);
            } catch (\Throwable $e) {
                error_log('[sso] ' . self::SIGNED_IN_EVENT . ' listener failed for profile ' . $profileId . ': ' . $e->getMessage());
            }
        }

        return new Response(302, '', ['Location' => $this->formPage($form['form_id'])]);
    }

    /**
     * The form a `?form=<public slug>` names, when its public link is live,
     * asks people to sign in, and the request's host does not name a
     * different workspace. Null otherwise: every refusal looks the same.
     *
     * @return array{tenant_id: int, form_id: int, slug: string}|null
     */
    private function formTarget(Request $request, string $slug): ?array
    {
        $slug = \Whity\Core\Form\PublicFormLink::address($slug);
        if ($this->forms === null || $slug === null) {
            return null;
        }

        $form = $this->forms->findByPublicSlug($slug);
        if ($form === null
            || !\Whity\Core\Form\PublicFormLink::servesPublicly($form)
            || ($form['public_requires_sign_in'] ?? false) !== true
        ) {
            return null;
        }
        $tenantId = (int) ($form['tenant_id'] ?? 0);
        $formId = (int) ($form['id'] ?? 0);
        if ($tenantId <= 0 || $formId <= 0) {
            return null;
        }

        $hostTenant = $this->hostResolver->resolveTenantIdByHost(\Whity\Core\Http\RequestHost::fromRequest($request));
        if ($hostTenant !== null && $hostTenant !== $tenantId) {
            return null;
        }

        return ['tenant_id' => $tenantId, 'form_id' => $formId, 'slug' => $slug];
    }

    /** Back to the form's public page with an outcome the page explains. */
    private function formOutcome(string $slug, string $outcome, bool $canAddAddress = false): Response
    {
        $slug = \Whity\Core\Form\PublicFormLink::address($slug);
        if ($slug === null) {
            return $this->fail('failed');
        }

        return new Response(302, '', ['Location' => rtrim($this->frontendLink(\Whity\Core\Http\FrontendUrls::PUBLIC_FORM), '/')
            . '/' . $slug . '?sso=' . rawurlencode($outcome) . ($canAddAddress ? '&add=1' : '')]);
    }

    /** The signed-in page where a form that asks for sign-in is filled in (WHIT-920). */
    private function formPage(int $formId): string
    {
        $urls = $this->frontendUrls ?? new \Whity\Core\Http\FrontendUrls(['APP_URL' => $this->appUrl]);

        return rtrim($urls->base(), '/') . '/forms/' . $formId;
    }

    /**
     * A refused `/start`, answered where the visitor started: a workspace's
     * sign-up page, a form's public page, or the sign-in page.
     *
     * @param array{tenant_id: int, form_id: int, slug: string}|null $form
     */
    private function startRefused(?int $joinTenantId, string $joinSlug, ?array $form, string $reason): Response
    {
        if ($joinTenantId !== null) {
            return $this->joinOutcome($joinSlug, $reason);
        }
        if ($form !== null) {
            return $this->formOutcome($form['slug'], $reason);
        }

        return $this->fail($reason);
    }

    private ?\Whity\Core\Signup\SignInSignUpHint $signUpHint = null;

    private ?\Whity\Core\Plugin\PublicForm\BotCheck $emailCodeBot = null;

    /** WHIT-1617: the bot check the sign-in page shows before asking for an emailed code. */
    public function useEmailCodeBotCheck(\Whity\Core\Plugin\PublicForm\BotCheck $bot): void
    {
        $this->emailCodeBot = $bot;
    }

    /** What the sign-in page offers a newcomer; without it the page keeps "Create a workspace". */
    public function useSignUpHint(\Whity\Core\Signup\SignInSignUpHint $hint): void
    {
        $this->signUpHint = $hint;
    }

    /**
     * PUBLIC: the ENABLED SSO providers for the current tenant, for the login
     * screen to render "Sign in with …" buttons. Resolves the tenant by host (as
     * /start does) and returns only display-safe fields — provider_key,
     * display_name, and the provider's own brand (WHIT-1595): display_names
     * ({language: name}) and icon_url — NEVER client_id/secret/issuer. Returns an empty list when SSO
     * is globally disabled, so the login UI shows no buttons. With `?link=1` it
     * lists what the signed-in person may link instead (see linkProviders()).
     */
    public function providers(Request $request): Response
    {
        // WHIT-1168: whether the page may still offer email and password.
        $passwordSignIn = \Whity\Core\Identity\PasswordSignIn::allowed($this->settings);
        // What "New here?" may point to: workspace sign-up only when it is
        // open, or the one workspace's join link.
        $signUp = $this->signUpHint?->forSignInPage(
            $this->hostResolver->resolveTenantIdByHost(\Whity\Core\Http\RequestHost::fromRequest($request))
        ) ?? ['workspace' => true, 'join_slug' => null, 'domains' => [], 'email_code' => false];
        $rest = [
            'password_sign_in' => $passwordSignIn,
            'sign_up' => $signUp,
            'email_code' => \Whity\Auth\EmailSignInCodes::allowed($this->settings),
            'bot_check' => $this->emailCodeBot !== null && $this->emailCodeBot->isRequired() && $this->emailCodeBot->isReady()
                ? ['provider' => $this->emailCodeBot->provider(), 'site_key' => $this->emailCodeBot->siteKey()]
                : null,
            // WHIT-2175: where an app opens the browser to sign its person in with
            // this server's own pages; null where apps may not.
            'app_sign_in' => $this->takesApps() ? ['start' => AppStartHandler::START] : null,
        ];
        if ($this->query('link') === '1') {
            // WHIT-2339: what is linked here is for AI apps and signs nobody in.
            $rest['link_only'] = !$this->ssoEnabled() && $this->linkingAllowed();
        } else {
            $rest['sign_in_note'] = \Whity\Core\Identity\SignInServices::note($this->settings);
            $rest['sign_in_link'] = \Whity\Core\Identity\SignInServices::link($this->settings);
        }

        return Response::json(['data' => array_map(
            static fn (array $provider): array => ['display_names' => (object) $provider['display_names']] + $provider,
            $this->query('link') === '1' ? $this->linkProviders($request) : $this->signInProviders($request)
        )] + $rest);
    }

    /**
     * What Settings › Security offers to link (`?link=1`): the operator's
     * providers, whichever workspace owns the address, because `/start?link=1`
     * uses only those. Nothing for somebody that flow would refuse, nor on a
     * workspace's address other than the server's own: the provider sends the
     * browser back to the server's address, where neither the signed flow
     * cookie nor the session of this one exists, so linking could not finish.
     *
     * @return list<array{provider_key: string, display_name: string, display_names: array<string, string>, icon_url: ?string, creates_workspace: bool}>
     */
    private function linkProviders(Request $request): array
    {
        if (!$this->linkingAllowed() || $this->linkTarget() === null) {
            return [];
        }
        $host = strtolower((string) preg_replace('/:\d+$/', '', \Whity\Core\Http\RequestHost::fromRequest($request)));
        if ($this->resolveTenantId($request) !== 0 && $host !== strtolower((string) parse_url($this->appUrl, PHP_URL_HOST))) {
            return [];
        }

        return $this->enabledProviders(0);
    }

    /** Whether a person may be signed in to an app on their device (WHIT-1406, WHIT-2175). */
    private function takesApps(): bool
    {
        return $this->nativeCodes !== null && $this->appSignIn !== null && AppStartHandler::allowed($this->settings);
    }

    /**
     * The providers somebody may sign in with at this address, as a page shows
     * them; none while federated sign-in is off.
     *
     * @return list<array{provider_key: string, display_name: string, display_names: array<string, string>, icon_url: ?string, creates_workspace: bool}>
     */
    public function signInProviders(Request $request): array
    {
        if (!$this->ssoEnabled()) {
            return [];
        }

        return $this->enabledProviders($this->resolveTenantId($request));
    }

    /** @return list<array{provider_key: string, display_name: string, display_names: array<string, string>, icon_url: ?string, creates_workspace: bool}> */
    private function enabledProviders(int $tenantId): array
    {
        $out = [];
        // WHIT-2344: only the server's own providers, and only where the operator lets people
        // who belong nowhere make a workspace; see FederatedWorkspaceProvisioner.
        $createsWorkspace = $tenantId === 0 && ($this->workspaces?->enabled() ?? false);
        foreach (\Whity\Core\Identity\SignInServices::inOrder($this->providers->listForTenant($tenantId), $this->settings) as $row) {
            if (($row['enabled'] ?? false) === true) {
                $out[] = [
                    'provider_key' => (string) $row['provider_key'],
                    // The name older clients read; the newer ones prefer
                    // display_names in the reader's language (WHIT-1595).
                    'display_name' => (string) $row['display_name'],
                    'display_names' => array_filter((array) ($row['display_names'] ?? []), is_string(...)),
                    'icon_url' => is_string($row['icon_url'] ?? null) ? $row['icon_url'] : null,
                    'creates_workspace' => $createsWorkspace,
                ];
            }
        }

        return $out;
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /**
     * @param array<string, string> $params
     */
    private function providerKey(array $params): ?string
    {
        $key = strtolower(trim($params['provider'] ?? ''));
        return preg_match('/^[a-z][a-z0-9_]{1,63}$/', $key) === 1 ? $key : null;
    }

    /**
     * Resolve the tenant whose IdP config drives this /start, from the request
     * host. An unresolved host falls back to the system tenant (0) — this is
     * BY DESIGN under tiered trust: tenant 0 is the operator's GLOBAL-TRUST tier,
     * reached via the default/apex host (e.g. "Sign in with Google" configured by
     * the deployment operator). If tenant 0 has no such provider, the lookup still
     * fails closed (findEnabledByProviderKey(0, …) → null → `provider_unavailable`),
     * so the fall-through can only ever reach the operator's own configuration,
     * never another tenant's.
     */
    private function resolveTenantId(Request $request): int
    {
        $host = \Whity\Core\Http\RequestHost::fromRequest($request);
        return $this->hostResolver->resolveTenantIdByHost($host) ?? 0;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function discoveryUrl(array $config): string
    {
        $discovery = isset($config['discovery_url']) ? (string) $config['discovery_url'] : '';
        if ($discovery !== '') {
            return $discovery;
        }
        return rtrim((string) $config['issuer'], '/') . '/.well-known/openid-configuration';
    }

    /**
     * @param array<string, mixed> $config
     * @param array<string, mixed>|null $discovery the operator's provider's discovery document,
     *        only for a global-trust (system tenant) provider
     */
    private function providerFor(array $config, ?array $discovery = null): StandardOidcProvider
    {
        $scopes = array_values(array_filter(explode(' ', (string) $config['scopes']), static fn(string $s): bool => $s !== ''));
        if ($scopes === []) {
            $scopes = ['openid', 'email', 'profile'];
        }
        // WHIT-1547: the operator's provider is asked for the person's other
        // proved addresses when it offers them (Whity ID's `whity_emails`), so
        // nobody has to edit the provider's scopes for joining by domain to work.
        if ($this->whityIdEmails !== null && $discovery !== null
            && in_array(\Whity\Core\Identity\WhityIdEmails::CLAIM, (array) ($discovery['scopes_supported'] ?? []), true)
            && !in_array(\Whity\Core\Identity\WhityIdEmails::CLAIM, $scopes, true)
        ) {
            $scopes[] = \Whity\Core\Identity\WhityIdEmails::CLAIM;
        }
        return new StandardOidcProvider(
            (string) $config['provider_key'],
            (string) $config['display_name'],
            $scopes,
        );
    }

    private function redirectUri(string $providerKey): string
    {
        return rtrim($this->appUrl, '/') . '/api/v1/auth/sso/' . $providerKey . '/callback';
    }

    /**
     * Read an OIDC callback query parameter. The framework does not model query
     * strings on {@see Request} (routing uses the path only), so the provider's
     * ?code/?state/?error come from $_GET, which FrankenPHP populates per request.
     */
    private function query(string $name): ?string
    {
        $value = $_GET[$name] ?? null;
        return is_string($value) ? $value : null;
    }

    /**
     * The email to stamp on the session: prefer the profile's primary address,
     * fall back to the IdP-asserted one.
     */
    private function loginEmailFor(int $profileId, ?string $identityEmail): string
    {
        $primary = $this->emails->findPrimaryForProfile($profileId);
        if ($primary !== null && isset($primary['email'])) {
            return (string) $primary['email'];
        }
        return $identityEmail ?? '';
    }

    /**
     * Translate completeFederatedLogin's JSON result into a browser 302. Session
     * cookies were already emitted as a side effect of the login; here we only
     * choose the destination.
     */
    private function redirectForLoginResult(Response $result, int $profileId, string $email, FederatedProviderContext $ctx): Response
    {
        $body = json_decode($result->getBody(), true);
        $data = is_array($body) ? $body : [];

        if ($result->getStatusCode() === 200 && isset($data['user'])) {
            return new Response(302, '', ['Location' => $this->returnTo !== null
                ? $this->frontendUrls()->base() . $this->returnTo
                : $this->frontendLink(\Whity\Core\Http\FrontendUrls::SSO_SUCCESS)]);
        }
        if ($result->getStatusCode() === 200 && ($data['requires_tenant_selection'] ?? false) === true) {
            // The tenant-selection cookie is set; the login UI completes the choice.
            return $this->toSignInPage('sso=select');
        }
        $setUp = $this->codeAppFirst($result, !$ctx->isGlobalTrust());
        if ($setUp !== null) {
            return $setUp;
        }
        if ($result->getStatusCode() === 403 && $ctx->isGlobalTrust()) {
            return $this->noWorkspace($profileId, $email, $ctx);
        }
        // No active membership, or anything unexpected.
        return $this->fail(($data['details']['reason'] ?? null) === 'access_paused' ? 'access_paused' : 'no_membership');
    }

    /**
     * The workspace requires a code app and this person has none yet: the login page
     * opens the set-up a password sign-in gets (WHIT-2136). Null for any other answer.
     *
     * A sign-in from the workspace's own provider may not touch the person's account
     * ({@see \Whity\Auth\TenantConfinement}), and no app is set up while password sign-in
     * is off: then the page says so, instead of opening a set-up that is refused.
     */
    private function codeAppFirst(Response $result, bool $confined): ?Response
    {
        $data = $result->getStatusCode() === 202 ? json_decode($result->getBody(), true) : null;
        $token = is_array($data) && ($data['requires_2fa_enrollment'] ?? false) === true ? ($data['enrollment_token'] ?? null) : null;
        if (!is_string($token) || $token === '') {
            return null;
        }
        if ($confined || !\Whity\Core\Identity\PasswordSignIn::allowed($this->settings)) {
            return $this->fail('needs_code_app');
        }
        CookieManager::setTwoFactorEnrollmentToken($token);

        return $this->toSignInPage('sso=enroll');
    }

    /** The sign-in page, still knowing the page the person asked for (WHIT-2342). */
    private function toSignInPage(string $marker): Response
    {
        $next = $this->returnTo === null ? '' : '&next=' . rawurlencode($this->returnTo);

        return new Response(302, '', ['Location' => $this->frontendLink(\Whity\Core\Http\FrontendUrls::SSO_LOGIN) . '?' . $marker . $next]);
    }

    /**
     * Somebody the operator's own provider signed in who has no active
     * membership (WHIT-994). Rather than a `no_membership` error code, they
     * land on a page that either invites them to create a workspace, tells
     * them a place is waiting for them, or says plainly that they need an
     * invitation, naming the address they signed in with.
     *
     * What they hold there is NOT a session: a short-lived signed cookie
     * naming the profile, the address and the provider, good only for
     * GET/POST /api/auth/sso/workspace, which re-checks every gate.
     *
     * A deactivated account, a tenant's own provider, or a composition with
     * no provisioner keeps the old generic bounce: nothing is offered.
     */
    private function noWorkspace(int $profileId, string $email, FederatedProviderContext $ctx): Response
    {
        if ($this->workspaces === null
            || $this->workspaces->stateFor($profileId, $ctx) === \Whity\Core\Tenant\FederatedWorkspaceProvisioner::STATE_REFUSED
        ) {
            return $this->fail('no_membership');
        }

        $token = $this->jwtParser->create([
            'profile_id'  => $profileId,
            'email'       => $email,
            'provider_id' => $ctx->providerId,
        ], SsoWorkspaceSetupHandler::TOKEN_TTL, SsoWorkspaceSetupHandler::TOKEN_TYPE);
        CookieManager::setWorkspaceSetupToken($token, SsoWorkspaceSetupHandler::TOKEN_TTL);

        return new Response(302, '', ['Location' => $this->frontendLink(\Whity\Core\Http\FrontendUrls::SSO_NO_WORKSPACE)]);
    }

    /**
     * Bounce to the login page with a generic, non-enumerating SSO marker.
     *
     * A callback for signing in AGAIN (to sign, or to confirm a gated approval) goes back to the
     * page it came from with `sign_in_failed` instead: that person is already signed in, and the
     * login page left them signing in afresh with nothing recorded (WHIT-1371).
     */
    private function fail(string $reason): Response
    {
        $native = $this->nativeCallback;
        if ($native !== null) {
            // The app is waiting on 127.0.0.1; a bounce to the login page would
            // leave it waiting. The reason is the same non-enumerating code.
            return self::loopbackRedirect((int) $native['native_port'], (string) $native['native_state'], ['error' => $reason]);
        }

        $reauth = $this->reauthCallback;
        if ($reauth !== null) {
            $this->logReauth('sign_in_failed', $reauth, $reason);

            return $this->reauthBack($reauth, 'sign_in_failed');
        }

        // They are signed in already: the sign-in page has nothing to tell them.
        if ($this->linkCallback) {
            return $this->linkOutcome($reason === 'provider_unavailable' ? $reason : 'failed');
        }

        return $this->toSignInPage('sso_error=' . $reason);
    }

    /**
     * What the reauth callback in progress came from, read from the signed flow cookie; null for
     * any other callback. Reset per request: workers keep this object between requests.
     *
     * @var array<string, mixed>|null
     */
    private ?array $reauthCallback = null;

    /**
     * The native flow in progress, read from the signed flow cookie; null for
     * any other callback. Reset per request: workers keep this object.
     *
     * @var array<string, mixed>|null
     */
    private ?array $nativeCallback = null;

    /** The page to open after the sign-in in progress, already checked. Reset per request like the two above. */
    private ?string $returnTo = null;

    /** The callback in progress finishes a link from settings. Reset per request like the two above. */
    private bool $linkCallback = false;

    /**
     * How long a native app's one-time code lives (WHIT-1406). The app is
     * already listening when the browser is redirected to it.
     */
    public const NATIVE_CODE_TTL = \Whity\Auth\NativeSignInCodes::TTL_SECONDS;

    /**
     * The native return a `/start?mode=native` asks for, or null when any part
     * is not what the app would send: a loopback port a person's app can
     * listen on (1024-65535), a PKCE S256 challenge, a state of the app's own.
     *
     * @return array{port: int, challenge: string, state: string}|null
     */
    public static function nativeTarget(?string $port, ?string $challenge, ?string $state): ?array
    {
        if ($port === null || preg_match('/^[1-9][0-9]{3,4}$/', $port) !== 1) {
            return null;
        }
        $portNumber = (int) $port;
        if ($portNumber < 1024 || $portNumber > 65535) {
            return null;
        }
        if ($challenge === null || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) !== 1) {
            return null;
        }
        if ($state === null || preg_match('/^[A-Za-z0-9_-]{8,128}$/', $state) !== 1) {
            return null;
        }

        return ['port' => $portNumber, 'challenge' => $challenge, 'state' => $state];
    }

    /**
     * Only ever to the loopback address and the port the app named at
     * `/start`, with the app's own state echoed, so a redirect can't be
     * pointed anywhere else by anything that happened in between.
     *
     * @param array<string, string> $query
     */
    public static function loopbackRedirect(int $port, string $state, array $query): Response
    {
        $query = ['state' => $state] + $query;

        // 303: what follows an answer from a form is always a plain GET.
        return new Response(303, '', ['Location' => 'http://127.0.0.1:' . $port . '/callback?' . http_build_query($query)]);
    }

    /**
     * The person is signed in by the provider: ask them whether the app may be
     * too (WHIT-1406, WHIT-2117). Only their Continue makes the app's one-time
     * code, bound to the PKCE challenge it sent. It carries the provider's trust
     * tier, so `exchange()` confines the session exactly as a browser sign-in
     * through the same provider would be.
     *
     * @param array<string, mixed> $flow
     */
    private function nativeReturn(array $flow, int $profileId, string $email, int $providerId, int $tenantId, FederatedProviderContext $ctx): Response
    {
        if ($this->appSignIn === null || !is_string($flow['native_challenge'] ?? null)) {
            return $this->fail('native_unavailable');
        }

        return $this->appSignIn->ask($profileId, $email, $providerId, (string) ($flow['provider_key'] ?? ''), $tenantId, !$ctx->isGlobalTrust(), [
            'port' => (int) $flow['native_port'],
            'challenge' => (string) $flow['native_challenge'],
            'state' => (string) $flow['native_state'],
        ]);
    }

    /**
     * POST /api/v1/auth/sso/native/exchange (WHIT-1406): the native app turns
     * its one-time code into a token-mode session. Body `{code, code_verifier}`
     * and the header `X-Auth-Mode: token`, since the answer is tokens in the
     * body and never a cookie. The code is spent on the first attempt whatever
     * its outcome; a wrong verifier, an expired code or a replay answer the
     * same generic 401 and are audited by reason. What comes back is what a
     * federated browser sign-in gets: tokens, or the memberships to choose
     * from with a selection token for `/auth/select-tenant`.
     *
     * @param array<string, string> $params
     */
    public function exchange(Request $request, array $params = []): Response
    {
        if ($this->nativeCodes === null || !AppStartHandler::allowed($this->settings)) {
            return Response::error('Native sign-in is not available', 404);
        }
        if (strtolower(trim((string) ($request->getHeader('X-Auth-Mode') ?? ''))) !== 'token') {
            return Response::error('Send X-Auth-Mode: token', 400);
        }
        $ip = \Whity\Core\RateLimit\ClientIp::fromRequest($request);
        if ($this->throttle !== null && $this->throttle->isThrottled(null, $ip)) {
            return \Whity\Core\RateLimit\RateLimited::response(60);
        }

        $body = json_decode($request->getBody(), true);
        $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';
        $verifier = is_array($body) && is_string($body['code_verifier'] ?? null) ? $body['code_verifier'] : '';
        if (preg_match('/^[A-Za-z0-9_-]{43}$/', $code) !== 1 || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $verifier) !== 1) {
            return Response::error('code and code_verifier are required', 400);
        }

        $row = $this->nativeCodes->consume($code);
        if ($row === null) {
            return $this->exchangeRefused('unknown_code', null, $ip);
        }
        if ($this->nativeCodes->isExpired($row)) {
            return $this->exchangeRefused('expired', $row['profile_id'], $ip);
        }
        if (!hash_equals($row['code_challenge'], \Whity\Auth\NativeSignInCodes::challengeFor($verifier))) {
            return $this->exchangeRefused('wrong_verifier', $row['profile_id'], $ip);
        }
        if (!$row['current']) {
            return $this->exchangeRefused('signed_out', $row['profile_id'], $ip);
        }

        $result = $this->auth->completeFederatedLogin(
            $row['profile_id'],
            $row['email'],
            $request,
            $row['tenant_trust'] ? $row['provider_tenant_id'] : null,
            $row['tenant_trust'],
            atEpoch: $row['token_epoch'],
            // No provider: they signed in with this server's own sign-in (WHIT-2175).
            ownSignIn: $row['provider_id'] === 0,
        );
        $this->audit?->record('auth.native.exchanged', [
            'tenant_id'   => $row['tenant_trust'] ? $row['provider_tenant_id'] : null,
            'actor_id'    => $row['profile_id'],
            'target_type' => 'profile',
            'target_id'   => $row['profile_id'],
            'metadata'    => ($row['provider_id'] === 0 ? [] : ['provider_id' => $row['provider_id']]) + ['status' => $result->getStatusCode()],
        ]);

        return $result;
    }

    /** One generic answer for every refused exchange; the reason goes to the audit log only. */
    private function exchangeRefused(string $reason, ?int $profileId, ?string $ip): Response
    {
        $this->throttle?->recordFailure(null, $ip);
        $this->audit?->record('auth.native.exchange_refused', [
            'tenant_id'   => null,
            'actor_id'    => $profileId,
            'target_type' => 'profile',
            'target_id'   => $profileId,
            'metadata'    => ['reason' => $reason],
        ]);

        return CredentialRefusal::error('Invalid or expired code');
    }

    /**
     * Back to the page that asked for the sign-in, with the outcome it explains.
     *
     * @param array<string, mixed> $flow
     */
    private function reauthBack(array $flow, string $outcome): Response
    {
        $purpose = is_string($flow['reauth_purpose'] ?? null) ? $flow['reauth_purpose'] : null;
        $returnTo = (string) ($flow['reauth_return_to'] ?? '/');
        $base = rtrim(($this->frontendUrls ?? new \Whity\Core\Http\FrontendUrls(['APP_URL' => $this->appUrl]))->base(), '/');

        return new Response(302, '', [
            'Location' => $base . $returnTo . ($purpose !== null ? '?identity_check=' : '?signing=') . rawurlencode($outcome),
        ]);
    }

    /**
     * One line per signing-in-again outcome, so a failure can be traced (WHIT-1371). Only the
     * person's id, the approval's kind (never its subject), the outcome and a short reason: no
     * token, code, email or subject.
     *
     * @param array<string, mixed>|null $flow
     */
    private function logReauth(string $outcome, ?array $flow, ?string $detail = null, ?string $mode = null): void
    {
        $purpose = is_string($flow['reauth_purpose'] ?? null) ? $flow['reauth_purpose'] : null;
        // Scrubbed like every log line here; it carries no secret to begin with.
        \Whity\Core\Log\ScrubbedErrorLog::write('[sso.reauth] ' . json_encode([
            'outcome'    => $outcome,
            'mode'       => $mode ?? ($purpose !== null ? 'gate' : 'sign'),
            'kind'       => $purpose !== null ? strstr($purpose, ':', true) : null,
            'profile_id' => is_int($flow['reauth_profile_id'] ?? null) ? $flow['reauth_profile_id'] : null,
            'detail'     => $detail,
        ], JSON_UNESCAPED_SLASHES));
    }

    /** Why a `?reauth=` start was refused, for the log. */
    private function reauthRefusal(): string
    {
        if ($this->sessions === null || $this->identities === null || $this->signingChallenges === null) {
            return 'not_wired';
        }

        return $this->sessions->validateAccessToken() === null ? 'no_session' : 'bad_request';
    }
}
