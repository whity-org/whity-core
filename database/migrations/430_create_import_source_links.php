<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateImportSourceLinks: what a "Bring in from…" import already brought in
 * (WHIT-1585, design section 34 §6).
 *
 * - `import_source_links`: one row per record brought in from another tool's
 *   export: the tool (`source`: `hubspot`, `odoo`, `quickbooks`), the export
 *   it came from (`file`: `contacts`, `deals`, `open_invoices`, …), the row's
 *   own id there (`external_id`: HubSpot's Record ID, Odoo's ID, a
 *   QuickBooks name or number) and the Whity record it became. Bringing the
 *   same export in again finds every row here, so it never makes a second
 *   record. Undo removes the links its import made.
 *
 * Tenant-owned and named literally for TenantOwnedTablesTest and
 * CoreTablesTest. Idempotent and reversible.
 */
final class CreateImportSourceLinks
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS import_source_links (
                id           SERIAL PRIMARY KEY,
                tenant_id    INTEGER       NOT NULL REFERENCES tenants(id)     ON DELETE CASCADE,
                source       VARCHAR(20)   NOT NULL,
                file         VARCHAR(40)   NOT NULL,
                external_id  VARCHAR(160)  NOT NULL,
                entity_type  VARCHAR(40)   NOT NULL,
                -- @reference-lint-ignore: the record a row became; its table depends on entity_type, and a link to a record deleted since is ignored
                entity_id    INTEGER       NOT NULL,
                job_id       INTEGER                REFERENCES import_jobs(id) ON DELETE SET NULL,
                created_at   TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_import_source_links ON import_source_links(tenant_id, source, file, external_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_import_source_links_job ON import_source_links(tenant_id, job_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS import_source_links');
    }
}
