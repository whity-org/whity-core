<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Who learns and who teaches (design 57, sections 3 and 4). Personal data.
 *
 *  - `learn_enrolments`: a contact in a course, with an optional group, from
 *    and until. One row per contact and course; ending keeps the row, and the
 *    keeping time (section 5) runs from `ended_at`.
 *  - `learn_teachers`: a member of staff who teaches a course, or only one of
 *    its groups. A teacher reads results of these learners only; another
 *    course answers 404.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnEnrolments
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_enrolments (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                contact_id INTEGER NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
                group_ref VARCHAR(64),
                status VARCHAR(6) NOT NULL DEFAULT 'active' CHECK (status IN ('active', 'ended')),
                started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                ended_at TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_teachers (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                profile_id INTEGER NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                group_ref VARCHAR(64),
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_enrolments_contact ON learn_enrolments(tenant_id, course_id, contact_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_enrolments_contact_idx ON learn_enrolments(tenant_id, contact_id)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_enrolments_ended_idx ON learn_enrolments(tenant_id, ended_at)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_teachers ON learn_teachers(tenant_id, course_id, profile_id, COALESCE(group_ref, ''))");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_teachers_profile_idx ON learn_teachers(tenant_id, profile_id)");
    }

    public static function down(Database $db): void
    {
        $db->exec("DROP TABLE IF EXISTS learn_teachers");
        $db->exec("DROP TABLE IF EXISTS learn_enrolments");
    }
}
