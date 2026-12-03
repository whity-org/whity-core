<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Incoming webhooks (design section 47 §6, WHIT-1501): an address another
 * program posts to, and what it sends shows in one channel under this name.
 * Only the address's hash is kept; `prefix` is the start of its secret, to
 * recognise it by.
 *
 * Idempotent and reversible.
 */
final class CreateChatWebhooks
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_webhooks (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                conversation_id       BIGINT      NOT NULL REFERENCES conversations(id) ON DELETE CASCADE,
                name                  VARCHAR(60) NOT NULL,
                secret_hash           CHAR(64)    NOT NULL UNIQUE,
                prefix                VARCHAR(12) NOT NULL,
                created_by_profile_id INTEGER     REFERENCES profiles(id) ON DELETE SET NULL,
                last_used_at          TIMESTAMP,
                created_at            TIMESTAMP   NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_webhooks_channel ON chat_webhooks (tenant_id, conversation_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_webhooks_conversation ON chat_webhooks (conversation_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_webhooks_creator ON chat_webhooks (created_by_profile_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS chat_webhooks');
    }
}
