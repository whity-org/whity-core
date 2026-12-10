<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateConnections: a workspace's connections to outside products through a
 * connector plugin, and the permission to make them (WHIT-1583, design section
 * 46 §6.1, docs/design/46-connector-framework.md §2).
 *
 * - `connections`: one row per workspace and connected account. `provider` is
 *   the connector's key and `plugin` the plugin that offered it. `profile_id`
 *   is the person it acts as. `secret_encrypted` holds the tokens or the typed
 *   key as one encrypted JSON; `oauth_verifier_encrypted` the PKCE verifier of
 *   a sign-in under way, of which only the hash of `state` is kept. `status` is
 *   connecting, preview, active, paused, needs_sign_in, failing or
 *   disconnected. `settings` and `preview` are JSON. Tenant-owned.
 * - `connections:manage`, granted to the roles that run the workspace
 *   (`settings:write`: Owner and Admin). Forward and idempotent.
 *
 * Idempotent and reversible.
 */
final class CreateConnections
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS connections (
                id                       SERIAL PRIMARY KEY,
                tenant_id                INTEGER        NOT NULL REFERENCES tenants(id)  ON DELETE CASCADE,
                profile_id               INTEGER                 REFERENCES profiles(id) ON DELETE SET NULL,
                provider                 VARCHAR(40)    NOT NULL,
                plugin                   VARCHAR(120),
                name                     VARCHAR(120)   NOT NULL,
                status                   VARCHAR(16)    NOT NULL DEFAULT \'connecting\',
                auth_kind                VARCHAR(16)    NOT NULL,
                secret_encrypted         TEXT,
                token_expires_at         TIMESTAMP,
                scopes                   TEXT,
                account_id               VARCHAR(255),
                account_label            VARCHAR(255),
                oauth_state_hash         VARCHAR(64),
                oauth_verifier_encrypted TEXT,
                oauth_started_at         TIMESTAMP,
                settings                 TEXT           NOT NULL DEFAULT \'{}\',
                preview                  TEXT,
                last_error               VARCHAR(500),
                attention_since          TIMESTAMP,
                last_sync_at             TIMESTAMP,
                disconnected_at          TIMESTAMP,
                created_at               TIMESTAMP      NOT NULL DEFAULT NOW(),
                updated_at               TIMESTAMP      NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_connections_tenant ON connections(tenant_id, status)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_connections_oauth_state ON connections(oauth_state_hash)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at)
             VALUES (:name, :description, NOW())
             ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::CONNECTIONS_MANAGE, ':description' => 'Connect the workspace to other products, such as a CRM or accounting package']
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
            [':audience' => CorePermissions::SETTINGS_WRITE, ':name' => CorePermissions::CONNECTIONS_MANAGE]
        );
    }

    public static function down(Database $db): void
    {
        $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => CorePermissions::CONNECTIONS_MANAGE]);
        $db->query('DELETE FROM permissions WHERE name = :name', [':name' => CorePermissions::CONNECTIONS_MANAGE]);
        $db->exec('DROP TABLE IF EXISTS connections');
    }
}
