<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\Backfill;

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
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS answer_days INTEGER NULL");
        }
        $db->exec('ALTER TABLE document_route_recipients ADD COLUMN IF NOT EXISTS late_told_at TIMESTAMP NULL');
        // Every workspace's open items. A run that stopped half way carries on here.
        Backfill::inBatches(
            $db,
            table: 'document_route_recipients',
            set: 'late_told_at = CURRENT_TIMESTAMP',
            where: 'closed_by_event_id IS NULL AND late_told_at IS NULL',
        );
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE document_route_recipients DROP COLUMN IF EXISTS late_told_at');
        foreach (self::STEPS as $table) {
            $db->exec("ALTER TABLE {$table} DROP COLUMN IF EXISTS answer_days");
        }
    }
}
