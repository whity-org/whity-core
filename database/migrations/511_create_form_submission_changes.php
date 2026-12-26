<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What somebody has changed in a submission that was sent back to them, and not
 * sent yet (WHIT-2110).
 *
 * One row for each person who may change it, and only they read theirs: the reviewers
 * go on seeing what was sent. An administrator can give a submission to somebody else
 * to change, who starts from what was sent and never sees or replaces the first
 * sender's row. The rows go when the submission is sent again or withdrawn, in the same
 * transaction, and each with the submission or its person. Nobody can refuse a submission
 * while it waits for its sender, so a refused one has none.
 *
 *  - `version` changes with every save. A page may write only over a version it has seen.
 *  - `page` is the open page that saved last, a random word it chose. That page may go
 *    on saving when the answer to its last save never reached it.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible.
 */
final class CreateFormSubmissionChanges
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS form_submission_changes (
                submission_id BIGINT      NOT NULL REFERENCES form_submissions(id) ON DELETE CASCADE,
                tenant_id     INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id    INTEGER     NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                data          JSONB       NOT NULL DEFAULT '{}'::jsonb,
                step          INTEGER,
                version       VARCHAR(32) NOT NULL,
                page          VARCHAR(64) NOT NULL,
                updated_at    TIMESTAMP   NOT NULL DEFAULT NOW(),
                PRIMARY KEY (submission_id, profile_id)
            )
        ");
        $db->exec(
            'CREATE INDEX IF NOT EXISTS idx_form_submission_changes_person
                ON form_submission_changes(tenant_id, profile_id)'
        );
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS form_submission_changes');
    }
}
