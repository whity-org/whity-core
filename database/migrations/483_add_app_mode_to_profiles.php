<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A person's easy or full mode (WHIT-1800, docs/design/53-easy-mode.md), on
 * `profiles` next to `text_size`, because it belongs to the person in every
 * workspace and on every device.
 *
 *   app_mode      'easy', 'full', or null while the person hasn't chosen, which
 *                 shows full. Null is kept apart from 'full' so a workspace's
 *                 own start can apply to people who haven't chosen.
 *   ask_app_mode  whether the question after sign-in may ask this person; false
 *                 once they tick "Don't ask me again". The question itself is
 *                 off until an installation or a workspace turns it on.
 *
 * Additive, so nothing to backfill and nothing changes for anybody. Idempotent
 * and reversible.
 */
class AddAppModeToProfiles
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS app_mode VARCHAR(8) NULL');
        $db->exec('ALTER TABLE profiles ADD COLUMN IF NOT EXISTS ask_app_mode BOOLEAN NOT NULL DEFAULT TRUE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS ask_app_mode');
        $db->exec('ALTER TABLE profiles DROP COLUMN IF EXISTS app_mode');
    }
}
