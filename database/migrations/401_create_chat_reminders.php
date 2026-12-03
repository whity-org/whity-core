<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * `/remind` in team chat (design section 47 §6, WHIT-1503): a reminder in a
 * person's own words, theirs alone. `conversation_id` is the chat it was
 * written in. `remind_at` is UTC; once the reminder is in their Inbox,
 * `reminded_at` says when, and the row goes when they are done with it.
 *
 * Idempotent and reversible.
 */
final class CreateChatReminders
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_reminders (
                id              SERIAL PRIMARY KEY,
                tenant_id       INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id      INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                conversation_id BIGINT    REFERENCES conversations(id) ON DELETE SET NULL,
                body            TEXT      NOT NULL,
                remind_at       TIMESTAMP NOT NULL,
                reminded_at     TIMESTAMP,
                created_at      TIMESTAMP NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_reminders_due ON chat_reminders (remind_at) WHERE reminded_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_reminders_person ON chat_reminders (tenant_id, profile_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_reminders_conversation ON chat_reminders (conversation_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS chat_reminders');
    }
}
