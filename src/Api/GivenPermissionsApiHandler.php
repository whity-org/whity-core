<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\RBAC\StaffOnlyPermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Validation\Field;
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
 *   POST /api/v1/roles/{id}/given-permissions/people/identity-check → { profile_ids } or { email }: start it for these people
 *   POST /api/v1/roles/{id}/given-permissions/people                → the same with { code }: put them in the role (WHIT-1780)
 *
 * It is a door of its own so that every other way to change a role keeps the
 * plain rule, "you can only give what you hold". This one is for a signed-in
 * person, in the workspace they work in, for one of its own roles. No
 * permission slug on the routes, so agents, connected apps and API keys can't
 * reach them, and {@see self::enter()} refuses them again. Taking the
 * permission away is the ordinary `DELETE /api/roles/{id}/permissions`.
 *
 * Never a private role, nor one a private role builds on
 * ({@see StaffOnlyPermissions}).
 *
 * People are put in such a role here for the same reason: the code would protect
 * nothing if a borrowed session could then add itself, or an address, to the
 * role. The code is for exactly these people. They keep the role they have and
 * get this one besides, by the ordinary routes' own code, with all its checks.
 *
 * No audit entry, no permission and no person: written together or not at all.
 */
final class GivenPermissionsApiHandler
{
    public const AUDIT_ACTION = 'role.permission_given';
    public const AUDIT_PERSON = 'role.visit_records_person_added';

    /** People one code may add at once. */
    private const MAX_PEOPLE = 100;

    private ?UsersApiHandler $users = null;
    private ?InvitationsApiHandler $invitations = null;

    public function __construct(
        private readonly PDO $db,
        private readonly RoleChecker $roles,
        private readonly RoleGrantGuard $guard,
        private readonly HookManager $hooks,
        private readonly AuditLogger $audit,
        private readonly ?GatedApproval $gate = null,
    ) {
    }

