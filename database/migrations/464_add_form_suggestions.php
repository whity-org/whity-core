<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Suggested and quick answers in the guided way to fill a form (WHIT-1710).
 *
 * - `form_fields.suggestions`: what the form's author set up for one question
 *   ({@see \Whity\Core\Form\AnswerSuggestions}). Null suggests nothing, so a form
 *   nobody set up behaves as before. Beside the question and not in it: changing it
 *   leaves the form's version, drafts and submissions alone.
 * - `form_drafts.suggested`: which of a draft's answers a suggestion filled in, and
 *   which the person took over, by question key. Never an answer.
 * - `form_guided_runs.suggestions_kept` and `suggestions_changed`: how many, in a
 *   test of the guided way. Null when nothing was suggested.
 *
 * Idempotent and reversible.
 */
final class AddFormSuggestions
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE form_fields ADD COLUMN IF NOT EXISTS suggestions JSONB');
        $db->exec('ALTER TABLE form_drafts ADD COLUMN IF NOT EXISTS suggested JSONB');
        $db->exec('ALTER TABLE form_guided_runs ADD COLUMN IF NOT EXISTS suggestions_kept INTEGER');
        $db->exec('ALTER TABLE form_guided_runs ADD COLUMN IF NOT EXISTS suggestions_changed INTEGER');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE form_guided_runs DROP COLUMN IF EXISTS suggestions_changed');
        $db->exec('ALTER TABLE form_guided_runs DROP COLUMN IF EXISTS suggestions_kept');
        $db->exec('ALTER TABLE form_drafts DROP COLUMN IF EXISTS suggested');
        $db->exec('ALTER TABLE form_fields DROP COLUMN IF EXISTS suggestions');
    }
}
