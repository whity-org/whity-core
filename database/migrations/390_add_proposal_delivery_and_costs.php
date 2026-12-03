<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddProposalDeliveryAndCosts — what happens once a phase is accepted, and the
 * running costs of the first two years (WHIT-1486, design section 44 §9.2,
 * §11, register PQ.17, PQ.22).
 *
 * - `prop_templates`, `prop_proposals`: `deposit_bp`, the share of a phase
 *   paid when it is accepted (the rest is paid when it is delivered), and
 *   `cost_inputs`, the sizes a person expects and how fast they grow.
 * - `prop_proposals.change_of_id`: the accepted proposal this one is a change
 *   request to. It shares that one's deal and its Taskaat project.
 * - `prop_proposals.taskaat_claimed_at`, `taskaat_problem`: one run at a time
 *   makes the project and its tasks, and what stopped the last one.
 * - `prop_phase_quotes.delivered_at`, `delivered_by_profile_id`: a person
 *   marked the phase as delivered.
 * - `prop_proposal_items.taskaat_done_at`: when its task was last seen done,
 *   so an option a person opens again is not closed again by the same news.
 *
 * Idempotent and reversible.
 */
final class AddProposalDeliveryAndCosts
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE prop_templates ADD COLUMN IF NOT EXISTS deposit_bp INTEGER NOT NULL DEFAULT 5000');
        $db->exec('ALTER TABLE prop_templates ADD COLUMN IF NOT EXISTS cost_inputs TEXT');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS deposit_bp INTEGER NOT NULL DEFAULT 5000');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS cost_inputs TEXT');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS change_of_id INTEGER REFERENCES prop_proposals(id) ON DELETE SET NULL');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS taskaat_claimed_at TIMESTAMP');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS taskaat_problem VARCHAR(500)');
        $db->exec('ALTER TABLE prop_phase_quotes ADD COLUMN IF NOT EXISTS delivered_at TIMESTAMP');
        $db->exec('ALTER TABLE prop_phase_quotes ADD COLUMN IF NOT EXISTS delivered_by_profile_id INTEGER REFERENCES profiles(id) ON DELETE SET NULL');
        $db->exec('ALTER TABLE prop_proposal_items ADD COLUMN IF NOT EXISTS taskaat_done_at VARCHAR(40)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE prop_proposal_items DROP COLUMN IF EXISTS taskaat_done_at');
        $db->exec('ALTER TABLE prop_phase_quotes DROP COLUMN IF EXISTS delivered_by_profile_id');
        $db->exec('ALTER TABLE prop_phase_quotes DROP COLUMN IF EXISTS delivered_at');
        foreach (['taskaat_problem', 'taskaat_claimed_at', 'change_of_id', 'cost_inputs', 'deposit_bp'] as $column) {
            $db->exec('ALTER TABLE prop_proposals DROP COLUMN IF EXISTS ' . $column);
        }
        $db->exec('ALTER TABLE prop_templates DROP COLUMN IF EXISTS cost_inputs');
        $db->exec('ALTER TABLE prop_templates DROP COLUMN IF EXISTS deposit_bp');
    }
}
