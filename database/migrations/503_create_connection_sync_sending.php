<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * New records on their way to a connected product (WHIT-2036).
 *
 * A row is written and committed before a record is made on the other side, and
 * goes in the same transaction that keeps its link. What is left when a run was
 * cut off names the one record that may have arrived.
 *
 *  - `reference`: a random text, the same on every try, so a product that takes
 *    a key against repeats, or keeps our reference, makes it once. It says
 *    nothing about the workspace, a person or the record.
 *  - `whity_version`: which state of the record was sent.
 *  - `tries`: how often no answer came. After the third a person decides.
 *  - `state`: `sending`; `unsure` (cut off, or no answer: a person decides); `again` (no
 *    answer came, or a person asked: it goes out at the next run); `linked`
 *    (settled, but it took more than one try, so a second one with the same
 *    reference is still recognised); `twice` (two came back with it); `gone`
 *    (archived in Whity meanwhile: not shown, and `unsure` again if it returns).
 *
 * Tenant-owned. Idempotent and reversible.
 */
final class CreateConnectionSyncSending
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS connection_sync_sending (
                id            SERIAL PRIMARY KEY,
                tenant_id     INTEGER       NOT NULL REFERENCES tenants(id)     ON DELETE CASCADE,
                connection_id INTEGER       NOT NULL REFERENCES connections(id) ON DELETE CASCADE,
                job           VARCHAR(40)   NOT NULL,
                record_type   VARCHAR(40)   NOT NULL,
                -- @reference-lint-ignore: a record of record_type, in the table that type names
                whity_id      INTEGER       NOT NULL,
                whity_version VARCHAR(255),
                reference     VARCHAR(64)   NOT NULL,
                state         VARCHAR(10)   NOT NULL DEFAULT \'sending\',
                tries         INTEGER       NOT NULL DEFAULT 0,
                created_at    TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at    TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_connection_sync_sending ON connection_sync_sending(connection_id, record_type, whity_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_connection_sync_sending_reference ON connection_sync_sending(connection_id, reference)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_connection_sync_sending_tenant ON connection_sync_sending(tenant_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS connection_sync_sending');
    }
}
