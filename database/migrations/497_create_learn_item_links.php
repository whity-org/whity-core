<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Which skills a question practises and which facet values it has (design 57,
 * section 3), for building a test from filters.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnItemLinks
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_item_skills (
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                item_id BIGINT NOT NULL REFERENCES learn_items(id) ON DELETE CASCADE,
                skill_id BIGINT NOT NULL REFERENCES learn_skills(id) ON DELETE CASCADE,
                PRIMARY KEY (tenant_id, item_id, skill_id)
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_item_facet_values (
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                item_id BIGINT NOT NULL REFERENCES learn_items(id) ON DELETE CASCADE,
                facet_value_id BIGINT NOT NULL REFERENCES learn_facet_values(id) ON DELETE CASCADE,
                PRIMARY KEY (tenant_id, item_id, facet_value_id)
            )
            SQL);
        $db->exec("CREATE INDEX IF NOT EXISTS learn_item_skills_skill_idx ON learn_item_skills(tenant_id, skill_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_item_facet_values_value_idx ON learn_item_facet_values(tenant_id, facet_value_id)");
    }

    public static function down(Database $db): void
    {
        $db->exec("DROP TABLE IF EXISTS learn_item_facet_values");
        $db->exec("DROP TABLE IF EXISTS learn_item_skills");
    }
}
