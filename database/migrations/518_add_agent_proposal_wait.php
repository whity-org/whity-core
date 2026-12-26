<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * An approval that waits before it goes (WHIT-2154).
 *
 * `agent_proposals.run_after` is when an approved order, letter or message goes
 * (UTC); until then the person can take it back. Null: it ran when it was
 * approved. `run_started_at` is when its run was claimed, so it goes once at
 * most, also when a worker stops halfway. `held` is what the person decided (the
 * edited arguments, the items kept, how they proved it is them), kept only until
 * the run begins. `came_back` says why one that waited didn't run and waits for the
 * person again; it is cleared when they decide.
 *
 * Idempotent and reversible.
 */
final class AddAgentProposalWait
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS run_after TIMESTAMP');
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS run_started_at TIMESTAMP');
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS held JSONB');
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS came_back VARCHAR(40)');
        // The few that wait or were left behind, for the look every five minutes.
        SafeIndex::create($db, 'idx_agent_proposals_held', 'agent_proposals', 'run_after, id', where: 'run_after IS NOT NULL AND result IS NULL');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP INDEX IF EXISTS idx_agent_proposals_held');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS came_back');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS held');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS run_started_at');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS run_after');
    }
}
