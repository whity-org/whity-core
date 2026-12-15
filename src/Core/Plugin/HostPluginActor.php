<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use PDO;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Jobs\PluginActor;
use Whity\Sdk\Jobs\PluginActorRefused;
use Whity\Sdk\PluginInterface;

/**
 * The host side of {@see PluginActor} (SDK 1.215, WHIT-1592): a plugin's job
 * writes as the plugin itself.
 *
 * Who it acts as: one service account per workspace, plugin and plugin role
 * (`plugin_actors`, migration 433). Like the API keys' service accounts
 * (WHIT-1497) it is a profile that can never sign in, with one membership of
 * status 'service' in the workspace, so the permission checks every SDK write
 * already makes ({@see \Whity\Auth\RoleChecker}) apply unchanged. Its role is
 * the plugin's own role, the one it created: it holds the plugin's own
 * permissions and the core ones an operator approved for it in this workspace
 * ({@see PluginCoreGrants}), and nothing a plugin can add by itself.
 *
 * While the work runs, {@see AuditContext} names the plugin as the actor
 * ({@see Actor::plugin()}), and puts back whoever acted before afterwards.
 *
 * TENANT-OWNED reads: every `plugin_actors` and `memberships` statement binds
 * `tenant_id`.
 */
final class HostPluginActor implements PluginActor
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /**
     * @param \Closure(string): string $displayName the name people see for a plugin, by plugin name
     * @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default
     */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $displayName,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function act(PluginInterface $plugin, string $role, callable $work): mixed
    {
        $profileId = $this->profileId($plugin, $role);

        return AuditContext::actingAs(
            Actor::plugin($profileId, PluginIdentity::slugOf($plugin)),
            static fn (): mixed => $work($profileId),
        );
    }

    /**
     * The service account the plugin acts as with this role in the call's
     * workspace, made the first time.
     *
     * @throws PluginActorRefused
     */
    public function profileId(PluginInterface $plugin, string $role): int
    {
        $tenantId = ($this->workspace)();
        if ($tenantId === null || $tenantId <= 0) {
            throw new PluginActorRefused('A plugin acts as itself in a workspace, and this call has none.', PluginActorRefused::NO_WORKSPACE);
        }
        try {
            $pluginName = PluginIdentity::nameOf($plugin);
        } catch (\InvalidArgumentException) {
            throw new PluginActorRefused('Only a plugin the host loaded can act as itself. Pass the plugin itself ($this).', PluginActorRefused::NOT_LOADED);
        }

        $roleId = $this->ownRole($pluginName, $role, $tenantId);
        if ($roleId === null) {
            throw new PluginActorRefused("The plugin {$pluginName} did not create a role named {$role} here.", PluginActorRefused::UNKNOWN_ROLE);
        }

        return $this->existing($tenantId, $pluginName, $roleId) ?? $this->make($tenantId, $pluginName, $roleId);
    }

    /**
     * A role this plugin created: in the workspace, else a global one. A role
     * the plugin did not create, even one an operator lets it grant to, is not
     * the plugin's to act as: it may hold far more than the plugin was given.
     */
    private function ownRole(string $pluginName, string $role, int $tenantId): ?int
    {
        // The workspace's own roles or the global ones (tenant_id IS NULL), as the role seeder reads them.
        $stmt = $this->db->prepare(
            'SELECT id FROM roles
              WHERE name = :name AND plugin_key = :plugin AND (tenant_id = :tenant_id OR tenant_id IS NULL)
              ORDER BY CASE WHEN tenant_id IS NULL THEN 1 ELSE 0 END, id
              LIMIT 1'
        );
        $stmt->execute([':name' => $role, ':plugin' => $pluginName, ':tenant_id' => $tenantId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function existing(int $tenantId, string $pluginName, int $roleId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT profile_id FROM plugin_actors WHERE tenant_id = :tenant_id AND plugin_key = :plugin AND role_id = :role_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':plugin' => $pluginName, ':role_id' => $roleId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /**
     * Makes the service account. When another job made it at the same moment,
     * that one is kept and this one undone (inside a caller's transaction the
     * unused profile stays, unlinked and unable to sign in).
     */
    private function make(int $tenantId, string $pluginName, int $roleId): int
    {
        $name = mb_substr(trim(($this->displayName)($pluginName)), 0, 120);
        $owned = !$this->db->inTransaction();
        if ($owned) {
            $this->db->beginTransaction();
        }
        try {
            // Unscoped by design: profiles is a sanctioned GLOBAL identity table (ADR 0005 §1)
            $profile = $this->db->prepare(
                "INSERT INTO profiles (display_name, password_hash, auth_method, created_at, updated_at)
                 VALUES (:name, '', :auth_method, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP) RETURNING id"
            );
            $profile->execute([':name' => $name !== '' ? $name : $pluginName, ':auth_method' => AuthMethod::SERVICE]);
            $profileId = (int) $profile->fetchColumn();
            $profile->closeCursor();

            $this->db->prepare(
                'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
                 VALUES (:profile_id, :tenant_id, :role_id, :status, CURRENT_TIMESTAMP)'
            )->execute([
                ':profile_id' => $profileId,
                ':tenant_id' => $tenantId,
                ':role_id' => $roleId,
                ':status' => MembershipRepository::STATUS_SERVICE,
            ]);

            $actor = $this->db->prepare(
                'INSERT INTO plugin_actors (tenant_id, plugin_key, role_id, profile_id, created_at)
                 VALUES (:tenant_id, :plugin, :role_id, :profile_id, CURRENT_TIMESTAMP)
                 ON CONFLICT (tenant_id, plugin_key, role_id) DO NOTHING'
            );
            $actor->execute([':tenant_id' => $tenantId, ':plugin' => $pluginName, ':role_id' => $roleId, ':profile_id' => $profileId]);
            $won = $actor->rowCount() === 1;
        } catch (\Throwable $e) {
            if ($owned && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        if ($won) {
            if ($owned) {
                $this->db->commit();
            }

            return $profileId;
        }
        if ($owned) {
            $this->db->rollBack();
        }

        return $this->existing($tenantId, $pluginName, $roleId)
            ?? throw new \RuntimeException('The plugin actor another job made is gone.');
    }
}
