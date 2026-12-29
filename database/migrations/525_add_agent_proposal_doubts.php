<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What an assistant says about its own request (WHIT-2192): what it didn't check,
 * and its best reason against doing it. Its own words, plain text, at most
 * {@see \Whity\Core\Agent\ProposalDoubts::MAX_LENGTH} characters each, and null
 * when it said nothing, as on every request that exists now.
 *
 * Idempotent and reversible.
 */
final class AddAgentProposalDoubts
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS not_checked TEXT');
        $db->exec('ALTER TABLE agent_proposals ADD COLUMN IF NOT EXISTS reason_against TEXT');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS reason_against');
        $db->exec('ALTER TABLE agent_proposals DROP COLUMN IF EXISTS not_checked');
    }
}
