<?php

declare(strict_types=1);

namespace Whity\Auth;

use Psr\Log\LoggerInterface;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Delegation\DelegationReach;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Database\Database;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * Role Checker for verifying user roles and permissions from the database.
 *
 * Queries profile roles and permissions from the database and verifies whether a
 * profile holds a specific role or permission. Authorization is always tenant
 * scoped: every public check ({@see self::hasRoleForProfile()},
 * {@see self::hasPermissionForProfile()}, {@see self::getEffectiveRolesForProfile()})
 * takes the resolved tenant id so that grants reached through tenant-scoped
 * organizational units can never leak across tenant boundaries.
 *
 * Membership-aware permission model (WC-bc07b6de)
 * ------------------------------------------------
 * Effective permissions are resolved from the caller's MEMBERSHIP in the ACTIVE
 * tenant. A caller identified by (profile_id, active_tenant_id) maps to exactly
 * one `memberships` row (UNIQUE(profile_id, tenant_id)), which carries the
 * `role_id` and optional `ou_id` for that tenant. The same profile can be admin
 * in tenant A and read-only in tenant B — permissions are strictly per-membership.
 *
 * Primary API (the only API — the legacy user_id-based methods were removed by
 * the identity hard cutover, WC-idcut-F, when the `users` table was retired):
 *   - {@see self::hasPermissionForProfile()} — membership-aware permission check.
 *   - {@see self::hasRoleForProfile()} — membership-aware role check.
 *   - {@see self::getEffectivePermissionsForProfile()} — full resolution set.
 *
 * Effective-roles model (WC-54)
 * -----------------------------
 * A caller's EFFECTIVE role set is the UNION of:
 *  1. Their DIRECT role (from `memberships.role_id`).
 *  2. Every role assigned to the organizational unit the caller belongs to
 *     (`memberships.ou_id`), AND every role assigned to that OU's ANCESTORS —
 *     the chain of `organizational_units.parent_id` walked UP to the root.
 *     A caller in a child OU therefore inherits the roles granted to every OU
 *     above it. All OU role lookups are filtered by
 *     `ou_role_assignments.tenant_id = :tenantId`, so an OU role assigned in
 *     tenant A never grants anything in tenant B.
 *
 * The caller's EFFECTIVE PERMISSION set is then the union of the
 * hierarchy-resolved permission set (see below) of EVERY effective role. So a
 * permission is granted if the membership role — or any OU/ancestor-OU role,
 * or any role those inherit through the role hierarchy — holds it.
 *
 * Role hierarchy (WC-15)
 * ----------------------
 * Roles may be arranged into an inheritance hierarchy via the
 * {@see roles}.parent_id column (super_admin -> admin -> editor -> viewer). A
 * higher role automatically inherits every permission granted to the roles
 * beneath it. The effective permission set for a role is resolved by walking up
 * the parent chain and unioning each role's directly-granted permissions.
 *
 * Cycle/depth safety
 * ------------------
 * A malformed hierarchy (e.g. A -> B -> A in roles, or a cyclic OU parent chain)
 * must never hang request processing. Every traversal — the role parent chain AND
 * the OU parent chain — tracks visited ids and is bounded by a hard
 * {@see self::MAX_HIERARCHY_DEPTH} safeguard; a detected cycle (or exceeding the
 * depth bound) is logged as a warning and resolution terminates gracefully with
 * whatever was collected so far.
 *
 * Worker-level caches
 * -------------------
 * Two derived, non-request-specific caches memoise resolution so authorization
 * never re-walks the graph on every check:
 *  - {@see self::$effectivePermissionCache}: roleId => permission list (a role's
 *    hierarchy-resolved permissions; tenant-independent).
 *  - {@see self::$effectiveUserPermissionCache}: cache key => permission list.
 *    Keys have the form "p:profileId:tenantId:delegationFlag".
 * Both hold only derived data (no request-specific state), so they are safe to
 * share across the requests a FrankenPHP worker serves. They MUST be invalidated
 * whenever role/permission assignments, the role hierarchy, OU membership, or OU
 * role assignments change — {@see RolesApiHandler}, {@see UsersApiHandler},
 * {@see OusApiHandler}, and {@see DelegationsApiHandler} call
 * {@see self::clearCache()} after any mutating write.
 */
class RoleChecker
{
    /**
     * Hard upper bound on hierarchy traversal depth (role parent chain AND OU
     * parent chain).
     *
     * Acts as a belt-and-braces safeguard alongside visited-set cycle detection:
     * even a pathological or corrupted hierarchy can never loop or recurse beyond
     * this many levels.
     */
    private const MAX_HIERARCHY_DEPTH = 64;

    /**
     * Process (worker) level cache of resolved effective permissions per role.
     *
     * Structure: [roleId => ['perm:a', 'perm:b', ...]]. Derived data only; never
     * holds request-specific state, so it is safe to reuse across requests on a
     * persistent worker. A role's resolved permissions are tenant-independent, so
     * this cache is keyed by role id alone. Invalidated via {@see self::clearCache()}.
     *
     * @var array<int, array<int, string>>
     */
    private static array $effectivePermissionCache = [];

    /**
     * Process (worker) level cache of a caller's full effective permission set.
     *
     * Keys have the form:
     *  - "p:{profileId}:{tenantId}:{delegationFlag}" — membership-aware resolution
     *    (profile_id + active_tenant_id → memberships row).
     *
     * The delegation-awareness flag ("1" when a DelegatedPermissionResolver is
     * wired, "0" otherwise) prevents two checkers — the enforcement checker and
     * the bounding checker — from colliding on the same key, which would permit
     * transitive re-delegation escalation (WC-34).
     *
     * Derived data only; invalidated via {@see self::clearCache()}.
     *
     * @var array<string, array<int, string>>
     */
    private static array $effectiveUserPermissionCache = [];

    /**
     * #2224: profile+tenant => {@see self::getPermissionScopesForProfile()}.
     * Same lifetime as the caches above.
     *
     * @var array<string, array<string, list<int|null>>>
     */
    private static array $permissionScopeCache = [];

