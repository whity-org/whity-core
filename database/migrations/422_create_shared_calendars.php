<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateSharedCalendars: the workspace's calendar and each unit's (WHIT-1565,
 * design section 49, register SH.1–SH.11).
 *
 * - `calendar_shared_categories`: a workspace's kinds of shared event, with
 *   English and Arabic `names`, a `colour` from the categorical series (1 to
 *   6) and whether its events `closes` the day. `seed_key` names the seven a
 *   workspace starts with, so making them twice makes them once.
 * - `calendar_shared_events`: an event in the workspace's calendar (`ou_id`
 *   null) or a unit's. Days are local and inclusive (`start_date`,
 *   `end_date`); `start_time` and `end_time` are local wall-clock times, null
 *   for all day. A closure is an all-day event in a closing category.
 *
 * `calendar:shared_manage` goes to the roles that run the workspace
 * (`settings:write`); `calendar:unit_post` to no role, an admin grants it.
 *
 * Idempotent and reversible.
 */
final class CreateSharedCalendars
{
    /** @var array<string, array{0: string, 1: ?string}> permission => [description, what its first holders hold] */
    private const PERMISSIONS = [
        CorePermissions::CALENDAR_SHARED_MANAGE => ['Post to the workspace calendar and every unit calendar, and change their categories', CorePermissions::SETTINGS_WRITE],
        CorePermissions::CALENDAR_UNIT_POST => ['Post to the calendars of your own units and the units below them', null],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS calendar_shared_categories (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                seed_key              VARCHAR(40),
                names                 TEXT          NOT NULL,
                colour                SMALLINT      NOT NULL DEFAULT 1 CHECK (colour BETWEEN 1 AND 6),
                closes                BOOLEAN       NOT NULL DEFAULT FALSE,
                position              INTEGER       NOT NULL DEFAULT 0,
                archived_at           TIMESTAMP,
                created_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_calendar_shared_categories_tenant ON calendar_shared_categories(tenant_id, position)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_calendar_shared_categories_seed ON calendar_shared_categories(tenant_id, seed_key) WHERE seed_key IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS calendar_shared_events (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                ou_id                 INTEGER                REFERENCES organizational_units(id) ON DELETE CASCADE,
                category_id           INTEGER       NOT NULL REFERENCES calendar_shared_categories(id),
                titles                TEXT          NOT NULL,
                notes                 TEXT          NOT NULL DEFAULT \'{}\',
                start_date            DATE          NOT NULL,
                end_date              DATE          NOT NULL,
                start_time            VARCHAR(5),
                end_time              VARCHAR(5),
                created_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                updated_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CHECK (end_date >= start_date),
                CHECK ((start_time IS NULL) = (end_time IS NULL))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_calendar_shared_events_days ON calendar_shared_events(tenant_id, start_date, end_date)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_calendar_shared_events_ou ON calendar_shared_events(tenant_id, ou_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_calendar_shared_events_category ON calendar_shared_events(category_id)');

        foreach (self::PERMISSIONS as $name => [$description, $audience]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, CURRENT_TIMESTAMP)
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            if ($audience === null) {
                continue;
            }
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT rp.role_id, added.id, CURRENT_TIMESTAMP
                   FROM role_permissions rp
                   JOIN permissions held ON held.id = rp.permission_id AND held.name = :audience
                   JOIN permissions added ON added.name = :name
                  WHERE NOT EXISTS (
                        SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id
                  )',
                [':audience' => $audience, ':name' => $name]
            );
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => $name]);
            $db->query('DELETE FROM permissions WHERE name = :name', [':name' => $name]);
        }
        $db->exec('DROP TABLE IF EXISTS calendar_shared_events');
        $db->exec('DROP TABLE IF EXISTS calendar_shared_categories');
    }
}
