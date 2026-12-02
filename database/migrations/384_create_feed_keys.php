<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateFeedKeys — the keys Power BI, Excel and other tools read the data feed
 * with, and the permission to make them (WHIT-1470, design section 43 §6.1,
 * §6.4, DF.11–DF.14).
 *
 * - `feed_keys`: one person's read-only key in one workspace. Only the key's
 *   SHA-256 is stored (`key_hash`), with its first 8 characters (`prefix`) to
 *   recognise it by. `datasets` is `*` or a JSON list. `expires_at` is null for
 *   a key that never expires. A revoked key keeps its row, for the audit.
 *   Tenant-owned.
 * - `feed:use` ("Connect reporting tools such as Power BI or Excel"), granted by
 *   capability to the roles that run the workspace (`settings:write`: Owner
 *   and Admin) and to those that post to the books (`accounting:post`: each
 *   workspace's Accountant role). Forward and idempotent.
 *
 * Idempotent and reversible.
 */
final class CreateFeedKeys
{
    /** @var list<string> */
    private const AUDIENCE = [CorePermissions::SETTINGS_WRITE, CorePermissions::ACCOUNTING_POST];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS feed_keys (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)  ON DELETE CASCADE,
                profile_id            INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                name                  VARCHAR(120)  NOT NULL,
                key_hash              VARCHAR(64)   NOT NULL,
                prefix                VARCHAR(12)   NOT NULL,
                datasets              TEXT          NOT NULL DEFAULT \'*\',
                expires_at            TIMESTAMP,
                last_used_at          TIMESTAMP,
                last_used_ip_hash     VARCHAR(64),
                last_used_agent       VARCHAR(200),
                revoked_at            TIMESTAMP,
                revoked_by            INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_feed_keys_hash ON feed_keys(key_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_feed_keys_person ON feed_keys(tenant_id, profile_id)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at)
             VALUES (:name, :description, NOW())
             ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::FEED_USE, ':description' => 'Connect reporting tools such as Power BI or Excel']
        );
        $permissionId = self::permissionId($db, CorePermissions::FEED_USE);
        if ($permissionId === null) {
            return;
        }
        foreach (self::rolesHoldingAny($db, self::AUDIENCE) as $roleId) {
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 VALUES (:role_id, :permission_id, NOW())
                 ON CONFLICT (role_id, permission_id) DO NOTHING',
                [':role_id' => $roleId, ':permission_id' => $permissionId]
            );
        }
    }

    public static function down(Database $db): void
    {
        $permissionId = self::permissionId($db, CorePermissions::FEED_USE);
        if ($permissionId !== null) {
            $db->query('DELETE FROM role_permissions WHERE permission_id = :id', [':id' => $permissionId]);
            $db->query('DELETE FROM permissions WHERE id = :id', [':id' => $permissionId]);
        }
        $db->exec('DROP TABLE IF EXISTS feed_keys');
    }

    /**
     * @param list<string> $permissions
     * @return list<int>
     */
    private static function rolesHoldingAny(Database $db, array $permissions): array
    {
        $roleIds = [];
        foreach ($permissions as $permission) {
            $rows = $db->query(
                'SELECT rp.role_id
                   FROM role_permissions rp
                   JOIN permissions p ON p.id = rp.permission_id
                  WHERE p.name = :name',
                [':name' => $permission]
            )->fetchAll();
            foreach ($rows as $row) {
                $roleIds[(int) $row['role_id']] = true;
            }
        }

        return array_keys($roleIds);
    }

    private static function permissionId(Database $db, string $name): ?int
    {
        $id = $db->query('SELECT id FROM permissions WHERE name = :name', [':name' => $name])->fetchColumn();

        return $id === false ? null : (int) $id;
    }
}
