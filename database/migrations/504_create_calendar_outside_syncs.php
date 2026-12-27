<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Who let which plugin sync their calendar (SDK 1.285, WHIT-2075).
 *
 * One row for each person, workspace and plugin. Only the person makes one,
 * signed in; without it the plugin reads nothing of their calendar and writes
 * nothing on it. `paused` is true while the plugin is not on in the workspace:
 * its outside events are then `paused` too, so they are not shown and take no
 * time, and come back with it.
 *
 * Idempotent and reversible.
 */
final class CreateCalendarOutsideSyncs
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS calendar_outside_syncs (
                id         SERIAL PRIMARY KEY,
                tenant_id  INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                plugin     VARCHAR(100) NOT NULL,
                paused     BOOLEAN      NOT NULL DEFAULT FALSE,
                created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_calendar_outside_syncs_person ON calendar_outside_syncs(tenant_id, profile_id, plugin)');
    }

    public static function down(Database $db): void
    {
        $db->exec("UPDATE calendar_events SET status = 'confirmed' WHERE kind = 'external' AND status = 'paused'");
        $db->exec('DROP TABLE IF EXISTS calendar_outside_syncs');
    }
}
