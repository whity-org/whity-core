<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Who switched a whole account off, and when (WHIT-2093).
 *
 * Only whoever runs the installation can do that since WHIT-2091, so a row with
 * `switched_off_at` was switched off by them and only they switch it on again.
 * Accounts that were off before this have neither: nobody knows who did it, and
 * their workspace may still switch them on.
 *
 * `switched_off_by` is a profile id without a foreign key, so the account stays
 * off for the workspace when that administrator's own profile goes.
 *
 * Idempotent and reversible.
 */
class AddWhoSwitchedAnAccountOff
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS switched_off_at TIMESTAMP');
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS switched_off_by INTEGER');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS switched_off_by');
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS switched_off_at');
    }
}
