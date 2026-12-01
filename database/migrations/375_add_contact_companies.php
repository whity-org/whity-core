<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddContactCompanies — companies live inside contacts (WHIT-1451, design
 * section 42 §4.3, register CR.6; owner, 1 December 2026: "Accept all").
 *
 * - `kind`: `person` (every existing contact) or `company`. A company is a
 *   contact like any other: quoted, invoiced, tagged, with a tax number.
 * - `company_id`: the company contact this person works at.
 * - `job_title`, `website`: what a sales team writes down.
 * - `owner_profile_id`: the person in the workspace who looks after the
 *   contact. Nothing is guessed: existing rows keep no owner.
 *
 * Nothing is backfilled: `contact_person` stays as it is, and staff turn a
 * contact into a company themselves (section 42 §4.3).
 *
 * Idempotent and reversible.
 */
final class AddContactCompanies
{
    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE contacts ADD COLUMN IF NOT EXISTS kind VARCHAR(10) NOT NULL DEFAULT 'person'");
        $db->exec('ALTER TABLE contacts ADD COLUMN IF NOT EXISTS company_id INTEGER REFERENCES contacts(id) ON DELETE SET NULL');
        $db->exec("ALTER TABLE contacts ADD COLUMN IF NOT EXISTS job_title VARCHAR(150) NOT NULL DEFAULT ''");
        $db->exec("ALTER TABLE contacts ADD COLUMN IF NOT EXISTS website VARCHAR(300) NOT NULL DEFAULT ''");
        $db->exec('ALTER TABLE contacts ADD COLUMN IF NOT EXISTS owner_profile_id INTEGER REFERENCES profiles(id) ON DELETE SET NULL');
        // migration-lint: allow index-not-concurrent (contacts holds a few hundred rows per workspace and the columns were added above, empty; no real customers yet, owner 16 Nov 2026)
        $db->exec('CREATE INDEX IF NOT EXISTS idx_contacts_tenant_company ON contacts(tenant_id, company_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_contacts_tenant_kind ON contacts(tenant_id, kind, name)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_contacts_tenant_kind');
        $db->exec('DROP INDEX IF EXISTS idx_contacts_tenant_company');
        foreach (['owner_profile_id', 'website', 'job_title', 'company_id', 'kind'] as $column) {
            $db->exec("ALTER TABLE contacts DROP COLUMN IF EXISTS {$column}");
        }
    }
}
