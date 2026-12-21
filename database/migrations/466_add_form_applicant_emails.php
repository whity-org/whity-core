<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What a form writes to the person who sent it (WHIT-1713).
 *
 * - `forms.sent_back_email`: when the form is sent back for changes, email them
 *   the note and a link to change it. Off, so an existing form changes nothing.
 * - `forms.approved_email`: the workspace's own words for the approval email, as
 *   `{"en": …, "ar": …}`; null keeps the standard sentence.
 *
 * Idempotent and reversible.
 */
final class AddFormApplicantEmails
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS sent_back_email BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS approved_email TEXT');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS approved_email');
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS sent_back_email');
    }
}
