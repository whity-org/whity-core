<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Whity events in a channel (design section 47 §6, WHIT-1504): which of
 * `Whity\Core\Events\PublicEvents` each channel asked for.
 *
 * Idempotent and reversible.
 */
final class CreateChatChannelEvents
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_channel_events (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                conversation_id       BIGINT      NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                event                 VARCHAR(60) NOT NULL,
                created_by_profile_id INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_chat_channel_events ON chat_channel_events (conversation_id, event)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_channel_events_event ON chat_channel_events (tenant_id, event)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_channel_events_creator ON chat_channel_events (created_by_profile_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS chat_channel_events');
    }
}
