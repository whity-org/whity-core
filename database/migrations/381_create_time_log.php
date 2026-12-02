<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateTimeLog — the hours people work, against a code (WHIT-1466, design
 * section 44 §6, register PQ.10; owner, 2 Dec 2026, Q2: a minimal core time
 * log now, budgets and time billing in L7).
 *
 * - `time_codes`: what an hour belongs to. `general` codes are the
 *   workspace's own (Internal, Sales, Training, Client work, seeded the first
 *   time the codes are read); `proposal_item` codes are made for each
 *   accepted option of a proposal (section 44 §11, a later phase adds the
 *   foreign key when `prop_proposal_items` exists). `billable` is the
 *   default for entries logged to it. `name` is the original text and
 *   `names` every language as LocalizedText JSON.
 * - `time_entries`: one person's minutes on a day against a code. A running
 *   timer is an entry with `running_since` set and `minutes` 0 until it
 *   stops; one per person at a time (a partial unique index). `locked_at` is
 *   set when an hourly rate is approved over its month (section 44 §7.3), so
 *   the rate's input does not move under it. `external_ref` makes a plugin's
 *   or an agent's entry idempotent.
 *
 * Grants `time:log` to every staff role (anchor `calendar:read`, as
 * migration 249 does) and `time:read:all` to the roles that run the
 * workspace (anchors `settings:write`, `roles:write`), by capability as
 * ci-grant-by-role-name-guard requires.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateTimeLog
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        CorePermissions::TIME_LOG => 'Log your own working time and run a timer',
        CorePermissions::TIME_READ_ALL => 'See everyone\'s logged time, not only your own',
    ];

    /** @var array<string, list<string>> */
    private const AUDIENCES = [
        CorePermissions::TIME_LOG => [CorePermissions::CALENDAR_READ],
        CorePermissions::TIME_READ_ALL => [CorePermissions::SETTINGS_WRITE, CorePermissions::ROLES_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS time_codes (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                code                    VARCHAR(40)   NOT NULL,
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                kind                    VARCHAR(20)   NOT NULL DEFAULT \'general\',
                billable                BOOLEAN       NOT NULL DEFAULT FALSE,
                -- @reference-lint-ignore: the accepted proposal option this code belongs to; prop_proposal_items arrives with proposals (section 44 P3), which adds the foreign key
                proposal_item_id        INTEGER,
                taskaat_task_ref        VARCHAR(128),
                contact_id              INTEGER                REFERENCES contacts(id) ON DELETE SET NULL,
                position                INTEGER       NOT NULL DEFAULT 0,
                closed_at               TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin            VARCHAR(60),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_time_codes_code ON time_codes(tenant_id, code)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_time_codes_open ON time_codes(tenant_id, closed_at, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS time_entries (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                profile_id              INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                work_date               DATE          NOT NULL,
                minutes                 INTEGER       NOT NULL DEFAULT 0,
                time_code_id            INTEGER       NOT NULL REFERENCES time_codes(id) ON DELETE RESTRICT,
                billable                BOOLEAN       NOT NULL DEFAULT FALSE,
                note                    VARCHAR(1000) NOT NULL DEFAULT \'\',
                source                  VARCHAR(20)   NOT NULL DEFAULT \'manual\',
                running_since           TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                external_ref            VARCHAR(128),
                owner_plugin            VARCHAR(60),
                locked_at               TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (minutes >= 0 AND minutes <= 1440)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_time_entries_person ON time_entries(tenant_id, profile_id, work_date)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_time_entries_code ON time_entries(tenant_id, time_code_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_time_entries_billable ON time_entries(tenant_id, work_date, billable)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_time_entries_running ON time_entries(tenant_id, profile_id) WHERE running_since IS NOT NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_time_entries_external_ref ON time_entries(tenant_id, external_ref) WHERE external_ref IS NOT NULL');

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
        $db->exec('DROP TABLE IF EXISTS time_entries');
        $db->exec('DROP TABLE IF EXISTS time_codes');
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
