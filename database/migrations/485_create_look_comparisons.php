<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Comparing two looks (WHIT-1819, design section 55).
 *
 * - `look_comparisons`: the operator's, one running at a time.
 *   - `looks`: JSON, a list of {skin, share}; the shares add up to 100.
 *   - `tenant_ids`: JSON, the workspaces that take part; null for every one.
 *   - `starts_on`, `ends_on`: the first and last day somebody is given a look.
 *     After it everybody keeps theirs until the operator stops or chooses.
 *   - `status`: `running`, `stopped`, or `chosen` with `chosen_skin`.
 *   - `result`: the totals, kept when the people's rows are deleted.
 * - `look_comparison_people`: the look a person was `given`, once, and the one
 *   they have `shown` now. `drawn_in` is the workspace they were in then.
 *   `asked_on`, `ease` and `note` are the one question; no `ease` is "Not now".
 * - `look_comparison_jobs`: totals for each look, day and named job, with nobody
 *   in them. `times` is JSON: how many finished within each band.
 *
 * Idempotent and reversible.
 */
final class CreateLookComparisons
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS look_comparisons (
                id                    BIGSERIAL    PRIMARY KEY,
                status                VARCHAR(8)   NOT NULL DEFAULT 'running',
                looks                 TEXT         NOT NULL,
                tenant_ids            TEXT,
                starts_on             DATE         NOT NULL,
                ends_on               DATE         NOT NULL,
                chosen_skin           VARCHAR(160),
                result                TEXT,
                closed_at             TIMESTAMP,
                created_by_profile_id INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT look_comparisons_status_check CHECK (status IN ('running', 'stopped', 'chosen'))
            )
        ");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS look_comparisons_running_idx ON look_comparisons (status) WHERE status = 'running'");

        $db->exec('
            CREATE TABLE IF NOT EXISTS look_comparison_people (
                comparison_id BIGINT       NOT NULL REFERENCES look_comparisons(id) ON DELETE CASCADE,
                profile_id    INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                drawn_in      INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                given         VARCHAR(160) NOT NULL,
                shown         VARCHAR(160) NOT NULL,
                tries         INTEGER      NOT NULL DEFAULT 0,
                given_on      DATE         NOT NULL,
                last_seen_on  DATE         NOT NULL,
                asked_on      DATE,
                ease          SMALLINT,
                note          TEXT,
                PRIMARY KEY (comparison_id, profile_id),
                CONSTRAINT look_comparison_people_ease_check CHECK (ease BETWEEN 1 AND 5)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS look_comparison_people_drawn_in_idx ON look_comparison_people (comparison_id, drawn_in)');
        $db->exec('CREATE INDEX IF NOT EXISTS look_comparison_people_profile_idx ON look_comparison_people (profile_id)');

        $db->exec("
            CREATE TABLE IF NOT EXISTS look_comparison_jobs (
                comparison_id BIGINT       NOT NULL REFERENCES look_comparisons(id) ON DELETE CASCADE,
                look          VARCHAR(160) NOT NULL,
                job           VARCHAR(80)  NOT NULL,
                day           DATE         NOT NULL,
                started       INTEGER      NOT NULL DEFAULT 0,
                finished      INTEGER      NOT NULL DEFAULT 0,
                times         TEXT         NOT NULL DEFAULT '{}',
                PRIMARY KEY (comparison_id, look, job, day)
            )
        ");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS look_comparison_jobs');
        $db->exec('DROP TABLE IF EXISTS look_comparison_people');
        $db->exec('DROP TABLE IF EXISTS look_comparisons');
    }
}
