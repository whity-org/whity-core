<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use PDO;
use Whity\Auth\ActiveTenantMembershipGuard;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\AiAppMatch;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;

/**
 * Accepts access tokens from the configured OAuth authorization server at /mcp
 * (WHIT-709 part B, ADR-0015).
 *
 * Part A told clients where to sign in. This is the other half: the token a
 * client comes back with is verified and turned into the same McpPrincipal an
 * MCP token produces, so RBAC, scope, the tenant switch, rate limits and audit
 * all apply unchanged.
 *
 * Verification is {@see IssuerJwtVerifier}'s: signature against the issuer's
 * published asymmetric key, `exp` required, `iss` exact, and `aud` must name
 * this MCP endpoint (RFC 8707). A token minted for another resource is not
 * accepted here.
 *
 * Who the token is: `(iss, sub)` through the GLOBAL-trust namespace of
 * `external_identities`, the links single sign-on already keeps. The issuer is
 * operator configuration, which is exactly what global trust means (migration
 * 047). There is no linking or provisioning here: a person signs in to Whity
 * once with the same provider, and from then on their token resolves.
 *
 * Which workspace: the tenant claim (`tenant_id` unless configured) when the
 * token carries one, else the profile's only active membership. A token that
 * names none, held by a person with several workspaces, covers all of them
 * (WHIT-1532, "One connection, all workspaces"): it acts in the workspace the
 * person last chose for that app with the choose_workspace tool, and until
 * they choose, only the workspace tools work ({@see WorkspaceChoices},
 * {@see \Whity\Mcp\Tools\WorkspaceTools}). Either way an ACTIVE membership
 * is required, checked on every call, so suspension takes effect immediately. The system tenant (id 0) is never reachable this way: its
 * authority needs no membership row, so an outside server naming it would
 * otherwise grant cross-tenant power to any linked account.
 *
 * Several, but not all: a token may list the workspaces the person picked in
 * {@see self::WORKSPACES_CLAIM}. It then works as one covering all of them,
 * with only those offered and chosen. The list wins over the tenant claim,
 * which the server still sends with one of them, so an instance that does not
 * know the list stays in that one instead of taking the token for all. A list
 * that cannot be read, or none of whose workspaces is left, is refused.
 *
 * Who acts (WHIT-825): a token whose client the authorization server marks
 * as an agent (`whity_agent: true`) is an `ai-agent` principal acting for the
 * token's person, under the agent model of MCP-TOOL-SURFACE §5.11. The token
 * carries no grant entries, so the default grant applies: reads Allowed,
 * writes Ask first (a proposal the person approves). Any other token, the claim
 * absent or not exactly `true`, is the person's own client (`oauth`), as
 * before. The claim is believed only because the signature, issuer and
 * audience checks above passed: it is the trusted issuer's statement, and an
 * agent principal can only ever do less than the person.
 *
 * Returns null for a token that is not valid (the 401 that sends a client to
 * sign in) and throws {@see OAuthTokenRefusedException} for one that is valid
 * but unusable (a 403 with a message, since signing in again would not help).
 *
 * Instance state is configuration that is the same for every request:
 * FrankenPHP worker-safe.
 */
final class OAuthAccessTokenVerifier
{
    public const DEFAULT_TENANT_CLAIM = 'tenant_id';

    /**
     * The workspaces the person picked, when they picked several but not all:
     * a list of ids. Only ever narrows what the token reaches.
     */
    public const WORKSPACES_CLAIM = 'whity_workspaces';

    /** The claim the authorization server sets on an agent client's tokens. */
    public const AGENT_CLAIM = 'whity_agent';

    /** The claim with the time the person allowed the app; a renewed token carries the same one. */
    public const CONNECTED_CLAIM = 'connected_at';

    /**
     * An agent's principal id: stable across its access tokens, so its
     * proposals stay its own after a refresh, and never equal to an MCP
     * token's jti. Fits agent_principal_id (64).
     */
    public const AGENT_ID_PREFIX = 'oauth-agent:';

    /** The resource path under `/mcp` of a workspace agent: `agents/<slug>` (WHIT-819). */
    public const AGENT_RESOURCE_PREFIX = 'agents/';

    private readonly IssuerJwtVerifier $jwt;

