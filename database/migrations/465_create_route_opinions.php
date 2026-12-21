<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * Opinions on a route step (WHIT-1712).
 *
 * The person holding a step can ask named people for an opinion before they
 * decide what to do. Opinions live beside the route and are not steps of it, so
 * quorums, approvals and certificates never see them.
 *
 *  - Three options on `document_route_template_steps` (a design's stages) and on
 *    `document_route_steps` (copied when the route is issued):
 *    `opinion_role_id`, the role whose holders may be asked (NULL: the step asks
 *    nobody, which is every step written before this migration); `opinion_days`,
 *    how long they get unless a request says otherwise; and `first_act_closes`,
 *    whether one holder passing the item on also closes the others' items.
 *  - `route_opinions`: one row per request. `closed_at` ends it, with why.
 *    `used_event_id` is the send-back whose note was written from it, so the same
 *    opinion does not fill the next round's note.
 *  - `route_opinion_notes`: insert-only. The reviewer's text is the `original`
 *    row and is never changed; keeping, editing or removing it adds a row naming
 *    who did it and when. The newest row is how the note stands.
 *
 * `opinion_role_id` has no foreign key, like the role a step's own rule names:
 * a deleted role leaves nobody to ask instead of changing the step.
 *
 * Tenant-owned (CoreTables, TenantOwnedTables): every query binds tenant_id.
 * Idempotent (IF NOT EXISTS) and reversible.
 */
final class CreateRouteOpinions
{
    public static function up(Database $db): void
    {
        foreach (['document_route_template_steps', 'document_route_steps'] as $table) {
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS opinion_role_id INTEGER");
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS opinion_days INTEGER NOT NULL DEFAULT 7");
            $db->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS first_act_closes BOOLEAN NOT NULL DEFAULT FALSE");
        }

        $db->exec("
            CREATE TABLE IF NOT EXISTS route_opinions (
                id                   BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id            INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                route_id             BIGINT       NOT NULL REFERENCES document_routes(id) ON DELETE CASCADE,
                step_id              BIGINT       NOT NULL REFERENCES document_route_steps(id) ON DELETE CASCADE,
                reviewer_profile_id  INTEGER      NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                requested_by         INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                message              TEXT,
                requested_at         TIMESTAMP    NOT NULL,
                due_at               TIMESTAMP    NOT NULL,
                reminded_at          TIMESTAMP,
                late_told_at         TIMESTAMP,
                answered_at          TIMESTAMP,
                subject_version      INTEGER,
                closed_at            TIMESTAMP,
                closed_reason        VARCHAR(20)
                                     CHECK (closed_reason IN ('answered', 'cancelled', 'moved_on')),
                closed_by            INTEGER      REFERENCES profiles(id) ON DELETE SET NULL,
                used_event_id        BIGINT       REFERENCES document_route_events(id) ON DELETE SET NULL
            )
        ");
        // One open request per person on a route; asking again needs the first one closed.
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_route_opinions_open
                       ON route_opinions(tenant_id, route_id, reviewer_profile_id) WHERE closed_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_opinions_route ON route_opinions(tenant_id, route_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_opinions_reviewer ON route_opinions(tenant_id, reviewer_profile_id)');
        // The sweep reads only what is still open, by when it is due.
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_opinions_due ON route_opinions(due_at) WHERE closed_at IS NULL');

        $db->exec("
            CREATE TABLE IF NOT EXISTS route_opinion_notes (
                id          BIGSERIAL    NOT NULL PRIMARY KEY,
                tenant_id   INTEGER      NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                opinion_id  BIGINT       NOT NULL REFERENCES route_opinions(id) ON DELETE CASCADE,
                kind        VARCHAR(20)  NOT NULL CHECK (kind IN ('original', 'kept', 'edited', 'removed')),
                body        TEXT,
                by_profile_id INTEGER    REFERENCES profiles(id) ON DELETE SET NULL,
                created_at  TIMESTAMP    NOT NULL
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS idx_route_opinion_notes_opinion ON route_opinion_notes(tenant_id, opinion_id)');
        // The reviewer's own words exist once.
        $db->exec("CREATE UNIQUE INDEX IF NOT EXISTS uq_route_opinion_notes_original
                       ON route_opinion_notes(tenant_id, opinion_id) WHERE kind = 'original'");
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS route_opinion_notes');
        $db->exec('DROP TABLE IF EXISTS route_opinions');
        foreach (['document_route_steps', 'document_route_template_steps'] as $table) {
            foreach (['first_act_closes', 'opinion_days', 'opinion_role_id'] as $column) {
                $db->exec("ALTER TABLE {$table} DROP COLUMN IF EXISTS {$column}");
            }
        }
    }
}
