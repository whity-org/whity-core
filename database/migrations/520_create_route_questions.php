<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Questions to the applicant while their application is read (WHIT-2156).
 *
 *  - `route_questions`: one conversation about one question of the form, between
 *    whoever holds a review stage and the person who applied. One open
 *    conversation per question; `closed_at` is when somebody at the stage said
 *    it is answered. `field_title` is the question as it was then (JSON, by
 *    language), so it still reads well after the form is changed.
 *  - `route_question_messages`: what each of them wrote, oldest first.
 *
 * The application stays where it is and its answers don't change. A reviewer who
 * is asked for an opinion reads none of it.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible.
 */
class CreateRouteQuestions
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS route_questions (
                id          BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                route_id    BIGINT       NOT NULL REFERENCES document_routes(id) ON DELETE CASCADE,
                step_id     BIGINT       NOT NULL REFERENCES document_route_steps(id) ON DELETE CASCADE,
                field_key   VARCHAR(255) NOT NULL,
                field_title TEXT,
                asked_by    INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                created_at  TIMESTAMP    NOT NULL,
                closed_at   TIMESTAMP,
                closed_by   INTEGER      REFERENCES profiles(id) ON DELETE SET NULL
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_route_questions_open
                       ON route_questions(tenant_id, route_id, field_key) WHERE closed_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_questions_route ON route_questions(tenant_id, route_id)');
        $db->exec('
            CREATE TABLE IF NOT EXISTS route_question_messages (
                id             BIGSERIAL NOT NULL PRIMARY KEY,
                tenant_id      INTEGER   NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                question_id    BIGINT    NOT NULL REFERENCES route_questions(id) ON DELETE CASCADE,
                profile_id     INTEGER   REFERENCES profiles(id) ON DELETE SET NULL,
                from_applicant BOOLEAN   NOT NULL DEFAULT FALSE,
                body           TEXT      NOT NULL,
                created_at     TIMESTAMP NOT NULL
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_question_messages_question
                       ON route_question_messages(tenant_id, question_id, id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS route_question_messages');
        $db->exec('DROP TABLE IF EXISTS route_questions');
    }
}
