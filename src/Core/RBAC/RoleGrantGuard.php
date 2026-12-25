<?php

declare(strict_types=1);

namespace Whity\Core\RBAC;

use Whity\Auth\RoleChecker;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Response;

/**
 * The one rule every grant path follows: a caller may only grant what they
 * already hold, at the scope they are granting at.
 *
 * "Grant" covers every way authority reaches somebody — giving a person a role,
 * attaching a role to an OU, granting a role at one resource, naming the role a
 * new sign-up lands in, and putting permissions into a role. Without this rule
 * any of those permissions is a way to become admin: `users:write` sets your
 * own role to admin, `roles:manage` adds every permission to a role you hold,
 * `ous:assign` attaches admin to your own OU.
 *
 * Delegations already followed it ({@see \Whity\Core\Delegation\DelegationService::delegate()}),
 * and so did the bulk role change ({@see \Whity\Api\UsersBulkApiHandler::changeRole()}).
 * This is the same rule written once for the rest.
 *
 * WHAT COUNTS AS HELD. The caller's effective permissions in the tenant they
 * act in: their roles, their OU's roles, and live delegations. For a grant at
 * one resource, what they hold AT that resource, which can only be wider.
 *
 * OWNER-ONLY PERMISSIONS ARE NOT COMPARED ({@see WorkspaceOwners::OWNER_ONLY_PERMISSIONS}).
 * They are dropped at resolution for anybody who is not an owner, whatever
 * role they come from, so granting them to a non-owner gives nothing; and an
 * admin who is not an owner must still be able to make somebody else admin,
 * which carries them.
 *
 * PLUGIN PERMISSIONS IN THE SYSTEM WORKSPACE. A caller acting in the System
 * workspace (tenant 0) who holds `plugins:enable` may grant any permission a
 * plugin can own ({@see CorePermissions::isPluginOwnable()}), held or not.
 *
 * GIVEN ON PURPOSE ({@see self::GIVEN_ON_PURPOSE}). The one exception for core
 * permissions, and it is not made here: {@see self::notHeld()} compares these
 * like any other, on every path. Only {@see \Whity\Api\GivenPermissionsApiHandler}
 * asks {@see self::mayGiveOnPurpose()}, and only it puts people in a role that
 * has one, with {@see self::afterConfirming()} (WHIT-1780).
 *
 * Callers check that a role is visible to the tenant FIRST, so somebody else's
 * private role reads as "not found" and never as "has permissions you do not
 * hold".
 */
final class RoleGrantGuard
{
    /** The machine reason on every refusal, shared with the bulk role change. */
    public const REASON = 'exceeds_your_access';

    /**
     * What somebody who may change roles and settings can give without holding
     * it. No role holds these after an update, because holding one opens what
     * an update must not open; so nobody could ever give it.
     *
     *  - `calendar:visit_notes` opens the visit records (AP.21).
     *
     * @var list<string>
     */
    public const GIVEN_ON_PURPOSE = [CorePermissions::CALENDAR_VISIT_NOTES];

    /** The System workspace, where plugins are enabled for the whole install. */
    private const SYSTEM_TENANT_ID = 0;

    private readonly RoleChecker $roleChecker;

    /**
     * Whatever checker the caller has, the guard asks what the person holds
     * themselves (#2661): a permission delegated for a while must not become a
     * lasting role.
     */
    public function __construct(RoleChecker $roleChecker, private readonly bool $confirmed = false)
    {
        $this->roleChecker = $roleChecker->withoutDelegations();
    }

    /**
     * The guard for one act whose person has just confirmed it's them: it lets
     * {@see self::GIVEN_ON_PURPOSE} pass for somebody who may give those, and
     * nothing else they don't hold. Never wire it into an ordinary route.
     */
    public function afterConfirming(): self
    {
        return new self($this->roleChecker, true);
    }

