<?php

declare(strict_types=1);

namespace Database\Migrations;

use Whity\Core\RBAC\CorePermissionDescriptions;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateGoals — what the company is trying to reach (WHIT-1512, design
 * section 48 §3 and §7, register GK.1-GK.10).
 *
 * - `goals`: one sentence, an owner, a period and a way to tell it is reached.
 *   `level` is `workspace`, `branch` (with `ou_id`) or `person` (with
 *   `person_profile_id`). `ou_id` is set null when the branch is deleted and
 *   the level stays `branch`, so a branch's goal never turns into the whole
 *   company's. `progress_from` is `kpi` (from `start_amount` to
 *   `target_amount` in the KPI's own unit), `goals` (the average of the goals
 *   below it), `hand` (a person types it) or `tasks` (kept for G3, refused
 *   until then). `hand_progress` is in hundredths of a percent, with who typed
 *   it and when. A closed goal keeps `result` (`reached`, `missed`,
 *   `dropped`), the lesson, and the progress and verdict it had, which then
 *   stop changing.
 * - `goal_updates`: check-ins (`kind` = `check_in`: the person's view, their
 *   words, the counted verdict at that moment) and each change of a target or
 *   a date (`kind` = `change`: what, from and to).
 *
 * Grants `goals:write` to the roles that manage people (anchors `ous:write`,
 * `time:read:all`, `settings:write`, `roles:write`) by capability, as
 * ci-grant-by-role-name-guard requires. Brings the descriptions of
 * `goals:read` and `goals:manage` up to date now that goals exist.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateGoals
{
    /** @var list<string> */
    private const AUDIENCE = [
        CorePermissions::OUS_WRITE,
        CorePermissions::TIME_READ_ALL,
        CorePermissions::SETTINGS_WRITE,
        CorePermissions::ROLES_WRITE,
    ];

    /** What migration 446 wrote, for down(). @var array<string, string> */
    private const BEFORE = [
        CorePermissions::GOALS_READ => 'See the company\'s KPIs and whether they reach their targets',
        CorePermissions::GOALS_MANAGE => 'Make and change KPIs and their targets',
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS goals (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                title                   VARCHAR(300)  NOT NULL,
                reason                  VARCHAR(1000) NOT NULL DEFAULT \'\',
                level                   VARCHAR(10)   NOT NULL,
                ou_id                   INTEGER                REFERENCES organizational_units(id) ON DELETE SET NULL,
                person_profile_id       INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_profile_id        INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                parent_id               INTEGER                REFERENCES goals(id) ON DELETE SET NULL,
                period_from             DATE          NOT NULL,
                period_to               DATE          NOT NULL,
                progress_from           VARCHAR(10)   NOT NULL,
                kpi_id                  INTEGER                REFERENCES kpis(id) ON DELETE SET NULL,
                start_amount            BIGINT,
                target_amount           BIGINT,
                hand_progress           INTEGER,
                hand_by_profile_id      INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                hand_at                 TIMESTAMP,
                check_in_every          VARCHAR(10)   NOT NULL DEFAULT \'week\',
                reminded_on             DATE,
                state                   VARCHAR(10)   NOT NULL DEFAULT \'open\',
                result                  VARCHAR(10),
                lesson                  VARCHAR(1000) NOT NULL DEFAULT \'\',
                final_progress          INTEGER,
                final_verdict           VARCHAR(15),
                closed_by_profile_id    INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                closed_at               TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (level IN (\'workspace\', \'branch\', \'person\')),
                CHECK (progress_from IN (\'kpi\', \'goals\', \'hand\', \'tasks\')),
                CHECK (check_in_every IN (\'week\', \'month\')),
                CHECK (state IN (\'open\', \'closed\')),
                CHECK (result IS NULL OR result IN (\'reached\', \'missed\', \'dropped\')),
                CHECK (hand_progress IS NULL OR (hand_progress >= 0 AND hand_progress <= 10000)),
                CHECK (period_to >= period_from)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_goals_tenant ON goals(tenant_id, state)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_goals_parent ON goals(tenant_id, parent_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_goals_open ON goals(state, reminded_on)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS goal_updates (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                goal_id                 INTEGER       NOT NULL REFERENCES goals(id) ON DELETE CASCADE,
                kind                    VARCHAR(10)   NOT NULL,
                author_profile_id       INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                person_view             VARCHAR(10),
                body                    VARCHAR(1000) NOT NULL DEFAULT \'\',
                hand_progress           INTEGER,
                counted_verdict         VARCHAR(15),
                field                   VARCHAR(20),
                old_value               VARCHAR(100),
                new_value               VARCHAR(100),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (kind IN (\'check_in\', \'change\')),
                CHECK (person_view IS NULL OR person_view IN (\'on_track\', \'unsure\', \'off_track\'))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_goal_updates_goal ON goal_updates(tenant_id, goal_id, created_at)');

        $db->query(
            'INSERT INTO permissions (name, description, created_at)
             VALUES (:name, :description, NOW())
             ON CONFLICT (name) DO NOTHING',
            [':name' => CorePermissions::GOALS_WRITE, ':description' => self::describe(CorePermissions::GOALS_WRITE)]
        );
        foreach (array_keys(self::BEFORE) as $name) {
            $db->query('UPDATE permissions SET description = :description WHERE name = :name', [':name' => $name, ':description' => self::describe($name)]);
        }
        $permissionId = self::permissionId($db, CorePermissions::GOALS_WRITE);
        if ($permissionId !== null) {
            foreach (self::rolesHoldingAny($db, self::AUDIENCE) as $roleId) {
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
        $permissionId = self::permissionId($db, CorePermissions::GOALS_WRITE);
        if ($permissionId !== null) {
            $db->query('DELETE FROM role_permissions WHERE permission_id = :permission_id', [':permission_id' => $permissionId]);
            $db->query('DELETE FROM permissions WHERE id = :id', [':id' => $permissionId]);
        }
        foreach (self::BEFORE as $name => $description) {
            $db->query('UPDATE permissions SET description = :description WHERE name = :name', [':name' => $name, ':description' => $description]);
        }
        $db->exec('DROP TABLE IF EXISTS goal_updates');
        $db->exec('DROP TABLE IF EXISTS goals');
    }

    private static function describe(string $name): string
    {
        return CorePermissionDescriptions::for($name) ?? $name;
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
