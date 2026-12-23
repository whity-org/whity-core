<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\Backfill;

/**
 * Notifications of private chats (WHIT-1746, design section 51 §9).
 *
 * - `private_chat_people.notify`: what a person chose for one chat: 'usual',
 *   'all' or 'nothing'.
 * - `private_chat_people.emailed_message_id`: the newest announcement a daily
 *   email told them of, so none is told twice.
 * - `private_chats.told_message_id`: the newest message devices were told of.
 *
 * Idempotent and reversible.
 */
final class AddPrivateChatNotices
{
    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE private_chat_people ADD COLUMN IF NOT EXISTS notify VARCHAR(8) NOT NULL DEFAULT 'usual'");
        // @reference-lint-ignore: positions in the chat's message ids, not messages; they stay valid when that message is gone
        $db->exec('ALTER TABLE private_chat_people ADD COLUMN IF NOT EXISTS emailed_message_id BIGINT NOT NULL DEFAULT 0');
        // @reference-lint-ignore: as above
        $db->exec('ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS told_message_id BIGINT NOT NULL DEFAULT 0');
        // What was written before this is not news.
        Backfill::inBatches(
            $db,
            table: 'private_chats',
            set: 'told_message_id = COALESCE((SELECT MAX(m.id) FROM messages m WHERE m.tenant_id = private_chats.tenant_id AND m.conversation_id = private_chats.conversation_id), 0)',
            where: 'told_message_id = 0',
            key: 'conversation_id',
        );
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE private_chats DROP COLUMN IF EXISTS told_message_id');
        $db->exec('ALTER TABLE private_chat_people DROP COLUMN IF EXISTS emailed_message_id');
        $db->exec('ALTER TABLE private_chat_people DROP COLUMN IF EXISTS notify');
    }
}