    public function __construct(
        // WHIT-1623: or where to read it on each use, so connecting to Whity
        // ID from the settings turns OAuth on without a restart.
        private readonly string|OAuthIssuer $issuer,
        private readonly string $resource,
        HttpClient $http,
        JwksProvider $jwks,
        private readonly PDO $db,
        ?string $jwksUri = null,
        private readonly string $tenantClaim = self::DEFAULT_TENANT_CLAIM,
        // WHIT-1532: null keeps the old refusal of a token that names no
        // workspace for a person with several.
        private readonly ?WorkspaceChoices $choices = null,
        private readonly ?AiAppMatch $match = null,
    ) {
        $this->jwt = new IssuerJwtVerifier($issuer, $http, $jwks, $jwksUri);
    }

    /**
     * Built when {@see ProtectedResource} is on, from MCP_OAUTH_JWKS_URI
     * (optional; discovered otherwise) and MCP_OAUTH_TENANT_CLAIM. Given a
     * resolver (WHIT-1623), built whenever APP_URL is known, and refusing
     * every token for as long as no issuer is configured.
     */
    public static function fromEnv(ProtectedResource $resource, HttpClient $http, JwksProvider $jwks, PDO $db, ?WorkspaceChoices $choices = null, ?OAuthIssuer $issuer = null, ?AiAppMatch $match = null): ?self
    {
        $claim = self::env('MCP_OAUTH_TENANT_CLAIM');
        if ($issuer !== null) {
            if (!$resource->knowsResource()) {
                return null;
            }
            return new self(
                $issuer,
                (string) $resource->endpoint(),
                $http,
                $jwks,
                $db,
                null,
                $claim ?? self::DEFAULT_TENANT_CLAIM,
                $choices,
            );
        }
        if (!$resource->enabled()) {
            return null;
        }
        $jwksUri = self::env('MCP_OAUTH_JWKS_URI');
        return new self(
            (string) $resource->issuer(),
            (string) $resource->resource(),
            $http,
            $jwks,
            $db,
            $jwksUri,
            $claim ?? self::DEFAULT_TENANT_CLAIM,
            $choices,
            $match,
        );
    }

