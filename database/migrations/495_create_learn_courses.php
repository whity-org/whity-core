<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What a workspace teaches (design 57, section 3):
 *
 *  - `learn_courses`: a course, its title and summary by language (JSON), its
 *    languages and settings, and whether it is a draft, published or archived.
 *  - `learn_facets` and `learn_facet_values`: ways to group its questions, such
 *    as subject and system, and their values.
 *  - `learn_skills`: what a question practises.
 *  - `learn_stimuli`: a case that several questions share.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnCourses
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_courses (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                handle VARCHAR(64) NOT NULL,
                title TEXT NOT NULL,
                summary TEXT NOT NULL DEFAULT '{}',
                languages TEXT NOT NULL DEFAULT '["en"]',
                status VARCHAR(10) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft', 'published', 'archived')),
                settings TEXT NOT NULL DEFAULT '{}',
                timed_only BOOLEAN NOT NULL DEFAULT FALSE,
                created_by_profile_id INTEGER REFERENCES profiles(id) ON DELETE SET NULL,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_facets (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                key VARCHAR(64) NOT NULL,
                name TEXT NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_facet_values (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                facet_id BIGINT NOT NULL REFERENCES learn_facets(id) ON DELETE CASCADE,
                key VARCHAR(64) NOT NULL,
                name TEXT NOT NULL,
                position INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_skills (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                key VARCHAR(64) NOT NULL,
                title TEXT NOT NULL,
                description TEXT NOT NULL DEFAULT '{}',
                position INTEGER NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_stimuli (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                uid VARCHAR(64) NOT NULL,
                body TEXT NOT NULL,
                media TEXT NOT NULL DEFAULT '[]',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_courses_handle ON learn_courses(tenant_id, handle)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_facets_key ON learn_facets(tenant_id, course_id, key)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_facet_values_key ON learn_facet_values(tenant_id, facet_id, key)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_skills_key ON learn_skills(tenant_id, course_id, key)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_stimuli_uid ON learn_stimuli(tenant_id, course_id, uid)");
    }

    public static function down(Database $db): void
    {
        $db->exec("DROP TABLE IF EXISTS learn_stimuli");
        $db->exec("DROP TABLE IF EXISTS learn_skills");
        $db->exec("DROP TABLE IF EXISTS learn_facet_values");
        $db->exec("DROP TABLE IF EXISTS learn_facets");
        $db->exec("DROP TABLE IF EXISTS learn_courses");
    }
}
