<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The record of the other product that looks like the one Whity was sending
 * (WHIT-2036): the same email came in, which is no proof, so a person says
 * whether it is the one. Its id there, and its name to recognise it by.
 *
 * Idempotent and reversible.
 */
final class AddFoundToConnectionSyncSending
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE connection_sync_sending ADD COLUMN IF NOT EXISTS found_id VARCHAR(255)');
        $db->exec('ALTER TABLE connection_sync_sending ADD COLUMN IF NOT EXISTS found_name VARCHAR(255)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE connection_sync_sending DROP COLUMN IF EXISTS found_name');
        $db->exec('ALTER TABLE connection_sync_sending DROP COLUMN IF EXISTS found_id');
    }
}
