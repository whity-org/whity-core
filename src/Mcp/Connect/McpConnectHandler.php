<?php

declare(strict_types=1);

namespace Whity\Mcp\Connect;

use Whity\Auth\TokenValidator;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\Tools\ToolsListHandler;

/**
 * What the "Connect an AI app" wizard needs from the server (WHIT-697).
 *
 *   GET  /api/mcp/connect          — where to connect, whether it can work yet,
 *                                    and the scopes behind each plain-language preset
 *   POST /api/mcp/connect/preview  — the tools an app holding a given scope would
 *                                    see, for the caller, before any token exists
 *   GET  /api/mcp/connect/sign-ins/{app} — how often an app that signs in has
 *                                    connected for the caller, per workspace (WHIT-1528)
 *
 * Neither has a route permission, like token issuance, where the wizard ends: a
 * person connects their own AI app (#1623). The info is the workspace's settings
 * and the permission catalogue, and the preview runs the tools/list filter for the
 * caller, so it shows only what they could already do.
 *
 * The presets are built here, not in the UI, because they are lists of
 * permission names and only the server knows which exist. A preset is a starting
 * point the UI shows the user, who still sees and confirms the scope it issues.
 *
 * Worker-safe: no request state is kept on the instance.
 */
final class McpConnectHandler
{
    /**
     * @param \Closure(int): bool $tenantMcpEnabled The same check the MCP transport applies.
     * @param string|null         $endpoint         The public MCP URL, or null when the
     *                                              deployment does not know its own address.
     * @param SignInConnections|null $signIns       Null when apps cannot sign in here (no
     *                                              authorization server is configured).
     * @param (\Closure(): bool)|null $signInOn     WHIT-1623: whether an authorization server
     *                                              is configured now, when that can change
     *                                              while the worker runs. Null: always, given
     *                                              $signIns.
     */
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly ToolsListHandler $toolsListHandler,
        private readonly PermissionRegistry $permissionRegistry,
        private readonly \Closure $tenantMcpEnabled,
        private readonly bool $serverEnabled,
        private readonly ?string $endpoint,
        private readonly ?SignInConnections $signIns = null,
        private readonly ?\Closure $signInOn = null,
        // WHIT-1892: whether the workspace makes every AI app ask.
        private readonly ?\Whity\Mcp\Auth\AskFirst $askFirst = null,
    ) {}

    private function signInAvailable(): bool
    {
        return $this->signIns !== null && ($this->signInOn === null || ($this->signInOn)());
    }

    /**
     * The endpoint for an APP_URL, or null when it is unset.
     */
    public static function endpointFor(string $appUrl): ?string
    {
        $appUrl = rtrim(trim($appUrl), '/');
        return $appUrl === '' ? null : $appUrl . '/mcp';
    }

    /** @param array<string, mixed> $params */
    public function info(Request $request, array $params = []): Response
    {
        $identity = $this->identity($request);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [, $tenantId] = $identity;

        $known = array_keys($this->permissionRegistry->getAll());
        sort($known);

        $reads    = array_values(array_filter($known, static fn (string $p): bool => str_ends_with($p, ':read')));
        $areas    = [];
        foreach ($known as $permission) {
            $areas[strstr($permission, ':', true) ?: $permission][] = $permission;
        }
        ksort($areas);

        return Response::json([
            'endpoint'      => $this->endpoint,
            'serverEnabled' => $this->serverEnabled,
            'tenantEnabled' => ($this->tenantMcpEnabled)($tenantId),
            'signIn'        => $this->signInAvailable(),
            'askFirstRequired' => $this->askFirst?->required($tenantId) === true,
            'presets'       => [
                'everything' => McpScope::CAPABILITIES,
                // Without a single read permission this preset would carry no
                // permission entry, and a scope with none is not narrowed at all.
                'readOnly'   => $reads === [] ? null : [...McpScope::CAPABILITIES, ...$reads],
            ],
            'areas' => array_map(
                static fn (string $area, array $permissions): array => ['area' => $area, 'permissions' => $permissions],
                array_keys($areas),
                array_values($areas),
            ),
        ], 200);
    }

    /** @param array<string, mixed> $params */
    public function preview(Request $request, array $params = []): Response
    {
        $identity = $this->identity($request);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $tenantId] = $identity;

        $body  = json_decode($request->getBody(), true);
        $scope = is_array($body) ? ($body['scope'] ?? null) : null;
        if (!is_array($scope) || $scope === [] || array_filter($scope, static fn (mixed $s): bool => !is_string($s) || $s === '') !== []) {
            return Response::error('scope must be a non-empty array of strings', 422);
        }
        /** @var list<string> $scope */
        $scope = array_values(array_unique($scope));

        // The same rules issuance applies, so a preview never shows a scope
        // the next step would refuse to issue.
        $errors = McpScope::issuanceErrors($scope, array_keys($this->permissionRegistry->getAll()));
        if ($errors !== []) {
            return Response::error(implode('; ', $errors), 422);
        }

        $principal = new McpPrincipal(
            profileId: $profileId,
            userId: $profileId,
            tenantId: $tenantId,
            principalKind: 'preview',
            scope: $scope,
            jti: 'preview',
        );

        $tools = array_map(
            static function (array $tool): array {
                $plain = \Whity\Mcp\Tools\ToolCatalogue::describe($tool);

                return [
                    'name'        => (string) ($tool['name'] ?? ''),
                    'description' => (string) ($tool['description'] ?? ''),
                    'plainName'   => $plain['plainName'],
                    'plainNameAr' => $plain['plainNameAr'],
                ];
            },
            $this->toolsListHandler->listFor($principal, $tenantId),
        );

        return Response::json(['tools' => $tools], 200);
    }

    /**
     * The wizard asks when it opens and again until a count moves. Every workspace
     * of the caller, not the open one: they pick the workspace while signing in.
     *
     * @param array<string, mixed> $params
     */
    public function signIns(Request $request, array $params = []): Response
    {
        $identity = $this->identity($request);
        if ($identity === null) {
            return Response::error('Unauthenticated', 401);
        }
        $app = is_string($params['app'] ?? null) ? $params['app'] : '';
        if ($this->signIns === null || !$this->signInAvailable() || !SignInConnections::knows($app)) {
            return Response::error('Not found', 404);
        }

        return Response::json([
            'workspaces' => $this->signIns->of($identity[0], $app),
            // WHIT-1532: sign-ins with one connection for all the person's workspaces.
            'all'        => $this->signIns->allOf($identity[0], $app),
        ], 200)
            ->withHeaders(['Cache-Control' => 'no-store']);
    }

    /**
     * The caller's (profile_id, active_tenant_id), failing closed like
     * McpTokenHandler: no usable identity is a 401, never the system principal.
     *
     * @return array{0: int, 1: int}|null
     */
    private function identity(Request $request): ?array
    {
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims === null) {
            $header = $request->getHeader('Authorization') ?? '';
            $token  = stripos($header, 'Bearer ') === 0 ? trim(substr($header, 7)) : '';
            $claims = $token !== '' ? $this->tokenValidator->validateAccessTokenFromBearer($token) : null;
        }
        if ($claims === null) {
            return null;
        }
        $profileId = $claims['profile_id'] ?? null;
        $tenantId  = $claims['active_tenant_id'] ?? null;
        if (!is_int($profileId) || $profileId <= 0 || !is_int($tenantId) || $tenantId < 0) {
            return null;
        }
        return [$profileId, $tenantId];
    }
}