    private Database $db;
    private PermissionRegistry $registry;
    private ?LoggerInterface $logger;

    /**
     * Optional resolver for delegated permissions (WC-34).
     *
     * When wired, a caller's effective permission set is unioned with the LIVE
     * (non-revoked) permissions delegated to them — directly or through any of
     * their effective roles, within OU scope — so a delegation actually grants
     * access through {@see self::hasPermissionForProfile()}. When null, delegation
     * contributes nothing and resolution behaves exactly as before.
     */
    private ?DelegatedPermissionResolver $delegationResolver;

    /**
     * Constructor.
     *
     * @param Database                        $db                 The database connection instance.
     * @param PermissionRegistry              $registry           The permission registry instance.
     * @param LoggerInterface|null            $logger             Optional PSR-3 logger used to warn on
     *                                                            circular hierarchies. When null, no
     *                                                            output is emitted (keeps tests clean).
     * @param DelegatedPermissionResolver|null $delegationResolver Optional delegated-permission
     *                                                            resolver (WC-34). When null, delegated
     *                                                            grants are not consulted.
     */
    public function __construct(
        Database $db,
        PermissionRegistry $registry,
        ?LoggerInterface $logger = null,
        ?DelegatedPermissionResolver $delegationResolver = null
    ) {
        $this->db = $db;
        $this->registry = $registry;
        $this->logger = $logger;
        $this->delegationResolver = $delegationResolver;
    }

    /**
     * The same checker for what a person holds themselves, without what was
     * delegated to them for a while. A borrowed permission is not theirs to
     * hand on ({@see \Whity\Core\RBAC\RoleGrantGuard}).
     */
    public function withoutDelegations(): self
    {
        $own = clone $this;
        $own->delegationResolver = null;

        return $own;
    }

    // =========================================================================
    // Membership-aware public API (WC-bc07b6de — preferred for new callers)
    // =========================================================================

    /**
     * Check if a profile effectively has a specific role within a tenant,
     * resolving from the `memberships` table.
     *
     * A profile "has" a role when it is in their EFFECTIVE role set —
     * their membership role OR any role assigned to their membership OU or
     * any of its ancestors, all scoped to {@see $tenantId}. System tenant (id 0)
     * retains platform-wide authority: checks against tenant 0 return true when
     * the profile's system-tenant membership carries the required role.
     *
     * Pass $resourceType and $resourceId together to ask the question AT one
     * record, so a role granted through `resource_role_assignments` is askable
     * and not merely resolvable: {@see self::getEffectiveRolesForProfile()} has
     * honoured resource scope since WC-712 §2, and calling it here with no
     * resource arguments discarded that capability — "this profile holds role X
     * at record A" was fully representable in storage, fully resolvable, and
     * unreachable through the method a caller would naturally use.
     *
     * The scoped answer is a SUPERSET of the unscoped one: a resource grant only
     * ever widens authority at that resource. It is never a substitute for tenant
     * membership — a profile with no ACTIVE membership resolves to nothing
     * whatever is granted at the resource.
     *
     * @param int         $profileId    The profile id (ADR 0005 §1).
     * @param string      $requiredRole The role name to verify against.
     * @param int         $tenantId     The resolved tenant id (0 = system tenant).
     * @param string|null $resourceType A registered resource type, e.g. `ou`.
     * @param int|null    $resourceId   The id of that resource.
     * @return bool True if the profile effectively has the required role.
     */
    public function hasRoleForProfile(
        int $profileId,
        string $requiredRole,
        int $tenantId,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): bool {
        $effectiveRoles = $this->getEffectiveRolesForProfile($profileId, $tenantId, $resourceType, $resourceId);
        return in_array($requiredRole, $effectiveRoles, true);
    }

    /**
     * Check if a profile effectively has a specific permission within a tenant,
     * resolving from the `memberships` table (membership-aware primary path).
     *
     * Resolution order:
     *  1. The permission must exist in the {@see PermissionRegistry}.
     *  2. The profile must have an ACTIVE membership in $tenantId (suspended
     *     memberships contribute no permissions — the token may still be valid
     *     but the HTTP middleware should already have rejected it; this is a
     *     second line of defence).
     *  3. The membership's role — and every OU/ancestor-OU role in that tenant —
     *     is expanded through the role hierarchy to build the effective set.
     *  4. Live delegations (when a DelegatedPermissionResolver is wired) are
     *     unioned in last.
     *
     * A `:read` permission string can never satisfy a `:write` check.
     *
     * @param int    $profileId  The profile id.
     * @param string $permission The permission string to verify (colon notation).
     * @param int    $tenantId   The resolved tenant id (0 = system tenant).
     * @return bool True if the profile effectively has the permission.
     */
    public function hasPermissionForProfile(
        int $profileId,
        string $permission,
        int $tenantId,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): bool {
        if (!$this->registry->exists($permission)) {
            return false;
        }
        return in_array(
            $permission,
            $this->getEffectivePermissionsForProfile($profileId, $tenantId, $resourceType, $resourceId),
            true
        );
    }

    /**
     * Get a profile's effective roles (names) within a tenant, resolving from
     * the `memberships` table.
     *
     * Returns the union of:
     *  1. The profile's direct role from `memberships.role_id` in the given tenant.
     *  2. Roles assigned to the profile's OU and every ancestor OU (walking
     *     `organizational_units.parent_id` up to the root), via
     *     `ou_role_assignments`, filtered to {@see $tenantId}.
     *
     * @param int $profileId The profile id.
     * @param int $tenantId  The tenant ID for scoping (0 = system tenant).
     * @return array<int, string> Distinct effective role NAMES.
     */
    public function getEffectiveRolesForProfile(
        int $profileId,
        int $tenantId,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): array {
        $roleIds = $this->getEffectiveRoleIdsForProfile($profileId, $tenantId, $resourceType, $resourceId);
        if ($roleIds === []) {
            return [];
        }

        $names = [];
        foreach ($roleIds as $roleId) {
            $name = $this->getRoleName($roleId);
            if ($name !== null) {
                $names[$name] = true;
            }
        }

        return array_keys($names);
    }

