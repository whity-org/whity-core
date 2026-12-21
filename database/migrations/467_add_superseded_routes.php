<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Database\Database;

/**
 * A submission moved to another route (WHIT-1714).
 *
 * `document_routes.superseded_by_route_id` names the route that took over. The
 * old route keeps its trail, its items and its opinions; only this pointer says
 * it no longer decides anything. Null, as for every route until now, is a route
 * that was never replaced.
 *
 * Idempotent and reversible.
 */
final class AddSupersededRoutes
{
    public static function up(Database $db): void
    {
        $db->exec('ALTER TABLE document_routes ADD COLUMN IF NOT EXISTS superseded_by_route_id BIGINT REFERENCES document_routes(id) ON DELETE SET NULL');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE document_routes DROP COLUMN IF EXISTS superseded_by_route_id');
    }
}
