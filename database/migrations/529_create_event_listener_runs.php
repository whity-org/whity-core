<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;
use Whity\Database\Migration\Backfill;

/**
 * Which listeners of a queued event are done with it (#3445), so that a repeat
 * runs only the one that failed. The rows go once the whole event is delivered.
 *
 * An event tried before this has no such rows: nobody can say which of its
 * listeners ran. It is not repeated by itself, but stands with the stopped jobs,
 * where the operator can run it again. One that was never tried runs as usual.
 */
final class CreateEventListenerRuns
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS event_listener_runs (
                event_id  VARCHAR(26)  NOT NULL REFERENCES event_outbox(event_id) ON DELETE CASCADE,
                listener  VARCHAR(191) NOT NULL,
                tenant_id INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                done_at   TIMESTAMP    NOT NULL DEFAULT NOW(),
                PRIMARY KEY (event_id, listener)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_event_listener_runs_tenant ON event_listener_runs(tenant_id)');
        Backfill::inBatches(
            $db,
            table: 'event_outbox',
            set: "status = 'dead', reserved_at = NULL, updated_at = NOW(),
                  last_error = COALESCE(NULLIF(last_error, ''), 'Whity was updated before this event was delivered')",
            where: "status IN ('pending', 'reserved') AND attempts > 0",
            key: 'event_id',
        );
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS event_listener_runs');
    }
}
