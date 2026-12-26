<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\RBAC\StaffOnlyPermissions;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Sdk\Contribute\CorePermissionRequestsInterface;
use Whity\Sdk\PluginInterface;

/**
 * Core permissions a plugin's roles hold because an operator approved them
 * (#2256).
 *
 * A plugin grants only its own permissions ({@see \Whity\Core\PluginRoleSeeder}).
 * When its roles need a core one (an HR role writing approved leave to the
 * calendar needs `calendar:write` and `calendar:manage`), the plugin ASKS
 * through {@see CorePermissionRequestsInterface}, and nothing happens until an
 * operator approves it, per role and per workspace.
 *
 * Rules:
 *  - An approval grants exactly what the plugin asked for that role, or the
 *    part of it the operator picked, and never anything else: a slug the
 *    plugin did not ask for, or one that is not a core permission, is refused.
 *  - Each approved permission is one `plugin_core_grants` row (who approved it,
 *    when) and one `role_permissions` row marked `granted_by_plugin`, so
 *    {@see \Whity\Core\PluginRoleSeeder::removeGrants()} takes it away with the
 *    plugin's other grants. A permission the role already held for another
 *    reason keeps that grant: revoking takes back only what the approval added.
 *  - Turning the plugin off in a workspace, or revoking, removes the grants and
 *    the approvals there ({@see self::removeAll()}). Turning it off or removing
 *    it for the installation does so in every workspace
 *    ({@see self::removeEverywhere()}). Updating it is neither: what was
 *    approved stays.
 *  - Taking back that fails is finished at the next plugin load
 *    ({@see self::finishRemovals()}), and before anything new is approved.
 *  - `tenant_id` 0 means the global roles, as everywhere in the seeder.
 *
 * Per workspace also for a global role (WHIT-1592): a plugin's roles are
 * usually global (`roles.tenant_id` NULL, seeded at boot). Approving one in
 * workspace N writes only the `plugin_core_grants` row for N, never a
 * `role_permissions` row on the global role, which would grant it in every
 * workspace. {@see \Whity\Auth\RoleChecker} adds the approvals for the
 * workspace it is asked about. An approval with `tenant_id` 0 (the operator
 * chose every workspace) still writes the `role_permissions` row and holds
 * everywhere, as before.
 */
final class PluginCoreGrants
{
    /** `app_settings` keys naming the plugins whose approvals are being taken back. */
    private const REMOVING = 'plugins.core_access_removing.';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * What the plugin asks for: role name => core permissions, de-duplicated.
     * Anything that is not a core permission is dropped here; the plugin's own
     * permissions go through the seeder, not through an approval.
     *
     * @return array<string, list<string>>
     */
    public static function requests(PluginInterface $plugin): array
    {
        if (!$plugin instanceof CorePermissionRequestsInterface) {
            return [];
        }
        try {
            // A plugin is third-party code: its answer is checked, not trusted
            // to match the interface's declared shape.
            /** @var array<mixed, mixed> $raw */
            $raw = $plugin->getCorePermissionRequests();
        } catch (\Throwable) {
            return [];
        }

        $core = array_fill_keys(CorePermissions::all(), true);
        $requests = [];
        foreach ($raw as $role => $slugs) {
            if (!is_string($role) || $role === '' || !is_array($slugs)) {
                continue;
            }
            $kept = [];
            foreach ($slugs as $slug) {
                if (is_string($slug) && isset($core[$slug])) {
                    $kept[$slug] = true;
                }
            }
            if ($kept !== []) {
                $names = array_keys($kept);
                sort($names);
                $requests[$role] = $names;
            }
        }
        ksort($requests);

        return $requests;
    }

    /**
     * For each role the plugin asks for, in one workspace: what it asks for and
     * what is approved.
     *
     * @return list<array{role: string, role_id: int|null, requested: list<string>, granted: list<string>}>
     */
    public function status(PluginInterface $plugin, int $tenantId): array
    {
        $rows = [];
        foreach (self::requests($plugin) as $role => $requested) {
            $roleId = $this->roleId($role, $tenantId, $plugin->getName());
            $rows[] = [
                'role' => $role,
                'role_id' => $roleId,
                'requested' => $requested,
                'granted' => $roleId === null ? [] : $this->granted($plugin->getName(), $roleId, $tenantId, true),
            ];
        }

        return $rows;
    }

