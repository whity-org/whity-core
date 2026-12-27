<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Who removed a connected AI app (WHIT-2047), and when it last tried again.
 *
 *  - `mcp_connected_apps.revoked_by`: `owner` (the person it works for) or
 *    `admin` (somebody who manages AI connections), who alone allow it again.
 *    NULL on a removed app: nobody chose it, such as when its person left the
 *    workspace, or it was removed before this column; the person allows it.
 *  - `mcp_connected_apps.refused_at`: when a removed app's try was last written
 *    in the activity log, so an app that keeps trying fills one line a day.
 *
 * Idempotent and reversible.
 */
final class AddConnectedAppRemovedBy
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE mcp_connected_apps ADD COLUMN IF NOT EXISTS revoked_by VARCHAR(8)');
        $db->exec('ALTER TABLE mcp_connected_apps ADD COLUMN IF NOT EXISTS refused_at TIMESTAMP');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE mcp_connected_apps DROP COLUMN IF EXISTS refused_at');
        $db->exec('ALTER TABLE mcp_connected_apps DROP COLUMN IF EXISTS revoked_by');
    }
}
