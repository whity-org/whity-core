<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth;

use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\RBAC\PermissionRegistry;

/**
 * HTTP handler for MCP token management endpoints (WC-2686308f).
 *
 *   POST   /api/mcp/tokens          — issue a new MCP token
 *   GET    /api/mcp/tokens          — list active tokens for the current profile
 *   GET    /api/mcp/tokens/starting-grant — what a new agent credential would start with (WHIT-1040)
 *   DELETE /api/mcp/tokens/{jti}    — revoke a token
 *   GET    /api/mcp/tokens/{jti}/grant — an agent credential's grant, explained (WHIT-832)
 *   PATCH  /api/mcp/tokens/{jti}/grant — change it: Off, Ask first or Allowed per permission
 *
 * All endpoints require a signed-in person (the access token cookie, or a bearer
 * access token), and each acts only on that person's own tokens, so none needs a
 * route permission (#1623). A token never does more than its owner: the scope
 * rules check it at issue and RBAC checks every call. Administration across a
 * workspace is /api/admin/mcp/tokens, on mcp:tokens:manage. The issued MCP tokens
 * are then used as Bearer tokens on POST /mcp (machine-to-machine calls from AI
 * clients).
 *
 * Post-cutover (step E): session tokens carry only profile_id / active_tenant_id.
 * The caller's profile_id and tenantId are resolved exclusively from those claims.
 */