    /**
     * Whether the operator approved `$permission` for the plugin's `$role` in
     * this workspace, and the grant is in place.
     */
    public function isGranted(string $pluginName, string $role, string $permission, int $tenantId): bool
    {
        $roleId = $this->roleId($role, $tenantId, $pluginName);

        return $roleId !== null && in_array($permission, $this->granted($pluginName, $roleId, $tenantId, true), true);
    }

    /**
     * Approve the plugin's request for one role in one workspace: all of it,
     * or the listed part of it. The role is the workspace's own, else the
     * plugin's global role; either way the approval holds in that workspace
     * only. `$tenantId` 0 approves the global role for every workspace.
     *
     * @param list<string>|null $permissions Null: everything the plugin asks for this role.
     * @return list<string> What this call granted (already-approved ones are not repeated).
     *
     * @throws \InvalidArgumentException When the role isn't asked for, doesn't
     *         exist there, or a listed permission wasn't asked for.
     * @throws \DomainException When a private role would open visit records (WHIT-1778).
     */
    public function approve(PluginInterface $plugin, string $role, int $tenantId, ?int $approvedBy, ?array $permissions = null): array
    {
        $requested = self::requests($plugin)[$role] ?? null;
        if ($requested === null) {
            throw new \InvalidArgumentException("The plugin does not ask for core permissions for role {$role}");
        }
        $pluginName = $plugin->getName();
        // What is still to be taken back goes first, so it can't take this approval.
        if ((new GlobalSettingsRepository($this->db))->get(self::REMOVING . sha1($pluginName)) !== null) {
            $this->removeEverywhere($pluginName);
        }
        $roleId = $this->roleId($role, $tenantId, $pluginName);
        if ($roleId === null) {
            throw new \InvalidArgumentException("Role {$role} does not exist in this workspace");
        }
        // A global role approved for one workspace: the approval row alone,
        // which RoleChecker reads for that workspace. A role_permissions row
        // on a global role would hold in every workspace.
        $grantOnRole = !($tenantId > 0 && $this->isGlobal($roleId));
        $wanted = $permissions ?? $requested;
        $extra = array_values(array_diff($wanted, $requested));
        if ($extra !== []) {
            throw new \InvalidArgumentException('Not asked for by the plugin: ' . implode(', ', $extra));
        }

        if (array_intersect($wanted, RoleGrantGuard::GIVEN_ON_PURPOSE) !== [] && (new StaffOnlyPermissions($this->db))->reachesPrivate($roleId)) {
            throw new \DomainException("Role {$role} is private, or the base of a private one, so it can't open visit records");
        }

        $insertApproval = $this->db->prepare(
            'INSERT INTO plugin_core_grants (tenant_id, plugin_key, role_id, permission, approved_by_profile_id, created_at)
             VALUES (:tenant_id, :plugin, :role_id, :permission, :by, CURRENT_TIMESTAMP)
             ON CONFLICT (tenant_id, role_id, plugin_key, permission) DO NOTHING'
        );
        $insertGrant = $this->db->prepare(
            'INSERT INTO role_permissions (role_id, permission_id, granted_by_plugin, created_at)
             SELECT :role_id, id, :plugin, CURRENT_TIMESTAMP FROM permissions WHERE name = :permission
             ON CONFLICT (role_id, permission_id) DO NOTHING'
        );

        $granted = [];
        $owned = !$this->db->inTransaction();
        if ($owned) {
            $this->db->beginTransaction();
        }
        try {
            $wanted = array_values(array_unique($wanted));
            sort($wanted);
            foreach ($wanted as $permission) {
                $insertApproval->execute([
                    ':tenant_id' => $tenantId,
                    ':plugin' => $pluginName,
                    ':role_id' => $roleId,
                    ':permission' => $permission,
                    ':by' => $approvedBy,
                ]);
                if ($insertApproval->rowCount() === 1) {
                    $granted[] = $permission;
                }
                if ($grantOnRole) {
                    $insertGrant->execute([':role_id' => $roleId, ':plugin' => $pluginName, ':permission' => $permission]);
                }
            }
            if ($owned) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($owned && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $granted;
    }

    /**
     * Take back an approval for one role in one workspace: all of it, or the
     * listed permissions. Only what was approved there: an approval for every
     * workspace (`tenant_id` 0) is taken back with `$tenantId` 0.
     *
     * @param list<string>|null $permissions Null: everything approved for this role.
     * @return list<string> What was taken back.
     */
    public function revoke(string $pluginName, string $role, int $tenantId, ?array $permissions = null): array
    {
        $roleId = $this->roleId($role, $tenantId, $pluginName);
        if ($roleId === null) {
            return [];
        }
        $approved = $this->granted($pluginName, $roleId, $tenantId, false);
        $taken = $permissions === null ? $approved : array_values(array_intersect($approved, $permissions));
        if ($taken === []) {
            return [];
        }

        $owned = !$this->db->inTransaction();
        if ($owned) {
            $this->db->beginTransaction();
        }
        try {
            $this->removeRows($pluginName, [$roleId], $taken, $tenantId);
            if ($owned) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($owned && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        return $taken;
    }

    /**
     * Every approval the plugin holds in a workspace, and its grants, gone:
     * the plugin was turned off there or removed. Approving again is the
     * operator's to do.
     */
    public function removeAll(string $pluginName, int $tenantId): void
    {
        $stmt = $this->db->prepare(
            'SELECT DISTINCT role_id, permission FROM plugin_core_grants WHERE tenant_id = :tenant_id AND plugin_key = :plugin'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':plugin' => $pluginName]);
        $byRole = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $byRole[(int) $row['role_id']][] = (string) $row['permission'];
        }
        foreach ($byRole as $roleId => $permissions) {
            $this->removeRows($pluginName, [$roleId], $permissions, $tenantId);
        }
    }

    /**
     * The plugin is off or gone for everybody: its approvals and their grants
     * end in every workspace, and the ones for every workspace (0) with them.
     * Noted before it starts, so {@see self::finishRemovals()} finishes it when
     * it fails part way.
     */
    public function removeEverywhere(string $pluginName): void
    {
        $settings = new GlobalSettingsRepository($this->db);
        $settings->set(self::REMOVING . sha1($pluginName), $pluginName);
        foreach ($this->workspacesWithApprovals($pluginName) as $tenantId) {
            $this->removeAll($pluginName, $tenantId);
        }
        $settings->delete(self::REMOVING . sha1($pluginName));
        RoleChecker::clearCache();
    }

    /** Finish every {@see self::removeEverywhere()} that failed. Runs at each plugin load. */
    public function finishRemovals(): void
    {
        foreach ((new GlobalSettingsRepository($this->db))->all() as $key => $pluginName) {
            if (str_starts_with($key, self::REMOVING)) {
                $this->removeEverywhere($pluginName);
            }
        }
    }

    /**
     * Where the plugin holds approvals; 0 is every workspace.
     *
     * @return list<int>
     */
    public function workspacesWithApprovals(string $pluginName): array
    {
        // @tenant-guard-ignore: the plugin's state for the whole installation, asked by the operator's own actions; ids only
        $stmt = $this->db->prepare('SELECT DISTINCT tenant_id FROM plugin_core_grants WHERE plugin_key = :plugin ORDER BY tenant_id');
        $stmt->execute([':plugin' => $pluginName]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Everything approved for the plugin's roles, also while the plugin itself
     * isn't loaded and can't say what it asks for.
     *
     * @return list<array{tenant_id: int, workspace: string, role: string, granted: list<string>}>
     */
    public function approvals(string $pluginName, ?int $onlyTenantId = null): array
    {
        $rows = [];
        foreach ($this->workspacesWithApprovals($pluginName) as $tenantId) {
            if ($onlyTenantId !== null && $tenantId !== $onlyTenantId) {
                continue;
            }
            $stmt = $this->db->prepare(
                'SELECT r.name AS role, t.name AS workspace, g.permission
                   FROM plugin_core_grants g
                   JOIN roles r ON r.id = g.role_id
                   LEFT JOIN tenants t ON t.id = g.tenant_id
                  WHERE g.tenant_id = :tenant_id AND g.plugin_key = :plugin
                  ORDER BY r.name, g.permission'
            );
            $stmt->execute([':tenant_id' => $tenantId, ':plugin' => $pluginName]);
            $byRole = [];
            $workspace = '';
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $workspace = (string) ($row['workspace'] ?? '');
                $byRole[(string) $row['role']][] = (string) $row['permission'];
            }
            foreach ($byRole as $role => $granted) {
                $rows[] = [
                    'tenant_id' => $tenantId,
                    'workspace' => $workspace,
                    'role' => (string) $role,
                    'granted' => array_values(array_unique($granted)),
                ];
            }
        }

        return $rows;
    }

    /**
     * @param list<int>    $roleIds
     * @param list<string> $permissions
     */
    private function removeRows(string $pluginName, array $roleIds, array $permissions, int $tenantId): void
    {
        foreach ($roleIds as $roleId) {
            // A global role's approval for one workspace wrote no
            // role_permissions row; the one there belongs to an approval for
            // every workspace, and stays.
            $grantOnRole = !($tenantId > 0 && $this->isGlobal($roleId));
            foreach ($permissions as $permission) {
                $this->db->prepare(
                    'DELETE FROM plugin_core_grants
                      WHERE tenant_id = :tenant_id AND plugin_key = :plugin AND role_id = :role_id AND permission = :permission'
                )->execute([':tenant_id' => $tenantId, ':plugin' => $pluginName, ':role_id' => $roleId, ':permission' => $permission]);
                if (!$grantOnRole) {
                    continue;
                }
                // Only the row this approval wrote: one that core or an admin
                // wrote carries no plugin name and stays.
                $this->db->prepare(
                    'DELETE FROM role_permissions
                      WHERE role_id = :role_id AND granted_by_plugin = :plugin
                        AND permission_id IN (SELECT id FROM permissions WHERE name = :permission)'
                )->execute([':role_id' => $roleId, ':plugin' => $pluginName, ':permission' => $permission]);
            }
        }
    }

    /**
     * What is approved for the role in this workspace. With `$everywhere`, a
     * global role's approval for every workspace counts too, since it holds
     * here; without it, only what was approved here (what revoking here takes).
     *
     * @return list<string>
     */
    private function granted(string $pluginName, int $roleId, int $tenantId, bool $everywhere): array
    {
        $tenants = $everywhere && $tenantId > 0 && $this->isGlobal($roleId) ? [$tenantId, 0] : [$tenantId];
        $placeholders = implode(', ', array_fill(0, count($tenants), '?'));
        $stmt = $this->db->prepare(
            "SELECT DISTINCT permission FROM plugin_core_grants
              WHERE tenant_id IN ({$placeholders}) AND plugin_key = ? AND role_id = ?
              ORDER BY permission"
        );
        $stmt->execute([...$tenants, $pluginName, $roleId]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function isGlobal(int $roleId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM roles WHERE id = :id AND tenant_id IS NULL');
        $stmt->execute([':id' => $roleId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The role in the workspace's scope (0 = the global roles). In a
     * workspace with no role of that name, the plugin's own global role
     * (WHIT-1592): the loader seeds a plugin's roles globally, and the
     * approval is still for this workspace only. Only a role the plugin made,
     * so a global core role of the same name is never picked up this way.
     */
    private function roleId(string $role, int $tenantId, string $pluginName): ?int
    {
        if ($tenantId === 0) {
            $stmt = $this->db->prepare('SELECT id FROM roles WHERE name = :name AND tenant_id IS NULL ORDER BY id LIMIT 1');
            $stmt->execute([':name' => $role]);
            $id = $stmt->fetchColumn();

            return $id === false ? null : (int) $id;
        }
        $stmt = $this->db->prepare('SELECT id FROM roles WHERE name = :name AND tenant_id = :tenant_id ORDER BY id LIMIT 1');
        $stmt->execute([':name' => $role, ':tenant_id' => $tenantId]);
        $id = $stmt->fetchColumn();
        if ($id !== false) {
            return (int) $id;
        }
        $stmt = $this->db->prepare(
            'SELECT id FROM roles WHERE name = :name AND tenant_id IS NULL AND plugin_key = :plugin ORDER BY id LIMIT 1'
        );
        $stmt->execute([':name' => $role, ':plugin' => $pluginName]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }
}
