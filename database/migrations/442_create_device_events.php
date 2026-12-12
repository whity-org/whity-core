<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * The workspace's public events, kept a few days for the phone and desktop
 * apps to pull (WHIT-1600): `GET /api/v1/me/events?since=<cursor>`.
 *
 * The apps' business modules react to core events by their public names
 * (`deal.won`, `invoice.paid`; {@see \Whity\Core\Events\PublicEvents}). Desktop
 * cannot receive webhooks and a phone is only woken by push, so they ask what
 * happened since their cursor.
 *
 * - One row per event, written from the outbox after the change is saved.
 *   `event_key` is the outbox's id for it, so an event delivered twice is kept
 *   once.
 * - `record` and `record_id` say what it is about, as webhooks do. Nothing of
 *   the record itself is kept: the app reads it with the person's own token.
 * - `id` is the cursor. Rows go after {@see \Whity\Core\Events\DeviceEvents::KEEP_DAYS}
 *   days (`core.device_events.prune`, once a day).
 *
 * TENANT-OWNED.
 */
final class CreateDeviceEvents
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS device_events (
                id          BIGSERIAL    PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                event       VARCHAR(64)  NOT NULL,
                record      VARCHAR(32)  NOT NULL,
                -- @reference-lint-ignore: the id of the record the event is about, in the table its record type names; it may be gone by the time an app reads it
                record_id   BIGINT       NOT NULL,
                event_key   VARCHAR(128) NOT NULL DEFAULT '',
                happened_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS device_events_tenant_idx ON device_events (tenant_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS device_events_happened_idx ON device_events (happened_at)');
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS device_events_key_unique ON device_events (tenant_id, event, event_key) WHERE event_key <> ''");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS device_events');
    }
}