final class McpTokenHandler
{
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly McpTokenService $mcpTokenService,
        // Validates permission entries in a requested scope (WHIT-695). Without
        // it no permission name is known, so only capability scopes are issued.
        private readonly ?PermissionRegistry $permissionRegistry = null,
        // WHIT-832: the grant screen. Whether the person holds a permission,
        // the operations an agent could be offered (for each permission's
        // effective modes), and the audit trail of every change.
        private readonly ?RoleChecker $roleChecker = null,
        /** @var (\Closure(): list<array{permission: string, readOnly: bool, agentPolicy: string}>)|null */
        private readonly ?\Closure $agentOperations = null,
        private readonly ?AuditLoggerInterface $audit = null,
        // WHIT-1892: whether the workspace makes every AI app ask.
        private readonly ?AskFirst $askFirst = null,
    ) {}

    /**
     * POST /api/mcp/tokens
     *
     * Body: {"name": string, "scope": string[], "asks"?: "chat"|"whity"|"never"}.
     * A person's own app asks before it changes anything unless `asks` is `never`
     * (WHIT-1892), and always when the workspace requires asking. Where it asks is
     * their choice too (WHIT-2352). `asksFirst` (bool) is the older form.
     * Returns 201 with {jti, token, name, scope, expires_at} on success.
     */
    /** @param array<string, mixed> $params */
    public function create(Request $request, array $params = []): Response
    {
        $claims = $this->callerClaims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }

        $body = json_decode($request->getBody(), true);
        if (!is_array($body)) {
            return Response::error('Invalid JSON body', 400);
        }

        $name  = isset($body['name']) && is_string($body['name']) ? trim($body['name']) : '';
        $scope = $body['scope'] ?? null;

        if ($name === '' || strlen($name) > 255) {
            return Response::error('name is required and must not exceed 255 characters', 422, ['code' => $name === '' ? 'key_no_name' : 'key_name_long']);
        }

        if (!is_array($scope) || $scope === []) {
            return Response::error('scope must be a non-empty array of strings', 422);
        }

        foreach ($scope as $s) {
            if (!is_string($s) || $s === '') {
                return Response::error('each scope entry must be a non-empty string', 422);
            }
        }
        /** @var list<string> $scope */
        $scope = array_values(array_unique($scope));

        // WHIT-695: scopes are enforced now, so a typo is no longer harmless —
        // an unknown name would narrow the token to nothing, and a scope with
        // no capability would open every method family.
        $known  = $this->permissionRegistry !== null ? array_keys($this->permissionRegistry->getAll()) : [];
        $errors = McpScope::issuanceErrors($scope, $known);
        if ($errors !== []) {
            return Response::error(implode('; ', $errors), 422);
        }

        // WHIT-754: an agent credential, for an AI that works unattended for
        // this person. It acts under their RBAC, narrowed by its per-permission
        // grant (`grant:` entries), and its Ask-first calls become proposals
        // they approve. Without `agent`, the token is the person's own client.
        $agent = ($body['agent'] ?? false) === true;
        if (!$agent && array_filter($scope, static fn (string $s): bool => str_starts_with($s, AgentScopeGrant::PREFIX)) !== []) {
            return Response::error('grant: entries apply to agent credentials only; set agent: true', 422);
        }

        $identity = $this->requireProfileIdentity($claims);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        // WHIT-1040 (TplAgentCredential): the starting grant is held to the
        // same rule as a later change (PATCH .../grant): each mode must be one
        // the grant screen offers this person for that permission. So an agent
        // is never issued Allowed or Ask first on a permission its issuer
        // lacks, nor Allowed on something that can't be undone; Off is always
        // possible. RBAC still checks every call either way.
        if ($agent) {
            $problems = $this->startingGrantProblems($scope, $profileId, $tenantId);
            if ($problems !== []) {
                return Response::error(implode('; ', $problems), 422, ['code' => 'grant_above_issuer']);
            }
        }

        // What the person chose, or null when they were not asked; where the
        // workspace requires asking, nobody makes a key that doesn't.
        $asks = AskFirst::chosenIn($body);
        if ($asks === false) {
            return Response::error("asks must be 'chat', 'whity' or 'never'", 422);
        }
        if ($asks === AskFirst::NEVER && $this->askFirst?->required($tenantId) === true) {
            $asks = null;
        }

        $token = $this->mcpTokenService->issue($profileId, $tenantId, $name, $scope, principalKind: $agent ? AgentScopeGrant::AGENT_KIND : 'user', asks: $agent ? null : $asks);
        ['jti' => $jti, 'exp' => $exp] = $this->extractClaims($token);

        return new Response(201, (string) json_encode([
            'jti'        => $jti,
            'token'      => $token,
            'name'       => $name,
            'scope'      => $scope,
            'agent'      => $agent,
            'asks_first' => $agent ? null : $asks !== AskFirst::NEVER,
            'asks'       => $agent ? null : $asks ?? AskFirst::CHAT,
            'expires_at' => date('c', (int) $exp),
        ], JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * GET /api/mcp/tokens
     *
     * Returns 200 with {"tokens": [...]} listing active tokens for the caller.
     *
     * @param array<string, mixed> $params
     */
    public function list(Request $request, array $params = []): Response
    {
        $claims = $this->callerClaims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }

        $identity = $this->requireProfileIdentity($claims);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        $tokens = $this->mcpTokenService->listForUser($profileId, $tenantId);

        return new Response(200, (string) json_encode([
            'tokens'             => $tokens,
            'ask_first_required' => $this->askFirst?->required($tenantId) === true,
        ], JSON_THROW_ON_ERROR), [
            'Content-Type' => 'application/json',
        ]);
    }

    /**
     * DELETE /api/mcp/tokens/{jti}
     *
     * Returns 204 on success, 404 if the JTI is unknown or belongs to another profile.
     *
     * @param array<string, mixed> $params
     */
    public function revoke(Request $request, array $params = []): Response
    {
        $claims = $this->callerClaims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }

        $jti = isset($params['jti']) && is_string($params['jti']) ? trim($params['jti']) : '';
        if ($jti === '') {
            return Response::error('jti is required', 400);
        }

        $identity = $this->requireProfileIdentity($claims);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        if (!$this->mcpTokenService->revoke($jti, $profileId, $tenantId)) {
            return Response::error('Token not found', 404);
        }

        return new Response(204, '', ['Content-Type' => 'application/json']);
    }

    /**
     * GET /api/mcp/tokens/{jti}/grant (WHIT-832)
     *
     * One of the caller's agent credentials, permission by permission: the
     * mode they set (null: the default), the modes they may set and why any is
     * withheld, and what the agent can do now with that permission's reads and
     * writes. 404 for a token that is not the caller's or not an agent's.
     *
     * @param array<string, mixed> $params
     */
    public function grant(Request $request, array $params = []): Response
    {
        $found = $this->agentCredential($request, $params);
        if ($found instanceof Response) {
            return $found;
        }
        [$token, $profileId, $tenantId] = $found;

        return Response::json(['data' => $this->presentGrant($token, $profileId, $tenantId)], 200);
    }

    /**
     * GET /api/mcp/tokens/starting-grant (WHIT-1040, TplAgentCredential)
     *
     * The grant screen's rows for an agent credential not issued yet, so the
     * person sets its starting grant before the key exists: each permission
     * they hold with the modes they may give (the default reads Allowed and
     * asks first for everything else, and nothing without undo is Allowed),
     * and the permissions an agent could use that they don't hold, which they
     * can't give. POST /api/mcp/tokens checks the chosen modes the same way.
     *
     * @param array<string, mixed> $params
     */
    public function startingGrant(Request $request, array $params = []): Response
    {
        $claims = $this->callerClaims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }
        $identity = $this->requireProfileIdentity($claims);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        $operations = $this->operations();
        $candidates = array_values(array_unique(array_column($operations, 'permission')));
        sort($candidates);
        $held = $this->held($candidates, $profileId, $tenantId);

        return Response::json(['data' => [
            'scope'       => McpScope::CAPABILITIES,
            'permissions' => (new AgentGrantView($operations))->rows(McpScope::CAPABILITIES, $held),
            'notHeld'     => array_values(array_diff($candidates, $held)),
        ]], 200);
    }

    /**
     * PATCH /api/mcp/tokens/{jti}/grant (WHIT-832)
     *
     * Body: {"<permission>": "off" | "ask" | "allow" | "default", ...}. Each
     * mode must be one the grant screen offers for that permission, so the
     * agent never gets above the person. Applies to the token the client
     * already holds, from its next call. Every change is audit-logged.
     *
     * @param array<string, mixed> $params
     */
    public function updateGrant(Request $request, array $params = []): Response
    {
        $found = $this->agentCredential($request, $params);
        if ($found instanceof Response) {
            return $found;
        }
        [$token, $profileId, $tenantId] = $found;

        $body = json_decode($request->getBody(), true);
        if (!is_array($body) || $body === [] || array_is_list($body)) {
            return Response::error('Send an object of permission => off, ask, allow or default', 422);
        }

        /** @var list<string> $scope */
        $scope  = $token['scope'];
        $before = AgentScopeGrant::fromScope($scope)->entries();
        $view   = new AgentGrantView($this->operations());
        $errors = [];
        $why    = null;
        foreach ($body as $permission => $mode) {
            $permission = (string) $permission;
            if (!is_string($mode) || !in_array($mode, [...AgentScopeGrant::MODES, 'default'], true)) {
                $errors[] = "{$permission}: the mode must be off, ask, allow or default";
                continue;
            }
            if ($mode === 'default') {
                $scope = AgentScopeGrant::withMode($scope, $permission, null);
                continue;
            }
            $choices = $view->choices($permission, $scope, $this->held([$permission], $profileId, $tenantId));
            if (!in_array($mode, $choices['modes'], true)) {
                $errors[] = "{$permission}: " . ($choices['withheld'][$mode]['message'] ?? 'not possible');
                $why ??= $choices['withheld'][$mode]['reason'] ?? null;
                continue;
            }
            $scope = AgentScopeGrant::withMode($scope, $permission, $mode);
        }
        if ($errors !== []) {
            return Response::error(implode('; ', $errors), 422, $why === null ? [] : ['code' => $why]);
        }

        $this->mcpTokenService->updateScope((string) $token['jti'], $profileId, $tenantId, $scope);
        $after = AgentScopeGrant::fromScope($scope)->entries();
        $this->audit?->record('mcp.token.grant_changed', [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $profileId,
            'target_type'   => 'mcp_token',
            'metadata'      => ['jti' => $token['jti'], 'name' => $token['name'], 'before' => $before, 'after' => $after],
        ]);

        $token['scope'] = $scope;
        return Response::json(['data' => $this->presentGrant($token, $profileId, $tenantId)], 200);
    }

    /**
     * PATCH /api/mcp/tokens/{jti}/ask-first (WHIT-1892)
     *
     * Body: {"asks": "chat"|"whity"|"never"}, or the older {"asksFirst": bool}.
     * Whether, and where, one of the caller's own apps asks before it changes
     * anything (WHIT-2352). Applies from its next call. Only a signed-in
     * person's access token passes, so no app changes this for itself.
     *
     * @param array<string, mixed> $params
     */
    public function updateAsksFirst(Request $request, array $params = []): Response
    {
        $identity = $this->requireProfileIdentity($this->callerClaims($request) ?? []);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        $jti   = isset($params['jti']) && is_string($params['jti']) ? trim($params['jti']) : '';
        $token = $jti !== '' ? $this->mcpTokenService->findActive($jti, $profileId, $tenantId) : null;
        // An agent follows its own grant.
        if ($token === null || $token['principal_kind'] !== 'user') {
            return Response::error('Connection not found', 404);
        }
        $body = json_decode($request->getBody(), true);
        $asks = is_array($body) ? AskFirst::chosenIn($body) : null;
        if (!is_string($asks)) {
            return Response::error("asks must be 'chat', 'whity' or 'never'", 422);
        }
        if ($asks === AskFirst::NEVER && $this->askFirst?->required($tenantId) === true) {
            return Response::error('This workspace makes every AI app ask first', 409, ['code' => 'ask_first_required']);
        }
        $this->mcpTokenService->setAsks($jti, $profileId, $tenantId, $asks);
        $this->audit?->record('mcp.token.ask_first_changed', [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $profileId,
            'target_type'   => 'mcp_token',
            'metadata'      => ['jti' => $jti, 'name' => $token['name'], 'before' => AskFirst::modeOf($token['asks_first'], $token['asks_how']), 'after' => $asks],
        ]);

        return Response::json(['asksFirst' => $asks !== AskFirst::NEVER, 'asks' => $asks]);
    }

    /**
     * Why a new agent credential's `grant:` entries can't be issued, one line
     * per permission, in the grant screen's words. Empty when every mode is
     * one the screen offers.
     *
     * @param list<string> $scope
     * @return list<string>
     */
    private function startingGrantProblems(array $scope, int $profileId, int $tenantId): array
    {
        $entries = AgentScopeGrant::fromScope($scope)->entries();
        // Without a role checker nothing reads as held: issue as before and
        // leave it to RBAC on every call, rather than refuse every grant.
        if ($entries === [] || $this->roleChecker === null) {
            return [];
        }

        $view     = new AgentGrantView($this->operations());
        $held     = $this->held(array_keys($entries), $profileId, $tenantId);
        $problems = [];
        foreach ($entries as $permission => $mode) {
            $choices = $view->choices((string) $permission, $scope, $held);
            if (!in_array($mode, $choices['modes'], true)) {
                $problems[] = "{$permission}: " . ($choices['withheld'][$mode]['message'] ?? 'not possible');
            }
        }

        return $problems;
    }

    /**
     * The signed-in caller: the auth cookie, or a bearer access token from a
     * client signed in with `X-Auth-Mode: token` (a native app, or a headless
     * frontend's server). Only an access token passes, so an MCP token can't
     * mint, revoke or re-grant anything.
     *
     * @return array<string, mixed>|null
     */
    private function callerClaims(Request $request): ?array
    {
        if (!SignedInPerson::is($request)) {
            return null;
        }
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims !== null) {
            return $claims;
        }
        $header = $request->getHeader('Authorization') ?? '';
        if (stripos($header, 'Bearer ') !== 0) {
            return null;
        }
        $token = trim(substr($header, 7));
        return $token !== '' ? $this->tokenValidator->validateAccessTokenFromBearer($token) : null;
    }

    /**
     * The caller's active agent credential named by the route, with who they are.
     *
     * @param array<string, mixed> $params
     * @return array{0: array<string, mixed>, 1: int, 2: int}|Response
     */
    private function agentCredential(Request $request, array $params): array|Response
    {
        $claims = $this->callerClaims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }
        $identity = $this->requireProfileIdentity($claims);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        $jti   = isset($params['jti']) && is_string($params['jti']) ? trim($params['jti']) : '';
        $token = $jti !== '' ? $this->mcpTokenService->findActive($jti, $profileId, $tenantId) : null;
        // Only the granting person sees or changes a grant; anyone else, and a
        // person's own client (no grant), reads as not found.
        if ($token === null || $token['principal_kind'] !== AgentScopeGrant::AGENT_KIND) {
            return Response::error('Agent credential not found', 404);
        }
        return [$token, $profileId, $tenantId];
    }

    /**
     * @param array<string, mixed> $token
     * @return array<string, mixed>
     */
    private function presentGrant(array $token, int $profileId, int $tenantId): array
    {
        /** @var list<string> $scope */
        $scope      = $token['scope'];
        $operations = $this->operations();
        $candidates = array_values(array_unique([
            ...array_column($operations, 'permission'),
            ...array_keys(AgentScopeGrant::fromScope($scope)->entries()),
        ]));

        return [
            'jti'         => $token['jti'],
            'name'        => $token['name'],
            'permissions' => (new AgentGrantView($operations))->rows($scope, $this->held($candidates, $profileId, $tenantId)),
        ];
    }

    /**
     * Which of $permissions the person holds in this workspace.
     *
     * @param list<string> $permissions
     * @return list<string>
     */
    private function held(array $permissions, int $profileId, int $tenantId): array
    {
        if ($this->roleChecker === null) {
            return [];
        }
        return array_values(array_filter(
            $permissions,
            fn (string $permission): bool => $this->roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId),
        ));
    }

    /** @return list<array{permission: string, readOnly: bool, agentPolicy: string}> */
    private function operations(): array
    {
        return $this->agentOperations !== null ? ($this->agentOperations)() : [];
    }

    /**
     * Resolve the caller's (profile_id, active_tenant_id) from validated claims.
     *
     * Fail closed (WC-idcut-E): post-cutover every session token carries a
     * positive-int profile_id and an int active_tenant_id. If either is absent or
     * the wrong type the caller has no usable identity — return null so the
     * endpoint answers 401 rather than defaulting to 0 (which would have keyed
     * MCP tokens to the system principal). This mirrors TokenValidator's own
     * positive-int profile_id gate as defense in depth.
     *
     * @param array<string, mixed> $claims Validated access-token claims.
     * @return array{0: int, 1: int}|null [profileId, tenantId], or null to reject.
     */
    private function requireProfileIdentity(array $claims): ?array
    {
        $profileId = $claims['profile_id'] ?? null;
        $tenantId  = $claims['active_tenant_id'] ?? null;

        if (!is_int($profileId) || $profileId <= 0 || !is_int($tenantId) || $tenantId < 0) {
            return null;
        }

        return [$profileId, $tenantId];
    }

    /**
     * Base64url-decode the JWT payload to extract jti and exp.
     *
     * @return array<string, mixed>
     */
    private function extractClaims(string $token): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            return ['jti' => null, 'exp' => null];
        }
        $payload = json_decode(
            (string) base64_decode(strtr($parts[1], '-_', '+/')),
            true
        );
        return is_array($payload) ? $payload : ['jti' => null, 'exp' => null];
    }
}
