<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * One to one between a private person and a member of staff (WHIT-1743, design
 * section 51 §5, §7, §9).
 *
 * - `private_chats` holds the two people of a chat of the type `direct`, the
 *   lower profile id first, so the same two have one chat however many lists
 *   they share. Whether they may write is asked of the lists, not stored.
 * - `private_chat_staff`: what a member of staff chose for themselves: whether
 *   they take private messages, a sentence of their own, and when they usually
 *   answer. No row is the usual choice: they do, and nothing is shown.
 * - `private_chat_settings.private_messages`: the workspace's limit.
 *
 * Idempotent and reversible.
 */
final class AddPrivateDirectChats
{
    public static function up(Database $db): void
    {
        foreach (['low_profile_id', 'high_profile_id'] as $column) {
            $db->exec("ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS {$column} INTEGER REFERENCES profiles(id) ON DELETE CASCADE");
        }
        // migration-lint: allow index-not-concurrent (470 makes private_chats in the same release, so the table has no rows and nothing writes to it)
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS private_chats_two_unique ON private_chats (tenant_id, low_profile_id, high_profile_id) WHERE type = 'direct'");
        // migration-lint: allow index-not-concurrent (as above)
        $db->exec("CREATE INDEX IF NOT EXISTS private_chats_high_idx ON private_chats (tenant_id, high_profile_id) WHERE type = 'direct'");
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS private_messages BOOLEAN NOT NULL DEFAULT TRUE');
        $db->exec('
            CREATE TABLE IF NOT EXISTS private_chat_staff (
                tenant_id      INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id     INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                takes_messages BOOLEAN      NOT NULL DEFAULT TRUE,
                note           VARCHAR(280),
                usual_days     VARCHAR(16),
                usual_from     VARCHAR(5),
                usual_to       VARCHAR(5),
                updated_at     TIMESTAMP    NOT NULL DEFAULT NOW(),
                PRIMARY KEY (tenant_id, profile_id)
            )
        ');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS private_chat_staff');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS private_messages');
        $db->exec("DELETE FROM conversations WHERE kind = 'private' AND id IN (SELECT conversation_id FROM private_chats WHERE type = 'direct')");
        $db->exec('DROP INDEX IF EXISTS private_chats_high_idx');
        $db->exec('DROP INDEX IF EXISTS private_chats_two_unique');
        foreach (['high_profile_id', 'low_profile_id'] as $column) {
            $db->exec("ALTER TABLE private_chats DROP COLUMN IF EXISTS {$column}");
        }
    }
}