    /**
     * The permissions in `$permissions` the caller does not hold. Empty means
     * the grant is allowed.
     *
     * @param array<array-key, string> $permissions `resource:action` slugs to grant.
     * @return list<string> The ones the caller lacks, sorted.
     */
    public function notHeld(
        int $actorProfileId,
        int $tenantId,
        array $permissions,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): array {
        if ($permissions === []) {
            return [];
        }

        $held = array_fill_keys(
            $this->roleChecker->getEffectivePermissionsForProfile($actorProfileId, $tenantId, $resourceType, $resourceId),
            true
        );

        // In the System workspace, whoever may enable plugins may also hand out
        // what those plugins declare. Somebody has to: nobody holds a plugin's
        // permission until it is granted (admin has no wildcard), so without
        // this a permission like `whity_pay:manage` could never reach any role.
        // It widens nothing real, because choosing which plugin code runs is
        // already more than any one of its permissions. Core permissions, and
        // anything under a core resource, are still compared as before.
        $pluginGrantor = $tenantId === self::SYSTEM_TENANT_ID && isset($held[CorePermissions::PLUGINS_ENABLE]);

        $missing = [];
        foreach ($permissions as $permission) {
            if (isset($held[$permission]) || in_array($permission, WorkspaceOwners::OWNER_ONLY_PERMISSIONS, true)) {
                continue;
            }
            if ($pluginGrantor && CorePermissions::isPluginOwnable($permission)) {
                continue;
            }
            if ($this->confirmed && $this->mayGiveOnPurpose($actorProfileId, $tenantId, $permission)) {
                continue;
            }
            $missing[$permission] = true;
        }

        $missing = array_keys($missing);
        sort($missing);

        return $missing;
    }

    /** Whether the caller may change roles and settings in this workspace. */
    public function mayGive(int $actorProfileId, int $tenantId): bool
    {
        return $this->roleChecker->hasPermissionForProfile($actorProfileId, CorePermissions::ROLES_MANAGE, $tenantId)
            && $this->roleChecker->hasPermissionForProfile($actorProfileId, CorePermissions::SETTINGS_WRITE, $tenantId);
    }

    /** Whether the caller may give this one permission without holding it. */
    public function mayGiveOnPurpose(int $actorProfileId, int $tenantId, string $permission): bool
    {
        return in_array($permission, self::GIVEN_ON_PURPOSE, true) && $this->mayGive($actorProfileId, $tenantId);
    }

    /**
     * The permissions of role `$roleId` (with everything it inherits) that the
     * caller does not hold. Empty means the caller may grant the role.
     *
     * @return list<string>
     */
    public function roleNotHeld(
        int $actorProfileId,
        int $tenantId,
        int $roleId,
        ?string $resourceType = null,
        ?int $resourceId = null
    ): array {
        return $this->notHeld(
            $actorProfileId,
            $tenantId,
            $this->roleChecker->getEffectivePermissionsForRole($roleId, $tenantId),
            $resourceType,
            $resourceId
        );
    }

    /** @return array<int, string> Everything role `$roleId` gives, with what it inherits. */
    public function roleGives(int $roleId, int $tenantId): array
    {
        return $this->roleChecker->getEffectivePermissionsForRole($roleId, $tenantId);
    }

    /**
     * As {@see self::roleNotHeld()}, for taking the role away from somebody:
     * whoever may give {@see self::GIVEN_ON_PURPOSE} may also take it back
     * (WHIT-1780). It opens nothing, so it needs no code.
     *
     * @return list<string>
     */
    public function roleNotHeldToTakeAway(int $actorProfileId, int $tenantId, int $roleId): array
    {
        return $this->afterConfirming()->roleNotHeld($actorProfileId, $tenantId, $roleId);
    }

    /**
     * The permissions inherited from OU `$ouId` (and every ancestor OU in
     * `$tenantId`) that the caller does not hold. Empty means the caller may
     * place a person into `$ouId` or re-parent another OU under it (#2513, #2514).
     *
     * @return list<string>
     */
    public function ouNotHeld(int $actorProfileId, int $tenantId, int $ouId): array
    {
        return $this->notHeld(
            $actorProfileId,
            $tenantId,
            $this->roleChecker->getEffectivePermissionsForOu($ouId, $tenantId),
        );
    }

    /**
     * Effective permissions held by `$targetProfileId` in `$targetTenantId`
     * (across primary + secondary memberships and OU inheritance) that the
     * actor does not hold in `$actingTenantId` (#2651).
     *
     * @return list<string>
     */
    public function profileNotHeld(
        int $actorProfileId,
        int $actingTenantId,
        int $targetProfileId,
        ?int $targetTenantId = null
    ): array {
        return $this->notHeld(
            $actorProfileId,
            $actingTenantId,
            $this->roleChecker->getEffectivePermissionsForProfile($targetProfileId, $targetTenantId ?? $actingTenantId),
        );
    }

    /**
     * The 403 every grant path answers with. Names the permissions, which the
     * caller can already see in the permission catalogue, so they know what to
     * ask for.
     *
     * @param list<string> $missing
     */
    public static function refusal(array $missing, string $message = 'This role has permissions you do not hold'): Response
    {
        return Response::error($message, 403, [
            'reason' => self::REASON,
            'permissions' => $missing,
        ]);
    }
}
