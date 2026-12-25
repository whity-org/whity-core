<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * How an address and a membership came to be (WHIT-1910).
 *
 *  - `profile_emails.shown_by`: how the person showed they hold the address
 *    (`link`, `code`, `provider`). NULL: nobody has. A row whose writer forgot to
 *    say so is NULL too, so forgetting never makes an address proven. Rows from
 *    before this column say `before`: they work as they did, and can be counted.
 *  - `profile_emails.vouched_by_tenant_id`: the workspace whose administrator
 *    typed the address or a password for the account. That workspace may rely on
 *    its own word; others wait until the person has shown they hold the address.
 *    No foreign key on purpose: a deleted workspace changes nothing about it.
 *  - `profile_emails.vouched_at`: when that was, for an address its owner had
 *    shown before. Only what was added since can be somebody else's. NULL: the
 *    address was never shown, or was typed too, so nothing about it is certain.
 *  - `profile_emails.vouched_second_step`: a hash of the second step that was on
 *    at that moment. While it is still the same one, it is the person's own.
 *  - `password_resets.email`: the address a reset link was mailed to.
 *  - `memberships.added_to_existing`: an administrator added a person who
 *    already had an account, so how that person signs in stays theirs.
 *  - `invitations.link_shown`: the link was handed to the inviter instead of
 *    emailed, so opening it says nothing about the address.
 *
 * Existing rows keep today's behaviour. Idempotent and reversible.
 */
class AddAddressAndMembershipOrigin
{
    public static function up(Database $db): void
    {
        // The default fills the rows that are there; new ones must say it themselves.
        $db->exec("ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS shown_by VARCHAR(16) DEFAULT 'before'");
        $db->exec('ALTER TABLE profile_emails ALTER COLUMN shown_by DROP DEFAULT');
        $db->exec('ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS vouched_by_tenant_id INTEGER');
        $db->exec('ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS vouched_at TIMESTAMP');
        $db->exec('ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS vouched_second_step CHAR(64)');
        $db->exec('ALTER TABLE password_resets ADD COLUMN IF NOT EXISTS email VARCHAR(255)');
        $db->exec('ALTER TABLE memberships ADD COLUMN IF NOT EXISTS added_to_existing BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('ALTER TABLE invitations ADD COLUMN IF NOT EXISTS link_shown BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS link_shown');
        $db->exec('ALTER TABLE memberships DROP COLUMN IF EXISTS added_to_existing');
        $db->exec('ALTER TABLE password_resets DROP COLUMN IF EXISTS email');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS vouched_second_step');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS vouched_at');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS vouched_by_tenant_id');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS shown_by');
    }
}
