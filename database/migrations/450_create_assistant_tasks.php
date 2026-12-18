<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Work a person handed to their assistant in the Whity app (WHIT-1633).
 *
 * The work itself runs as the person's assigned workspace agent, through the
 * same calls an agent makes over MCP, so what needs approving waits in
 * `agent_proposals` and what ran is in `agent_actions`. This row only keeps
 * the hand-off together: what was asked (`kind`), the calls it made and
 * where each one stands (`steps`, JSON: `[{ref, tool, proposal_id, status,
 * error}]`), and a status for the list.
 *
 * - `status`: `waiting` (some steps wait for approval), `running`, `done`,
 *   `partly_done`, `failed`, `declined`, `nothing_to_do` or `off`.
 * - `agent_principal_id`: the `agent:<assignmentId>` it ran as.
 *
 * TENANT-OWNED; one person's own (`profile_id`).
 */
final class CreateAssistantTasks
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS assistant_tasks (
                id                 BIGSERIAL    PRIMARY KEY,
                tenant_id          INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id         INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                agent_principal_id VARCHAR(64)  NOT NULL DEFAULT '',
                kind               VARCHAR(64)  NOT NULL,
                status             VARCHAR(16)  NOT NULL DEFAULT 'running',
                steps              TEXT         NOT NULL DEFAULT '[]',
                message            TEXT,
                created_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at         TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS assistant_tasks_person_idx ON assistant_tasks (tenant_id, profile_id, created_at)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS assistant_tasks');
    }
}
