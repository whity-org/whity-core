<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\ConnectedApps;

/**
 * The AI apps people connected over MCP (WHIT-1670): see them and remove one.
 *
 * `GET /api/mcp/apps` and `DELETE /api/mcp/apps/{id}`: the person's own apps in
 * the workspace. `GET /api/admin/mcp/apps` and `DELETE /api/admin/mcp/apps/{id}`:
 * everyone's, for people who manage AI connections (`mcp:tokens:manage`).
 * Removing access refuses the app's current tokens; it can sign in again.
 */
final class ConnectedAppsApiHandler
{
    public function __construct(
        private readonly ConnectedApps $apps,
        private readonly RoleChecker $roleChecker,
    ) {
    }

    /** @param array<string, string> $params */
    public function listMine(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if ($tenantId === null || $profileId === null) {
            return Response::error('Sign in to a workspace first', 403);
        }
        return Response::json(['apps' => $this->apps->list($tenantId, $profileId)]);
    }

    /** @param array<string, string> $params */
    public function revokeMine(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if ($tenantId === null || $profileId === null) {
            return Response::error('Sign in to a workspace first', 403);
        }
        return $this->apps->revoke(self::id($params), $tenantId, $profileId, $profileId)
            ? Response::json(['revoked' => true])
            : Response::error('No such app, or its access was already removed', 404);
    }

    /** @param array<string, string> $params */
    public function listAll(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if (!$this->manages($tenantId, $profileId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::MCP_TOKENS_MANAGE]);
        }
        /** @var int $tenantId */
        return Response::json(['apps' => $this->apps->list($tenantId, null)]);
    }

    /** @param array<string, string> $params */
    public function revokeAny(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if (!$this->manages($tenantId, $profileId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::MCP_TOKENS_MANAGE]);
        }
        /** @var int $tenantId */
        /** @var int $profileId */
        return $this->apps->revoke(self::id($params), $tenantId, null, $profileId)
            ? Response::json(['revoked' => true])
            : Response::error('No such app, or its access was already removed', 404);
    }

    /** @phpstan-assert-if-true !null $tenantId */
    private function manages(?int $tenantId, ?int $profileId): bool
    {
        return $tenantId !== null && $profileId !== null
            && $this->roleChecker->hasPermissionForProfile($profileId, CorePermissions::MCP_TOKENS_MANAGE, $tenantId);
    }

    /** @return array{0: int|null, 1: int|null} */
    private static function caller(Request $request): array
    {
        $tenantId = TenantContext::getTenantId();
        $actor    = $request->user;
        $profile  = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        return [$tenantId === null || $tenantId === 0 ? null : $tenantId, $profile];
    }

    /** @param array<string, string> $params */
    private static function id(array $params): int
    {
        $id = $params['id'] ?? '';
        return ctype_digit($id) ? (int) $id : 0;
    }
}
