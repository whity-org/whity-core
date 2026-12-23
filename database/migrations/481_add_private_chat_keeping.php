<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * How long private chats are kept (WHIT-1747, design section 51 §10).
 *
 * - `private_chats.ended_on`: the first night the chat was found read-only
 *   because its list had ended. Empty again when the list goes on.
 * - `private_chats.delete_on`: the day it is deleted, written a week before.
 * - `private_chat_settings.read_only_after_days` and `keep_months`: the two
 *   periods, which administrators can change.
 *
 * Idempotent and reversible.
 */
final class AddPrivateChatKeeping
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS ended_on DATE');
        $db->exec('ALTER TABLE private_chats ADD COLUMN IF NOT EXISTS delete_on DATE');
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS read_only_after_days INTEGER NOT NULL DEFAULT 14');
        $db->exec('ALTER TABLE private_chat_settings ADD COLUMN IF NOT EXISTS keep_months INTEGER NOT NULL DEFAULT 12');
        // Deleting a message looks for the ones that quote it.
        SafeIndex::create($db, 'messages_reply_to_idx', 'messages', 'reply_to_message_id', where: 'reply_to_message_id IS NOT NULL');
    }

    public static function down(Database $db): void
    {
        SafeIndex::drop($db, 'messages_reply_to_idx');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS keep_months');
        $db->exec('ALTER TABLE private_chat_settings DROP COLUMN IF EXISTS read_only_after_days');
        $db->exec('ALTER TABLE private_chats DROP COLUMN IF EXISTS delete_on');
        $db->exec('ALTER TABLE private_chats DROP COLUMN IF EXISTS ended_on');
    }
}
