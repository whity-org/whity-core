<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * AddProposalAcceptance — the paper a proposal went out as, and what is kept
 * when a customer accepts a phase (WHIT-1480, design section 44 §10.1, §10.3,
 * register PQ.18, PQ.21).
 *
 * - `prop_proposals.document_id`: the issued PDF that went out.
 * - `prop_proposals.ask_signature`: accepting online needs a drawn signature.
 * - `prop_phase_quotes.evidence`: what was kept when the phase was accepted,
 *   as the exact JSON text that `seal` signs with the instance's key
 *   (`seal_key_id`): the name, the words ticked, the time, the address's hash,
 *   the PDF's hash and the hash of the phase's content.
 * - `prop_phase_quotes.paper_file_id`: the scan, when it was signed on paper.
 *
 * Idempotent and reversible.
 */
final class AddProposalAcceptance
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS document_id BIGINT REFERENCES documents(id) ON DELETE SET NULL');
        $db->exec('ALTER TABLE prop_proposals ADD COLUMN IF NOT EXISTS ask_signature BOOLEAN NOT NULL DEFAULT false');
        $db->exec('ALTER TABLE prop_phase_quotes ADD COLUMN IF NOT EXISTS evidence TEXT');
        $db->exec('ALTER TABLE prop_phase_quotes ADD COLUMN IF NOT EXISTS seal VARCHAR(200)');
        $db->exec('ALTER TABLE prop_phase_quotes ADD COLUMN IF NOT EXISTS seal_key_id VARCHAR(64)');
        $db->exec('ALTER TABLE prop_phase_quotes ADD COLUMN IF NOT EXISTS paper_file_id BIGINT REFERENCES stored_files(id) ON DELETE SET NULL');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE prop_phase_quotes DROP COLUMN IF EXISTS paper_file_id');
        $db->exec('ALTER TABLE prop_phase_quotes DROP COLUMN IF EXISTS seal_key_id');
        $db->exec('ALTER TABLE prop_phase_quotes DROP COLUMN IF EXISTS seal');
        $db->exec('ALTER TABLE prop_phase_quotes DROP COLUMN IF EXISTS evidence');
        $db->exec('ALTER TABLE prop_proposals DROP COLUMN IF EXISTS ask_signature');
        $db->exec('ALTER TABLE prop_proposals DROP COLUMN IF EXISTS document_id');
    }
}
