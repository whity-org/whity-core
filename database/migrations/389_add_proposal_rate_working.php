<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddProposalRateWorking — the hourly rate worked out from the books and the
 * time log, and default hours learned from finished projects (design section
 * 44 §7, §8, register PQ.11, PQ.12, PQ.14).
 *
 * - `prop_catalogs.rate_*`: how a catalog's rate is worked out: the margin,
 *   the step it rounds up to, and the accounts a person ticked or unticked
 *   (`{"<account id>": true|false}`; an account not named follows the rule).
 * - `prop_rates`: how a rate was made, kept as it was that day: the period,
 *   each account's amount, the billable hours by person, the capacity estimate
 *   when there was one, the margin and the step. `proposed` waits for a person
 *   (one per catalog at a time); `dismissed` was turned down.
 * - `prop_hour_suggestions`: a suggested default for an option's hours, from
 *   the version it was worked out against. One row per version.
 * - `time_codes.proposal_item_id` points at the accepted option, one code each.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class AddProposalRateWorking
{
    private const RATE_COLUMNS = [
        'period_from' => 'DATE',
        'period_to' => 'DATE',
        'costs' => 'TEXT',
        'costs_minor' => 'BIGINT',
        'hours' => 'TEXT',
        'billable_minutes' => 'BIGINT',
        'estimate' => 'TEXT',
        'margin_bp' => 'INTEGER',
        'step_minor' => 'BIGINT',
        'decided_by_profile_id' => 'INTEGER REFERENCES profiles(id) ON DELETE SET NULL',
        'decided_at' => 'TIMESTAMP',
    ];

    private const CATALOG_COLUMNS = ['rate_margin_bp' => 'INTEGER', 'rate_step_minor' => 'BIGINT', 'rate_accounts' => 'TEXT'];

    public static function up(Database $db): void
    {
        foreach (self::CATALOG_COLUMNS as $column => $type) {
            $db->exec('ALTER TABLE prop_catalogs ADD COLUMN IF NOT EXISTS ' . $column . ' ' . $type);
        }
        foreach (self::RATE_COLUMNS as $column => $type) {
            $db->exec('ALTER TABLE prop_rates ADD COLUMN IF NOT EXISTS ' . $column . ' ' . $type);
        }
        // migration-lint: allow index-not-concurrent (a handful of rates per catalog)
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_rates_proposed ON prop_rates(tenant_id, catalog_id) WHERE status = \'proposed\'');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_hour_suggestions (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                option_id               INTEGER       NOT NULL REFERENCES prop_options(id) ON DELETE CASCADE,
                from_version_id         INTEGER       NOT NULL REFERENCES prop_option_versions(id) ON DELETE CASCADE,
                sample_count            INTEGER       NOT NULL,
                median_minutes          INTEGER       NOT NULL,
                suggested_minutes       INTEGER       NOT NULL,
                status                  VARCHAR(12)   NOT NULL DEFAULT \'proposed\',
                decided_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                decided_at              TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_hour_suggestions_version ON prop_hour_suggestions(tenant_id, from_version_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_hour_suggestions_status ON prop_hour_suggestions(tenant_id, status)');

        // migration-lint: allow index-not-concurrent (a few dozen codes per workspace, and no row has an item yet)
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_time_codes_proposal_item ON time_codes(tenant_id, proposal_item_id) WHERE proposal_item_id IS NOT NULL');
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE time_codes DROP CONSTRAINT IF EXISTS fk_time_codes_proposal_item');
            // migration-lint: allow not-idempotent (the same constraint is dropped just above)
            $db->exec('ALTER TABLE time_codes ADD CONSTRAINT fk_time_codes_proposal_item FOREIGN KEY (proposal_item_id) REFERENCES prop_proposal_items(id) ON DELETE SET NULL NOT VALID');
            $db->exec('ALTER TABLE time_codes VALIDATE CONSTRAINT fk_time_codes_proposal_item');
        }
    }

    public static function down(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE time_codes DROP CONSTRAINT IF EXISTS fk_time_codes_proposal_item');
        }
        $db->exec('DROP INDEX IF EXISTS uq_time_codes_proposal_item');
        $db->exec('DROP TABLE IF EXISTS prop_hour_suggestions');
        $db->exec('DROP INDEX IF EXISTS uq_prop_rates_proposed');
        foreach (array_keys(self::RATE_COLUMNS) as $column) {
            $db->exec('ALTER TABLE prop_rates DROP COLUMN IF EXISTS ' . $column);
        }
        foreach (array_keys(self::CATALOG_COLUMNS) as $column) {
            $db->exec('ALTER TABLE prop_catalogs DROP COLUMN IF EXISTS ' . $column);
        }
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
