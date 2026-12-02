<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * CreateProposalPriceBook — outside providers' prices, and which an option
 * triggers (WHIT-1472, design section 44 §9, register PQ.15-PQ.17).
 *
 * - `prop_price_entries`: a provider's item with its unit (`month`, `year`,
 *   `once`, `per_1000`, `per_unit`), price (NULL = not known yet: a person
 *   fills it in, never a guess), free tier, introductory months and renewal
 *   price, sizes of one product (`tier_group`, `capacity`), and the
 *   `source_url` and `checked_on` it was read from. Older than about 90 days
 *   is shown as stale (PQ.15).
 * - `prop_price_checks`: every change of price, renewal price, source or
 *   date, append-only (a trigger refuses UPDATE always and DELETE while the
 *   workspace exists), so a proposal can show what it was priced on.
 * - `prop_option_costs`: the running costs an option version triggers, with a
 *   quantity and a bilingual note ("per 1,000 messages a month").
 *
 * Numbered 386 (383-385 are held for the data feed lane). Tenant-owned, named
 * literally for TenantOwnedTablesTest and CoreTablesTest. Idempotent and
 * reversible.
 */
final class CreateProposalPriceBook
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_price_entries (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                provider                VARCHAR(120)  NOT NULL,
                item                    VARCHAR(200)  NOT NULL,
                items                   TEXT,
                unit                    VARCHAR(20)   NOT NULL DEFAULT \'month\',
                price_minor             BIGINT,
                currency                VARCHAR(3)    NOT NULL,
                free_quantity           BIGINT,
                free_unit               VARCHAR(40)   NOT NULL DEFAULT \'\',
                intro_months            INTEGER,
                renewal_price_minor     BIGINT,
                tier_group              VARCHAR(60),
                capacity                BIGINT,
                capacity_unit           VARCHAR(40)   NOT NULL DEFAULT \'\',
                source_url              VARCHAR(1000) NOT NULL DEFAULT \'\',
                checked_on              DATE,
                checked_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                note                    VARCHAR(1000) NOT NULL DEFAULT \'\',
                archived_at             TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin            VARCHAR(60),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_price_entries_provider ON prop_price_entries(tenant_id, provider, item)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_price_entries_checked ON prop_price_entries(tenant_id, checked_on)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_price_checks (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                entry_id                INTEGER       NOT NULL REFERENCES prop_price_entries(id) ON DELETE CASCADE,
                old_price_minor         BIGINT,
                new_price_minor         BIGINT,
                old_renewal_price_minor BIGINT,
                new_renewal_price_minor BIGINT,
                currency                VARCHAR(3)    NOT NULL,
                source_url              VARCHAR(1000) NOT NULL DEFAULT \'\',
                checked_on              DATE,
                checked_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed the price, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_price_checks_entry ON prop_price_checks(tenant_id, entry_id, created_at)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_option_costs (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                version_id              INTEGER       NOT NULL REFERENCES prop_option_versions(id) ON DELETE CASCADE,
                price_entry_id          INTEGER       NOT NULL REFERENCES prop_price_entries(id) ON DELETE RESTRICT,
                quantity                INTEGER       NOT NULL DEFAULT 1,
                quantity_note           TEXT
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_option_costs ON prop_option_costs(tenant_id, version_id, price_entry_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_option_costs_entry ON prop_option_costs(tenant_id, price_entry_id)');

        self::appendOnly($db);
    }

    public static function down(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_price_checks_append_only ON prop_price_checks');
            $db->exec('DROP FUNCTION IF EXISTS prop_price_checks_append_only()');
        } else {
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_price_checks_no_update');
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_price_checks_no_delete');
        }
        $db->exec('DROP TABLE IF EXISTS prop_option_costs');
        $db->exec('DROP TABLE IF EXISTS prop_price_checks');
        $db->exec('DROP TABLE IF EXISTS prop_price_entries');
    }

    private static function appendOnly(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION prop_price_checks_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'prop_price_checks is append-only: record a new check instead';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_price_checks_append_only ON prop_price_checks');
            $db->exec('CREATE TRIGGER trg_prop_price_checks_append_only BEFORE UPDATE OR DELETE ON prop_price_checks FOR EACH ROW EXECUTE FUNCTION prop_price_checks_append_only()');

            return;
        }
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_prop_price_checks_no_update BEFORE UPDATE ON prop_price_checks
            BEGIN SELECT RAISE(ABORT, 'prop_price_checks is append-only: record a new check instead'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_prop_price_checks_no_delete BEFORE DELETE ON prop_price_checks
            WHEN EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id)
            BEGIN SELECT RAISE(ABORT, 'prop_price_checks is append-only: record a new check instead'); END");
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