    /**
     * Whether one of these roles is in effect for a person in a workspace, by
     * the same reading as {@see self::getEffectiveRolesForProfile()} (WHIT-2155).
     *
     * @param list<int> $roleIds
     */
    public function holdsAnyRole(int $profileId, int $tenantId, array $roleIds): bool
    {
        return $roleIds !== [] && array_intersect($roleIds, $this->getEffectiveRoleIdsForProfile($profileId, $tenantId)) !== [];
    }

    /**
     * Resolve a profile's full EFFECTIVE permission set within a tenant,
     * using the `memberships` table as the authority for role resolution.
     *
     * The union, over every effective role of the profile (membership role +
     * every tenant-scoped OU/ancestor-OU role), of that role's hierarchy-resolved
     * permissions. This is the set {@see self::hasPermissionForProfile()} tests
     * against.
     *
     * Results are memoised in the per-profile worker-level cache (keyed by
     * "p:{profileId}:{tenantId}:{flag}"); {@see self::clearCache()} invalidates
     * them after any role/membership/delegation mutation.
     *
     * @param int $profileId The profile id.
     * @param int $tenantId  The resolved tenant id (0 = system tenant).
     * @return array<int, string> The effective permission strings.
     */
    public function getEffectivePermissionsForProfile(
        int $profileId,
        int $tenantId,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): array {
        // The resource scope MUST be part of the cache key. Without it a scoped
        // answer computed for one resource would be served for an unscoped
        // question (or for a different resource) — silently widening authority,
        // which is the failure direction this whole seam exists to avoid.
        $scopeKey = $resourceType !== null && $resourceId !== null
            ? $resourceType . '#' . $resourceId
            : '-';
        $cacheKey = 'p:' . $profileId . ':' . $tenantId . ':'
            . ($this->delegationResolver !== null ? '1' : '0') . ':' . $scopeKey;
        $resolved = self::$effectiveUserPermissionCache[$cacheKey]
            ??= $this->resolveEffectivePermissionsForProfile($profileId, $tenantId, $resourceType, $resourceId);

        // WHIT-1497: a request that came with an API key is answered with only
        // what the key's scopes let through, whatever its person may do. After
        // the cache, so the cached set is always the whole one.
        return ActiveApiKey::narrow($profileId, $tenantId, $resolved);
    }

    /** @return array<int, string> */
    private function resolveEffectivePermissionsForProfile(
        int $profileId,
        int $tenantId,
        ?string $resourceType,
        ?int $resourceId
    ): array {
        // #2254: no ACTIVE membership here means nothing here — not a role, not
        // a resource grant, and not a delegation either. Roles already stopped
        // at this gate; delegations did not, so a suspended or removed member
        // kept every live delegation made to them.
        if ($this->getActiveMembershipRows($profileId, $tenantId) === []) {
            return [];
        }

        $permissions = [];

        $effectiveRoleIds = $this->getEffectiveRoleIdsForProfile($profileId, $tenantId, $resourceType, $resourceId);
        foreach ($effectiveRoleIds as $roleId) {
            foreach ($this->getEffectivePermissionsForRole($roleId, $tenantId) as $permission) {
                $permissions[$permission] = true;
            }
        }

        // WHIT-1592: core permissions an operator approved for a plugin's
        // global role in THIS workspace only. They are no role_permissions row
        // (that would hold in every workspace), so they are read here.
        foreach ($this->workspaceApprovedPermissions($effectiveRoleIds, $tenantId) as $permission) {
            $permissions[$permission] = true;
        }

        // WC-34: union in LIVE delegated permissions via the profile-id path.
        // The DelegatedPermissionResolver interface still takes a user_id; during
        // the transition we pass the profile_id as the "userId" argument because
        // the delegation rows now reference profile_ids (migration 037). The
        // resolver remains tenant-scoped and honours OU scope.
        if ($this->delegationResolver !== null) {
            $inScopeOuIds = $this->getOuChainIdsForProfile($profileId, $tenantId);
            foreach (
                $this->delegationResolver->delegatedPermissionsForUser(
                    $profileId,
                    $tenantId,
                    $effectiveRoleIds,
                    $inScopeOuIds
                ) as $permission
            ) {
                $permissions[$permission] = true;
            }
        }

        $resolved = array_keys($permissions);

        // WHIT-915: a customer is never staff. When every active membership the
        // profile holds here is a customer one, privileged permissions are dropped
        // whatever the role, an OU, a resource grant or a delegation says — so an
        // admin who later gives a customer an admin role has not made them an
        // admin. Promoting a customer is a change of membership kind, not of role.
        if ($resolved !== [] && $this->isCustomerOnly($profileId, $tenantId)) {
            $resolved = array_values(array_filter(
                $resolved,
                static fn (string $p): bool => !CustomerSafeRole::isPrivilegedPermission($p)
            ));
        }

        // WHIT-1169: only an owner keeps the owner-only permissions (paying and
        // changing the plan), whatever role they come from. A workspace with no
        // owner recorded caps nothing, so it keeps working as before.
        if (
            $tenantId !== 0
            && array_intersect($resolved, WorkspaceOwners::OWNER_ONLY_PERMISSIONS) !== []
            && !$this->keepsOwnerOnlyPermissions($profileId, $tenantId)
        ) {
            $resolved = array_values(array_diff($resolved, WorkspaceOwners::OWNER_ONLY_PERMISSIONS));
        }

        return $resolved;
    }

    /**
     * True when this profile is an owner of the workspace, or the workspace has
     * no owner recorded (WHIT-1169).
     */
    private function keepsOwnerOnlyPermissions(int $profileId, int $tenantId): bool
    {
        try {
            $statement = $this->db->query(
                'SELECT profile_id FROM workspace_owners WHERE tenant_id = :tenantId',
                [':tenantId' => $tenantId]
            );
            $owners = array_map('intval', $statement->fetchAll(\PDO::FETCH_COLUMN));
        } catch (\Throwable) {
            // Only a schema from before migration 300 lacks the table.
            return true;
        }

        return $owners === [] || in_array($profileId, $owners, true);
    }

