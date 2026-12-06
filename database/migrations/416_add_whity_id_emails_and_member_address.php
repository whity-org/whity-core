<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Several email addresses on one Whity ID (WHIT-1547, WID-60).
 *
 * - `profile_emails.source`: where a confirmed address came from. NULL is the
 *   person's own (added and confirmed in core, or the sign-in address);
 *   `whity_id` is one of the other proved addresses Whity ID sends in its
 *   `whity_emails` claim. Only `whity_id` rows are removed when Whity ID stops
 *   sending them, so an address the person confirmed here is never touched.
 * - `memberships.contact_email`: the address a workspace knows the person by,
 *   when they joined it with one that is not their main address (it matched
 *   the workspace's email domains). NULL means the main address, as before.
 *
 * Both new, all-NULL columns. Idempotent and reversible.
 */
final class AddWhityIdEmailsAndMemberAddress
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS source VARCHAR(16)');
        $db->exec('ALTER TABLE memberships ADD COLUMN IF NOT EXISTS contact_email VARCHAR(255)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE memberships DROP COLUMN IF EXISTS contact_email');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS source');
    }
}
