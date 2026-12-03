<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateApiKeys: the keys other programs call the API with, and the two
 * permissions to make them (WHIT-1497, design section 46 §3, CN.6).
 *
 * - `api_keys`: one key in one workspace. Only the key's SHA-256 is stored
 *   (`key_hash`), with its first 8 characters (`prefix`) to recognise it by.
 *   `profile_id` is who the key acts as: for `kind` 'personal' the person who
 *   made it, for 'service' a service account (a `profiles` row with
 *   `auth_method` 'service' and a `memberships` row with status 'service').
 *   `scopes` is a JSON map of area to `read` or `write`. `expires_at` is null
 *   for a key that never expires. A revoked key keeps its row, for the audit.
 *   Tenant-owned.
 * - `api_keys:use` ("Make API keys that act as yourself") and
 *   `api_keys:manage`, granted to the roles that run the workspace
 *   (`settings:write`: Owner and Admin). Forward and idempotent.
 *
 * Idempotent and reversible.
 */
final class CreateApiKeys
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        CorePermissions::API_KEYS_USE => 'Make API keys that act as yourself',
        CorePermissions::API_KEYS_MANAGE => 'Make keys for service accounts, and see and revoke every key',
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS api_keys (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)  ON DELETE CASCADE,
                profile_id            INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                kind                  VARCHAR(16)   NOT NULL DEFAULT \'personal\',
                created_by            INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                name                  VARCHAR(120)  NOT NULL,
                key_hash              VARCHAR(64)   NOT NULL,
                prefix                VARCHAR(12)   NOT NULL,
                scopes                TEXT          NOT NULL,
                expires_at            TIMESTAMP,
                last_used_at          TIMESTAMP,
                last_used_ip_hash     VARCHAR(64),
                last_used_agent       VARCHAR(200),
                revoked_at            TIMESTAMP,
                revoked_by            INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_api_keys_hash ON api_keys(key_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_api_keys_acts_as ON api_keys(tenant_id, profile_id)');

        foreach (self::PERMISSIONS as $name => $description) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT rp.role_id, added.id, NOW()
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :audience
                   JOIN permissions added ON added.name = :name
                  WHERE NOT EXISTS (
                        SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id
                  )',
                [':audience' => CorePermissions::SETTINGS_WRITE, ':name' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
        $db->exec('DROP TABLE IF EXISTS api_keys');
    }
}
