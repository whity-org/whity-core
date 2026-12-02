<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateProposals — proposals built from the option catalog (WHIT-1479,
 * design section 44 §5, §10, register PQ.5-PQ.9, PQ.13, PQ.19-PQ.21).
 *
 * - `prop_rates`: the hourly rate a person approved for a catalog. The newest
 *   `approved` one prices new drafts; earlier ones are `replaced`. Until the
 *   rate is worked out from real costs (P4) a person types it.
 * - `prop_proposals`: a proposal to a customer. A draft changes freely and
 *   keeps its rate until someone moves it to the new one; sending freezes it.
 *   The links' raw tokens are never kept, only their hashes.
 * - `prop_phase_quotes`: the contracts a proposal was sent as, each with its
 *   quote (`sales_quotes`), so each phase is accepted on its own.
 * - `prop_proposal_items`: the options picked, each at one published version,
 *   with the hours for this customer and, once sent, its frozen prices.
 * - `prop_credit_uses`: which earlier, paid work gave which credit; one use
 *   per source, given back when the contract is declined, expires or is
 *   withdrawn.
 * - `sales_quotes.proposal_id`: the proposal a quote belongs to.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateProposals
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_rates (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                catalog_id              INTEGER       NOT NULL REFERENCES prop_catalogs(id) ON DELETE CASCADE,
                rate_minor              BIGINT        NOT NULL,
                currency                VARCHAR(3)    NOT NULL,
                status                  VARCHAR(20)   NOT NULL DEFAULT \'approved\',
                note                    VARCHAR(500)  NOT NULL DEFAULT \'\',
                approved_by_profile_id  INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                approved_at             TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (rate_minor > 0)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_rates_approved ON prop_rates(tenant_id, catalog_id) WHERE status = \'approved\'');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_rates_catalog ON prop_rates(tenant_id, catalog_id, id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_proposals (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                number                  VARCHAR(40),
                title                   VARCHAR(200)  NOT NULL,
                status                  VARCHAR(20)   NOT NULL DEFAULT \'draft\',
                catalog_id              INTEGER       NOT NULL REFERENCES prop_catalogs(id),
                template_id             INTEGER                REFERENCES prop_templates(id) ON DELETE SET NULL,
                cloned_from_id          INTEGER                REFERENCES prop_proposals(id) ON DELETE SET NULL,
                contact_id              INTEGER       NOT NULL REFERENCES contacts(id),
                company_id              INTEGER                REFERENCES contacts(id) ON DELETE SET NULL,
                deal_id                 INTEGER                REFERENCES crm_deals(id) ON DELETE SET NULL,
                currency                VARCHAR(3)    NOT NULL,
                rate_id                 INTEGER                REFERENCES prop_rates(id) ON DELETE SET NULL,
                rate_minor              BIGINT,
                rules                   TEXT,
                tax_category            VARCHAR(40)   NOT NULL DEFAULT \'standard\',
                tax_bp                  INTEGER       NOT NULL DEFAULT 0,
                net_minor               BIGINT        NOT NULL DEFAULT 0,
                tax_minor               BIGINT        NOT NULL DEFAULT 0,
                total_minor             BIGINT        NOT NULL DEFAULT 0,
                language                VARCHAR(4)    NOT NULL DEFAULT \'en\',
                valid_until             DATE          NOT NULL,
                terms                   TEXT,
                payment_terms           TEXT,
                notes                   TEXT          NOT NULL DEFAULT \'\',
                provider_quoted         TEXT          NOT NULL DEFAULT \'[]\',
                running_costs           TEXT,
                public_token_hash       VARCHAR(64),
                scope_token_hash        VARCHAR(64),
                idempotency_key         VARCHAR(128),
                owner_plugin            VARCHAR(60),
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that drafted it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                sent_by_profile_id      INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                submitted_at            TIMESTAMP,
                sent_at                 TIMESTAMP,
                cancelled_at            TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_proposals_number ON prop_proposals(tenant_id, number) WHERE number IS NOT NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_proposals_idempotency ON prop_proposals(tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_proposals_public ON prop_proposals(public_token_hash) WHERE public_token_hash IS NOT NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_proposals_scope ON prop_proposals(scope_token_hash) WHERE scope_token_hash IS NOT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_proposals_status ON prop_proposals(tenant_id, status, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_proposals_contact ON prop_proposals(tenant_id, contact_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_proposals_deal ON prop_proposals(tenant_id, deal_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_phase_quotes (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                proposal_id             INTEGER       NOT NULL REFERENCES prop_proposals(id) ON DELETE CASCADE,
                group_id                INTEGER                REFERENCES prop_groups(id) ON DELETE SET NULL,
                position                INTEGER       NOT NULL DEFAULT 1,
                names                   TEXT,
                totals                  TEXT          NOT NULL DEFAULT \'{}\',
                quote_id                INTEGER       NOT NULL REFERENCES sales_quotes(id),
                accepted_at             TIMESTAMP,
                closed_at               TIMESTAMP,
                annex_document_id       BIGINT                 REFERENCES documents(id) ON DELETE SET NULL,
                taskaat_project_ref     VARCHAR(100),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_phase_quotes_quote ON prop_phase_quotes(tenant_id, quote_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_phase_quotes_proposal ON prop_phase_quotes(tenant_id, proposal_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_proposal_items (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                proposal_id             INTEGER       NOT NULL REFERENCES prop_proposals(id) ON DELETE CASCADE,
                option_id               INTEGER       NOT NULL REFERENCES prop_options(id),
                option_version_id       INTEGER       NOT NULL REFERENCES prop_option_versions(id),
                group_id                INTEGER                REFERENCES prop_groups(id) ON DELETE SET NULL,
                group_names             TEXT,
                position                INTEGER       NOT NULL DEFAULT 0,
                minutes                 INTEGER       NOT NULL DEFAULT 0,
                adjust_reason           VARCHAR(300)  NOT NULL DEFAULT \'\',
                credit_removed_reason   VARCHAR(300),
                added_by_rule           VARCHAR(10),
                feature_key             VARCHAR(60),
                list_price_minor        BIGINT        NOT NULL DEFAULT 0,
                reuse_of_item_id        INTEGER                REFERENCES prop_proposal_items(id) ON DELETE SET NULL,
                reuse_minor             BIGINT        NOT NULL DEFAULT 0,
                credit_minor            BIGINT        NOT NULL DEFAULT 0,
                price_minor             BIGINT        NOT NULL DEFAULT 0,
                phase_quote_id          INTEGER                REFERENCES prop_phase_quotes(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (minutes >= 0)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_proposal_items_option ON prop_proposal_items(tenant_id, proposal_id, option_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_proposal_items_phase ON prop_proposal_items(tenant_id, phase_quote_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_proposal_items_feature ON prop_proposal_items(tenant_id, feature_key)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_credit_uses (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                source_item_id          INTEGER       NOT NULL REFERENCES prop_proposal_items(id),
                item_id                 INTEGER       NOT NULL REFERENCES prop_proposal_items(id) ON DELETE CASCADE,
                amount_minor            BIGINT        NOT NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (amount_minor > 0)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_credit_uses_source ON prop_credit_uses(tenant_id, source_item_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_credit_uses_item ON prop_credit_uses(tenant_id, item_id)');

        $db->exec('ALTER TABLE sales_quotes ADD COLUMN IF NOT EXISTS proposal_id INTEGER REFERENCES prop_proposals(id) ON DELETE SET NULL');
        // migration-lint: allow index-not-concurrent (the column was added above and is empty; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_sales_quotes_proposal ON sales_quotes(tenant_id, proposal_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_sales_quotes_proposal');
        $db->exec('ALTER TABLE sales_quotes DROP COLUMN IF EXISTS proposal_id');
        $db->exec('DROP TABLE IF EXISTS prop_credit_uses');
        $db->exec('DROP TABLE IF EXISTS prop_proposal_items');
        $db->exec('DROP TABLE IF EXISTS prop_phase_quotes');
        $db->exec('DROP TABLE IF EXISTS prop_proposals');
        $db->exec('DROP TABLE IF EXISTS prop_rates');
    }
}