    /**
     * Whether the profile is a member of STAFF here: at least one active
     * membership that is not a customer one (#2256).
     */
    public function isActiveStaff(int $profileId, int $tenantId): bool
    {
        try {
            $statement = $this->db->query(
                "SELECT 1 FROM memberships
                  WHERE profile_id = :profileId AND tenant_id = :tenantId AND status = 'active' AND kind <> 'customer'
                  LIMIT 1",
                [':profileId' => $profileId, ':tenantId' => $tenantId]
            );
        } catch (\Throwable) {
            return false;
        }

        return $statement->fetchColumn() !== false;
    }

    /**
     * Active staff here with an account that is switched on. Switching an
     * account off leaves its memberships alone, so work done in somebody's name
     * while they are not signed in (a job, a sync) asks this and not only
     * {@see self::isActiveStaff()}.
     */
    public function isWorkingHere(int $profileId, int $tenantId): bool
    {
        if (!$this->isActiveStaff($profileId, $tenantId)) {
            return false;
        }
        try {
            $statement = $this->db->query("SELECT 1 FROM profiles WHERE id = :profileId AND status = 'active'", [':profileId' => $profileId]);
        } catch (\Throwable) {
            return false;
        }

        return $statement->fetchColumn() !== false;
    }

    /**
     * Whether the profile is ONLY a customer in this workspace: it holds at
     * least one active membership here and every active one is `kind =
     * customer` (WHIT-915). A profile that is both staff and a customer (two
     * rows) is staff.
     */
    public function isCustomerOnly(int $profileId, int $tenantId): bool
    {
        try {
            $statement = $this->db->query(
                "SELECT kind FROM memberships
                  WHERE profile_id = :profileId AND tenant_id = :tenantId AND status = 'active'",
                [':profileId' => $profileId, ':tenantId' => $tenantId]
            );
            $kinds = $statement->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            // Only a schema from before migration 222 lacks the column, and
            // every row there is staff.
            return false;
        }

        if ($kinds === []) {
            return false;
        }
        foreach ($kinds as $kind) {
            if ($kind !== 'customer') {
                return false;
            }
        }

        return true;
    }

    /**
     * Resolve the effective permission set for a role, including everything
     * inherited from roles beneath it in the hierarchy.
     *
     * Walks up the parent chain starting at $roleId, unioning each role's
     * directly-granted permissions. Traversal is protected by visited-set cycle
     * detection and a hard {@see self::MAX_HIERARCHY_DEPTH} bound: a circular or
     * over-deep hierarchy is logged as a warning and resolution terminates with
     * the permissions gathered so far rather than looping forever.
     *
     * Results are memoised in the per-role worker-level cache; {@see self::clearCache()}
     * invalidates them after any role/permission assignment change.
     *
     * @param int      $roleId   The role whose effective permissions to resolve.
     * @param int|null $tenantId Optional tenant id for structured warning context.
     * @return array<int, string> The effective (own + inherited) permission strings.
     */
    public function getEffectivePermissionsForRole(int $roleId, ?int $tenantId = null): array
    {
        if (isset(self::$effectivePermissionCache[$roleId])) {
            return self::$effectivePermissionCache[$roleId];
        }

        $permissions = [];
        $visited = [];
        $currentRoleId = $roleId;
        $depth = 0;

        while ($currentRoleId !== null) {
            // Cycle detection: a role we have already visited means the hierarchy
            // loops back on itself. Stop and warn rather than spin forever.
            if (isset($visited[$currentRoleId])) {
                $this->warnCircularHierarchy($roleId, $currentRoleId, $tenantId, array_keys($visited));
                break;
            }

            // Depth safeguard: bounds even a non-repeating-but-pathological chain.
            if ($depth >= self::MAX_HIERARCHY_DEPTH) {
                $this->warnMaxDepthExceeded($roleId, $tenantId);
                break;
            }

            $visited[$currentRoleId] = true;
            $depth++;

            foreach ($this->getDirectPermissionsForRole($currentRoleId) as $permission) {
                $permissions[$permission] = true;
            }

            $currentRoleId = $this->getParentRoleId($currentRoleId);
        }

        $resolved = array_keys($permissions);
        self::$effectivePermissionCache[$roleId] = $resolved;

        return $resolved;
    }

    /**
     * All permissions granted by roles assigned to `$ouId` and every ancestor
     * OU in `$tenantId` (with role inheritance resolved). Used by
     * {@see \Whity\Core\RBAC\RoleGrantGuard::ouNotHeld()} so placing a person
     * into an OU or re-parenting an OU under a privileged parent cannot hand
     * out permissions the caller does not hold (#2513, #2514).
     *
     * @return list<string>
     */
    public function getEffectivePermissionsForOu(int $ouId, int $tenantId): array
    {
        $permissions = [];
        foreach ($this->getOuChainRoleIds($ouId, $tenantId) as $roleId) {
            foreach ($this->getEffectivePermissionsForRole($roleId, $tenantId) as $permission) {
                $permissions[$permission] = true;
            }
        }

        return array_keys($permissions);
    }

    /**
     * The roles somebody placed like this has: their own, and every role on
     * their OU and the OUs above it (WHIT-2340).
     *
     * @return list<int>
     */
    public function roleIdsAt(int $tenantId, ?int $roleId, ?int $ouId): array
    {
        $roleIds = $ouId === null ? [] : $this->getOuChainRoleIds($ouId, $tenantId);
        if ($roleId !== null) {
            $roleIds[] = $roleId;
        }

        return array_values(array_unique($roleIds));
    }

    /**
     * What these roles give in one workspace, with what an operator approved
     * for them there (WHIT-1592). Nobody's own limits are applied: that is
     * {@see self::getEffectivePermissionsForProfile()}.
     *
     * @param list<int> $roleIds
     * @return list<string>
     */
    public function permissionsOfRoles(array $roleIds, int $tenantId): array
    {
        $permissions = $this->workspaceApprovedPermissions($roleIds, $tenantId);
        foreach ($roleIds as $roleId) {
            array_push($permissions, ...$this->getEffectivePermissionsForRole($roleId, $tenantId));
        }

        return array_values(array_unique($permissions));
    }

