<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddProposalGuidedSetup — a template's questions, answered by the team or by
 * a customer from a link (WHIT-1488, design section 44 §12 P6).
 *
 * - `prop_templates.questions`: the questions, each with its answers and the
 *   options each answer adds or takes out, by key.
 * - `prop_proposals.setup`: the questions and answers it was started from, as
 *   they were worded then, with who answered.
 * - `prop_setup_links`: the questions sent to a customer. Only the link's hash
 *   is kept. It expires, can be withdrawn, and is answered once; the answers
 *   make a draft (`proposal_id`) for the person who sent it.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class AddProposalGuidedSetup
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE prop_templates ADD COLUMN IF NOT EXISTS questions TEXT');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS setup TEXT');
        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_setup_links (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                template_id             INTEGER       NOT NULL REFERENCES prop_templates(id) ON DELETE CASCADE,
                contact_id              INTEGER       NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
                deal_id                 INTEGER                REFERENCES crm_deals(id) ON DELETE SET NULL,
                title                   VARCHAR(200)  NOT NULL DEFAULT \'\',
                language                VARCHAR(8)    NOT NULL DEFAULT \'en\',
                token_hash              VARCHAR(64)   NOT NULL,
                expires_at              TIMESTAMP     NOT NULL,
                withdrawn_at            TIMESTAMP,
                answered_at             TIMESTAMP,
                proposal_id             INTEGER                REFERENCES prop_proposals(id) ON DELETE SET NULL,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_setup_links_token ON prop_setup_links(token_hash)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_setup_links_open ON prop_setup_links(tenant_id, answered_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_setup_links_proposal ON prop_setup_links(proposal_id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS prop_setup_links');
        $db->exec('ALTER TABLE prop_proposals DROP COLUMN IF EXISTS setup');
        $db->exec('ALTER TABLE prop_templates DROP COLUMN IF EXISTS questions');
    }
}
