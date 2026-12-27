<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Where the paper of a certificate signed by hand stands (WHIT-2156).
 *
 * Whoever signs is asked once it was printed, and answers one of three: printed
 * and signed, printed only, or neither. Until it is signed they say why not.
 *
 *  - `printed_at`, `signed_at`: when somebody said so; NULL is "not yet".
 *  - `paper_reason`: `printing`, `away` or `other` while it isn't signed, and
 *    `paper_note` their own words.
 *  - `paper_at`, `paper_by`: the last answer. NULL: nobody was asked, or nobody
 *    answered. Certificates the applicant was already told about count as signed,
 *    because whoever told them said so.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent and reversible.
 */
class AddPaperToRouteCertificates
{
    private const COLUMNS = [
        'printed_at' => 'TIMESTAMP',
        'signed_at' => 'TIMESTAMP',
        'paper_reason' => "TEXT CHECK (paper_reason IN ('printing', 'away', 'other'))",
        'paper_note' => 'TEXT',
        'paper_at' => 'TIMESTAMP',
        'paper_by' => 'INTEGER REFERENCES profiles(id) ON DELETE SET NULL',
    ];

    public static function up(Database $db): void
    {
        foreach (self::COLUMNS as $name => $type) {
            $db->exec("ALTER TABLE route_certificates ADD COLUMN IF NOT EXISTS {$name} {$type}");
        }
        $db->exec('UPDATE route_certificates SET printed_at = told_at, signed_at = told_at, paper_at = told_at, paper_by = told_by WHERE told_at IS NOT NULL AND paper_at IS NULL');
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::COLUMNS) as $name) {
            $db->exec("ALTER TABLE route_certificates DROP COLUMN IF EXISTS {$name}");
        }
    }
}
