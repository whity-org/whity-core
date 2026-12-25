<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * How an address and a membership came to be (WHIT-1910).
 *
 *  - `profile_emails.vouched_by_tenant_id`: the workspace whose administrator
 *    typed the address when they made the account. Its owner can sign in with it
 *    as before; other workspaces wait until the person has shown they hold it.
 *    NULL means shown, or from before this column. No foreign key on purpose: a
 *    deleted workspace must not turn a typed address into a shown one.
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
        $db->exec('ALTER TABLE profile_emails ADD COLUMN IF NOT EXISTS vouched_by_tenant_id INTEGER');
        $db->exec('ALTER TABLE memberships ADD COLUMN IF NOT EXISTS added_to_existing BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('ALTER TABLE invitations ADD COLUMN IF NOT EXISTS link_shown BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS link_shown');
        $db->exec('ALTER TABLE memberships DROP COLUMN IF EXISTS added_to_existing');
        $db->exec('ALTER TABLE profile_emails DROP COLUMN IF EXISTS vouched_by_tenant_id');
    }
}
