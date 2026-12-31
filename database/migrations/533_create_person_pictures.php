<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A person's own picture (WHIT-2301): the pattern they picked, or their photo.
 *
 * No row is the usual case: the pattern then comes from the person's id.
 *
 *  - `seed`: the pattern they picked. Kept under a photo, so it is back when the
 *    photo goes.
 *  - `photo`: the picture itself (JPEG, base64), not the name of a file. It is
 *    small, and in one row "removed" is true at once: no copy waits in a storage.
 *  - `photo_version`: changes with every photo. It is in the address a browser
 *    asks for, so nobody is shown the previous one.
 *
 * Global (SanctionedGlobalTables): a picture is the person's in every
 * workspace, like their name. Who may see it is asked at every read
 * ({@see \Whity\Core\Identity\PersonPicture}). Idempotent and reversible.
 */
final class CreatePersonPictures
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS person_pictures (
                profile_id    INTEGER     NOT NULL PRIMARY KEY REFERENCES profiles(id) ON DELETE CASCADE,
                seed          VARCHAR(40),
                photo         TEXT,
                photo_version VARCHAR(32),
                updated_at    TIMESTAMP   NOT NULL
            )
        ');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS person_pictures');
    }
}
