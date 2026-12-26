<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Tests and answers (design 57, section 3). Personal data.
 *
 *  - `learn_sessions`: one test a learner took, made or repeated by the
 *    phone's `client_uuid`, with `version` for If-Match.
 *  - `learn_responses`: one answer, insert only, marked again on the server.
 *    `contact_id` is cleared when the learner deletes their account, so a
 *    question's totals still count but nobody can tell whose answer it was.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible. Design 57 (WHIT-1662).
 */
final class CreateLearnSessions
{
    public static function up(Database $db): void
    {
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_sessions (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                client_uuid VARCHAR(36) NOT NULL,
                contact_id INTEGER NOT NULL REFERENCES contacts(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                mode VARCHAR(5) NOT NULL CHECK (mode IN ('tutor', 'timed')),
                filters TEXT NOT NULL DEFAULT '{}',
                item_version_ids TEXT NOT NULL DEFAULT '[]',
                time_limit_s INTEGER,
                time_used_s INTEGER NOT NULL DEFAULT 0,
                started_at TIMESTAMP,
                timed_by VARCHAR(5) CHECK (timed_by IS NULL OR timed_by IN ('core', 'phone')),
                state VARCHAR(9) NOT NULL DEFAULT 'open' CHECK (state IN ('open', 'paused', 'submitted')),
                version INTEGER NOT NULL DEFAULT 1,
                submitted_at TIMESTAMP,
                review_opened_at TIMESTAMP,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec(<<<'SQL'
            CREATE TABLE IF NOT EXISTS learn_responses (
                id BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                client_uuid VARCHAR(36) NOT NULL,
                session_id BIGINT REFERENCES learn_sessions(id) ON DELETE SET NULL,
                contact_id INTEGER REFERENCES contacts(id) ON DELETE CASCADE,
                course_id BIGINT NOT NULL REFERENCES learn_courses(id) ON DELETE CASCADE,
                item_id BIGINT NOT NULL REFERENCES learn_items(id) ON DELETE CASCADE,
                item_version_id BIGINT NOT NULL REFERENCES learn_item_versions(id) ON DELETE CASCADE,
                answer TEXT NOT NULL,
                correct BOOLEAN NOT NULL,
                client_correct BOOLEAN,
                seconds INTEGER NOT NULL DEFAULT 0,
                changed BOOLEAN NOT NULL DEFAULT FALSE,
                late BOOLEAN NOT NULL DEFAULT FALSE,
                answered_at TIMESTAMP NOT NULL,
                received_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
            SQL);
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_sessions_client ON learn_sessions(tenant_id, client_uuid)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_sessions_contact_idx ON learn_sessions(tenant_id, contact_id, course_id)");
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_learn_responses_client ON learn_responses(tenant_id, client_uuid)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_responses_contact_idx ON learn_responses(tenant_id, contact_id, item_id, answered_at)");
        $db->exec("CREATE INDEX IF NOT EXISTS learn_responses_course_idx ON learn_responses(tenant_id, course_id, answered_at)");
    }

    public static function down(Database $db): void
    {
        $db->exec("DROP TABLE IF EXISTS learn_responses");
        $db->exec("DROP TABLE IF EXISTS learn_sessions");
    }
}
