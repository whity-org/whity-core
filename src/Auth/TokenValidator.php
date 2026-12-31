<?php

namespace Whity\Auth;

use PDO;
use Whity\Auth\Exception\InvalidMembershipException;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Mcp\Auth\OAuth\OAuthTokenRefusedException;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;

/**
 * Token Validator for validating JWT access and refresh tokens
 *
 * Validates JWT tokens from cookies using JwtParser and enforces two revocation
 * controls (WC-185):
 *   1. Per-token revocation — the token's `jti` is checked against the
 *      revoked_tokens table (used on logout and password change).
 *   2. Per-profile token epoch — the token's `token_epoch` claim is checked
 *      against `profiles.token_epoch`. Bumping an epoch (on password change)
 *      invalidates ALL of that profile's tokens at once across every device.
 *
 * WC-idcut-E: post-cutover — only {profile_id, active_tenant_id} claim shape
 * is accepted. Legacy {user_id, tenant_id} claims are no longer read.
 * The dual-claim split-brain guard is removed (only one tenant claim exists).
 *
 * Both access and refresh tokens are subject to both controls. Returns decoded
 * token claims on success or null on failure.
 */
class TokenValidator
{
    private JwtParser $jwtParser;
    private PDO $db;

    /**
     * Membership gate: a {profile_id, active_tenant_id} token requires an active
     * membership in its declared tenant (or system-tenant authority, id 0).
     */
    private ActiveTenantMembershipGuard $membershipGuard;

    /** Access tokens from the configured OAuth authorization server (WHIT-709); null when off. */
    private ?OAuthAccessTokenVerifier $oauthVerifier = null;

    /** The workspace the call being handled named; only ever set inside {@see workingIn()}. */
    private ?int $namedWorkspace = null;

    /**
     * @param JwtParser $jwtParser The JWT parser instance for token validation
     * @param PDO $db Database connection for revocation checks
     */
    public function __construct(JwtParser $jwtParser, PDO $db)
    {
        $this->jwtParser = $jwtParser;
        $this->db = $db;
        $this->membershipGuard = new ActiveTenantMembershipGuard($db);
    }

    /**
     * Validate access token from cookie.
     *
     * @return array|null The decoded token claims on success, null on any failure
     */
    public function validateAccessToken(): ?array
    {
        $token = CookieManager::getAccessToken();
        if ($token === null) {
            return null;
        }

        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'access') {
            return null;
        }

        // Defense-in-depth (WC-idcut-E): post-cutover every access token MUST
        // carry a positive-int profile_id. Reject an absent/zero profile_id up
        // front so a profile_id=0 token can never reach a downstream handler
        // and be mistaken for the system principal.
        $profileId = $claims['profile_id'] ?? null;
        if (!is_int($profileId) || $profileId <= 0) {
            return null;
        }

        if ($this->isTokenRevoked($claims['jti'])) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * Validate refresh token from cookie.
     *
     * @return array|null The decoded token claims on success, null on any failure
     */
    public function validateRefreshToken(): ?array
    {
        $token = CookieManager::getRefreshToken();
        if ($token === null) {
            return null;
        }

        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'refresh') {
            return null;
        }

