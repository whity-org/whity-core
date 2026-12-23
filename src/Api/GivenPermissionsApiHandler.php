<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * Giving a role one of the permissions an administrator may give without
 * holding it ({@see RoleGrantGuard::GIVEN_ON_PURPOSE}, WHIT-1778, AP.21):
 *
 *   GET  /api/v1/roles/{id}/given-permissions                → which, whether the role has it, and whether it is yours too
 *   POST /api/v1/roles/{id}/given-permissions/identity-check → { permission }: start "Confirm it's you"
 *   POST /api/v1/roles/{id}/given-permissions                → { permission, code }: give it
 *
 * It is a door of its own so that every other way to change a role keeps the
 * plain rule, "you can only give what you hold". This one is for a signed-in
 * person, in the workspace they work in, for one of its own roles. No
 * permission slug on the routes, so agents, connected apps and API keys can't
 * reach them, and {@see self::enter()} refuses them again. Taking the
 * permission away is the ordinary `DELETE /api/roles/{id}/permissions`.
 *
 * Never a private role, nor one a private role inherits from: those are for
 * people who don't work here.
 *
 * No audit entry, no permission: both are written together or not at all.
 */
final class GivenPermissionsApiHandler
{
    public const AUDIT_ACTION = 'role.permission_given';

    public function __construct(
        private readonly PDO $db,
        private readonly RoleChecker $roles,
        private readonly RoleGrantGuard $guard,
        private readonly HookManager $hooks,
        private readonly AuditLogger $audit,
        private readonly ?GatedApproval $gate = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $entered = $this->enter($request, $params);
        if ($entered instanceof Response) {
            return $entered;
        }
        [$tenantId, $me, $role] = $entered;
        $has = $this->roles->getEffectivePermissionsForRole($role['id'], $tenantId);

        return Response::json(['data' => [
            'permissions' => array_map(
                static fn (string $permission): array => ['name' => $permission, 'has' => in_array($permission, $has, true)],
                RoleGrantGuard::GIVEN_ON_PURPOSE
            ),
            'yours' => $this->isMine($tenantId, $me, $role),
            'private' => $role['private'],
        ]])->withHeaders(['Cache-Control' => 'no-store']);
    }

    /** @param array<string, string> $params */
    public function identityCheck(Request $request, array $params = []): Response
    {
        $asked = $this->asked($request, $params);

        return $asked instanceof Response
            ? $asked
            : GatedApprovalHttp::start($this->gate, $asked[0], $asked[1], GatedApproval::ROLE_PERMISSION, self::subject($asked[2]['id'], $asked[3]));
    }

    /** @param array<string, string> $params */
    public function give(Request $request, array $params = []): Response
    {
        $asked = $this->asked($request, $params);
        if ($asked instanceof Response) {
            return $asked;
        }
        [$tenantId, $me, $role, $permission] = $asked;
        $method = GatedApprovalHttp::confirm($this->gate, $tenantId, $me, GatedApproval::ROLE_PERMISSION, self::subject($role['id'], $permission), JsonBody::parsed($request));
        if ($method instanceof Response) {
            return $method;
        }

        $changes = ['permissions' => [$permission], 'permissionsChange' => 'grant'];
        try {
            $this->hooks->dispatch('role.updating', ['id' => $role['id'], 'changes' => $changes, 'tenant_id' => $tenantId]);
            $this->write($tenantId, $me, $role, $permission, $method);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[GivenPermissionsApiHandler] not given', $e);

            return Response::error('That did not work, so nothing changed. Please try again.', 500);
        }
        RoleChecker::clearCache();
        $this->hooks->dispatch('role.updated', ['id' => $role['id'], 'changes' => $changes, 'tenant_id' => $tenantId]);

        return $this->show($request, $params);
    }

