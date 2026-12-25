<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * WHIT-2020: when the address of a contact that already has quotes, orders or
 * bills was changed by somebody who may not read them. Until a colleague who
 * may confirms it, the address opens nothing in the customer area.
 *
 * Idempotent and reversible.
 */
class AddLinkWaitsToContacts
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE contacts ADD COLUMN IF NOT EXISTS link_waits_since TIMESTAMP');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE contacts DROP COLUMN IF EXISTS link_waits_since');
    }
}
