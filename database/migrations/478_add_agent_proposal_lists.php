<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * One approval for a list of calls (WHIT-1766).
 *
 * `agent_proposals.item_list` holds the calls an AI app asked for together, with
 * what became of each once the person decided, and which app asked; null is a
 * proposal for one call. They are kept in the row because they are decided, read
 * and expire with it, and there are at most 50.
 *
 * `agent_proposals.item_version` is the version of what a single call acts on, when
 * its plugin names one (SDK 1.249), so a call approved after the record changed is
 * refused; each call of a list keeps its own in the list.
 *
 * Idempotent and reversible.
 */
final class AddAgentProposalLists
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS item_list JSONB');
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS item_version VARCHAR(64)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS item_version');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS item_list');
    }
}
