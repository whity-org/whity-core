<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * CreateCrmLeads — interest that is not a customer yet (WHIT-1457, design
 * section 42 §5, register CR.3-CR.5; owner, 1 Dec 2026, Q1: a separate Leads
 * list).
 *
 * - `crm_leads`: who (name, company name, email, mobile, phone), what they
 *   asked about (`interest`, an estimated value in a currency), where it came
 *   from (`source`, `source_ref`: the form submission, conversation or import),
 *   its status (`new`, `contacted`, `converted`, `disqualified` with a reason)
 *   and its owner. Once converted it keeps `contact_id` and `deal_id`, as the
 *   record of where the customer came from. `external_ref` makes a plugin's
 *   capture idempotent.
 * - `crm_deals.lead_id` and `crm_activities.lead_id` (columns from 374 and 376)
 *   gain their foreign keys.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateCrmLeads
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_leads (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                    VARCHAR(200)  NOT NULL,
                company_name            VARCHAR(200)  NOT NULL DEFAULT \'\',
                email                   VARCHAR(320)  NOT NULL DEFAULT \'\',
                mobile                  VARCHAR(40)   NOT NULL DEFAULT \'\',
                phone                   VARCHAR(40)   NOT NULL DEFAULT \'\',
                interest                VARCHAR(1000) NOT NULL DEFAULT \'\',
                estimated_value_minor   BIGINT        NOT NULL DEFAULT 0,
                currency                VARCHAR(3)    NOT NULL,
                source                  VARCHAR(60)   NOT NULL DEFAULT \'manual\',
                source_ref              VARCHAR(128),
                status                  VARCHAR(15)   NOT NULL DEFAULT \'new\',
                owner_profile_id        INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                disqualify_reason       VARCHAR(500)  NOT NULL DEFAULT \'\',
                contact_id              INTEGER                REFERENCES contacts(id) ON DELETE SET NULL,
                deal_id                 INTEGER                REFERENCES crm_deals(id) ON DELETE SET NULL,
                converted_at            TIMESTAMP,
                converted_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                external_ref            VARCHAR(128),
                owner_plugin            VARCHAR(60),
                archived_at             TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_leads_status ON crm_leads(tenant_id, status, created_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_leads_email ON crm_leads(tenant_id, email)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_leads_mobile ON crm_leads(tenant_id, mobile)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_leads_owner ON crm_leads(tenant_id, owner_profile_id, status)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_crm_leads_external_ref ON crm_leads(tenant_id, external_ref) WHERE external_ref IS NOT NULL');

        // The lead columns the pipeline (374) and activities (376) kept for this phase.
        if ($db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            // migration-lint: allow constraint-not-valid (lead_id is empty everywhere: nothing wrote it before this migration)
            $db->exec('ALTER TABLE crm_deals DROP CONSTRAINT IF EXISTS fk_crm_deals_lead');
            // migration-lint: allow not-idempotent (the same constraint is dropped just above)
            $db->exec('ALTER TABLE crm_deals ADD CONSTRAINT fk_crm_deals_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE SET NULL');
            $db->exec('ALTER TABLE crm_activities DROP CONSTRAINT IF EXISTS fk_crm_activities_lead');
            // migration-lint: allow not-idempotent (the same constraint is dropped just above)
            $db->exec('ALTER TABLE crm_activities ADD CONSTRAINT fk_crm_activities_lead FOREIGN KEY (lead_id) REFERENCES crm_leads(id) ON DELETE CASCADE');
        }
        // migration-lint: allow index-not-concurrent (crm_activities is days old and lead_id is empty)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_activities_lead ON crm_activities(tenant_id, lead_id, occurred_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_crm_activities_lead');
        if ($db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $db->exec('ALTER TABLE crm_activities DROP CONSTRAINT IF EXISTS fk_crm_activities_lead');
            $db->exec('ALTER TABLE crm_deals DROP CONSTRAINT IF EXISTS fk_crm_deals_lead');
        }
        $db->exec('DROP TABLE IF EXISTS crm_leads');
    }
}