    /**
     * WHERE a profile holds each of its permissions in a tenant (#2224).
     *
     * `null` means tenant-wide: the permission comes from a membership's own
     * role. An OU id means the permission comes from a role assigned to that OU
     * (which its members, and the members of every OU below it, inherit), so it
     * is held for that OU's subtree only.
     *
     * Only permissions in the profile's effective set appear, so everything
     * that set drops (no active membership, customer-only, owner-only) is
     * dropped here too. Resource grants and delegations are never a scope: a
     * delegation is not something its holder may pass on, and a resource grant
     * is held at one record, not over people.
     *
     * @return array<string, list<int|null>> permission => the scopes it is held at
     */
    public function getPermissionScopesForProfile(int $profileId, int $tenantId): array
    {
        $cacheKey = $profileId . ':' . $tenantId . ':' . ($this->delegationResolver !== null ? '1' : '0');
        if (isset(self::$permissionScopeCache[$cacheKey])) {
            return self::$permissionScopeCache[$cacheKey];
        }

        $effective = array_fill_keys($this->getEffectivePermissionsForProfile($profileId, $tenantId), true);
        if ($effective === []) {
            return self::$permissionScopeCache[$cacheKey] = [];
        }

        /** @var array<string, array<string, int|null>> $scopes */
        $scopes = [];
        $add = function (int $roleId, ?int $ouId) use (&$scopes, $effective, $tenantId): void {
            foreach ($this->getEffectivePermissionsForRole($roleId, $tenantId) as $permission) {
                if (isset($effective[$permission])) {
                    $scopes[$permission][$ouId === null ? '-' : (string) $ouId] = $ouId;
                }
            }
        };

        foreach ($this->getActiveMembershipRows($profileId, $tenantId) as $membership) {
            if ($membership['role_id'] !== null) {
                $add($membership['role_id'], null);
            }
            if ($membership['ou_id'] !== null) {
                foreach ($this->buildOuChainIds($membership['ou_id'], $tenantId) as $ouId) {
                    foreach ($this->getRoleIdsAssignedToOu($ouId, $tenantId) as $roleId) {
                        $add($roleId, $ouId);
                    }
                }
            }
        }

        return self::$permissionScopeCache[$cacheKey] = array_map(static fn (array $s): array => array_values($s), $scopes);
    }

    /**
     * Where a profile may USE a permission (WHIT-2181): the units it is held
     * at, null for the whole workspace, none when it is not held.
     *
     * {@see self::getPermissionScopesForProfile()} answers what a person may
     * pass on, so it leaves out delegations; what they may read includes
     * them, each where it was made, and the core permissions an operator
     * approved for a plugin's role here.
     *
     * @return list<int|null>
     */
    public function getPermissionReach(int $profileId, int $tenantId, string $permission): array
    {
        if (!in_array($permission, $this->getEffectivePermissionsForProfile($profileId, $tenantId), true)) {
            return [];
        }
        $reach = $this->getPermissionScopesForProfile($profileId, $tenantId)[$permission] ?? [];
        if (in_array(null, $reach, true)) {
            return [null];
        }
        foreach ($this->getActiveMembershipRows($profileId, $tenantId) as $membership) {
            if ($membership['role_id'] !== null && in_array($permission, $this->workspaceApprovedPermissions([$membership['role_id']], $tenantId), true)) {
                return [null];
            }
            foreach ($membership['ou_id'] === null ? [] : $this->buildOuChainIds($membership['ou_id'], $tenantId) as $ouId) {
                $roleIds = $this->getRoleIdsAssignedToOu($ouId, $tenantId);
                if ($roleIds !== [] && in_array($permission, $this->workspaceApprovedPermissions(array_values($roleIds), $tenantId), true)) {
                    $reach[] = $ouId;
                }
            }
        }
        if ($this->delegationResolver instanceof DelegationReach) {
            $delegated = $this->delegationResolver->delegatedReachForUser(
                $profileId,
                $tenantId,
                $this->getEffectiveRoleIdsForProfile($profileId, $tenantId),
                $this->getOuChainIdsForProfile($profileId, $tenantId),
            );
            array_push($reach, ...($delegated[$permission] ?? []));
        }

        return in_array(null, $reach, true) ? [null] : array_values(array_unique($reach));
    }

    /**
     * An OU and every OU above it, tenant scoped: the OUs whose subtree
     * contains `$ouId` (#2224).
     *
     * @return list<int>
     */
    public function getOuAndAncestorIds(int $ouId, int $tenantId): array
    {
        return array_values($this->buildOuChainIds($ouId, $tenantId));
    }

    /**
     * Whether a profile holds `$permission` at a scope that covers `$ouId`
     * (null: the whole tenant) (#2224). Tenant-wide covers everything; an OU
     * covers itself and every OU below it.
     */
    public function holdsPermissionOver(int $profileId, int $tenantId, string $permission, ?int $ouId): bool
    {
        $scopes = $this->getPermissionScopesForProfile($profileId, $tenantId)[$permission] ?? [];
        if (in_array(null, $scopes, true)) {
            return true;
        }
        if ($ouId === null || $scopes === []) {
            return false;
        }

        return array_intersect($scopes, $this->getOuAndAncestorIds($ouId, $tenantId)) !== [];
    }

    /**
     * Invalidate the worker-level effective-permission caches.
     *
     * Must be called whenever any input to authorization changes — role/permission
     * assignments, the role hierarchy, a user's OU membership, membership role
     * changes, membership suspension/removal, or delegation changes — so subsequent
     * checks see the new grants rather than a stale resolved set.
     *
     * {@see RolesApiHandler}, {@see UsersApiHandler}, {@see OusApiHandler}, and
     * {@see DelegationsApiHandler} invoke this after any such mutating write.
     *
     * CONTRACT (WC-bc07b6de): the forthcoming membership-management HTTP API
     * (WC-32e5bb09) MUST call this method after any membership suspend, removal,
     * or role change. No membership-mutation HTTP path exists in this change set,
     * so there is nothing to wire here yet; a stale cache that keeps granting a
     * permission revoked by a membership change is a security bug. The invariant
     * is pinned by MembershipRbacTest::testClearCacheEnforcesConsistencyAroundMembershipSuspend.
     *
     * @return void
     */
    public static function clearCache(): void
    {
        self::$effectivePermissionCache = [];
        self::$effectiveUserPermissionCache = [];
        self::$permissionScopeCache = [];
    }

