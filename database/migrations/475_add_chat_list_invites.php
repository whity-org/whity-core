<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissionDescriptions;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * Inviting the people on a plugin's list who have no account (WHIT-1749,
 * design section 51 §11).
 *
 * - `chat_list_invites`: one row for each email that waits or went out. It
 *   holds the plugin's key and a hash of the address, never the address. The
 *   counts of the last 24 hours come from `sent_at`.
 * - `invitations.chat_list_id`: the list an invitation came from.
 * - `private_chat_settings.may_invite`, `invite_role_id` and `invite_domains`:
 *   the workspace's switch, the role they get, and its own domains.
 *   `invite_any_address` is the choice to invite at any address instead.
 * - `chat:invite-list`, for roles that change settings, never a private one. The
 *   permission alone does nothing: its holder must manage the list too, and
 *   somebody has to hold it before anybody can give it to a manager's role.
 *
 * Idempotent and reversible.
 */
final class AddChatListInvites
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS may_invite BOOLEAN NOT NULL DEFAULT FALSE');
        // migration-lint: allow constraint-not-valid (a new, all-NULL column: there is nothing to check)
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS invite_role_id INTEGER REFERENCES roles(id) ON DELETE SET NULL');
        $db->exec("ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS invite_domains TEXT NOT NULL DEFAULT ''");
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS invite_any_address BOOLEAN NOT NULL DEFAULT FALSE');
        // migration-lint: allow constraint-not-valid (a new, all-NULL column: there is nothing to check)
        $db->exec('ALTER TABLE invitations ADD COLUMN IF NOT EXISTS chat_list_id BIGINT REFERENCES chat_lists(id) ON DELETE SET NULL');

        $db->exec("
            CREATE TABLE IF NOT EXISTS chat_list_invites (
                id                     BIGSERIAL   PRIMARY KEY,
                tenant_id              INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                chat_list_id           BIGINT      NOT NULL REFERENCES chat_lists(id) ON DELETE CASCADE,
                person_key             VARCHAR(64) NOT NULL,
                email_hash             CHAR(64)    NOT NULL,
                invited_by_profile_id  INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                state                  VARCHAR(8)  NOT NULL DEFAULT 'waiting',
                tries                  INTEGER     NOT NULL DEFAULT 0,
                tried_at               TIMESTAMP,
                sent_at                TIMESTAMP,
                created_at             TIMESTAMP   NOT NULL DEFAULT NOW(),
                CONSTRAINT chat_list_invites_state_check CHECK (state IN ('waiting', 'sent', 'stopped', 'skipped', 'failed'))
            )
        ");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS chat_list_invites_waiting_unique ON chat_list_invites (chat_list_id, email_hash) WHERE state = 'waiting'");
        $db->exec('CREATE INDEX IF NOT EXISTS chat_list_invites_person_idx ON chat_list_invites (tenant_id, email_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS chat_list_invites_sent_idx ON chat_list_invites (sent_at)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at) VALUES (:name, :description, NOW()) ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::CHAT_INVITE_LIST, ':description' => CorePermissionDescriptions::for(CorePermissions::CHAT_INVITE_LIST) ?? CorePermissions::CHAT_INVITE_LIST]
        );
        $db->query(
            'INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT DISTINCT rp.role_id, wanted.id, NOW()
               FROM role_permissions rp
               JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
               JOIN roles r ON r.id = rp.role_id AND r.private_set_by IS NULL
               JOIN permissions wanted ON wanted.name = :wanted
              WHERE NOT EXISTS (SELECT 1 FROM role_permissions had WHERE had.role_id = rp.role_id AND had.permission_id = wanted.id)',
            [':held' => CorePermissions::SETTINGS_WRITE, ':wanted' => CorePermissions::CHAT_INVITE_LIST]
        );
    }

    public static function down(Database $db): void
    {
        $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => CorePermissions::CHAT_INVITE_LIST]);
        $db->query('DELETE FROM permissions WHERE name = :name', [':name' => CorePermissions::CHAT_INVITE_LIST]);
        $db->exec('DROP TABLE IF EXISTS chat_list_invites');
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS chat_list_id');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS invite_any_address');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS invite_domains');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS invite_role_id');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS may_invite');
    }
}
