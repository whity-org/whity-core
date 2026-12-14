<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateKpis — the numbers a company watches (WHIT-1511, design section 48 §4
 * and §7, register GK.1-GK.10).
 *
 * - `kpis`: what is watched. `source` says where its values come from:
 *   `counted` (a metric, `metric_key`), `typed` by its owner, or `sent` by
 *   another system with an API key. `data_permission` is the permission that
 *   governs the metric's data; a person without it sees the name and the
 *   verdict and no number, unless a holder set `shown_to_all`.
 *   `for_branch` stays true when the branch itself is deleted, so a branch's
 *   KPI never turns into the whole company's: it stops being counted.
 *   `last_night_on` is the last day the nightly count covered.
 * - `kpi_targets`: what the number should be by a date. They replace each
 *   other as dates pass, so the table holds the plan and the audit log who
 *   changed it.
 * - `kpi_values`: one current row for each period. A correction adds a row
 *   that names the one it replaces; nothing is overwritten except the running
 *   period's own count. `amount` is a whole number of the unit's smallest
 *   part: minor units of `kpis.currency`, hundredths of a percent, or
 *   thousandths.
 *
 * Grants `goals:read` and `kpis:enter` to every staff role (anchor
 * `calendar:read`, as migration 381 does) and `goals:manage` to the roles
 * that run the workspace (anchors `settings:write`, `roles:write`), by
 * capability as ci-grant-by-role-name-guard requires.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateKpis
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        CorePermissions::GOALS_READ => 'See the company\'s KPIs and whether they reach their targets',
        CorePermissions::GOALS_MANAGE => 'Make and change KPIs and their targets',
        CorePermissions::KPIS_ENTER => 'Type or send values for the KPIs you own',
    ];

    /** @var array<string, list<string>> */
    private const AUDIENCES = [
        CorePermissions::GOALS_READ => [CorePermissions::CALENDAR_READ],
        CorePermissions::KPIS_ENTER => [CorePermissions::CALENDAR_READ],
        CorePermissions::GOALS_MANAGE => [CorePermissions::SETTINGS_WRITE, CorePermissions::ROLES_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS kpis (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                description             VARCHAR(1000) NOT NULL DEFAULT \'\',
                source                  VARCHAR(10)   NOT NULL,
                metric_key              VARCHAR(130),
                data_permission         VARCHAR(100),
                unit                    VARCHAR(10)   NOT NULL,
                currency                VARCHAR(3),
                direction               VARCHAR(4)    NOT NULL DEFAULT \'up\',
                cadence                 VARCHAR(10)   NOT NULL DEFAULT \'month\',
                for_branch              BOOLEAN       NOT NULL DEFAULT FALSE,
                ou_id                   INTEGER                REFERENCES organizational_units(id) ON DELETE SET NULL,
                owner_profile_id        INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                shown_to_all            BOOLEAN       NOT NULL DEFAULT FALSE,
                last_night_on           DATE,
                last_tried_at           TIMESTAMP,
                count_failed            BOOLEAN       NOT NULL DEFAULT FALSE,
                archived_at             TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (source IN (\'counted\', \'typed\', \'sent\')),
                CHECK (unit IN (\'money\', \'percent\', \'number\')),
                CHECK (direction IN (\'up\', \'down\')),
                CHECK (cadence IN (\'week\', \'month\', \'quarter\'))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpis_tenant ON kpis(tenant_id, archived_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpis_counted ON kpis(source, archived_at, last_night_on)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS kpi_targets (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                kpi_id                  INTEGER       NOT NULL REFERENCES kpis(id) ON DELETE CASCADE,
                by_date                 DATE          NOT NULL,
                amount                  BIGINT        NOT NULL,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_kpi_targets_date ON kpi_targets(tenant_id, kpi_id, by_date)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS kpi_values (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                kpi_id                  INTEGER       NOT NULL REFERENCES kpis(id) ON DELETE CASCADE,
                period_from             DATE          NOT NULL,
                period_to               DATE          NOT NULL,
                amount                  BIGINT        NOT NULL,
                source                  VARCHAR(10)   NOT NULL,
                while_running           BOOLEAN       NOT NULL DEFAULT FALSE,
                other_currencies        VARCHAR(200)  NOT NULL DEFAULT \'\',
                note                    VARCHAR(500)  NOT NULL DEFAULT \'\',
                author_profile_id       INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                replaces_id             INTEGER                REFERENCES kpi_values(id) ON DELETE SET NULL,
                replaced_at             TIMESTAMP,
                recorded_at             TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_kpi_values_current ON kpi_values(tenant_id, kpi_id, period_from) WHERE replaced_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_kpi_values_history ON kpi_values(tenant_id, kpi_id, recorded_at)');

        foreach (self::PERMISSIONS as $name => $description) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
        }
        foreach (self::AUDIENCES as $slug => $audiencePermissions) {
            $permissionId = self::permissionId($db, $slug);
            if ($permissionId === null) {
                continue;
            }
            foreach (self::rolesHoldingAny($db, $audiencePermissions) as $roleId) {
                $db->query(
                    'INSERT INTO role_permissions (role_id, permission_id, created_at)
                     VALUES (:role_id, :permission_id, NOW())
                     ON CONFLICT (role_id, permission_id) DO NOTHING',
                    [':role_id' => $roleId, ':permission_id' => $permissionId]
                );
            }
        }
    }

    public static function down(Database $db): void
    {
        foreach (array_keys(self::PERMISSIONS) as $name) {
            $permissionId = self::permissionId($db, $name);
            if ($permissionId !== null) {
                $db->query('DELETE FROM role_permissions WHERE permission_id = :permission_id', [':permission_id' => $permissionId]);
                $db->query('DELETE FROM permissions WHERE id = :id', [':id' => $permissionId]);
            }
        }
        $db->exec('DROP TABLE IF EXISTS kpi_values');
        $db->exec('DROP TABLE IF EXISTS kpi_targets');
        $db->exec('DROP TABLE IF EXISTS kpis');
    }

    /**
     * @param list<string> $permissions
     * @return list<int>
     */
    private static function rolesHoldingAny(Database $db, array $permissions): array
    {
        $roleIds = [];
        foreach ($permissions as $permission) {
            $rows = $db->query(
                'SELECT rp.role_id
                   FROM role_permissions rp
                   JOIN permissions p ON p.id = rp.permission_id
                  WHERE p.name = :name',
                [':name' => $permission]
            )->fetchAll();
            foreach ($rows as $row) {
                $roleIds[(int) $row['role_id']] = true;
            }
        }

        return array_map('intval', array_keys($roleIds));
    }

    private static function permissionId(Database $db, string $name): ?int
    {
        $result = $db->query('SELECT id FROM permissions WHERE name = :name', [':name' => $name])->fetch();

        return $result === false ? null : (int) $result['id'];
    }
}