    /**
     * @param int|null $workspace for a token that covers several workspaces: the one this call is for, in place of the remembered choice (WHIT-2304)
     * @throws OAuthTokenRefusedException When the token is valid but cannot be used here.
     */
    public function verify(string $token, ?int $workspace = null): ?McpPrincipal
    {
        // WHIT-765: a token is for /mcp, or for one split under it (RFC 8707).
        // A split-bound token is valid here; the dispatcher lets it in only at
        // its own split.
        $claims = $this->jwt->verify($token, fn (array $audiences): bool => $this->splitOf($audiences) !== false);
        if ($claims === null) {
            return null;
        }
        $aud   = $claims['aud'] ?? null;
        $split = $this->splitOf(is_array($aud) ? $aud : [$aud]);
        $split = $split === false ? null : $split;

        $subject = $claims['sub'] ?? null;
        if (!is_string($subject) || $subject === '') {
            return null;
        }

        $scope = self::scopeFrom($claims);
        // Areas alone open nothing: a token must name what it may do.
        if (array_intersect(McpScope::CAPABILITIES, $scope) === []) {
            throw new OAuthTokenRefusedException(
                'The token grants none of the MCP scopes (' . implode(', ', McpScope::CAPABILITIES) . '). Reconnect and allow access.'
            );
        }

        $link = (new ExternalIdentityRepository($this->db))->findGlobalByIssuerSubject(
            is_string($claims['iss'] ?? null) ? $claims['iss'] : (string) $this->jwt->issuer(),
            $subject,
        );
        // WHIT-2340: a link made by matching an address stops while its person
        // must link by hand. An ordinary link is never asked about.
        if ($link === null || ($link['linked_via'] !== null && $this->match?->holds($link) !== true)) {
            throw new OAuthTokenRefusedException(
                'This sign-in is not linked to a Whity account. In Whity, link it in Settings under Password and two-step, or sign in with it once, then connect again.'
            );
        }
        $profileId = (int) $link['profile_id'];
        // WHIT-1532: a workspace agent's own resource stays in one workspace.
        $agentSplit = $split !== null && str_starts_with($split, self::AGENT_RESOURCE_PREFIX);
        $picked = self::pickedWorkspaces($claims);
        [$tenantId, $allWorkspaces, $chosen] = $this->tenantFor($profileId, $claims, !$agentSplit, $picked, $workspace);
        $clientKey = $allWorkspaces ? WorkspaceChoices::clientKeyOf($claims) : null;

        $guard = new ActiveTenantMembershipGuard($this->db);
        if (!$guard->allows(['profile_id' => $profileId, 'active_tenant_id' => $tenantId])) {
            throw new OAuthTokenRefusedException('This account is not an active member of the workspace the token names.');
        }

        $jti = $claims['jti'] ?? null;

        // WHIT-819: a token for /mcp/agents/<slug> acts as that workspace agent
        // for the person, under their grant, whichever client holds it. No
        // assignment is a 403 with what to do: signing in again wouldn't help.
        if ($agentSplit) {
            $assignments = new AgentAssignmentRepository($this->db);
            $slug        = substr($split, strlen(self::AGENT_RESOURCE_PREFIX));
            $active      = $assignments->activeScopeBySlug($slug, $tenantId, $profileId);
            if ($active === null && $assignments->isPausedSlug($slug, $tenantId)) {
                throw new OAuthTokenRefusedException('This agent is paused in this workspace. Someone who manages agents can resume it.');
            }
            if ($active === null) {
                throw new OAuthTokenRefusedException("You don't use this agent in this workspace. Start using it in Whity, then connect again.");
            }

            return new McpPrincipal(
                profileId: $profileId,
                userId: $profileId,
                tenantId: $tenantId,
                principalKind: AgentScopeGrant::AGENT_KIND,
                scope: self::agentScope($scope, $active['entries']),
                jti: self::AGENT_ID_PREFIX . substr(hash('sha256', self::clientOf($claims) . "\n" . $profileId), 0, 40),
                agentId: $active['principalId'],
                resourceSplit: $split,
                agentSlug: $active['slug'],
                // WHIT-837: a workspace agent goes by its definition's name.
                agentName: $active['name'],
                subject: $subject,
            );
        }

        if (self::isAgentClient($claims)) {
            return new McpPrincipal(
                profileId: $profileId,
                userId: $profileId,
                tenantId: $tenantId,
                principalKind: AgentScopeGrant::AGENT_KIND,
                scope: $scope,
                resourceSplit: $split,
                jti: self::AGENT_ID_PREFIX . substr(hash('sha256', self::clientOf($claims) . "\n" . $profileId), 0, 40),
                // WHIT-837: the name the operator registered (Whity ID sends
                // `client_name` for agent clients), else the client id.
                agentName: is_string($claims['client_name'] ?? null) && $claims['client_name'] !== '' ? $claims['client_name'] : self::clientOf($claims),
                subject: $subject,
                allWorkspaces: $allWorkspaces,
                workspaceChosen: $chosen,
                clientKey: $clientKey,
                onlyWorkspaces: $allWorkspaces ? $picked : null,
            );
        }

        return new McpPrincipal(
            profileId: $profileId,
            userId: $profileId,
            tenantId: $tenantId,
            principalKind: 'oauth',
            subject: $subject,
            scope: $scope,
            resourceSplit: $split,
            // A stable per-token handle for notification bookkeeping. Prefixed so
            // it can never collide with an MCP token's jti.
            jti: 'oauth:' . (is_string($jti) && $jti !== '' ? $jti : substr(hash('sha256', $token), 0, 32)),
            allWorkspaces: $allWorkspaces,
            workspaceChosen: $chosen,
            clientKey: $clientKey,
            onlyWorkspaces: $allWorkspaces ? $picked : null,
            // WHIT-1670: which app, and since when, for the connected-apps list.
            clientId: is_string($claims['client_id'] ?? $claims['azp'] ?? null) && ($claims['client_id'] ?? $claims['azp']) !== '' ? (string) ($claims['client_id'] ?? $claims['azp']) : null,
            connectedAt: self::connectedAt($claims),
            issuedAt: is_int($claims['iat'] ?? null) ? $claims['iat'] : null,
        );
    }

