<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreatePrintJobs: what waits to be printed, and how it ended (WHIT-2155,
 * whity-desktop ADR 0011, section 5).
 *
 * `request_key` is the caller's own, so pressing twice makes one job. `state`
 * has no "printed": the print system never says so. `document` is the base64
 * of what Whity made to be printed, and is emptied in the same statement that
 * ends the job. `document_id` says which stored document that was; it is a note
 * and no foreign key, so deleting a document changes nothing here. A finished job's row is deleted after 30 days; the activity
 * log keeps who printed what kind on which printer.
 *
 * Idempotent and reversible.
 */
final class CreatePrintJobs
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS print_jobs (
                id              BIGSERIAL     PRIMARY KEY,
                tenant_id       INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                computer_id     BIGINT        NOT NULL REFERENCES print_computers(id) ON DELETE CASCADE,
                printer_id      BIGINT        NOT NULL REFERENCES print_printers(id) ON DELETE CASCADE,
                profile_id      INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                plugin          VARCHAR(120),
                request_key     VARCHAR(100)  NOT NULL,
                kind            VARCHAR(10)   NOT NULL,
                copies          INTEGER       NOT NULL DEFAULT 1,
                -- @reference-lint-ignore: which stored document was printed, a fact of the print that outlives the document, like the activity log
                document_id     BIGINT,
                document_type   VARCHAR(80),
                document_sha256 VARCHAR(64),
                document        TEXT,
                state           VARCHAR(10)   NOT NULL DEFAULT 'waiting',
                reason          VARCHAR(40),
                expires_at      TIMESTAMP     NOT NULL,
                collected_at    TIMESTAMP,
                ended_at        TIMESTAMP,
                created_at      TIMESTAMP     NOT NULL DEFAULT NOW(),
                CONSTRAINT print_jobs_kind_check CHECK (kind IN ('test', 'document', 'receipt', 'label')),
                CONSTRAINT print_jobs_state_check CHECK (state IN ('waiting', 'sending', 'sent', 'failed', 'unknown', 'expired', 'cancelled'))
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS print_jobs_request_unique ON print_jobs (tenant_id, profile_id, request_key)');
        $db->exec('CREATE INDEX IF NOT EXISTS print_jobs_computer_idx ON print_jobs (computer_id, state, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS print_jobs_state_idx ON print_jobs (state, expires_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS print_jobs');
    }
}
