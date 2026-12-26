<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * How long somebody has to answer a step, and that they were told it is late
 * (WHIT-2133).
 *
 *  - `answer_days` on a design's stages and on the steps of a route: working days
 *    to answer. NULL, as every existing step stays, follows the workspace's
 *    setting (`documents.answer_days`).
 *  - `late_told_at` on a waiting item: when somebody was told that it is late, so
 *    nobody is told twice. What already waits when this runs is marked as told:
 *    the page shows it as late, and an update sends no flood of notices.
 *
 * Idempotent and reversible.
 */
final class AddAnswerDaysToRouteSteps
{
    private const STEPS = ['document_route_template_steps', 'document_route_steps'];

    public static function up(Database $db): void
    {
        foreach (self::STEPS as $table) {
            if (!self::hasColumn($db, $table, 'answer_days')) {
                $db->getPdo()->exec("ALTER TABLE {$table} ADD COLUMN answer_days INTEGER NULL");
            }
        }
        if (!self::hasColumn($db, 'document_route_recipients', 'late_told_at')) {
            $db->getPdo()->exec('ALTER TABLE document_route_recipients ADD COLUMN late_told_at TIMESTAMP NULL');
            // @tenant-guard-ignore: every workspace's open items, once, when the column is made
            $db->getPdo()->exec('UPDATE document_route_recipients SET late_told_at = CURRENT_TIMESTAMP WHERE closed_by_event_id IS NULL');
        }
    }

    public static function down(Database $db): void
    {
        if (self::hasColumn($db, 'document_route_recipients', 'late_told_at')) {
            $db->getPdo()->exec('ALTER TABLE document_route_recipients DROP COLUMN late_told_at');
        }
        foreach (self::STEPS as $table) {
            if (self::hasColumn($db, $table, 'answer_days')) {
                $db->getPdo()->exec("ALTER TABLE {$table} DROP COLUMN answer_days");
            }
        }
    }

    private static function hasColumn(Database $db, string $table, string $column): bool
    {
        $pdo = $db->getPdo();
        $stmt = $pdo->query($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? "SELECT 1 FROM information_schema.columns
                WHERE table_schema = current_schema() AND table_name = '{$table}' AND column_name = '{$column}'"
            : "SELECT 1 FROM pragma_table_info('{$table}') WHERE name = '{$column}'");
        $found = $stmt !== false && $stmt->fetchColumn() !== false;
        // Closed before any DDL: an open read cursor locks the table on SQLite.
        if ($stmt !== false) {
            $stmt->closeCursor();
        }

        return $found;
    }
}
