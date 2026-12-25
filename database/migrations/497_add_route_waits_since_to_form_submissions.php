<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Since when a form waits to start its route, because nobody could do the first
 * step when it was sent (WHIT-1373). It is kept and never counts as decided; an
 * administrator starts it from "move to another route"
 * ({@see \Whity\Core\Form\SubmissionRouteMoves}), which clears this.
 *
 * NULL on every existing row. Idempotent and reversible.
 */
final class AddRouteWaitsSinceToFormSubmissions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE form_submissions ADD COLUMN IF NOT EXISTS route_waits_since TIMESTAMP');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE form_submissions DROP COLUMN IF EXISTS route_waits_since');
    }
}
