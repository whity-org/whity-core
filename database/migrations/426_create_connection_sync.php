<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateConnectionSync: where each connection's sync jobs are, and what
 * happened (WHIT-1583, docs/design/46-connector-framework.md §2, §4).
 *
 * - `connection_sync_jobs`: one row per connection and declared sync job: the
 *   connector's opaque `sync_cursor`, when it runs next, failures in a row and until
 *   when it waits (rate limited or backing off).
 * - `connection_sync_log`: what admins read: runs with their counts (JSON),
 *   records that could not sync with the connector's sentence, sign-ins and
 *   pauses. `level` is info or error. Rows go after 30 days.
 *
 * Both tenant-owned. Idempotent and reversible.
 */
final class CreateConnectionSync
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS connection_sync_jobs (
                id              SERIAL PRIMARY KEY,
                tenant_id       INTEGER       NOT NULL REFERENCES tenants(id)     ON DELETE CASCADE,
                connection_id   INTEGER       NOT NULL REFERENCES connections(id) ON DELETE CASCADE,
                job             VARCHAR(40)   NOT NULL,
                sync_cursor     TEXT,
                next_run_at     TIMESTAMP,
                waiting_until   TIMESTAMP,
                failures        INTEGER       NOT NULL DEFAULT 0,
                last_run_at     TIMESTAMP,
                last_success_at TIMESTAMP,
                last_error      VARCHAR(500),
                created_at      TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at      TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_connection_sync_jobs ON connection_sync_jobs(connection_id, job)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_connection_sync_jobs_due ON connection_sync_jobs(next_run_at)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS connection_sync_log (
                id            SERIAL PRIMARY KEY,
                tenant_id     INTEGER       NOT NULL REFERENCES tenants(id)     ON DELETE CASCADE,
                connection_id INTEGER       NOT NULL REFERENCES connections(id) ON DELETE CASCADE,
                job           VARCHAR(40),
                kind          VARCHAR(20)   NOT NULL,
                level         VARCHAR(8)    NOT NULL DEFAULT \'info\',
                message       VARCHAR(500),
                counts        TEXT,
                record_type   VARCHAR(40),
                -- @reference-lint-ignore: a record of record_type, in the table that type names
                whity_id      INTEGER,
                -- @reference-lint-ignore: the outside product\'s own id, no row here
                external_id   VARCHAR(255),
                created_at    TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_connection_sync_log ON connection_sync_log(tenant_id, connection_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_connection_sync_log_old ON connection_sync_log(created_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS connection_sync_log');
        $db->exec('DROP TABLE IF EXISTS connection_sync_jobs');
    }
}
