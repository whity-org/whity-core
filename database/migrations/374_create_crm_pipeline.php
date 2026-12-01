<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateCrmPipeline — the sales pipeline's deals and stages (WHIT-1451,
 * design section 42 §4, register CR.7-CR.17).
 *
 * - `crm_pipelines`: a workspace's pipelines. `name` is the original text and
 *   `names` every language as LocalizedText JSON. One is the default.
 *   `currency` is the default for new deals (null: the workspace's).
 * - `crm_stages`: a pipeline's open stages, in order, each with its chance
 *   (`probability_bp`, 2500 = 25%) and the days after which a deal in it is
 *   "going quiet". Won and lost are a deal's status, never stages (CR.7).
 * - `crm_lost_reasons`: why deals are lost, bilingual, ordered.
 * - `crm_deals`: the deals. `rank` is a fractional key so a drag writes one
 *   row. `probability_bp` null follows the stage. `last_activity_at` and
 *   `next_activity_at` are projections the activity phase (P3) keeps.
 *   `lead_id` is filled by the leads phase (P4), which adds its foreign key.
 * - `crm_deal_contacts`: more people on a deal, with a role.
 * - `crm_deal_moves`: every stage and status change, append-only (CR.11): a
 *   trigger refuses UPDATE always and DELETE while the workspace exists, as
 *   `inv_moves` does, so purging a workspace still works.
 *
 * Grants `deals:read`, `deals:write`, `leads:read` and `leads:write` to the
 * roles that hold `contacts:read` (every staff role that sees customers), and
 * `deals:manage` and `deals:reports` to the roles that run the workspace
 * (anchors `settings:write`, `roles:write`), by capability as
 * ci-grant-by-role-name-guard requires.
 *
 * Every table is tenant-owned and named literally for TenantOwnedTablesTest
 * and CoreTablesTest. Idempotent and reversible.
 */
final class CreateCrmPipeline
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        CorePermissions::DEALS_READ => 'See deals, the pipeline board and their history',
        CorePermissions::DEALS_WRITE => 'Add and change deals, move them through stages, and mark them won or lost',
        CorePermissions::DEALS_MANAGE => 'Set up pipelines, stages and lost reasons, and hand any deal to someone else',
        CorePermissions::DEALS_REPORTS => 'See pipeline reports for everyone, not only your own deals',
        CorePermissions::LEADS_READ => 'See leads: people who showed interest and are not customers yet',
        CorePermissions::LEADS_WRITE => 'Add, work and convert leads',
    ];

    /** @var array<string, list<string>> */
    private const AUDIENCES = [
        CorePermissions::DEALS_READ => [CorePermissions::CONTACTS_READ],
        CorePermissions::DEALS_WRITE => [CorePermissions::CONTACTS_READ],
        CorePermissions::DEALS_MANAGE => [CorePermissions::SETTINGS_WRITE, CorePermissions::ROLES_WRITE],
        CorePermissions::DEALS_REPORTS => [CorePermissions::SETTINGS_WRITE, CorePermissions::ROLES_WRITE],
        CorePermissions::LEADS_READ => [CorePermissions::CONTACTS_READ],
        CorePermissions::LEADS_WRITE => [CorePermissions::CONTACTS_READ],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_pipelines (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                position              INTEGER       NOT NULL DEFAULT 0,
                is_default            BOOLEAN       NOT NULL DEFAULT FALSE,
                currency              VARCHAR(3),
                owner_plugin          VARCHAR(60),
                archived_at           TIMESTAMP,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_pipelines_tenant ON crm_pipelines(tenant_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_stages (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)       ON DELETE CASCADE,
                pipeline_id           INTEGER       NOT NULL REFERENCES crm_pipelines(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                position              INTEGER       NOT NULL DEFAULT 0,
                probability_bp        INTEGER       NOT NULL DEFAULT 0,
                stale_after_days      INTEGER,
                archived_at           TIMESTAMP,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_stages_pipeline ON crm_stages(tenant_id, pipeline_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_lost_reasons (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL DEFAULT \'{}\',
                position              INTEGER       NOT NULL DEFAULT 0,
                archived_at           TIMESTAMP,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_lost_reasons_tenant ON crm_lost_reasons(tenant_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_deals (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id)          ON DELETE CASCADE,
                number                  VARCHAR(30)   NOT NULL,
                title                   VARCHAR(200)  NOT NULL,
                pipeline_id             INTEGER       NOT NULL REFERENCES crm_pipelines(id),
                stage_id                INTEGER       NOT NULL REFERENCES crm_stages(id),
                status                  VARCHAR(10)   NOT NULL DEFAULT \'open\',
                value_minor             BIGINT        NOT NULL DEFAULT 0,
                currency                VARCHAR(3)    NOT NULL,
                probability_bp          INTEGER,
                expected_close_on       DATE,
                owner_profile_id        INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                contact_id              INTEGER                REFERENCES contacts(id),
                company_id              INTEGER                REFERENCES contacts(id),
                -- @reference-lint-ignore: crm_leads arrives with the leads phase (P4), which adds this foreign key
                lead_id                 INTEGER,
                source                  VARCHAR(60)   NOT NULL DEFAULT \'manual\',
                lost_reason_id          INTEGER                REFERENCES crm_lost_reasons(id) ON DELETE SET NULL,
                lost_note               VARCHAR(1000) NOT NULL DEFAULT \'\',
                closed_at               TIMESTAMP,
                closed_by_profile_id    INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                stage_entered_at        TIMESTAMP     NOT NULL DEFAULT NOW(),
                last_activity_at        TIMESTAMP,
                next_activity_at        TIMESTAMP,
                rank                    VARCHAR(64)   NOT NULL DEFAULT \'U\',
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed it, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                external_ref            VARCHAR(128),
                owner_plugin            VARCHAR(60),
                archived_at             TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_crm_deals_number ON crm_deals(tenant_id, number)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deals_board ON crm_deals(tenant_id, pipeline_id, status, stage_id, rank)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deals_owner ON crm_deals(tenant_id, owner_profile_id, status)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deals_close ON crm_deals(tenant_id, status, expected_close_on)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deals_contact ON crm_deals(tenant_id, contact_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deals_company ON crm_deals(tenant_id, company_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_crm_deals_external_ref ON crm_deals(tenant_id, external_ref) WHERE external_ref IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_deal_contacts (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)   ON DELETE CASCADE,
                deal_id               INTEGER       NOT NULL REFERENCES crm_deals(id) ON DELETE CASCADE,
                contact_id            INTEGER       NOT NULL REFERENCES contacts(id)  ON DELETE CASCADE,
                role                  VARCHAR(100)  NOT NULL DEFAULT \'\',
                position              INTEGER       NOT NULL DEFAULT 0,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_crm_deal_contacts ON crm_deal_contacts(tenant_id, deal_id, contact_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deal_contacts_contact ON crm_deal_contacts(tenant_id, contact_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS crm_deal_moves (
                id                      BIGSERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id)   ON DELETE CASCADE,
                deal_id                 INTEGER       NOT NULL REFERENCES crm_deals(id) ON DELETE CASCADE,
                from_pipeline_id        INTEGER                REFERENCES crm_pipelines(id) ON DELETE SET NULL,
                to_pipeline_id          INTEGER                REFERENCES crm_pipelines(id) ON DELETE SET NULL,
                from_stage_id           INTEGER                REFERENCES crm_stages(id) ON DELETE SET NULL,
                to_stage_id             INTEGER                REFERENCES crm_stages(id) ON DELETE SET NULL,
                from_status             VARCHAR(10),
                to_status               VARCHAR(10)   NOT NULL,
                value_minor             BIGINT        NOT NULL DEFAULT 0,
                currency                VARCHAR(3)    NOT NULL,
                lost_reason_id          INTEGER                REFERENCES crm_lost_reasons(id) ON DELETE SET NULL,
                moved_by_profile_id     INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent whose proposal made the move, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                on_behalf_of_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                moved_at                TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deal_moves_deal ON crm_deal_moves(tenant_id, deal_id, moved_at)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_crm_deal_moves_status ON crm_deal_moves(tenant_id, to_status, moved_at)');

        self::appendOnly($db);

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

        if (self::isPostgres($db)) {
            $db->exec('DROP TRIGGER IF EXISTS trg_crm_deal_moves_append_only ON crm_deal_moves');
            $db->exec('DROP FUNCTION IF EXISTS crm_deal_moves_append_only()');
        } else {
            $db->exec('DROP TRIGGER IF EXISTS trg_crm_deal_moves_no_update');
            $db->exec('DROP TRIGGER IF EXISTS trg_crm_deal_moves_no_delete');
        }
        $db->exec('DROP TABLE IF EXISTS crm_deal_moves');
        $db->exec('DROP TABLE IF EXISTS crm_deal_contacts');
        $db->exec('DROP TABLE IF EXISTS crm_deals');
        $db->exec('DROP TABLE IF EXISTS crm_lost_reasons');
        $db->exec('DROP TABLE IF EXISTS crm_stages');
        $db->exec('DROP TABLE IF EXISTS crm_pipelines');
    }

    /**
     * The moves refuse UPDATE always, and DELETE while their workspace
     * exists. Deleting a workspace (or a deal, by cascade during the purge)
     * after its `tenants` row is gone still works.
     */
    private static function appendOnly(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION crm_deal_moves_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'crm_deal_moves is append-only: record a new move instead';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_crm_deal_moves_append_only ON crm_deal_moves');
            $db->exec('CREATE TRIGGER trg_crm_deal_moves_append_only BEFORE UPDATE OR DELETE ON crm_deal_moves FOR EACH ROW EXECUTE FUNCTION crm_deal_moves_append_only()');

            return;
        }

        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_crm_deal_moves_no_update BEFORE UPDATE ON crm_deal_moves
            BEGIN SELECT RAISE(ABORT, 'crm_deal_moves is append-only: record a new move instead'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_crm_deal_moves_no_delete BEFORE DELETE ON crm_deal_moves
            WHEN EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id)
            BEGIN SELECT RAISE(ABORT, 'crm_deal_moves is append-only: record a new move instead'); END");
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

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
