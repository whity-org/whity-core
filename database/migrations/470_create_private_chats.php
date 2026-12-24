<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Groups made from a list, for private people and the staff who look after
 * them (WHIT-1742, design section 51 §3, §6, §7).
 *
 * A private chat is a row of `conversations` with the kind `private`, and its
 * lines are in `messages`. Team chat reads only the kind `team` and the customer
 * inbox only `customer`, so neither can show one, and it has no row in `chats`
 * or `chat_members`.
 *
 * - `private_chats`: what its managers chose. Who is in it is not stored here:
 *   it is whoever is on the list now (`chat_list_people`).
 * - `private_chat_people`: how far each person has read.
 * - `private_chat_settings`: the workspace's switch, off until an administrator
 *   turns it on, and its limits, which win over what a group chose.
 *
 * Idempotent and reversible.
 */
final class CreatePrivateChats
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS private_chats (
                conversation_id       BIGINT      NOT NULL PRIMARY KEY REFERENCES conversations(id) ON DELETE CASCADE,
                tenant_id             INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                type                  VARCHAR(8)  NOT NULL DEFAULT 'group',
                chat_list_id          BIGINT      REFERENCES chat_lists(id) ON DELETE CASCADE,
                everyone_writes       BOOLEAN     NOT NULL DEFAULT FALSE,
                reply_privately       BOOLEAN     NOT NULL DEFAULT TRUE,
                show_names            BOOLEAN     NOT NULL DEFAULT FALSE,
                files                 BOOLEAN     NOT NULL DEFAULT TRUE,
                paused_until          TIMESTAMP,
                changed_by_profile_id INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                changed_at            TIMESTAMP,
                created_by_profile_id INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP   NOT NULL DEFAULT NOW(),
                CONSTRAINT private_chats_type_check CHECK (type IN ('group', 'direct')),
                CONSTRAINT private_chats_list_check CHECK (type <> 'group' OR chat_list_id IS NOT NULL)
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS private_chats_list_unique ON private_chats (chat_list_id) WHERE chat_list_id IS NOT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS private_chats_tenant_idx ON private_chats (tenant_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS private_chat_people (
                conversation_id      BIGINT  NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                profile_id           INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                tenant_id            INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: a read mark, a position in the chat\'s message ids, not a message; it stays valid when that message is gone
                last_read_message_id BIGINT  NOT NULL DEFAULT 0,
                PRIMARY KEY (conversation_id, profile_id)
            )
        ');

        $db->exec("
            CREATE TABLE IF NOT EXISTS private_chat_settings (
                tenant_id             INTEGER     NOT NULL PRIMARY KEY REFERENCES tenants(id) ON DELETE CASCADE,
                enabled               BOOLEAN     NOT NULL DEFAULT FALSE,
                groups_by             VARCHAR(16) NOT NULL DEFAULT 'managers',
                everyone_may_write    BOOLEAN     NOT NULL DEFAULT TRUE,
                may_reply_privately   BOOLEAN     NOT NULL DEFAULT TRUE,
                may_show_names        BOOLEAN     NOT NULL DEFAULT FALSE,
                may_send_files        BOOLEAN     NOT NULL DEFAULT TRUE,
                changed_by_profile_id INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                changed_at            TIMESTAMP   NOT NULL DEFAULT NOW(),
                CONSTRAINT private_chat_settings_groups_by_check CHECK (groups_by IN ('managers', 'admins'))
            )
        ");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS private_chat_settings');
        $db->exec('DROP TABLE IF EXISTS private_chat_people');
        $db->exec('DROP TABLE IF EXISTS private_chats');
        $db->exec("DELETE FROM conversations WHERE kind = 'private'");
    }
}