    /** @param array{id: int, name: string, private: bool, heirs: list<string>} $role */
    private function write(int $tenantId, int $me, array $role, string $permission, string $method): void
    {
        $held = $this->roles->hasPermissionForProfile($me, $permission, $tenantId);
        $mine = $this->isMine($tenantId, $me, $role);
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT r.id, p.id, NOW() FROM roles r JOIN permissions p ON p.name = :permission
                  WHERE r.id = :role AND r.tenant_id = :tenant
                    AND NOT EXISTS (SELECT 1 FROM role_permissions had WHERE had.role_id = r.id AND had.permission_id = p.id)'
            );
            $stmt->execute([':permission' => $permission, ':role' => $role['id'], ':tenant' => $tenantId]);
            if ($stmt->rowCount() === 1) {
                $before = $this->entries($tenantId, $role['id']);
                $this->audit->record(self::AUDIT_ACTION, [
                    'tenant_id' => $tenantId,
                    'actor_user_id' => $me,
                    'target_type' => 'role',
                    'target_id' => $role['id'],
                    'metadata' => ['role' => $role['name'], 'permission' => $permission, 'giver_held_it' => $held, 'givers_own_role' => $mine, 'identity_check' => $method],
                ]);
                // The logger never throws; here the entry is part of the act.
                if ($this->entries($tenantId, $role['id']) !== $before + 1) {
                    throw new \RuntimeException('The audit entry was not written.');
                }
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    private function entries(int $tenantId, int $roleId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id = :tenant AND action = :action AND target_type = 'role' AND target_id = :role");
        $stmt->execute([':tenant' => $tenantId, ':action' => self::AUDIT_ACTION, ':role' => $roleId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Who asks, for which role and which permission, all of it allowed.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int, 2: array{id: int, name: string, private: bool, heirs: list<string>}, 3: string}|Response
     */
    private function asked(Request $request, array $params): array|Response
    {
        $entered = $this->enter($request, $params);
        if ($entered instanceof Response) {
            return $entered;
        }
        $permission = JsonBody::parsed($request)['permission'] ?? null;
        if (!is_string($permission) || !$this->guard->mayGiveOnPurpose($entered[1], $entered[0], $permission)) {
            return RoleGrantGuard::refusal(is_string($permission) ? [$permission] : [], 'You can only grant permissions you hold');
        }
        if ($entered[2]['private']) {
            return Response::error('This role, or one that builds on it, is for people who don\'t work here. Choose another role.', 409, ['code' => 'private_role']);
        }

        return [...$entered, $permission];
    }

    /**
     * A signed-in person who may change roles and settings here, and the role.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int, 2: array{id: int, name: string, private: bool, heirs: list<string>}}|Response
     */
    private function enter(Request $request, array $params): array|Response
    {
        $user = $request->user;
        $tenantId = TenantContext::getTenantId();
        $me = is_object($user) ? ($user->profile_id ?? null) : null;
        if (!is_object($user) || $tenantId === null || !is_int($me) || $me <= 0) {
            return Response::error('Unauthenticated', 401);
        }
        if (($user->type ?? 'access') !== 'access' || ($user->principal_kind ?? null) === McpPrincipal::KIND_AGENT
            || $request->isAgent() || McpCallerScope::active() !== null || ActiveApiKey::current() !== null) {
            return Response::error('Only a person signed in to Whity can do this.', 403, ['code' => 'person_only']);
        }
        if (!$this->guard->mayGive($me, $tenantId)) {
            return Response::error('Only somebody who may change roles and settings can do this.', 403);
        }
        $role = $this->role($tenantId, (int) ($params['id'] ?? 0));

        return $role === null ? Response::error('Role not found', 404) : [$tenantId, $me, $role];
    }

    /**
     * One of this workspace's own roles, never one shared by all workspaces.
     * `heirs`: the roles that inherit from it. `private`: it or an heir is.
     *
     * @return array{id: int, name: string, private: bool, heirs: list<string>}|null
     */
    private function role(int $tenantId, int $roleId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, name, parent_id, private_set_by FROM roles WHERE tenant_id = :tenant');
        $stmt->execute([':tenant' => $tenantId]);
        $all = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'id');
        if (!isset($all[$roleId])) {
            return null;
        }
        $family = [$roleId => $all[$roleId]];
        do {
            $before = count($family);
            foreach ($all as $id => $row) {
                if ($row['parent_id'] !== null && isset($family[(int) $row['parent_id']])) {
                    $family[$id] = $row;
                }
            }
        } while (count($family) > $before);
        $private = array_filter($family, static fn (array $row): bool => $row['private_set_by'] !== null) !== [];
        unset($family[$roleId]);

        return ['id' => $roleId, 'name' => (string) $all[$roleId]['name'], 'private' => $private, 'heirs' => array_values(array_map(static fn (array $row): string => (string) $row['name'], $family))];
    }

    /** @param array{id: int, name: string, private: bool, heirs: list<string>} $role */
    private function isMine(int $tenantId, int $me, array $role): bool
    {
        return array_intersect([$role['name'], ...$role['heirs']], $this->roles->getEffectiveRolesForProfile($me, $tenantId)) !== [];
    }

    private static function subject(int $roleId, string $permission): string
    {
        return $roleId . ':' . $permission;
    }
}
