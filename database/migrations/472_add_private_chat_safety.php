<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissionDescriptions;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * What makes chats with private people safe to open (WHIT-1744, design section
 * 51 §6, §8).
 *
 * - `private_chats.closed_*`: a one to one chat its member of staff, or the
 *   workspace, closed.
 * - `private_chat_stopped`: who may not write in a group for now, or until it
 *   is undone.
 * - `private_chat_reports` and `private_chat_report_lines`: a reported message,
 *   and the copy of it and the five before it. The copy goes when the report is
 *   decided.
 * - `private_chat_kept_words`: the words of a line before its author changed
 *   them, or of a line taken away, for 30 days and for a report's copy alone.
 * - `private_chat_settings.file_max_mb`: the largest file a private person
 *   sends.
 * - `chat:moderate`, given to the roles that set up the workspace
 *   (`settings:write`), and never to a private role.
 *
 * Idempotent and reversible.
 */
final class AddPrivateChatSafety
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS closed_at TIMESTAMP');
        // Who closed it decides who can open it again: 'staff' or 'moderators'.
        $db->exec('ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS closed_as VARCHAR(12)');
        $db->exec('ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS closed_by_profile_id INTEGER REFERENCES profiles(id) ON DELETE SET NULL');
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS file_max_mb INTEGER NOT NULL DEFAULT 10');

        $db->exec('
            CREATE TABLE IF NOT EXISTS private_chat_stopped (
                conversation_id   BIGINT    NOT NULL REFERENCES private_chats(conversation_id) ON DELETE CASCADE,
                profile_id        INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                tenant_id         INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                until             TIMESTAMP,
                by_profile_id     INTEGER   REFERENCES profiles(id) ON DELETE SET NULL,
                created_at        TIMESTAMP NOT NULL DEFAULT NOW(),
                PRIMARY KEY (conversation_id, profile_id)
            )
        ');
        $db->exec("
            CREATE TABLE IF NOT EXISTS private_chat_reports (
                id                     BIGSERIAL PRIMARY KEY,
                tenant_id              INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                conversation_id        BIGINT      NOT NULL REFERENCES private_chats(conversation_id) ON DELETE CASCADE,
                message_id             BIGINT      NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                reported_profile_id    INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                reporter_profile_id    INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                reason                 VARCHAR(20) NOT NULL,
                note                   VARCHAR(500),
                for_moderators         BOOLEAN     NOT NULL,
                outcome                VARCHAR(60),
                decided_by_profile_id  INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                decided_at             TIMESTAMP,
                created_at             TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS private_chat_reports_open_unique ON private_chat_reports (message_id, reporter_profile_id) WHERE decided_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS private_chat_reports_tenant_idx ON private_chat_reports (tenant_id, decided_at, id)');
        $db->exec('
            CREATE TABLE IF NOT EXISTS private_chat_report_lines (
                id                 BIGSERIAL    PRIMARY KEY,
                report_id          BIGINT       NOT NULL REFERENCES private_chat_reports(id) ON DELETE CASCADE,
                message_id         BIGINT       NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                tenant_id          INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                author_profile_id  INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                author_name        VARCHAR(255) NOT NULL,
                body               TEXT         NOT NULL,
                sent_at            TIMESTAMP    NOT NULL,
                was                VARCHAR(12),
                until              TIMESTAMP
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS private_chat_report_lines_report_idx ON private_chat_report_lines (report_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS private_chat_report_lines_message_idx ON private_chat_report_lines (tenant_id, message_id)');
        // `was`: 'changed', 'taken_back' (by its author) or 'removed' (by the managers or the workspace).
        $db->exec('
            CREATE TABLE IF NOT EXISTS private_chat_kept_words (
                id          BIGSERIAL   PRIMARY KEY,
                tenant_id   INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                message_id  BIGINT      NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                body        TEXT        NOT NULL,
                was         VARCHAR(12) NOT NULL,
                written_at  TIMESTAMP   NOT NULL,
                gone_at     TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS private_chat_kept_words_message_idx ON private_chat_kept_words (tenant_id, message_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS private_chat_kept_words_gone_idx ON private_chat_kept_words (gone_at)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at) VALUES (:name, :description, NOW()) ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::CHAT_MODERATE, ':description' => CorePermissionDescriptions::for(CorePermissions::CHAT_MODERATE) ?? CorePermissions::CHAT_MODERATE]
        );
        $db->query(
            'INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT DISTINCT rp.role_id, wanted.id, NOW()
               FROM role_permissions rp
               JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
               JOIN roles r ON r.id = rp.role_id AND r.private_set_by IS NULL
               JOIN permissions wanted ON wanted.name = :wanted
              WHERE NOT EXISTS (SELECT 1 FROM role_permissions had WHERE had.role_id = rp.role_id AND had.permission_id = wanted.id)',
            [':held' => CorePermissions::SETTINGS_WRITE, ':wanted' => CorePermissions::CHAT_MODERATE]
        );
    }

    public static function down(Database $db): void
    {
        $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => CorePermissions::CHAT_MODERATE]);
        $db->query('DELETE FROM permissions WHERE name = :name', [':name' => CorePermissions::CHAT_MODERATE]);
        foreach (['private_chat_kept_words', 'private_chat_report_lines', 'private_chat_reports', 'private_chat_stopped'] as $table) {
            $db->exec("DROP TABLE IF EXISTS {$table}");
        }
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS file_max_mb');
        foreach (['closed_by_profile_id', 'closed_as', 'closed_at'] as $column) {
            $db->exec("ALTER TABLE private_chats DROP COLUMN IF EXISTS {$column}");
        }
    }
}
