<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddDataFeedChangeTracking — what the data feed's first datasets need for
 * incremental refresh (WHIT-1469, design section 43 §5.3, §10 F1, DF.7).
 *
 * - `feed_deletions`: the key of a row a dataset served that was really
 *   deleted, kept 90 days so a BI tool's incremental refresh sees the delete.
 *   Written by the code that deletes (a draft's replaced invoice lines, a
 *   contact removed by an import's undo, a branch). Tenant-owned.
 * - `organizational_units.updated_at`: the `Branches` dataset's change column.
 *   Nullable: a unit not changed since this migration reads its `created_at`.
 * - `(tenant_id, updated_at, id)` indexes on the tables the datasets page by
 *   change: invoices, payments, contacts and accounts.
 *
 * Idempotent and reversible.
 */
final class AddDataFeedChangeTracking
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS feed_deletions (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                dataset               VARCHAR(60)   NOT NULL,
                row_key               BIGINT        NOT NULL,
                deleted_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_feed_deletions_key ON feed_deletions(tenant_id, dataset, row_key)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_feed_deletions_at ON feed_deletions(tenant_id, dataset, deleted_at, row_key)');

        $db->exec('ALTER TABLE organizational_units ADD COLUMN IF NOT EXISTS updated_at TIMESTAMP');

        // migration-lint: allow index-not-concurrent (a few thousand rows per workspace at most; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_acc_invoices_feed ON acc_invoices(tenant_id, updated_at, id)');
        // migration-lint: allow index-not-concurrent (a few thousand rows per workspace at most; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_acc_payments_feed ON acc_payments(tenant_id, updated_at, id)');
        // migration-lint: allow index-not-concurrent (a few hundred rows per workspace; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_contacts_feed ON contacts(tenant_id, updated_at, id)');
        // migration-lint: allow index-not-concurrent (a chart of accounts is a few hundred rows; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_acc_accounts_feed ON acc_accounts(tenant_id, updated_at, id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_acc_accounts_feed');
        $db->exec('DROP INDEX IF EXISTS idx_contacts_feed');
        $db->exec('DROP INDEX IF EXISTS idx_acc_payments_feed');
        $db->exec('DROP INDEX IF EXISTS idx_acc_invoices_feed');
        $db->exec('ALTER TABLE organizational_units DROP COLUMN IF EXISTS updated_at');
        $db->exec('DROP TABLE IF EXISTS feed_deletions');
    }
}
