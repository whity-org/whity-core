<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AskFirst;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\SignedInPerson;

/**
 * The AI apps people connected over MCP (WHIT-1670): see them and remove one.
 *
 * `GET /api/mcp/apps` and `DELETE /api/mcp/apps/{id}`: the person's own apps in
 * the workspace. `GET /api/admin/mcp/apps` and `DELETE /api/admin/mcp/apps/{id}`:
 * everyone's, for people who manage AI connections (`mcp:tokens:manage`).
 * Removing access keeps the app out until somebody allows it again with
 * `POST …/{id}/allow` (WHIT-2047): people only, never an app or an API key.
 *
 * WHIT-1892: `PATCH /api/mcp/apps/{id}` sets whether the person's own app asks
 * before it changes anything, and `GET`/`PUT /api/admin/mcp/ask-first` whether
 * the workspace makes every AI app ask. Only a signed-in person sets either: an
 * app, an agent or an API key is refused.
 */
final class ConnectedAppsApiHandler
{
    public function __construct(
        private readonly ConnectedApps $apps,
        private readonly RoleChecker $roleChecker,
        // WHIT-1892: whether the workspace makes every AI app ask.
        private readonly ?AskFirst $askFirst = null,
        private readonly ?AuditLoggerInterface $audit = null,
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
    public function updateMine(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if ($tenantId === null || $profileId === null || !SignedInPerson::is($request)) {
            return Response::error('Sign in to a workspace first', 403);
        }
        $body = json_decode($request->getBody(), true);
        $asks = is_array($body) ? AskFirst::chosenIn($body) : null;
        if (!is_string($asks)) {
            return Response::error("asks must be 'chat', 'whity' or 'never'", 422);
        }
        if ($asks === AskFirst::NEVER && $this->askFirst?->required($tenantId) === true) {
            return Response::error('This workspace makes every AI app ask first', 409, ['code' => 'ask_first_required']);
        }
        $changed = $this->apps->setAsks(self::id($params), $tenantId, $profileId, $asks);
        if ($changed === null) {
            return Response::error('No such app, or its access was removed', 404);
        }
        $this->audit?->record('mcp.app.ask_first_changed', [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $profileId,
            'target_type'   => 'mcp_app',
            'target_id'     => self::id($params),
            'metadata'      => $changed + ['after' => $asks],
        ]);

        return Response::json(['asksFirst' => $asks !== AskFirst::NEVER, 'asks' => $asks]);
    }

    /** @param array<string, string> $params */
    public function requirement(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if (!$this->manages($tenantId, $profileId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::MCP_TOKENS_MANAGE]);
        }

        return Response::json(['required' => $this->askFirst?->required($tenantId) === true]);
    }

    /** @param array<string, string> $params */
    public function updateRequirement(Request $request, array $params = []): Response
    {
        [$tenantId, $profileId] = self::caller($request);
        if (!SignedInPerson::is($request) || !$this->manages($tenantId, $profileId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::MCP_TOKENS_MANAGE]);
        }
        $required = self::flag($request, 'required');
        if ($required === null || $this->askFirst === null) {
            return Response::error('required must be true or false', 422);
        }
        $before = $this->askFirst->required($tenantId);
        $this->askFirst->require($tenantId, $required);
        $this->audit?->record('mcp.ask_first_required_changed', [
            'tenant_id'     => $tenantId,
            'actor_user_id' => $profileId,
            'target_type'   => 'tenant',
            'target_id'     => $tenantId,
            'metadata'      => ['before' => $before, 'after' => $required],
        ]);

        return Response::json(['required' => $required]);
    }

    private static function flag(Request $request, string $name): ?bool
    {
        $body = json_decode($request->getBody(), true);
        $flag = is_array($body) ? ($body[$name] ?? null) : null;

        return is_bool($flag) ? $flag : null;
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
        if (!SignedInPerson::is($request)) {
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