    /**
     * What a token's audiences give it: null for this server's own resource
     * (`/mcp`, which works everywhere), a split's name for `/mcp/<split>`, and
     * false for neither.
     *
     * @param array<mixed> $audiences
     */
    private function splitOf(array $audiences): string|null|false
    {
        if (in_array($this->resource, $audiences, true)) {
            return null;
        }
        $prefix = $this->resource . '/';
        foreach ($audiences as $audience) {
            if (is_string($audience) && str_starts_with($audience, $prefix) && strlen($audience) > strlen($prefix)) {
                return substr($audience, strlen($prefix));
            }
        }

        return false;
    }

    /**
     * Whether the token's client is an agent: the claim is exactly `true`.
     * Anything else (absent, "true", 1) is a person's own client.
     *
     * @param array<string, mixed> $claims
     */
    private static function isAgentClient(array $claims): bool
    {
        return ($claims[self::AGENT_CLAIM] ?? null) === true;
    }

    /**
     * The OAuth client an agent token was issued to (RFC 9068 `client_id`, or
     * `azp`). An agent must say which client it is, or its proposals could not
     * be told apart from another agent's.
     *
     * @param array<string, mixed> $claims
     * @throws OAuthTokenRefusedException
     */
    private static function clientOf(array $claims): string
    {
        $client = $claims['client_id'] ?? $claims['azp'] ?? null;
        if (!is_string($client) || $client === '') {
            throw new OAuthTokenRefusedException('An agent token must name its client (client_id). Ask the sign-in server to add it.');
        }
        return $client;
    }

    /**
     * The workspace the token acts in: [tenant id, covers all the person's
     * workspaces, the person has chosen one].
     *
     * @param array<string, mixed> $claims
     * @param list<int>|null       $picked The workspaces the token lists, null when it lists none.
     * @return array{0: int, 1: bool, 2: bool}
     * @throws OAuthTokenRefusedException
     */
    private function tenantFor(int $profileId, array $claims, bool $allowAll, ?array $picked, ?int $workspace): array
    {
        if ($picked !== null) {
            if (count($picked) === 1) {
                return [$picked[0], false, true];
            }
            if ($this->choices === null || !$allowAll) {
                throw new OAuthTokenRefusedException('This connection needs one workspace, and the token names several. Connect again and pick one.');
            }
            $available = $this->choices->available($profileId, $picked);
            if ($available === []) {
                throw new OAuthTokenRefusedException('You can no longer use any of the workspaces you picked for this app. Connect again and pick others.');
            }

            return $this->chosenAmong($profileId, $claims, $available, $workspace);
        }

        if (array_key_exists($this->tenantClaim, $claims)) {
            $value = $claims[$this->tenantClaim];
            $tenantId = is_int($value) ? $value : (is_string($value) && ctype_digit($value) ? (int) $value : null);
            if ($tenantId === null || $tenantId <= 0) {
                throw new OAuthTokenRefusedException(sprintf(
                    'The token\'s "%s" claim must name a workspace by its number. The system workspace cannot be used through sign-in; use an MCP token.',
                    $this->tenantClaim,
                ));
            }
            return [$tenantId, false, true];
        }

        // Resolves which tenant a signed-in profile acts in, so there is no tenant yet to scope by; the result is re-checked by ActiveTenantMembershipGuard
        $stmt = $this->db->prepare(
            "SELECT tenant_id FROM memberships WHERE profile_id = ? AND status = 'active' AND tenant_id <> 0 LIMIT 2"
        );
        $stmt->execute([$profileId]);
        $tenants = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (count($tenants) === 1) {
            return [(int) $tenants[0], false, true];
        }
        if ($tenants === []) {
            throw new OAuthTokenRefusedException('This account is not an active member of any workspace.');
        }
        if ($this->choices === null || !$allowAll) {
            throw new OAuthTokenRefusedException(sprintf(
                'This account belongs to several workspaces and the token does not say which. The sign-in server must add a "%s" claim.',
                $this->tenantClaim,
            ));
        }

        // WHIT-1532: all the person's workspaces. Their last choice for this
        // app when they may still work there; else the first they may, held
        // only until they choose.
        $available = $this->choices->available($profileId);
        if ($available === []) {
            throw new OAuthTokenRefusedException('AI apps are turned off in all of your workspaces. Ask an admin to turn them on in one of them.');
        }

        return $this->chosenAmong($profileId, $claims, $available, $workspace);
    }

