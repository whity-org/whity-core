<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Link previews in team chat (design section 47 §6, WHIT-1502): what the server
 * found at a web address somebody wrote, once for each workspace. `state` is
 * waiting (a worker has yet to look), shown, or none (nothing worth showing).
 * A row is found by the hash of its address, so a message needs no column.
 *
 * Idempotent and reversible.
 */
final class CreateChatLinkPreviews
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS chat_link_previews (
                tenant_id       INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                url_hash        CHAR(64)     NOT NULL,
                url             TEXT         NOT NULL,
                state           VARCHAR(8)   NOT NULL DEFAULT 'waiting',
                title           VARCHAR(300) NOT NULL DEFAULT '',
                site            VARCHAR(100) NOT NULL DEFAULT '',
                picture_file_id BIGINT       REFERENCES stored_files(id) ON DELETE SET NULL,
                fetched_at      TIMESTAMP,
                created_at      TIMESTAMP    NOT NULL DEFAULT NOW(),
                PRIMARY KEY (tenant_id, url_hash)
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_chat_link_previews_picture ON chat_link_previews (picture_file_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS chat_link_previews');
    }
}
