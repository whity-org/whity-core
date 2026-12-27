<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * `emptied_at`: when the secret fields of a finished AI app request were emptied
 * (WHIT-2092). A row that has it is never run or undone again.
 * `covered_fields`: the fields its operation had marked as secret when it was
 * asked, as the hourly job has no list of operations. Null on an older row,
 * where the fields' names alone decide.
 *
 * Idempotent. down() removes only these columns and their index: values that
 * were emptied don't come back.
 */
final class AddEmptiedAtToAgentRequests
{
    private const TABLES = ['agent_proposals', 'agent_actions'];

    public static function up(Database $db): void
    {
        foreach (self::TABLES as $table) {
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS emptied_at TIMESTAMP");
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS covered_fields TEXT");
            $db->exec("CREATE INDEX IF NOT EXISTS idx_{$table}_not_emptied ON {$table}(id) WHERE emptied_at IS NULL");
        }
    }

    public static function down(Database $db): void
    {
        foreach (self::TABLES as $table) {
            $db->exec("DROP INDEX IF EXISTS idx_{$table}_not_emptied");
            $db->exec("ALTER TABLE {$table} DROP COLUMN IF EXISTS covered_fields");
            $db->exec("ALTER TABLE {$table} DROP COLUMN IF EXISTS emptied_at");
        }
    }
}