    /**
     * @param array<string, mixed> $claims
     * @param non-empty-list<array{id: int, name: string, slug: ?string}> $available
     * @return array{0: int, 1: bool, 2: bool}
     */
    private function chosenAmong(int $profileId, array $claims, array $available, ?int $workspace): array
    {
        if ($workspace !== null) {
            if (!in_array($workspace, array_column($available, 'id'), true)) {
                throw new OAuthTokenRefusedException('This connection may not work in that workspace.');
            }

            return [$workspace, true, true];
        }
        $chosen = $this->choices?->current($profileId, WorkspaceChoices::clientKeyOf($claims), $available);

        return $chosen !== null ? [$chosen, true, true] : [$available[0]['id'], true, false];
    }

    /**
     * The workspaces the token lists, or null when it carries no list. A list
     * that cannot be read is refused, never passed over: without it the token
     * could reach more than the person picked.
     *
     * @param array<string, mixed> $claims
     * @return non-empty-list<int>|null
     * @throws OAuthTokenRefusedException
     */
    private static function pickedWorkspaces(array $claims): ?array
    {
        if (!array_key_exists(self::WORKSPACES_CLAIM, $claims)) {
            return null;
        }
        $ids = $claims[self::WORKSPACES_CLAIM];
        $readable = is_array($ids) && $ids !== [] && array_is_list($ids)
            && array_filter($ids, static fn (mixed $id): bool => !is_int($id) || $id <= 0) === [];
        if (!$readable) {
            throw new OAuthTokenRefusedException(sprintf(
                'The token\'s "%s" claim must list workspaces by their numbers. The system workspace cannot be used through sign-in; use an MCP token.',
                self::WORKSPACES_CLAIM,
            ));
        }

        return array_values(array_unique($ids));
    }

    /**
     * The token's scope and the agent's own entries as one. Where both name
     * areas the agent reaches only what both allow (WHIT-1730).
     *
     * @param list<string> $scope
     * @param list<string> $entries
     * @return list<string>
     */
    private static function agentScope(array $scope, array $entries): array
    {
        $rest = array_values(array_filter(
            [...$scope, ...$entries],
            static fn (string $entry): bool => !str_starts_with($entry, McpScope::TOOLSET_PREFIX),
        ));

        return [...$rest, ...McpScope::narrowerToolsets($scope, $entries)];
    }

    /**
     * When the person last allowed this app (Unix time, WHIT-2047). An app
     * renews its tokens by itself, so a token's own age says nothing about
     * that: a server that renews says it in {@see self::CONNECTED_CLAIM}, which
     * a renewal keeps. Null without it: then nobody can tell.
     *
     * @param array<string, mixed> $claims
     */
    private static function connectedAt(array $claims): ?int
    {
        $at = $claims[self::CONNECTED_CLAIM] ?? null;

        return is_int($at) ? $at : null;
    }

    /**
     * The MCP scopes the token grants: RFC 9068 `scope` (space-separated), or
     * the `scp` some servers use instead.
     *
     * The capabilities, and the areas the person chose on the consent screen
     * ({@see ScopeCatalogue}, WHIT-1730). An area is kept as written even when
     * this server doesn't know it: it reaches nothing, while dropping it could
     * leave no area at all, which means all of them. Anything else (a
     * permission, an agent's grant) is not the sign-in server's to give.
     *
     * @param array<string, mixed> $claims
     * @return list<string>
     */
    private static function scopeFrom(array $claims): array
    {
        $raw = $claims['scope'] ?? $claims['scp'] ?? null;
        $granted = is_string($raw) ? preg_split('/\s+/', trim($raw)) : (is_array($raw) ? $raw : []);
        $granted = array_filter((array) $granted, 'is_string');

        return [
            ...array_values(array_intersect(McpScope::CAPABILITIES, $granted)),
            ...array_values(array_unique(array_filter(
                $granted,
                static fn (string $entry): bool => str_starts_with($entry, McpScope::TOOLSET_PREFIX),
            ))),
        ];
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? getenv($name);
        $value = is_string($value) ? trim($value) : '';
        return $value === '' ? null : $value;
    }
}
