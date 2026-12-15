<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A sign-in provider carries its own brand (WHIT-1595): its name in each
 * language and an icon, so a white-labelled Whity ID (such as a university's
 * own sign-in service) is swapped in by configuration alone and the sign-in
 * buttons on the web and in the phone and desktop apps say its name in the
 * reader's language.
 *
 * - `display_names`: a JSON object of language code to name, such as
 *   `{"en": "Nuqta", "ar": "نقطة"}`; null when the provider has only its
 *   `display_name`, which stays the name for older clients.
 * - `icon_url`: an https address or a path on this site; null for the
 *   built-in icon.
 *
 * Idempotent and reversible.
 */
final class AddIdentityProviderBrand
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE identity_providers ADD COLUMN IF NOT EXISTS display_names TEXT');
        $db->exec('ALTER TABLE identity_providers ADD COLUMN IF NOT EXISTS icon_url VARCHAR(2048)');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE identity_providers DROP COLUMN IF EXISTS icon_url');
        $db->exec('ALTER TABLE identity_providers DROP COLUMN IF EXISTS display_names');
    }
}
