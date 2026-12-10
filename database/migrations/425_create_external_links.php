<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateExternalLinks: which Whity record is which record in an outside
 * product, per connection (WHIT-1583, design section 46 §5).
 *
 * Unique both ways for each connection and record type, so one contact can be
 * known to HubSpot, QuickBooks and a shop at once. `external_version` is the
 * outside change mark last read or written; `whity_version` is the Whity
 * change mark right after this connection last wrote the record, which is how
 * a change that came from a connection is not sent back to it. The existing
 * `external_ref` columns stay for their own job. Tenant-owned.
 *
 * Idempotent and reversible.
 */
final class CreateExternalLinks
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS external_links (
                id               SERIAL PRIMARY KEY,
                tenant_id        INTEGER       NOT NULL REFERENCES tenants(id)     ON DELETE CASCADE,
                connection_id    INTEGER       NOT NULL REFERENCES connections(id) ON DELETE CASCADE,
                record_type      VARCHAR(40)   NOT NULL,
                -- @reference-lint-ignore: a record of record_type, in the table that type names
                whity_id         INTEGER       NOT NULL,
                -- @reference-lint-ignore: the outside product\'s own id, no row here
                external_id      VARCHAR(255)  NOT NULL,
                external_version VARCHAR(255),
                whity_version    VARCHAR(64),
                last_direction   VARCHAR(8),
                last_seen_at     TIMESTAMP,
                created_at       TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at       TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_external_links_whity ON external_links(connection_id, record_type, whity_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_external_links_outside ON external_links(connection_id, record_type, external_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_external_links_record ON external_links(tenant_id, record_type, whity_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS external_links');
    }
}