    /** Both made with {@see RoleGrantGuard::afterConfirming()}, and used nowhere else. */
    public function usePeople(UsersApiHandler $users, InvitationsApiHandler $invitations): void
    {
        $this->users = $users;
        $this->invitations = $invitations;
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
                $this->record(self::AUDIT_ACTION, $tenantId, $me, $role, ['permission' => $permission, 'giver_held_it' => $held, 'givers_own_role' => $mine, 'identity_check' => $method]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /** @param array<string, string> $params */
    public function peopleIdentityCheck(Request $request, array $params = []): Response
    {
        $asked = $this->askedPeople($request, $params);

        return $asked instanceof Response
            ? $asked
            : GatedApprovalHttp::start($this->gate, $asked[0], $asked[1], GatedApproval::ROLE_PEOPLE, self::peopleSubject($asked[2]['id'], $asked[3], $asked[4]));
    }

    /** @param array<string, string> $params */
    public function addPeople(Request $request, array $params = []): Response
    {
        $asked = $this->askedPeople($request, $params);
        if ($asked instanceof Response) {
            return $asked;
        }
        [$tenantId, $me, $role, $people, $email] = $asked;
        [$users, $invitations] = [$this->users, $this->invitations];
        if ($users === null || $invitations === null) {
            return Response::error('Adding people is not available', 503);
        }
        $method = GatedApprovalHttp::confirm($this->gate, $tenantId, $me, GatedApproval::ROLE_PEOPLE, self::peopleSubject($role['id'], $people, $email), JsonBody::parsed($request));
        if ($method instanceof Response) {
            return $method;
        }

        $held = $this->guard->roleNotHeld($me, $tenantId, $role['id']) === [];
        $send = null;
        $this->db->beginTransaction();
        try {
            // The system workspace has to say it means itself.
            $here = $tenantId === 0 ? ['tenant_id' => 0] : [];
            foreach ($people as $profileId => $name) {
                $added = $users->addMembership(self::as($request, ['role_id' => $role['id']] + $here), ['id' => (string) $profileId]);
                if ($added->getStatusCode() >= 400) {
                    $this->db->rollBack();
                    RoleChecker::clearCache();

                    return $added;
                }
                if ($added->getStatusCode() === 201) {
                    $this->record(self::AUDIT_PERSON, $tenantId, $me, $role, ['profile_id' => $profileId, 'person' => $name, 'adder_held_it' => $held, 'themselves' => $profileId === $me, 'identity_check' => $method]);
                }
            }
            if ($email !== null) {
                [$invited, $send] = $invitations->prepare(self::as($request, ['email' => $email, 'role_id' => $role['id']]), [], true);
                if ($send === null) {
                    $this->db->rollBack();

                    return $invited;
                }
                $this->record(self::AUDIT_PERSON, $tenantId, $me, $role, ['invited' => $email, 'adder_held_it' => $held, 'themselves' => false, 'identity_check' => $method]);
            }
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            RoleChecker::clearCache();
            ScrubbedErrorLog::failure('[GivenPermissionsApiHandler] nobody added', $e);

            return Response::error('That did not work, so nobody was added. Please try again.', 500);
        }
        RoleChecker::clearCache();
        // Only now: a link must never lead to an invitation that was not saved.
        $sent = $send === null ? [] : $send();

        return Response::json(['data' => ['added' => count($people), 'invited' => $email, 'delivery' => $sent['delivery'] ?? null, 'link' => $sent['link'] ?? null]]);
    }

    /**
     * Who asks, for which role, and whom: names by profile id, or an address.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int, 2: array{id: int, name: string, private: bool, heirs: list<string>}, 3: array<int, string>, 4: ?string}|Response
     */
    private function askedPeople(Request $request, array $params): array|Response
    {
        $entered = $this->enter($request, $params);
        if ($entered instanceof Response) {
            return $entered;
        }
        [$tenantId, $me, $role] = $entered;
        if (!$this->roles->hasPermissionForProfile($me, CorePermissions::USERS_WRITE, $tenantId)) {
            return Response::error('Only somebody who may change people can do this.', 403);
        }
        if (array_intersect(RoleGrantGuard::GIVEN_ON_PURPOSE, $this->roles->getEffectivePermissionsForRole($role['id'], $tenantId)) === []) {
            return Response::error('This role doesn\'t open visit records. Add people to it the usual way.', 409, ['code' => 'not_needed']);
        }
        $missing = $this->guard->afterConfirming()->roleNotHeld($me, $tenantId, $role['id']);
        if ($missing !== []) {
            return RoleGrantGuard::refusal($missing);
        }

        $body = JsonBody::parsed($request);
        $ids = $body['profile_ids'] ?? [];
        $email = is_string($body['email'] ?? null) ? strtolower(trim($body['email'])) : null;
        if ($email !== null && ($ids !== [] || !Field::isEmail($email) || strlen($email) > 255)) {
            return Response::error('Choose people, or give one valid email address', 422, ['code' => 'who']);
        }
        if (!is_array($ids) || ($email === null && $ids === []) || count($ids) > self::MAX_PEOPLE || array_filter($ids, 'is_int') !== $ids) {
            return Response::error('Choose between 1 and ' . self::MAX_PEOPLE . ' people, or give one email address', 422, ['code' => 'who']);
        }
        $people = [];
        foreach ($ids as $id) {
            $name = $this->staffName($id, $tenantId);
            if ($name === null) {
                return Response::error('Only people who work in this workspace can be added.', 422, ['code' => 'not_staff']);
            }
            $people[$id] = $name;
        }
        ksort($people);

        return [$tenantId, $me, $role, $people, $email];
    }

    /** The name of somebody who works here; null for a customer, a private person or a stranger. */
    private function staffName(int $profileId, int $tenantId): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT p.display_name FROM memberships m JOIN profiles p ON p.id = m.profile_id
              WHERE m.profile_id = :profile AND m.tenant_id = :tenant AND m.status = 'active' AND m.kind <> 'customer'"
        );
        $stmt->execute([':profile' => $profileId, ':tenant' => $tenantId]);
        $name = $stmt->fetchColumn();

        return $name === false || PrivatePeople::includes($this->db, $profileId, $tenantId) ? null : (string) $name;
    }

