<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The guided way as a test on one form (WHIT-1707).
 *
 * - `forms.guided_fill`: `off`, `offered` or `test` for this form. Null follows the
 *   workspace's own setting, so an existing form changes nothing.
 * - `forms.guided_share`: in a test, how many of every 100 people start in the
 *   guided way.
 * - `form_guided_runs`: one row per person per form while a test runs. It holds which
 *   version they were given and times and counts, never an answer.
 *
 * The person is a profile, or for somebody with no account the hash of a random
 * cookie salted with the form, so rows of two forms can't be joined. The row goes
 * with the profile, the form or the workspace, as a draft's does.
 *
 * `excluded` says why a person isn't counted: `draft` (had started before the test),
 * `staff` (manages forms here), `edit` (changing something already sent). Null counts.
 *
 * Idempotent and reversible.
 */
final class CreateFormGuidedTest
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS guided_fill VARCHAR(8)');
        $db->exec('ALTER TABLE forms ADD COLUMN IF NOT EXISTS guided_share INTEGER NOT NULL DEFAULT 50');

        $db->exec("
            CREATE TABLE IF NOT EXISTS form_guided_runs (
                id             BIGSERIAL   NOT NULL PRIMARY KEY,
                tenant_id      INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                form_id        BIGINT      NOT NULL REFERENCES forms(id) ON DELETE CASCADE,
                profile_id     INTEGER     REFERENCES profiles(id) ON DELETE CASCADE,
                visitor_hash   CHAR(64),
                assigned       VARCHAR(8)  NOT NULL,
                shown          VARCHAR(8)  NOT NULL,
                share          INTEGER     NOT NULL,
                excluded       VARCHAR(8),
                switches       INTEGER     NOT NULL DEFAULT 0,
                switched_step  INTEGER,
                furthest_step  INTEGER     NOT NULL DEFAULT 0,
                active_seconds INTEGER     NOT NULL DEFAULT 0,
                opened_at      TIMESTAMP   NOT NULL,
                last_seen_at   TIMESTAMP   NOT NULL,
                started_at     TIMESTAMP,
                submitted_at   TIMESTAMP,
                submitted_in   VARCHAR(8),
                CONSTRAINT form_guided_runs_person CHECK (profile_id IS NOT NULL OR visitor_hash IS NOT NULL),
                UNIQUE (form_id, profile_id),
                UNIQUE (form_id, visitor_hash)
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_form_guided_runs_tenant_form ON form_guided_runs (tenant_id, form_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_form_guided_runs_profile ON form_guided_runs (profile_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS form_guided_runs CASCADE');
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS guided_share');
        $db->exec('ALTER TABLE forms DROP COLUMN IF EXISTS guided_fill');
    }
}
