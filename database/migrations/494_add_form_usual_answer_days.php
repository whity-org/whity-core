<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * How long an answer usually takes (WHIT-1970).
 *
 * `forms.usual_answer_days`: 1 to 60 working days, as the office sets it for the form; the
 * person who sent it reads it while they wait. Null, which every form starts as,
 * says nothing.
 *
 * Idempotent and reversible.
 */
final class AddFormUsualAnswerDays
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS usual_answer_days INTEGER CHECK (usual_answer_days BETWEEN 1 AND 60)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS usual_answer_days');
    }
}
