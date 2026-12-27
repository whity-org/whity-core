<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * The AI apps people connected over MCP (WHIT-1670): see them and remove one.
 *
 * `GET /api/mcp/apps` and `DELETE /api/mcp/apps/{id}`: the person's own apps in
 * the workspace. `GET /api/admin/mcp/apps` and `DELETE /api/admin/mcp/apps/{id}`:
 * everyone's, for people who manage AI connections (`mcp:tokens:manage`).
 * Removing access keeps the app out until somebody allows it again with
 * `POST …/{id}/allow` (WHIT-2047): people only, never an app or an API key.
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
        return Response::json(['apps' => $this->shown($tenantId, $profileId, $profileId)]);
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
        return Response::json(['apps' => $this->shown($tenantId, null, (int) $profileId)]);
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

    /** @param array<string, string> $params */
    public function allowMine(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if ($tenantId === null || $profileId === null) {
            return Response::error('Sign in to a workspace first', 403);
        }
        return $this->allow($request, $params, $tenantId, $profileId, false);
    }

    /** @param array<string, string> $params */
    public function allowAny(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if (!$this->manages($tenantId, $profileId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::MCP_TOKENS_MANAGE]);
        }
        /** @var int $tenantId */
        /** @var int $profileId */
        return $this->allow($request, $params, $tenantId, $profileId, true);
    }

    /** @param array<string, string> $params */
    private function allow(Request $request, array $params, int $tenantId, int $profileId, bool $asManager): Response
    {
        $type = is_object($request->user) ? ($request->user->type ?? null) : null;
        if (ActiveApiKey::current() !== null || $type === ApiKeyGate::CLAIM_TYPE || $type === 'mcp'
            || McpCallerScope::active() !== null || $request->isAgent()) {
            return Response::error('Only a person can allow an app again', 403);
        }

        return match ($this->apps->allow(self::id($params), $tenantId, $profileId, $asManager)) {
            ConnectedApps::ALLOWED   => Response::json(['allowed' => true]),
            ConnectedApps::IS_A_KEY  => Response::error('A removed key stays out. Make a new key for the app.', 409),
            ConnectedApps::NOT_YOURS => Response::error($asManager
                ? 'The person who uses this app removed it. Only they can allow it again.'
                : 'An administrator removed this app. Ask them to allow it again.', 403),
            default                  => Response::error('No such app, or it has access already', 404),
        };
    }

    /**
     * The apps, each with whether the reader may allow it again on this list.
     *
     * @return list<array<string, mixed>>
     */
    private function shown(int $tenantId, ?int $profileId, int $readerId): array
    {
        return array_map(static fn (array $app): array => $app + [
            'canAllow' => $app['revokedAt'] !== null && !$app['isKey']
                && ($app['revokedBy'] === ConnectedApps::BY_ADMIN ? $profileId === null : $app['personId'] === $readerId),
        ], $this->apps->list($tenantId, $profileId));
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
