<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * Where an AI app asks before it changes something (WHIT-2352).
 *
 * `asks_how`, beside `asks_first` on `mcp_tokens` and `mcp_connected_apps`: `chat`
 * or `whity` when the person chose it, null when they never did. Null reads as
 * `chat`, the default. `asks_first = FALSE` is still "don't ask", whatever it says.
 *
 * Connections from before that ask now go on waiting in Whity (`whity`) where the
 * person chose that or may have. A personal key was made on a form that offered the
 * choice. An app that signs in was given it without asking, so it takes the new
 * default, but only when the activity log goes back to the app's first use and says
 * nobody changed it: a log that starts later proves nothing.
 *
 * `mcp_chat_questions`: one row for each question Whity asked in an app's chat. It
 * holds hashes only, never the code, nor what was asked for.
 *
 * Idempotent and reversible. Going back leaves every connection asking in Whity.
 */
final class CreateMcpChatQuestions
{
    private const TABLES = ['mcp_tokens', 'mcp_connected_apps'];

    public static function up(Database $db): void
    {
        $new = !self::hasColumn($db, 'mcp_connected_apps') || !self::hasColumn($db, 'mcp_tokens');
        foreach (self::TABLES as $table) {
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS asks_how VARCHAR(8)");
        }
        // Once: after this a null says that the person never chose.
        if ($new) {
            $db->exec("UPDATE mcp_tokens SET asks_how = 'whity' WHERE asks_first = TRUE AND principal_kind = 'user' AND asks_how IS NULL");
            $db->exec("
                UPDATE mcp_connected_apps SET asks_how = 'whity'
                 WHERE asks_first = TRUE AND kind = 'oauth' AND asks_how IS NULL
                   AND (EXISTS (
                            SELECT 1 FROM audit_log a
                             WHERE a.tenant_id = mcp_connected_apps.tenant_id AND a.action = 'mcp.app.ask_first_changed'
                               AND a.target_id = mcp_connected_apps.id
                        )
                        OR NOT EXISTS (
                            SELECT 1 FROM audit_log a
                             WHERE a.tenant_id = mcp_connected_apps.tenant_id AND a.created_at <= mcp_connected_apps.first_used_at
                        ))
            ");
        }

        $db->exec(
            "CREATE TABLE IF NOT EXISTS mcp_chat_questions (
                id             BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id      INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id     INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                app            VARCHAR(191) NOT NULL,
                tool           VARCHAR(128) NOT NULL,
                arguments_hash VARCHAR(64)  NOT NULL,
                item_version   VARCHAR(64)  NULL,
                code_hash      VARCHAR(64)  NOT NULL UNIQUE,
                status         VARCHAR(16)  NOT NULL DEFAULT 'asked',
                created_at     TIMESTAMP    NOT NULL DEFAULT NOW(),
                expires_at     TIMESTAMP    NOT NULL,
                answered_at    TIMESTAMP    NULL
            )"
        );
        $db->exec('CREATE INDEX IF NOT EXISTS idx_mcp_chat_questions_asked ON mcp_chat_questions(tenant_id, profile_id, app, created_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_mcp_chat_questions_created ON mcp_chat_questions(created_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_mcp_chat_questions_created');
        $db->exec('DROP INDEX IF EXISTS idx_mcp_chat_questions_asked');
        $db->exec('DROP TABLE IF EXISTS mcp_chat_questions');
        foreach (self::TABLES as $table) {
            $db->exec("ALTER TABLE {$table} DROP COLUMN IF EXISTS asks_how");
        }
    }

    private static function hasColumn(Database $db, string $table): bool
    {
        $pdo     = $db->getPdo();
        $sqlite  = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $columns = $pdo->query($sqlite
            ? "PRAGMA table_info({$table})"
            : "SELECT column_name AS name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = '{$table}'");
        $names = $columns === false ? [] : array_column($columns->fetchAll(PDO::FETCH_ASSOC), 'name');
        if ($columns !== false) {
            $columns->closeCursor();
        }

        return in_array('asks_how', $names, true);
    }
}
