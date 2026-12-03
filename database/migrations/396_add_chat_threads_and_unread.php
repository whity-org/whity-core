<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\Text\SearchText;
use Whity\Database\Database;

/**
 * The Threads view and Mark unread (design section 47 §6, WHIT-1498).
 *
 * `chat_thread_follows`: one row per person and thread they have to do with,
 * written when they or someone else replies: `following` is false once they
 * stop following it, and `last_read_message_id` is the last reply they saw.
 * Threads from before this are followed by whoever wrote in them, as read.
 *
 * `chat_members.unread_from_id`: the message a person marked their chat unread
 * from. It is apart from `last_read_message_id`, which says what the others see
 * as Seen: marking a chat unread never takes that back.
 *
 * On PostgreSQL, an index of the messages' words as search folds them, so a
 * rare word is found among hundreds of thousands at once. It needs pg_trgm,
 * which comes with PostgreSQL; where this user may not add it, search works the
 * same without the index, only slower.
 *
 * Idempotent and reversible.
 */
final class AddChatThreadsAndUnread
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS chat_thread_follows (
                tenant_id            INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                root_message_id      BIGINT    NOT NULL REFERENCES messages(id) ON DELETE CASCADE,
                profile_id           INTEGER   NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                following            BOOLEAN   NOT NULL DEFAULT TRUE,
                -- @reference-lint-ignore: a read mark, a position in the thread, not a message
                last_read_message_id BIGINT    NOT NULL DEFAULT 0,
                created_at           TIMESTAMP NOT NULL DEFAULT NOW(),
                PRIMARY KEY (root_message_id, profile_id)
            )
        ');
        // migration-lint: allow index-not-concurrent (the table is new and empty)
        $db->exec('CREATE INDEX IF NOT EXISTS chat_thread_follows_person_idx ON chat_thread_follows (tenant_id, profile_id)');
        $db->exec('ALTER TABLE chat_members ADD COLUMN IF NOT EXISTS unread_from_id BIGINT');

        $db->exec("
            INSERT INTO chat_thread_follows (tenant_id, root_message_id, profile_id, last_read_message_id)
            SELECT w.tenant_id, w.root_id, w.profile_id,
                   (SELECT MAX(l.id) FROM messages l WHERE l.tenant_id = w.tenant_id AND l.thread_root_id = w.root_id)
              FROM (
                    SELECT tenant_id, thread_root_id AS root_id, author_profile_id AS profile_id
                      FROM messages
                     WHERE thread_root_id IS NOT NULL AND source = 'chat.person' AND author_profile_id IS NOT NULL
                    UNION
                    SELECT r.tenant_id, r.id, r.author_profile_id
                      FROM messages r
                     WHERE r.source = 'chat.person' AND r.author_profile_id IS NOT NULL
                       AND EXISTS (SELECT 1 FROM messages y WHERE y.tenant_id = r.tenant_id AND y.thread_root_id = r.id)
                   ) w
             WHERE TRUE
            ON CONFLICT (root_message_id, profile_id) DO NOTHING
        ");

        if ($db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            // The expression is the one search uses, or PostgreSQL would not use the index.
            $words = SearchText::sqlFold('body_text');
            // migration-lint: allow index-not-concurrent (a migration runs in a transaction, and a workspace's messages take seconds to index)
            $db->exec("
                DO \$do\$
                BEGIN
                    CREATE EXTENSION IF NOT EXISTS pg_trgm;
                    CREATE INDEX IF NOT EXISTS messages_words_idx ON messages USING gin (({$words}) gin_trgm_ops);
                EXCEPTION WHEN insufficient_privilege OR undefined_file OR feature_not_supported THEN
                    RAISE NOTICE 'pg_trgm is not available: chat search works without its index';
                END
                \$do\$
            ");
        }
    }

    public static function down(Database $db): void
    {
        // pg_trgm stays: something else may have come to use it.
        $db->exec('DROP INDEX IF EXISTS messages_words_idx');
        $db->exec('ALTER TABLE chat_members DROP COLUMN IF EXISTS unread_from_id');
        $db->exec('DROP TABLE IF EXISTS chat_thread_follows');
    }
}