    /** @param array<string, mixed> $body the same person's request, with another body */
    private static function as(Request $request, array $body): Request
    {
        $inner = new Request('POST', $request->getPath(), $request->getHeaders(), (string) json_encode($body));
        $inner->user = $request->user;

        return $inner;
    }

    /** @param array<int, string> $people */
    private static function peopleSubject(int $roleId, array $people, ?string $email): string
    {
        return $roleId . '-' . substr(hash('sha256', $email ?? implode(',', array_keys($people))), 0, 32);
    }

    /**
     * An entry that is part of the act: the logger never throws, so look.
     *
     * @param array{id: int, name: string, private: bool, heirs: list<string>} $role
     * @param array<string, mixed> $metadata
     */
    private function record(string $action, int $tenantId, int $me, array $role, array $metadata): void
    {
        $before = $this->entries($action, $tenantId, $role['id']);
        $this->audit->record($action, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $me,
            'target_type' => 'role',
            'target_id' => $role['id'],
            'metadata' => ['role' => $role['name']] + $metadata,
        ]);
        if ($this->entries($action, $tenantId, $role['id']) !== $before + 1) {
            throw new \RuntimeException('The audit entry was not written.');
        }
    }

    private function entries(string $action, int $tenantId, int $roleId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id = :tenant AND action = :action AND target_type = 'role' AND target_id = :role");
        $stmt->execute([':tenant' => $tenantId, ':action' => $action, ':role' => $roleId]);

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
            return StaffOnlyPermissions::refusal();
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
        if (!self::isSignedInPerson($request)) {
            return Response::error('Only a person signed in to Whity can do this.', 403, ['code' => 'person_only']);
        }
        if (!$this->guard->mayGive($me, $tenantId)) {
            return Response::error('Only somebody who may change roles and settings can do this.', 403);
        }
        $role = $this->role($tenantId, (int) ($params['id'] ?? 0));

        return $role === null ? Response::error('Role not found', 404) : [$tenantId, $me, $role];
    }

    /** A person in Whity itself: never an agent, a connected app or an API key. */
    public static function isSignedInPerson(Request $request): bool
    {
        $user = $request->user;

        return is_object($user) && ($user->type ?? 'access') === 'access'
            && ($user->principal_kind ?? null) !== McpPrincipal::KIND_AGENT
            && !$request->isAgent() && McpCallerScope::active() === null && ActiveApiKey::current() === null;
    }

    /**
     * One of this workspace's own roles, never one shared by all workspaces.
     * `heirs`: the roles that inherit from it. `private`: it or an heir is.
     *
     * @return array{id: int, name: string, private: bool, heirs: list<string>}|null
     */
    private function role(int $tenantId, int $roleId): ?array
    {
        $stmt = $this->db->prepare('SELECT name FROM roles WHERE id = :id AND tenant_id = :tenant');
        $stmt->execute([':id' => $roleId, ':tenant' => $tenantId]);
        $name = $stmt->fetchColumn();
        if (!is_string($name)) {
            return null;
        }
        $staffOnly = new StaffOnlyPermissions($this->db);

        return ['id' => $roleId, 'name' => $name, 'private' => $staffOnly->reachesPrivate($roleId), 'heirs' => array_column($staffOnly->heirs($roleId), 'name')];
    }

    /** @param array{id: int, name: string, private: bool, heirs: list<string>} $role */
    private function isMine(int $tenantId, int $me, array $role): bool
    {
        return array_intersect([$role['name'], ...$role['heirs']], $this->roles->getEffectiveRolesForProfile($me, $tenantId)) !== [];
    }

    private static function subject(int $roleId, string $permission): string
    {
        // Letters, digits, - and _ only: GatedApproval::isPurpose().
        return $roleId . '-' . str_replace(':', '-', $permission);
    }
}
