<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Whose word a person's name is (WHIT-1980).
 *
 * `profiles.name_from`: `person` (they said it themself), `provider` (their
 * sign-in brought it), `inviter` (whoever invited them typed it), `skipped`
 * (they were asked and left it). NULL: nobody has said, which is every account
 * from before this column. It only decides who is asked once what they want to
 * be called ({@see \Whity\Core\Identity\ChosenName}).
 *
 * Idempotent and reversible.
 */
class AddProfileNameFrom
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS name_from VARCHAR(16)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS name_from');
    }
}