    // =========================================================================
    // Membership-aware private helpers
    // =========================================================================

    /**
     * Resolve the distinct effective role IDs for a profile within a tenant,
     * using `memberships` as the authority.
     *
     * The union of:
     *  1. The membership's direct role_id (from `memberships.role_id`).
     *  2. Every role id assigned to the membership's OU and its ancestors
     *     (tenant scoped, via `ou_role_assignments`).
     *
     * @param int $profileId The profile id.
     * @param int $tenantId  The tenant ID for scoping.
     * @return array<int, int> Distinct effective role ids.
     */
    private function getEffectiveRoleIdsForProfile(
        int $profileId,
        int $tenantId,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): array {
        $roleIds = [];

        // EVERY active membership, not just the primary one (#712 §1). A profile
        // may hold more than one tenant-wide role, each with its own OU — the
        // doctor attending in Emergency and part-timing in Family Medicine. Both
        // roles apply, and both OU chains are in scope.
        //
        // Only ACTIVE rows are returned, per row: a suspended second role stops
        // granting without disturbing the primary one. No active row at all means
        // no membership, which is the gate a resource grant must never bypass.
        $memberships = $this->getActiveMembershipRows($profileId, $tenantId);
        if ($memberships === []) {
            return [];
        }

        foreach ($memberships as $membership) {
            if ($membership['role_id'] !== null) {
                $roleIds[$membership['role_id']] = true;
            }

            if ($membership['ou_id'] !== null) {
                foreach ($this->getOuChainRoleIds($membership['ou_id'], $tenantId) as $roleId) {
                    $roleIds[$roleId] = true;
                }
            }
        }

        // WC-712 §2: grants addressed at ONE resource. Additive by construction —
        // a resource grant can only widen authority at that resource, never narrow
        // it, so the scoped set is always a superset of the unscoped one. Requiring
        // an active membership first (above) means a resource grant cannot become a
        // back door into a tenant the profile does not belong to.
        if ($resourceType !== null && $resourceId !== null) {
            foreach ($this->getResourceGrantRoleIds($profileId, $tenantId, $resourceType, $resourceId) as $roleId) {
                $roleIds[$roleId] = true;
            }
        }

        return array_keys($roleIds);
    }

    /**
     * Role ids granted to a profile AT one resource (WC-712 §2).
     *
     * Matches both grant shapes in one query:
     *   - `profile_id IS NULL`      — everyone at this resource holds the role.
     *   - `profile_id = :profileId` — this profile holds it here specifically.
     *
     * Tenant-scoped explicitly rather than through the resource, so a row written
     * against another tenant's resource id can never be read back here.
     *
     * @return array<int, int> Distinct role ids granted at the resource.
     */
    private function getResourceGrantRoleIds(
        int $profileId,
        int $tenantId,
        string $resourceType,
        int $resourceId
    ): array {
        $statement = $this->db->query(
            'SELECT DISTINCT role_id FROM resource_role_assignments
             WHERE tenant_id = :tenantId
               AND resource_type = :resourceType
               AND resource_id = :resourceId
               AND (profile_id IS NULL OR profile_id = :profileId)',
            [
                ':tenantId' => $tenantId,
                ':resourceType' => $resourceType,
                ':resourceId' => $resourceId,
                ':profileId' => $profileId,
            ]
        );

        $roleIds = [];
        foreach ($statement->fetchAll(\PDO::FETCH_ASSOC) ?: [] as $row) {
            $roleIds[] = (int) $row['role_id'];
        }

        return $roleIds;
    }

    /**
     * Every ACTIVE membership a profile holds in a tenant.
     *
     * Not "what is this profile HERE?" (the primary row, which screens render
     * as the person's role and OU) but "everything this profile is here",
     * which is a set — and the only question authorization asks.
     *
     * A doctor attending in Emergency and part-timing in Family Medicine holds
     * two rows with two OUs; both contribute roles, and both OU chains are in
     * scope. Only ACTIVE rows count, per row — a suspended second role stops
     * granting without disturbing the primary one.
     *
     * @return list<array{role_id: int|null, ou_id: int|null}>
     */
    private function getActiveMembershipRows(int $profileId, int $tenantId): array
    {
        $statement = $this->db->query(
            // 'service' (WHIT-1497) is a service account's own membership: it holds
            // a role for the API keys that act as it, and is nobody on a people
            // list, a picker or a seat count, which all read 'active'.
            // Ordered so the primary row is first. Nothing here depends on the
            // order today — it is a union — but a stable order keeps the cache
            // key and any future first-wins reading deterministic.
            "SELECT role_id, ou_id FROM memberships
              WHERE profile_id = :profileId AND tenant_id = :tenantId
                AND status IN ('active', 'service')
              ORDER BY is_primary DESC, id ASC",
            [':profileId' => $profileId, ':tenantId' => $tenantId]
        );

        $rows = [];
        foreach ($statement->fetchAll() as $row) {
            $rows[] = [
                'role_id' => $row['role_id'] !== null ? (int) $row['role_id'] : null,
                'ou_id'   => $row['ou_id']   !== null ? (int) $row['ou_id']   : null,
            ];
        }

        return $rows;
    }

