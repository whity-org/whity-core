<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Questions and their versions (design 57, section 3):
 *
 *  - `learn_items`: one question in a course, by a `uid` that stays the same
 *    across imports, its type and its place in review. `current_version_id` is
 *    the published version learners get.
 *  - `learn_item_versions`: every version, insert only once approved. An edit to
 *    a published question makes a new draft; answers keep the version they
 *    answered. Who wrote it and who approved it are kept.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnItems
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_items (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                uid VARCHAR(64) NOT NULL,
                type_key VARCHAR(20) NOT NULL CHECK (type_key IN ('mcq_single', 'mcq_multi', 'true_false', 'numeric')),
                status VARCHAR(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'in_review', 'approved', 'published', 'retired')),
                current_version_id BIGINT,
                source VARCHAR(10) NOT NULL DEFAULT 'own' CHECK (source IN ('own', 'plugin', 'import')),
                source_ref VARCHAR(255),
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_item_versions (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                item_id BIGINT NOT NULL REFERENCES learn_items(id) ON DELETE CASCADE,
                version_no INTEGER NOT NULL,
                stimulus_id BIGINT REFERENCES learn_stimuli(id) ON DELETE SET NULL,
                stem TEXT NOT NULL,
                options TEXT NOT NULL DEFAULT '[]',
                answer_key TEXT NOT NULL DEFAULT '{}',
                explanation TEXT NOT NULL DEFAULT '{}',
                key_point TEXT NOT NULL DEFAULT '{}',
                refs TEXT NOT NULL DEFAULT '{}',
                difficulty VARCHAR(6) NOT NULL DEFAULT 'medium' CHECK (difficulty IN ('easy', 'medium', 'hard')),
                est_seconds INTEGER,
                origin VARCHAR(10) NOT NULL DEFAULT 'person' CHECK (origin IN ('person', 'ai', 'plugin')),
                created_by_profile_id INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
                approved_by_profile_id INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
                approved_at TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_items_uid ON learn_items(tenant_id, course_id, uid)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_items_course_status_idx ON learn_items(tenant_id, course_id, status)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_item_versions_no ON learn_item_versions(tenant_id, item_id, version_no)");
        // The published version is one of the question's own: the key can only
        // come once both tables exist. SQLite (local tests) can't add it later.
        if ($db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $db->exec('ALTER TABLE learn_items DROP CONSTRAINT IF EXISTS fk_learn_items_current_version');
            // migration-lint: allow not-idempotent (the same constraint is dropped just above)
            $db->exec('ALTER TABLE learn_items ADD CONSTRAINT fk_learn_items_current_version FOREIGN KEY (current_version_id) REFERENCES learn_item_versions(id) ON DELETE SET NULL');
        }
    }

    public static function down(Database $db): void
    {
        if ($db->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $db->exec('ALTER TABLE IF EXISTS learn_items DROP CONSTRAINT IF EXISTS fk_learn_items_current_version');
        }
        $db->exec("DROP TABLE IF EXISTS learn_item_versions");
        $db->exec("DROP TABLE IF EXISTS learn_items");
    }
}
