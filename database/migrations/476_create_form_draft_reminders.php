<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Reminders to people with an unfinished form (WHIT-1762).
 *
 * - `forms.draft_reminders_since`: when the form's reminders were turned on; null is
 *   off, which is what every form starts as.
 * - `form_draft_reminders`: one row per person and form once they were reminded, or
 *   were chosen for a reminder when it was turned on. It outlives the draft, so
 *   starting over never starts the reminders again. `once` marks somebody who already
 *   had an unfinished form when reminders were turned on: they get one, not two.
 *   `stop_token` is what the email's "Stop them" link carries, and stopping this
 *   form's reminders is all it can do.
 *
 * Idempotent and reversible.
 */
final class CreateFormDraftReminders
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS draft_reminders_since TIMESTAMP');
        $db->exec('
            CREATE TABLE IF NOT EXISTS form_draft_reminders (
                id           BIGSERIAL   NOT NULL PRIMARY KEY,
                tenant_id    INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                form_id      BIGINT      NOT NULL REFERENCES forms(id) ON DELETE CASCADE,
                profile_id   INTEGER     NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                once         BOOLEAN     NOT NULL DEFAULT FALSE,
                sent_count   INTEGER     NOT NULL DEFAULT 0,
                last_sent_at TIMESTAMP,
                stopped_at   TIMESTAMP,
                stop_token   VARCHAR(64) NOT NULL,
                UNIQUE (form_id, profile_id)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_form_draft_reminders_stop_token ON form_draft_reminders(stop_token)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_form_draft_reminders_tenant ON form_draft_reminders(tenant_id, form_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS form_draft_reminders CASCADE');
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS draft_reminders_since');
    }
}
