<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\SafeIndex;

/**
 * An invitation that makes the person an owner of the workspace (WHIT-2100).
 *
 * `invitations.ownership`: NULL is any other invitation. `first` makes the first
 * owner of a workspace that has none, and is sent only by the setup command.
 * `transfer` is kept for an owner handing over to somebody outside (WHIT-1369,
 * MW.3); nothing writes it yet and accepting one is refused.
 *
 * A workspace has at most one open `first` invitation: a new one ends the old.
 *
 * A column of its own rather than a word in `annotations`, which also carries
 * what plugins write.
 *
 * Idempotent and reversible.
 */
final class AddInvitationOwnership
{
    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE invitations ADD COLUMN IF NOT EXISTS ownership VARCHAR(16)
            CHECK (ownership IN ('first', 'transfer'))");
        SafeIndex::create($db, 'uq_invitations_first_owner', 'invitations', 'tenant_id', unique: true, where: "ownership = 'first' AND status = 'pending'");
    }

    public static function down(Database $db): void
    {
        // Without the column an open one would let its holder in as an ordinary administrator.
        $db->exec("UPDATE invitations SET status = 'revoked', revoked_at = NOW() WHERE ownership IS NOT NULL AND status = 'pending'");
        $db->exec('DROP INDEX IF EXISTS uq_invitations_first_owner');
        $db->exec('ALTER TABLE invitations DROP COLUMN IF EXISTS ownership');
    }
}
