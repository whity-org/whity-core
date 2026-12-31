<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Questions an assistant asks the person it acts for (WHIT-2274).
 *
 * One row is one question with two to four answers to choose from. It changes
 * nothing by itself: no answer is never a yes, and an answer is never an
 * approval ({@see \Whity\Core\Agent\AgentQuestionRepository}).
 *
 *  - `agent_principal_id`: who asked, as proposals name it (an agent's
 *    assignment, a connected app, a key).
 *  - `open_slot`: 1 to 3 while it is open. The unique index is what holds an
 *    assistant to three open questions, however many it asks at the same moment.
 *  - `snoozed_until`: Later. It is out of the person's list until then.
 *  - `read_at`: when the assistant read the answer. It can't be changed after.
 *  - `announced_at`: when a notification last counted it, so questions close to
 *    each other share one.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible.
 */
final class CreateAgentQuestions
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS agent_questions (
                id                 BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id          INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                agent_principal_id VARCHAR(255) NOT NULL,
                profile_id         INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                question           TEXT         NOT NULL,
                reason             TEXT,
                options            TEXT         NOT NULL,
                suggested          SMALLINT     NOT NULL,
                suggested_why      TEXT,
                not_checked        TEXT,
                reason_against     TEXT,
                link               TEXT,
                due_at             TIMESTAMP,
                urgent             BOOLEAN      NOT NULL DEFAULT FALSE,
                status             VARCHAR(16)  NOT NULL DEFAULT 'open',
                open_slot          SMALLINT,
                answer             SMALLINT,
                note               TEXT,
                answered_at        TIMESTAMP,
                read_at            TIMESTAMP,
                snoozed_until      TIMESTAMP,
                announced_at       TIMESTAMP,
                created_at         TIMESTAMP    NOT NULL
            )
        ");
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_agent_questions_open_slot
                       ON agent_questions(tenant_id, profile_id, agent_principal_id, open_slot) WHERE open_slot IS NOT NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_agent_questions_person
                       ON agent_questions(tenant_id, profile_id, status, id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS agent_questions');
    }
}
