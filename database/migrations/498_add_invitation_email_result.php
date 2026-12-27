<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * What became of an invitation's email, for the person who invited (WHIT-2025).
 *
 *  - `email_result`: `sent` (the mail server took it), `failed`, or `off` (this
 *    server sends none). NULL: nobody knows, as for every row from before this.
 *  - `emailed_at`: when the mail server took it.
 *  - `opened_at`: when the page behind the current link was first opened in
 *    a browser. Nothing about the reader is kept.
 *
 * Sending again gives a new link and clears all three. Idempotent and reversible.
 */
class AddInvitationEmailResult
{
    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE invitations ADD COLUMN IF NOT EXISTS email_result VARCHAR(16)
            CHECK (email_result IN ('sent', 'failed', 'off'))");
        $db->exec('ALTER TABLE invitations ADD COLUMN IF NOT EXISTS emailed_at TIMESTAMP');
        $db->exec('ALTER TABLE invitations ADD COLUMN IF NOT EXISTS opened_at TIMESTAMP');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS opened_at');
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS emailed_at');
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS email_result');
    }
}
