<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateWebhookSubscriptions: the other programs a workspace tells when
 * something happens, and the permission to choose them (WHIT-1505, design
 * section 46 §4).
 *
 * - `webhook_subscriptions`: one address and the events it is told about
 *   (`events`, a JSON list of names from PublicEvents). `profile_id` is whose
 *   permissions decide what is sent. `secret_encrypted` signs each delivery;
 *   the one before it, `previous_secret_encrypted`, signs too until
 *   `previous_until`. `pause_reason` is person, failing, gone or owner.
 *   `failures`, `hold_until` and `sending_since` belong to the sender.
 *   Tenant-owned.
 * - `webhooks:manage`, granted to the roles that run the workspace
 *   (`settings:write`: Owner and Admin). Forward and idempotent.
 *
 * Idempotent and reversible.
 */
final class CreateWebhookSubscriptions
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS webhook_subscriptions (
                id                        SERIAL PRIMARY KEY,
                tenant_id                 INTEGER        NOT NULL REFERENCES tenants(id)  ON DELETE CASCADE,
                profile_id                INTEGER                 REFERENCES profiles(id) ON DELETE SET NULL,
                name                      VARCHAR(120)   NOT NULL,
                url                       VARCHAR(2000)  NOT NULL,
                events                    TEXT           NOT NULL,
                full_record               BOOLEAN        NOT NULL DEFAULT FALSE,
                secret_encrypted          TEXT           NOT NULL,
                previous_secret_encrypted TEXT,
                previous_until            TIMESTAMP,
                status                    VARCHAR(16)    NOT NULL DEFAULT \'active\',
                paused_at                 TIMESTAMP,
                pause_reason              VARCHAR(16),
                failures                  INTEGER        NOT NULL DEFAULT 0,
                hold_until                TIMESTAMP,
                sending_since             TIMESTAMP,
                last_attempt_at           TIMESTAMP,
                last_success_at           TIMESTAMP,
                created_at                TIMESTAMP      NOT NULL DEFAULT NOW(),
                updated_at                TIMESTAMP      NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_webhook_subscriptions_tenant ON webhook_subscriptions(tenant_id, status)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at)
             VALUES (:name, :description, NOW())
             ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::WEBHOOKS_MANAGE, ':description' => 'Choose which other programs Whity tells when something happens']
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
            [':audience' => CorePermissions::SETTINGS_WRITE, ':name' => CorePermissions::WEBHOOKS_MANAGE]
        );
    }

    public static function down(Database $db): void
    {
        $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => CorePermissions::WEBHOOKS_MANAGE]);
        $db->query('DELETE FROM permissions WHERE name = :name', [':name' => CorePermissions::WEBHOOKS_MANAGE]);
        $db->exec('DROP TABLE IF EXISTS webhook_subscriptions');
    }
}