    /**
     * Collect the OU ids in scope for a profile: the OU of every ACTIVE
     * membership and every ancestor of each (walking
     * organizational_units.parent_id up to the root), tenant scoped. The same
     * set of rows {@see self::getEffectiveRoleIdsForProfile()} reads roles from.
     *
     * #2254: this used to read only the primary row, whatever its status, so a
     * suspended primary membership kept its OU's delegations live while an
     * active second membership's OU was ignored.
     *
     * @param int $profileId The profile id.
     * @param int $tenantId  The tenant id.
     * @return array<int, int> Distinct OU ids (own OUs + ancestors).
     */
    private function getOuChainIdsForProfile(int $profileId, int $tenantId): array
    {
        $ouIds = [];
        foreach ($this->getActiveMembershipRows($profileId, $tenantId) as $membership) {
            if ($membership['ou_id'] === null) {
                continue;
            }
            foreach ($this->buildOuChainIds($membership['ou_id'], $tenantId) as $ouId) {
                $ouIds[$ouId] = true;
            }
        }

        return array_keys($ouIds);
    }

    // =========================================================================
    // Shared OU helpers
    // =========================================================================

    /**
     * Build the full OU-chain ids list starting from $ouId, walking up to the root.
     *
     * Used by the membership-aware resolution path. Bounded by visited-set
     * cycle detection and a hard {@see self::MAX_HIERARCHY_DEPTH}.
     *
     * @param int $ouId     The starting OU id.
     * @param int $tenantId The tenant ID for scoping.
     * @return array<int, int> Distinct OU ids (own OU + ancestors).
     */
    private function buildOuChainIds(int $ouId, int $tenantId): array
    {
        $ouIds = [];
        $visited = [];
        $currentOuId = $ouId;
        $depth = 0;

        while ($currentOuId !== null) {
            if (isset($visited[$currentOuId])) {
                $this->warnCircularOuChain($ouId, $currentOuId, $tenantId, array_keys($visited));
                break;
            }

            if ($depth >= self::MAX_HIERARCHY_DEPTH) {
                $this->warnOuMaxDepthExceeded($ouId, $tenantId);
                break;
            }

            $visited[$currentOuId] = true;
            $depth++;
            $ouIds[$currentOuId] = true;

            $currentOuId = $this->getParentOuId($currentOuId, $tenantId);
        }

        return array_keys($ouIds);
    }

    /**
     * Collect every role id assigned to an OU and all of its ancestors.
     *
     * Walks the {@see organizational_units}.parent_id chain UP from $ouId to the
     * root, unioning the {@see ou_role_assignments} role ids found at each level.
     * All assignment lookups are filtered by {@see $tenantId}, and the parent-chain
     * lookups are tenant scoped too, so the walk can never cross into another
     * tenant's hierarchy. Bounded by visited-set cycle detection and a hard
     * {@see self::MAX_HIERARCHY_DEPTH}, mirroring the role-hierarchy walk.
     *
     * @param int $ouId     The OU the user belongs to.
     * @param int $tenantId The tenant ID for scoping.
     * @return array<int, int> Distinct role ids inherited through the OU chain.
     */
    private function getOuChainRoleIds(int $ouId, int $tenantId): array
    {
        $roleIds = [];
        $visited = [];
        $currentOuId = $ouId;
        $depth = 0;

        while ($currentOuId !== null) {
            if (isset($visited[$currentOuId])) {
                $this->warnCircularOuChain($ouId, $currentOuId, $tenantId, array_keys($visited));
                break;
            }

            if ($depth >= self::MAX_HIERARCHY_DEPTH) {
                $this->warnOuMaxDepthExceeded($ouId, $tenantId);
                break;
            }

            $visited[$currentOuId] = true;
            $depth++;

            foreach ($this->getRoleIdsAssignedToOu($currentOuId, $tenantId) as $roleId) {
                $roleIds[$roleId] = true;
            }

            $currentOuId = $this->getParentOuId($currentOuId, $tenantId);
        }

        return array_keys($roleIds);
    }

    /**
     * Get the role ids directly assigned to a single OU, tenant scoped.
     *
     * Still reads `ou_role_assignments`, deliberately. WC-712 §2 introduces the
     * general `resource_role_assignments` table and the OU is its natural
     * `resource_type='ou'` case, but FOLDING the OU in is a separate change: it
     * is a storage migration of a security-critical table that delivers no new
     * capability, and every OU grant already resolves correctly here. Moving it
     * belongs in its own reviewable change, not smuggled in beside a feature.
     *
     * Note the ancestor walk lives in {@see self::getOuChainRoleIds()}, not in
     * the storage — inheritance is a property of the OU tree. Generic resource
     * grants have no ancestry and correctly get none, so the fold is a pure
     * storage move when it happens.
     *
     * @param int $ouId     The OU id.
     * @param int $tenantId The tenant ID for scoping.
     * @return array<int, int> The assigned role ids.
     */
    private function getRoleIdsAssignedToOu(int $ouId, int $tenantId): array
    {
        $statement = $this->db->query(
            'SELECT role_id FROM ou_role_assignments WHERE ou_id = :ouId AND tenant_id = :tenantId',
            [':ouId' => $ouId, ':tenantId' => $tenantId]
        );
        $results = $statement->fetchAll();

        if ($results === false || $results === []) {
            return [];
        }

        return array_map(static fn($row) => (int) $row['role_id'], $results);
    }

    /**
     * Get the parent OU id for an OU, tenant scoped, or null at the root.
     *
     * @param int $ouId     The OU id.
     * @param int $tenantId The tenant ID for scoping.
     * @return int|null The parent OU id, or null when there is no parent.
     */
    private function getParentOuId(int $ouId, int $tenantId): ?int
    {
        $statement = $this->db->query(
            'SELECT parent_id FROM organizational_units WHERE id = :ouId AND tenant_id = :tenantId',
            [':ouId' => $ouId, ':tenantId' => $tenantId]
        );
        $result = $statement->fetch();

        if ($result === false || $result['parent_id'] === null) {
            return null;
        }

        return (int) $result['parent_id'];
    }

    /**
     * Resolve a role's name by id.
     *
     * @param int $roleId The role id.
     * @return string|null The role name, or null when the role does not exist.
     */
    private function getRoleName(int $roleId): ?string
    {
        // @tenant-guard-ignore: lookup by globally-unique role id (SERIAL PK)
        $statement = $this->db->query(
            'SELECT name FROM roles WHERE id = :roleId',
            [':roleId' => $roleId]
        );
        $result = $statement->fetch();

        if ($result === false) {
            return null;
        }

        return $result['name'];
    }

