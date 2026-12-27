<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Whose word a person's name is (WHIT-1980).
 *
 * `profiles.name_from`: `person` (they said it themself), `provider` (their
 * sign-in brought it), `inviter` (whoever invited them typed it), `skipped`
 * (they were asked and left it); the column takes no other word. NULL: nobody has
 * said. It only decides who is asked once what they want to
 * be called ({@see \Whity\Core\Identity\ChosenName}).
 *
 * An account from before this column whose name is more than the start of one of
 * its own addresses was given it by somebody: `person`, and nobody asks. The
 * others stay NULL and are asked once.
 *
 * Idempotent and reversible.
 */
class AddProfileNameFrom
{
    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE profiles ADD COLUMN IF NOT EXISTS name_from VARCHAR(16)
            CHECK (name_from IN ('person', 'provider', 'inviter', 'skipped'))");
        // The same rule as ChosenName::question(): the whole address, or its part before the @.
        $db->exec("UPDATE profiles SET name_from = 'person'
            WHERE name_from IS NULL AND TRIM(display_name) <> '' AND NOT EXISTS (
                SELECT 1 FROM profile_emails e WHERE e.profile_id = profiles.id
                   AND (e.email = TRIM(profiles.display_name)
                    OR SUBSTR(e.email, 1, LENGTH(TRIM(profiles.display_name)) + 1) = TRIM(profiles.display_name) || '@'))");
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS name_from');
    }
}
