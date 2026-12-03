<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Save for later, Remind me, Send later and drafts on every device (design
 * section 47 §6, WHIT-1500). Each row belongs to one person.
 *
 * - `chat_saved`: a message someone keeps for later. `remind_at` is UTC; once
 *   the reminder is in their Inbox, `reminded_at` says when.
 * - `chat_scheduled`: a message that goes out at `send_at` (UTC) and is then
 *   deleted here. `failed_reason`: it could not be sent, and why.
 * - `chat_drafts`: what someone is writing in a chat, or in a thread of it.
 *   `thread_root_id` is 0 for the chat itself, so it can be in the key.
 *
 * Idempotent and reversible.
 */
final class CreateChatLater
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_saved (
                id          SERIAL PRIMARY KEY,
                tenant_id   INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id  INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                message_id  BIGINT    NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                remind_at   TIMESTAMP,
                reminded_at TIMESTAMP,
                created_at  TIMESTAMP NOT NULL DEFAULT NOW(),
                UNIQUE (tenant_id, profile_id, message_id)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_saved_due ON chat_saved (remind_at) WHERE reminded_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_saved_message ON chat_saved (message_id)');
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_scheduled (
                id              SERIAL PRIMARY KEY,
                tenant_id       INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id      INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                conversation_id BIGINT    NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                thread_root_id  BIGINT    REFERENCES messages(id) ON DELETE CASCADE,
                also_to_chat    BOOLEAN   NOT NULL DEFAULT FALSE,
                body            TEXT      NOT NULL,
                mentions        TEXT,
                attachments     TEXT,
                send_at         TIMESTAMP NOT NULL,
                failed_reason   TEXT,
                created_at      TIMESTAMP NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_scheduled_due ON chat_scheduled (send_at) WHERE failed_reason IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_scheduled_person ON chat_scheduled (tenant_id, profile_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_scheduled_conversation ON chat_scheduled (conversation_id)');
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_drafts (
                tenant_id       INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id      INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                conversation_id BIGINT    NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: 0 for the chat itself, so it can be part of the key
                thread_root_id  BIGINT    NOT NULL DEFAULT 0,
                body            TEXT      NOT NULL,
                mentions        TEXT,
                updated_at      TIMESTAMP NOT NULL DEFAULT NOW(),
                PRIMARY KEY (tenant_id, profile_id, conversation_id, thread_root_id)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_drafts_conversation ON chat_drafts (conversation_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS chat_drafts');
        $db->exec('DROP TABLE IF EXISTS chat_scheduled');
        $db->exec('DROP TABLE IF EXISTS chat_saved');
    }
}