    /**
     * Get the permission strings granted directly to a single role.
     *
     * Joins role_permissions -> permissions and returns the permission names
     * (colon-notation slugs), excluding any inherited permissions.
     *
     * @param int $roleId The role id.
     * @return array<int, string> The directly-granted permission strings.
     */
    private function getDirectPermissionsForRole(int $roleId): array
    {
        $statement = $this->db->query(
            'SELECT p.name FROM permissions p
             JOIN role_permissions rp ON rp.permission_id = p.id
             WHERE rp.role_id = :roleId',
            [':roleId' => $roleId]
        );
        $results = $statement->fetchAll();

        if ($results === false || $results === []) {
            return [];
        }

        return array_map(static fn($row) => $row['name'], $results);
    }

    /**
     * Get the parent role id for a role, or null if it is a hierarchy root.
     *
     * @param int $roleId The role id.
     * @return int|null The parent role id, or null when there is no parent.
     */
    /**
     * Core permissions approved for these roles (or a role they inherit from)
     * in this workspace, where the role is a plugin's global role
     * ({@see \Whity\Core\Plugin\PluginCoreGrants}). An approval for a
     * workspace's own role, or for every workspace, is a role_permissions row
     * already and is not read here.
     *
     * @param array<int, int> $roleIds
     * @return list<string>
     */
    private function workspaceApprovedPermissions(array $roleIds, int $tenantId): array
    {
        if ($tenantId <= 0 || $roleIds === []) {
            return [];
        }
        $chain = [];
        foreach ($roleIds as $roleId) {
            $current = $roleId;
            $depth = 0;
            while ($current !== null && !isset($chain[$current]) && $depth < self::MAX_HIERARCHY_DEPTH) {
                $chain[$current] = true;
                $depth++;
                $current = $this->getParentRoleId($current);
            }
        }
        $ids = array_keys($chain);
        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $statement = $this->db->query(
            "SELECT DISTINCT g.permission
               FROM plugin_core_grants g
               JOIN roles r ON r.id = g.role_id AND r.tenant_id IS NULL
              WHERE g.tenant_id = ? AND g.role_id IN ({$placeholders})",
            [$tenantId, ...$ids]
        );

        return array_values(array_map('strval', $statement->fetchAll(\PDO::FETCH_COLUMN)));
    }

    private function getParentRoleId(int $roleId): ?int
    {
        // @tenant-guard-ignore: walks parent links by role PK; parent_id is written only by migrations, seeders and PluginRoleSeeder, never by a request
        $statement = $this->db->query(
            'SELECT parent_id FROM roles WHERE id = :roleId',
            [':roleId' => $roleId]
        );
        $result = $statement->fetch();

        if ($result === false || $result['parent_id'] === null) {
            return null;
        }

        return (int) $result['parent_id'];
    }

    // =========================================================================
    // Warning helpers
    // =========================================================================

    /**
     * Emit a structured warning that a circular role hierarchy was detected.
     *
     * @param int            $startRoleId  The role whose resolution started the walk.
     * @param int            $repeatRoleId The role that closed the cycle.
     * @param int|null       $tenantId     Tenant id for structured context.
     * @param array<int,int> $chain        The visited role-id chain leading to the cycle.
     * @return void
     */
    private function warnCircularHierarchy(int $startRoleId, int $repeatRoleId, ?int $tenantId, array $chain): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->warning('Circular role hierarchy detected; permission resolution terminated', [
            'event' => 'rbac.role_hierarchy.cycle_detected',
            'tenant_id' => $tenantId,
            'start_role_id' => $startRoleId,
            'repeated_role_id' => $repeatRoleId,
            'visited_chain' => $chain,
        ]);
    }

    /**
     * Emit a structured warning that the hierarchy depth safeguard was hit.
     *
     * @param int      $startRoleId The role whose resolution started the walk.
     * @param int|null $tenantId    Tenant id for structured context.
     * @return void
     */
    private function warnMaxDepthExceeded(int $startRoleId, ?int $tenantId): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->warning('Role hierarchy exceeded maximum depth; permission resolution terminated', [
            'event' => 'rbac.role_hierarchy.max_depth_exceeded',
            'tenant_id' => $tenantId,
            'start_role_id' => $startRoleId,
            'max_depth' => self::MAX_HIERARCHY_DEPTH,
        ]);
    }

    /**
     * Emit a structured warning that a circular OU parent chain was detected.
     *
     * @param int            $startOuId  The OU whose resolution started the walk.
     * @param int            $repeatOuId The OU that closed the cycle.
     * @param int            $tenantId   Tenant id for structured context.
     * @param array<int,int> $chain      The visited OU-id chain leading to the cycle.
     * @return void
     */
    private function warnCircularOuChain(int $startOuId, int $repeatOuId, int $tenantId, array $chain): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->warning('Circular organizational-unit hierarchy detected; OU role inheritance terminated', [
            'event' => 'rbac.ou_hierarchy.cycle_detected',
            'tenant_id' => $tenantId,
            'start_ou_id' => $startOuId,
            'repeated_ou_id' => $repeatOuId,
            'visited_chain' => $chain,
        ]);
    }

    /**
     * Emit a structured warning that the OU parent-chain depth safeguard was hit.
     *
     * @param int $startOuId The OU whose resolution started the walk.
     * @param int $tenantId  Tenant id for structured context.
     * @return void
     */
    private function warnOuMaxDepthExceeded(int $startOuId, int $tenantId): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->warning('Organizational-unit hierarchy exceeded maximum depth; OU role inheritance terminated', [
            'event' => 'rbac.ou_hierarchy.max_depth_exceeded',
            'tenant_id' => $tenantId,
            'start_ou_id' => $startOuId,
            'max_depth' => self::MAX_HIERARCHY_DEPTH,
        ]);
    }
}
