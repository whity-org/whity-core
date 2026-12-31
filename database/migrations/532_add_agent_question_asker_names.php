<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\Backfill;
use Whity\Database\Migration\SafeIndex;

/**
 * Assistants that share one connection each have their own questions (WHIT-2282).
 *
 *  - `asked_as`: the short name an assistant gave itself, as it is shown; empty
 *    when it gave none. A label and no identity ({@see \Whity\Core\Agent\AskerName}).
 *  - `asker_key`: the same name without capitals: what groups the questions.
 *  - `open_slot` counts to 3 for each name now, no longer for the whole connection.
 *  - `connection_slot`: 1 to 60 while it is open, for the whole connection. Its
 *    unique index is the ceiling, however many names ask at the same moment.
 *
 * Questions from before belong to the group without a name and keep their place.
 * Idempotent and reversible.
 */
final class AddAgentQuestionAskerNames
{
    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE agent_questions ADD COLUMN IF NOT EXISTS asked_as VARCHAR(60) NOT NULL DEFAULT ''");
        $db->exec("ALTER TABLE agent_questions ADD COLUMN IF NOT EXISTS asker_key VARCHAR(60) NOT NULL DEFAULT ''");
        $db->exec('ALTER TABLE agent_questions ADD COLUMN IF NOT EXISTS connection_slot SMALLINT');
        // An assistant had 1 to 3, each once, so the same numbers fit here.
        Backfill::inBatches($db, table: 'agent_questions', set: 'connection_slot = open_slot', where: 'open_slot IS NOT NULL AND connection_slot IS NULL');
        // The new ones first, so there is no moment without a limit.
        SafeIndex::create($db, 'uq_agent_questions_name_slot', 'agent_questions', 'tenant_id, profile_id, agent_principal_id, asker_key, open_slot', unique: true, where: 'open_slot IS NOT NULL');
        SafeIndex::create($db, 'uq_agent_questions_connection_slot', 'agent_questions', 'tenant_id, profile_id, agent_principal_id, connection_slot', unique: true, where: 'connection_slot IS NOT NULL');
        SafeIndex::drop($db, 'uq_agent_questions_open_slot');
    }

    public static function down(Database $db): void
    {
        // Several names had a first place each. They stay open, and stop counting.
        Backfill::inBatches($db, table: 'agent_questions', set: 'open_slot = NULL', where: "asker_key <> '' AND open_slot IS NOT NULL");
        SafeIndex::create($db, 'uq_agent_questions_open_slot', 'agent_questions', 'tenant_id, profile_id, agent_principal_id, open_slot', unique: true, where: 'open_slot IS NOT NULL');
        SafeIndex::drop($db, 'uq_agent_questions_connection_slot');
        SafeIndex::drop($db, 'uq_agent_questions_name_slot');
        $db->exec('ALTER TABLE agent_questions DROP COLUMN IF EXISTS connection_slot');
        $db->exec('ALTER TABLE agent_questions DROP COLUMN IF EXISTS asker_key');
        $db->exec('ALTER TABLE agent_questions DROP COLUMN IF EXISTS asked_as');
    }
}
