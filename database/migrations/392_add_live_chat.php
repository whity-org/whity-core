<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * Live chat (design section 47 §4, WHIT-1495).
 *
 * - `messages.client_id`: the sender's own id for a team chat message. Sending
 *   again after a lost answer returns the message already there.
 * - `chat_presence`: until when someone counts as active in a workspace. The
 *   open app renews it each minute; nothing about when or where is kept.
 * - `profiles.chat_show_active`: whether the person shows as active at all.
 *
 * Idempotent and reversible.
 */
final class AddLiveChat
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE messages ADD COLUMN IF NOT EXISTS client_id VARCHAR(64)');
        SafeIndex::create($db, 'uq_messages_client', 'messages', 'tenant_id, conversation_id, author_profile_id, client_id', unique: true, where: 'client_id IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_presence (
                tenant_id    INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id   INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                active_until TIMESTAMP NOT NULL,
                PRIMARY KEY (tenant_id, profile_id)
            )
        ');

        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS chat_show_active BOOLEAN NOT NULL DEFAULT TRUE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS chat_show_active');
        $db->exec('DROP TABLE IF EXISTS chat_presence');
        SafeIndex::drop($db, 'uq_messages_client');
        $db->exec('ALTER TABLE messages DROP COLUMN IF EXISTS client_id');
    }
}
