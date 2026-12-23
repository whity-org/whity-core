<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * Splash screens after sign-in (WHIT-1802, design section 52).
 *
 * - `splashes`: one card shown over the home page. `tenant_id` is the workspace
 *   whose staff see it, or 0: the operator's, for every workspace.
 *   - `kind`: `news`, or `service` for what people need to know (operator only).
 *   - `audience`: `staff` is the only one there is; a place for the customer area.
 *   - `reach`: `all` of them, those with one of the `roles` in `splash_roles`,
 *     or, for the operator's, the `admins` who run each workspace.
 *   - `place`: 1 first, 2 usual, 3 last, when several are waiting.
 *   - `texts`: JSON, language => {heading, body, button, alt}.
 *   - `starts_on`, `ends_on`: the first and last day, both included, in the
 *     reader's workspace's time zone; null for no limit.
 *   - `picture`: a file beside the workspace's branding pictures.
 * - `splash_answers`: what each person did with it. `outcome` is null while it
 *   has only been shown, then `later`, `opened` or `dismissed`; the last two end
 *   it for them. `tenant_id` is the splash's own.
 *
 * `splash:manage` goes to the roles that change the workspace's settings, never
 * to a private one.
 *
 * Idempotent and reversible.
 */
final class CreateSplashes
{
    public static function up(Database $db): void
    {
        $db->exec("
            CREATE TABLE IF NOT EXISTS splashes (
                id                    BIGSERIAL     PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                status                VARCHAR(12)   NOT NULL DEFAULT 'draft',
                kind                  VARCHAR(8)    NOT NULL DEFAULT 'news',
                audience              VARCHAR(12)   NOT NULL DEFAULT 'staff',
                reach                 VARCHAR(8)    NOT NULL DEFAULT 'all',
                place                 SMALLINT      NOT NULL DEFAULT 2,
                texts                 TEXT          NOT NULL DEFAULT '{}',
                link                  VARCHAR(2048) NOT NULL DEFAULT '',
                picture               VARCHAR(80)   NOT NULL DEFAULT '',
                starts_on             DATE,
                ends_on               DATE,
                published_at          TIMESTAMP,
                ended_at              TIMESTAMP,
                created_by_profile_id INTEGER       REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at            TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT splashes_status_check CHECK (status IN ('draft', 'published', 'ended')),
                CONSTRAINT splashes_kind_check CHECK (kind IN ('news', 'service')),
                CONSTRAINT splashes_audience_check CHECK (audience IN ('staff')),
                CONSTRAINT splashes_reach_check CHECK (reach IN ('all', 'roles', 'admins')),
                CONSTRAINT splashes_place_check CHECK (place BETWEEN 1 AND 3)
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS splashes_tenant_idx ON splashes (tenant_id, status)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS splash_roles (
                splash_id BIGINT  NOT NULL REFERENCES splashes(id) ON DELETE CASCADE,
                role_id   INTEGER NOT NULL REFERENCES roles(id) ON DELETE CASCADE,
                tenant_id INTEGER NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                PRIMARY KEY (splash_id, role_id)
            )
        ');

        $db->exec("
            CREATE TABLE IF NOT EXISTS splash_answers (
                splash_id   BIGINT      NOT NULL REFERENCES splashes(id) ON DELETE CASCADE,
                profile_id  INTEGER     NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                tenant_id   INTEGER     NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                outcome     VARCHAR(12),
                put_off     INTEGER     NOT NULL DEFAULT 0,
                shown_at    TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
                answered_at TIMESTAMP,
                PRIMARY KEY (splash_id, profile_id),
                CONSTRAINT splash_answers_outcome_check CHECK (outcome IN ('later', 'opened', 'dismissed'))
            )
        ");
        $db->exec('CREATE INDEX IF NOT EXISTS splash_answers_profile_idx ON splash_answers (profile_id)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at)
             VALUES (:name, :description, CURRENT_TIMESTAMP)
             ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::SPLASH_MANAGE, ':description' => 'Make the splash screens people see after signing in']
        );
        $db->query(
            'INSERT INTO role_permissions (role_id, permission_id, created_at)
             SELECT DISTINCT rp.role_id, added.id, CURRENT_TIMESTAMP
               FROM role_permissions rp
               JOIN permissions held ON held.id = rp.permission_id AND held.name = :held
               JOIN roles r ON r.id = rp.role_id AND r.private_set_by IS NULL
               JOIN permissions added ON added.name = :name
              WHERE NOT EXISTS (SELECT 1 FROM role_permissions x WHERE x.role_id = rp.role_id AND x.permission_id = added.id)',
            [':held' => CorePermissions::SETTINGS_WRITE, ':name' => CorePermissions::SPLASH_MANAGE]
        );
    }

    public static function down(Database $db): void
    {
        $db->query('DELETE FROM role_permissions WHERE permission_id IN (SELECT id FROM permissions WHERE name = :name)', [':name' => CorePermissions::SPLASH_MANAGE]);
        $db->query('DELETE FROM permissions WHERE name = :name', [':name' => CorePermissions::SPLASH_MANAGE]);
        $db->exec('DROP TABLE IF EXISTS splash_answers');
        $db->exec('DROP TABLE IF EXISTS splash_roles');
        $db->exec('DROP TABLE IF EXISTS splashes');
    }
}