        if ($this->isTokenRevoked($claims['jti'])) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * Validate a regular session access JWT passed as a Bearer token string.
     *
     * Non-browser (token mode) equivalent of validateAccessToken() — applies
     * the same validation chain against a raw bearer string.
     *
     * @param string $token Raw bearer token string.
     * @return array<string, mixed>|null Decoded claims on success, null on any failure.
     */
    public function validateAccessTokenFromBearer(string $token): ?array
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'access') {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '') {
            return null;
        }

        if ($this->isTokenRevoked($jti)) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * Whether an access token's session still stands: its jti isn't revoked and
     * its epoch is current. The HTTP gate asks this for every request, because a
     * signature alone says nothing about a sign-out or a password change.
     *
     * @param array<string, mixed> $claims Claims of a token already parsed as type `access`.
     */
    public function isAccessTokenLive(array $claims): bool
    {
        $jti = $claims['jti'] ?? null;

        return is_string($jti) && $jti !== ''
            && !$this->isTokenRevoked($jti)
            && $this->isTokenEpochCurrent($claims);
    }

    /**
     * Validate a refresh token passed as a Bearer string or body field.
     *
     * Used by handleRefresh() in token mode (WC-ddcd16ad).
     *
     * @param string $token Raw token string (not from cookie).
     * @return array<string, mixed>|null Decoded claims on success, null on any failure.
     */
    public function validateRefreshTokenFromString(string $token): ?array
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'refresh') {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '') {
            return null;
        }

        if ($this->isTokenRevoked($jti)) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * A refresh token core already rotated away (WHIT-1981): every check of
     * {@see validateRefreshTokenFromString()} except that its jti is revoked,
     * which it must be. Used only to ask whether its answer was lost; the
     * session row decides that ({@see SessionService::isLostAnswer()}).
     *
     * @return array<string, mixed>|null
     */
    public function validateRotatedRefreshToken(string $token): ?array
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null || ($claims['type'] ?? null) !== 'refresh') {
            return null;
        }
        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '' || !$this->isTokenRevoked($jti)) {
            return null;
        }
        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }
        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * Validate an MCP bearer token passed from the Authorization header.
     *
     * Checks: signature + expiry (via JwtParser), type='mcp', aud='mcp',
     * jti not in revoked_tokens, jti exists in mcp_tokens, epoch current.
     *
     * EPOCH-CHECKED (#2262), like device credentials. Issuing one is
     * self-service off any live session, so without the check a stolen
     * 15-minute access token could be swapped for 90 days of access that
     * survived a password change, a password reset and "Sign out other
     * sessions". A token minted before the claim existed counts as epoch 0.
     * A single token is still revoked explicitly via DELETE /api/mcp/tokens/{jti}.
     *
     * WC-idcut-E: profile_id/active_tenant_id only.
     *
     * @param string $token Raw bearer token string.
     * @return McpPrincipal|null Validated principal, or null on any failure.
     */
    public function validateMcpToken(string $token): ?McpPrincipal
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'mcp') {
            return null;
        }

        if (($claims['aud'] ?? null) !== 'mcp') {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '') {
            return null;
        }

        if ($this->isTokenRevoked($jti)) {
            return null;
        }

        $registered = $this->registeredMcpScope($jti);
        if ($registered === null) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        $ids = $this->principalIdsFromClaims($claims);
        if ($ids === null) {
            return null;
        }
        [$resolvedId, $tenantId] = $ids;

        $principalKind = $claims['principal_kind'] ?? 'user';
        $scope         = $claims['scope'] ?? [];

        if (!is_string($principalKind)) {
            return null;
        }

        if (!is_array($scope)) {
            return null;
        }

        // WHIT-816: a credential bound to a workspace agent takes its toolsets
        // and grant from the person's assignment on every call, so a change
        // there applies at once to every credential. A revoked assignment or an
        // archived agent refuses the call. The agent is one principal,
        // `agent:<assignmentId>`, however many credentials it has.
        $assignmentId = $principalKind === AgentScopeGrant::AGENT_KIND ? $this->assignmentOf($jti) : null;
        if ($assignmentId !== null) {
            $active = (new AgentAssignmentRepository($this->db))->activeScope($assignmentId, $tenantId, $resolvedId);
            if ($active === null) {
                return null;
            }
            $kept = array_values(array_filter(
                $scope,
                static fn (mixed $e): bool => is_string($e)
                    && !str_starts_with($e, AgentScopeGrant::PREFIX)
                    && !str_starts_with($e, McpScope::TOOLSET_PREFIX),
            ));

            return new McpPrincipal(
                profileId: $resolvedId,
                userId: $resolvedId,
                tenantId: $tenantId,
                principalKind: $principalKind,
                scope: [...$kept, ...$active['entries']],
                jti: $jti,
                agentId: $active['principalId'],
                agentSlug: $active['slug'],
                // WHIT-837: a workspace agent goes by its definition's name.
                agentName: $active['name'],
            );
        }

        // WHIT-832: an agent's grant can change after issue, so its grant
        // entries come from the stored row, never from the token. Everything
        // else in the scope is as issued.
        $scope = [
            ...array_values(array_filter($scope, static fn (mixed $e): bool => is_string($e) && !str_starts_with($e, AgentScopeGrant::PREFIX))),
            ...array_values(array_filter($registered['scope'], static fn (string $e): bool => str_starts_with($e, AgentScopeGrant::PREFIX))),
        ];

        /** @var list<string> $scope */
        return new McpPrincipal(
            profileId: $resolvedId,
            userId: $resolvedId,
            tenantId: $tenantId,
            principalKind: $principalKind,
            scope: $scope,
            jti: $jti,
            // WHIT-837: an agent credential is shown by the name it was issued with.
            agentName: $principalKind === AgentScopeGrant::AGENT_KIND ? $registered['name'] : null,
        );
    }

    /**
     * Validate a regular session access JWT passed as a Bearer token.
     *
     * Returns a McpPrincipal with principalKind='session' and full MCP scope.
     * WC-idcut-E: profile_id/active_tenant_id only; userId == profileId.
     *
     * @param string $token Raw bearer token string.
     * @return McpPrincipal|null Validated principal, or null on any failure.
     */
    public function validateSessionBearerForMcp(string $token): ?McpPrincipal
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'access') {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '') {
            return null;
        }

        if ($this->isTokenRevoked($jti)) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        $ids = $this->principalIdsFromClaims($claims);
        if ($ids === null) {
            return null;
        }
        [$resolvedId, $tenantId] = $ids;

        return new McpPrincipal(
            profileId: $resolvedId,
            userId: $resolvedId,
            tenantId: $tenantId,
            principalKind: 'session',
            scope: \Whity\Mcp\Auth\McpScope::CAPABILITIES,
            jti: $jti,
        );
    }

    /**
     * Validate any bearer token for MCP access.
     *
     * Tries the dedicated MCP token path first (type='mcp'), then a regular
     * session access token (type='access'), then, when configured, an access
     * token from the OAuth authorization server (WHIT-709).
     *
     * A request acts in one workspace from start to end. Each handler validates
     * the token again, and an all-workspaces connection may have chosen another
     * workspace since the request began (in the same batch, or from the person's
     * other computer), so a caller of another workspace than the request's is
     * refused here, for every handler at once.
     *
     * @param string $token Raw bearer token string.
     * @return McpPrincipal|null Validated principal, or null on any failure.
     * @throws OAuthTokenRefusedException When an OAuth token is valid but cannot be used here.
     * @throws McpException When the connection moved to another workspace since the request began.
     */
    public function validateBearerForMcp(string $token): ?McpPrincipal
    {
        $principal = $this->validateMcpToken($token)
            ?? $this->validateSessionBearerForMcp($token)
            ?? $this->oauthVerifier?->verify($token, $this->namedWorkspace);

        $working = TenantContext::getTenantId();
        if ($principal !== null && $working !== null && $principal->tenantId !== $working) {
            throw new McpException(ErrorCode::INVALID_PARAMS, 'The workspace changed after this request began. Nothing was read or changed; send this call again on its own.');
        }

        return $principal;
    }

    /**
     * Run one call in a workspace it named, in place of the one its app remembers (WHIT-2304).
     * Every check of the token inside then answers for that workspace, or refuses.
     *
     * @template T
     * @param \Closure(): T $call
     * @return T
     */
    public function workingIn(int $workspace, \Closure $call): mixed
    {
        $before = $this->namedWorkspace;
        $this->namedWorkspace = $workspace;
        try {
            return $call();
        } finally {
            $this->namedWorkspace = $before;
        }
    }

    /** Whether the call being handled named its workspace itself. */
    public function isWorkingIn(): bool
    {
        return $this->namedWorkspace !== null;
    }

    /**
     * Accept the OAuth authorization server's access tokens at /mcp (WHIT-709).
     * Called once while the worker boots; the verifier holds configuration only.
     */
    public function acceptOAuthAccessTokens(OAuthAccessTokenVerifier $verifier): void
    {
        $this->oauthVerifier = $verifier;
    }

    /**
     * Validate a DEVICE credential passed as a Bearer token — the long-lived
     * credential a native client exchanges for a session at
     * POST /api/v1/devices/token (WC-b-device-tokens).
     *
     * Checks: signature + expiry (via JwtParser), type='device', aud='device',
     * jti not in revoked_tokens, jti registered in `devices`, epoch current, and
     * the active membership guard.
     *
     * Device credentials ARE epoch-checked (unlike MCP tokens): enrollment is
     * self-service off a live session, so the credential is bound to the
     * profile's token_epoch at issue time and a password-change bump invalidates
     * it — "change your password" is a real kill switch for a leaked credential.
     * A specific lost device is still revoked individually via revoked_tokens.
     *
     * @param string $token Raw bearer token string.
     * @return array<string, mixed>|null Validated claims, or null on any failure.
     */
    public function validateDeviceToken(string $token): ?array
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'device') {
            return null;
        }

        if (($claims['aud'] ?? null) !== 'device') {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '') {
            return null;
        }

        if ($this->isTokenRevoked($jti)) {
            return null;
        }

        if (!$this->isDeviceRegistered($jti)) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * Validate a 2FA-ENROLLMENT token passed as a Bearer string (WC-525).
     *
     * Issued by {@see AuthHandler::issueSessionForProfile()} instead of a real
     * session when an admin-enforced 2FA policy's grace period has expired for
     * a profile that has not yet enrolled — narrowly scoped to let the caller
     * complete {@see \Whity\Api\TwoFactorHandler::setup()}/`confirm()` without a
     * full session. Checks: signature + expiry (via JwtParser), type =
     * 'two_factor_enrollment', jti not revoked, epoch current (a password
     * change invalidates a pending enrollment token too), and the active
     * membership guard.
     *
     * @param string $token Raw bearer token string.
     * @return array<string, mixed>|null Decoded claims, or null on any failure.
     */
    public function validateTwoFactorEnrollmentToken(string $token): ?array
    {
        $claims = $this->jwtParser->parse($token);
        if ($claims === null) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'two_factor_enrollment') {
            return null;
        }

        $jti = $claims['jti'] ?? null;
        if (!is_string($jti) || $jti === '') {
            return null;
        }

        if ($this->isTokenRevoked($jti)) {
            return null;
        }

        if (!$this->isTokenEpochCurrent($claims)) {
            return null;
        }

        if (!$this->membershipGuard->allows($claims)) {
            return null;
        }

        return $claims;
    }

    /**
     * Derive the MCP principal's [profileId, tenantId] from post-cutover claims.
     *
     * WC-idcut-E: profile_id/active_tenant_id only. Non-integer values fail closed.
     *
     * @param array<string, mixed> $claims The decoded token claims.
     * @return array{0: int, 1: int}|null [profileId, tenantId], or null on failure.
     */
    private function principalIdsFromClaims(array $claims): ?array
    {
        $profileId = $claims['profile_id'] ?? null;
        $tenantId  = $claims['active_tenant_id'] ?? null;

        if (!is_int($profileId) || !is_int($tenantId)) {
            return null;
        }

        return [$profileId, $tenantId];
    }

    /**
     * Check if a token has been revoked.
     *
     * revoked_tokens is the sanctioned GLOBAL (non-tenant-scoped) revocation
     * table: a jti is unique across the whole platform.
     *
     * @param string $jti The JWT ID to check for revocation
     * @return bool True if the token is revoked, false otherwise
     */
    private function isTokenRevoked(string $jti): bool
    {
        try {
            $stmt = $this->db->prepare('SELECT 1 FROM revoked_tokens WHERE jti = ? LIMIT 1');
            $stmt->execute([$jti]);
            return (bool) $stmt->fetchColumn();
        } catch (\Exception) {
            return true;
        }
    }

    /**
     * Check if a JTI has been registered in mcp_tokens.
     *
     * Guards against hand-crafted tokens with valid signatures.
     */
    /**
     * The stored scope and name of a registered MCP token, or null when the jti
     * was never issued (WHIT-832: its grant entries are the authority; WHIT-837:
     * its name is how an agent is shown).
     *
     * @return array{scope: list<string>, name: ?string}|null
     */
    private function registeredMcpScope(string $jti): ?array
    {
        try {
            // @tenant-guard-ignore: jti is a platform-wide unique handle (like revoked_tokens.jti);
            // querying by jti alone cannot pull a different tenant's row.
            $stmt = $this->db->prepare('SELECT scope, name FROM mcp_tokens WHERE jti = ? LIMIT 1');
            $stmt->execute([$jti]);
            $row = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return null;
            }
            $decoded = is_string($row['scope'] ?? null) ? json_decode($row['scope'], true) : null;
            return [
                'scope' => is_array($decoded) ? array_values(array_filter($decoded, 'is_string')) : [],
                'name'  => is_string($row['name'] ?? null) && $row['name'] !== '' ? $row['name'] : null,
            ];
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * The agent assignment a registered MCP token is bound to (WHIT-816), or
     * null for any other token.
     */
    private function assignmentOf(string $jti): ?int
    {
        try {
            // @tenant-guard-ignore: jti is a platform-wide unique handle (like revoked_tokens.jti);
            // the assignment it names is then read scoped to the token's own tenant and person.
            $stmt = $this->db->prepare('SELECT agent_assignment_id FROM mcp_tokens WHERE jti = ? LIMIT 1');
            $stmt->execute([$jti]);
            $raw = $stmt->fetchColumn();
            return $raw === false || $raw === null ? null : (int) $raw;
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Check if a jti is registered in `devices`.
     *
     * Guards against a hand-crafted, validly-signed token that was never issued
     * through device registration.
     */
    private function isDeviceRegistered(string $jti): bool
    {
        try {
            // @tenant-guard-ignore: jti is a platform-wide unique handle (like revoked_tokens.jti);
            // querying by jti alone cannot pull a different tenant's row.
            $stmt = $this->db->prepare('SELECT 1 FROM devices WHERE jti = ? LIMIT 1');
            $stmt->execute([$jti]);
            return (bool) $stmt->fetchColumn();
        } catch (\Exception) {
            return false;
        }
    }

    /**
     * Verify the token's epoch is not older than the profile's current epoch.
     *
     * WC-idcut-E: epoch is checked against profiles.token_epoch only.
     * The legacy users.token_epoch path is removed. Post-cutover EVERY valid
     * token carries a positive-int profile_id; a token missing it (or with a
     * non-positive value) is rejected outright — it cannot be proven current.
     *
     * `profiles` is a sanctioned GLOBAL identity table (ADR 0005 §1) — keyed by
     * primary key alone. Fails closed on a missing profile row or DB error.
     *
     * @param array<string, mixed> $claims The decoded token claims.
     * @return bool True when the epoch is current (or not applicable), false to reject.
     */
    private function isTokenEpochCurrent(array $claims): bool
    {
        $tokenEpoch = isset($claims['token_epoch']) ? (int) $claims['token_epoch'] : 0;
        $profileId  = $claims['profile_id'] ?? null;

        // Post-cutover (WC-idcut-E): EVERY valid token carries a positive-int
        // profile_id. A token without one is not epoch-checkable against
        // profiles.token_epoch, so it can never be proven current — reject it.
        if (!is_int($profileId) || $profileId <= 0) {
            return false;
        }

        return $this->isProfileEpochCurrent($profileId, $tokenEpoch);
    }

    /**
     * Epoch check against profiles.token_epoch.
     *
     * @param int $profileId  The token's profile_id claim.
     * @param int $tokenEpoch The token's embedded epoch (missing claim => 0).
     * @return bool True when the epoch is current, false to reject.
     */
    private function isProfileEpochCurrent(int $profileId, int $tokenEpoch): bool
    {
        try {
            $stmt = $this->db->prepare(
                'SELECT token_epoch FROM profiles WHERE id = ? LIMIT 1'
            );
            $stmt->execute([$profileId]);
            $stored = $stmt->fetchColumn();

            if ($stored === false) {
                return false;
            }

            return $tokenEpoch >= (int) $stored;
        } catch (\Exception) {
            return false;
        }
    }
}
