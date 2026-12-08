<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * Channels in Chat (design section 47 §5, register WC.2–WC.4, WHIT-1496).
 *
 * On `chats`, for `type = 'channel'` (its name is the conversation's subject):
 * - `channel_name`: the name in lower case, one per workspace whether the
 *   channel is public, private or archived.
 * - `visibility`: `public` (any staff member finds, reads and joins it) or
 *   `private` (its members only).
 * - `posting`: `all`, or `managers` for a channel that announces things.
 * - `is_general`: the one channel of the workspace that holds all staff.
 * - `is_default`: new staff join it.
 * - `archived_at`: read only and out of the list.
 *
 * `profiles.chat_prefs`: what a person chose for their chat: the layout, and
 * the order of the list's sections and which are folded. It takes over
 * `profiles.chat_layout`, whose 'bubbles' could not be told from no choice:
 * without one, channels show rows and the rest bubbles (WC.4). The old column
 * is kept for a server still running the code before this, and not read.
 *
 * Idempotent and reversible.
 */
final class AddChatChannels
{
    private const COLUMNS = [
        'topic' => 'VARCHAR(250)',
        'channel_name' => 'VARCHAR(80)',
        'visibility' => "VARCHAR(8) NOT NULL DEFAULT 'private'",
        'posting' => "VARCHAR(8) NOT NULL DEFAULT 'all'",
        'is_general' => 'BOOLEAN NOT NULL DEFAULT FALSE',
        'is_default' => 'BOOLEAN NOT NULL DEFAULT FALSE',
        'archived_at' => 'TIMESTAMP',
    ];

    public static function up(Database $db): void
    {
        foreach (self::COLUMNS as $column => $type) {
            $db->exec("ALTER TABLE chats ADD COLUMN IF NOT EXISTS {$column} {$type}");
        }
        if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            self::typeCheck($db, "'group', 'direct', 'channel'");
        } else {
            self::rebuildOnSqlite($db);
        }
        // migration-lint: allow index-not-concurrent (one small row per team chat, and no channel exists yet)
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS chats_channel_name_unique ON chats (tenant_id, channel_name) WHERE channel_name IS NOT NULL');
        // migration-lint: allow index-not-concurrent (as above)
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS chats_general_unique ON chats (tenant_id) WHERE is_general');

        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS chat_prefs JSONB');
        $db->exec("UPDATE profiles SET chat_prefs = '{\"layout\":\"rows\"}' WHERE chat_layout = 'rows' AND chat_prefs IS NULL");
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS chat_prefs');
        $db->exec('DROP INDEX IF EXISTS chats_general_unique');
        $db->exec('DROP INDEX IF EXISTS chats_channel_name_unique');
        // A channel becomes a group of its members, so nobody loses what was written.
        $db->exec("UPDATE chats SET type = 'group' WHERE type = 'channel'");
        if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            self::typeCheck($db, "'group', 'direct'");
        }
        foreach (array_keys(self::COLUMNS) as $column) {
            $db->exec("ALTER TABLE chats DROP COLUMN IF EXISTS {$column}");
        }
    }

    private static function typeCheck(Database $db, string $types): void
    {
        $db->exec('ALTER TABLE chats DROP CONSTRAINT IF EXISTS chats_type_check');
        // migration-lint: allow constraint-not-valid (one small row per team chat: the check is instant)
        $db->exec("ALTER TABLE chats ADD CONSTRAINT chats_type_check CHECK (type IN ({$types}))");
    }

    /** SQLite can't change a CHECK, so the table is made again with the wider one. */
    private static function rebuildOnSqlite(Database $db): void
    {
        $columns = 'conversation_id, tenant_id, type, direct_key, link_type, link_id, link_label, created_by_profile_id, created_at, '
            . implode(', ', array_keys(self::COLUMNS));
        $added = '';
        foreach (self::COLUMNS as $column => $type) {
            $added .= "{$column} {$type},\n";
        }
        $db->exec('DROP TABLE IF EXISTS chats_wide');
        $db->exec("
            CREATE TABLE IF NOT EXISTS chats_wide (
                conversation_id       BIGINT       NOT NULL PRIMARY KEY REFERENCES conversations(id) ON DELETE CASCADE,
                tenant_id             INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                type                  VARCHAR(16)  NOT NULL,
                direct_key            VARCHAR(64),
                link_type             VARCHAR(16),
                link_id               VARCHAR(64),
                link_label            VARCHAR(255),
                created_by_profile_id INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP    NOT NULL DEFAULT NOW(),
                {$added}
                CONSTRAINT chats_type_check CHECK (type IN ('group', 'direct', 'channel')),
                CONSTRAINT chats_link_check CHECK (link_type IS NULL OR link_type IN ('board', 'meeting', 'record'))
            )
        ");
        $db->exec("INSERT INTO chats_wide ({$columns}) SELECT {$columns} FROM chats");
        $db->exec('DROP TABLE IF EXISTS chats');
        $db->exec('ALTER TABLE chats_wide RENAME TO chats');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS chats_direct_unique ON chats (tenant_id, direct_key) WHERE direct_key IS NOT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS chats_link_idx ON chats (tenant_id, link_type, link_id)');
    }
}
