<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Certificates signed by hand (WHIT-1866).
 *
 *  - `document_route_templates.certificate_by_hand`: routes started from the
 *    design end with a certificate somebody prints and signs, so the applicant
 *    hears about an approval only when it is ready. False for every template,
 *    old and new, until an admin turns it on.
 *  - `route_certificates`: one row for a route started while it was on, written
 *    with the route. `told_at` is when the applicant was told where to collect
 *    it. No row, as for every route before this migration, means an approval is
 *    told at once, as always.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible.
 */
class CreateRouteCertificates
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE document_route_templates ADD COLUMN IF NOT EXISTS certificate_by_hand BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('
            CREATE TABLE IF NOT EXISTS route_certificates (
                route_id  BIGINT    NOT NULL PRIMARY KEY REFERENCES document_routes(id) ON DELETE CASCADE,
                tenant_id INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                told_at   TIMESTAMP,
                told_by   INTEGER   REFERENCES profiles(id) ON DELETE SET NULL,
                place     TEXT
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_certificates_waiting ON route_certificates(tenant_id) WHERE told_at IS NULL');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS route_certificates');
        $db->exec('ALTER TABLE document_route_templates DROP COLUMN IF EXISTS certificate_by_hand');
    }
}
