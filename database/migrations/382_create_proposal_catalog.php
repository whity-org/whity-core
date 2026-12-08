<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateProposalCatalog — what a business offers in its proposals (WHIT-1472,
 * design section 44 §4, register PQ.3-PQ.5; owner, 2 Dec 2026, "Accept all").
 *
 * - `prop_catalogs`: a catalog (apps, websites) with its currency and its
 *   rules: the price step (`round_to_minor`), what shared work still costs
 *   (`reuse_share_bp`), the most a credit may take off (`credit_cap_bp`,
 *   6000 = 60%) and yearly care (`care_bp`, null for none).
 * - `prop_groups`: phases (`is_phase`: each its own contract) and headings.
 * - `prop_options`: an option's identity (a stable `key`) and place; never
 *   deleted once used, archived instead. `current_version_id` is the
 *   published version proposals use.
 * - `prop_option_versions`: what an option says and costs. Name, summary,
 *   includes, excludes and limits are LocalizedText JSON. A DRAFT can change;
 *   once PUBLISHED a version never changes: a trigger refuses UPDATE, and
 *   DELETE while its workspace exists (PQ.3), so a sent proposal that points
 *   at it never changes either.
 * - `prop_option_links`: a version's needs (`requires`) and its either-or
 *   partners (`replaces`), between options so a newer version of the other
 *   option keeps the link.
 * - `prop_templates`: starting points: picks (option keys with optional
 *   minutes), terms, payment terms, days valid and the guided questions.
 *
 * Grants `proposals:read` and `proposals:write` to the roles that hold
 * `contacts:read` (staff who see customers), `proposals:catalog` to the roles
 * that run the workspace (`settings:write`, `roles:write`) and
 * `proposals:rates` (the hourly rate's working shows salary totals, Q8) to
 * those holding `roles:write`, by capability as ci-grant-by-role-name-guard
 * requires.
 *
 * Tenant-owned, named literally for TenantOwnedTablesTest and CoreTablesTest.
 * Idempotent and reversible.
 */
final class CreateProposalCatalog
{
    /** @var array<string, string> */
    private const PERMISSIONS = [
        CorePermissions::PROPOSALS_READ => 'See proposals, the option catalog and the price book',
        CorePermissions::PROPOSALS_WRITE => 'Draft, change and send proposals',
        CorePermissions::PROPOSALS_CATALOG => 'Change the option catalog, the templates and the price book',
        CorePermissions::PROPOSALS_RATES => 'See how the hourly rate is worked out, and approve rates and default hours',
    ];

    /** @var array<string, list<string>> */
    private const AUDIENCES = [
        CorePermissions::PROPOSALS_READ => [CorePermissions::CONTACTS_READ],
        CorePermissions::PROPOSALS_WRITE => [CorePermissions::CONTACTS_READ],
        CorePermissions::PROPOSALS_CATALOG => [CorePermissions::SETTINGS_WRITE, CorePermissions::ROLES_WRITE],
        CorePermissions::PROPOSALS_RATES => [CorePermissions::ROLES_WRITE],
    ];

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_catalogs (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                currency                VARCHAR(3)    NOT NULL,
                round_to_minor          BIGINT        NOT NULL DEFAULT 0,
                reuse_share_bp          INTEGER       NOT NULL DEFAULT 4000,
                credit_cap_bp           INTEGER       NOT NULL DEFAULT 6000,
                care_bp                 INTEGER,
                archived_at             TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin            VARCHAR(60),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_catalogs_tenant ON prop_catalogs(tenant_id, archived_at)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_groups (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                catalog_id              INTEGER       NOT NULL REFERENCES prop_catalogs(id) ON DELETE CASCADE,
                key                     VARCHAR(60)   NOT NULL,
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                description             TEXT,
                position                INTEGER       NOT NULL DEFAULT 0,
                is_phase                BOOLEAN       NOT NULL DEFAULT FALSE,
                colour                  VARCHAR(40),
                archived_at             TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_groups_key ON prop_groups(tenant_id, catalog_id, key)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_options (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                catalog_id              INTEGER       NOT NULL REFERENCES prop_catalogs(id) ON DELETE CASCADE,
                key                     VARCHAR(60)   NOT NULL,
                group_id                INTEGER       NOT NULL REFERENCES prop_groups(id) ON DELETE RESTRICT,
                position                INTEGER       NOT NULL DEFAULT 0,
                -- @reference-lint-ignore: the published version proposals use; prop_option_versions points back at this table, so the foreign key is added below on PostgreSQL
                current_version_id      INTEGER,
                archived_at             TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin            VARCHAR(60),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_options_key ON prop_options(tenant_id, catalog_id, key)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_options_group ON prop_options(tenant_id, group_id, position)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_option_versions (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                option_id               INTEGER       NOT NULL REFERENCES prop_options(id) ON DELETE CASCADE,
                version                 INTEGER       NOT NULL,
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                summary                 TEXT,
                includes                TEXT,
                excludes                TEXT,
                limits                  TEXT,
                pricing                 VARCHAR(10)   NOT NULL DEFAULT \'hours\',
                default_minutes         INTEGER       NOT NULL DEFAULT 0,
                fixed_price_minor       BIGINT,
                feature_key             VARCHAR(60),
                always_included         BOOLEAN       NOT NULL DEFAULT FALSE,
                published_at            TIMESTAMP,
                published_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                note                    VARCHAR(500)  NOT NULL DEFAULT \'\',
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                -- @reference-lint-ignore: the agent that proposed the change, kept for the trail even after the agent is removed
                agent_id                INTEGER,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (default_minutes >= 0)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_option_versions ON prop_option_versions(tenant_id, option_id, version)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_option_versions_draft ON prop_option_versions(tenant_id, option_id) WHERE published_at IS NULL');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_option_versions_feature ON prop_option_versions(tenant_id, feature_key)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_option_links (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                version_id              INTEGER       NOT NULL REFERENCES prop_option_versions(id) ON DELETE CASCADE,
                kind                    VARCHAR(10)   NOT NULL,
                option_id               INTEGER       NOT NULL REFERENCES prop_options(id) ON DELETE CASCADE
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_prop_option_links ON prop_option_links(tenant_id, version_id, kind, option_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS prop_templates (
                id                      SERIAL PRIMARY KEY,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                catalog_id              INTEGER       NOT NULL REFERENCES prop_catalogs(id) ON DELETE CASCADE,
                name                    VARCHAR(200)  NOT NULL,
                names                   TEXT,
                description             TEXT,
                picks                   TEXT          NOT NULL DEFAULT \'[]\',
                terms                   TEXT,
                payment_terms           TEXT,
                valid_days              INTEGER       NOT NULL DEFAULT 10,
                questions               TEXT,
                position                INTEGER       NOT NULL DEFAULT 0,
                archived_at             TIMESTAMP,
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                owner_plugin            VARCHAR(60),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_prop_templates_catalog ON prop_templates(tenant_id, catalog_id, position)');

        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE prop_options DROP CONSTRAINT IF EXISTS fk_prop_options_current_version');
            // migration-lint: allow not-idempotent (the same constraint is dropped just above)
            // migration-lint: allow constraint-not-valid (prop_options is created by this migration and empty)
            $db->exec('ALTER TABLE prop_options ADD CONSTRAINT fk_prop_options_current_version FOREIGN KEY (current_version_id) REFERENCES prop_option_versions(id) ON DELETE SET NULL');
        }
        self::frozenWhenPublished($db);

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
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_option_versions_frozen ON prop_option_versions');
            $db->exec('DROP FUNCTION IF EXISTS prop_option_versions_frozen()');
            $db->exec('ALTER TABLE IF EXISTS prop_options DROP CONSTRAINT IF EXISTS fk_prop_options_current_version');
        } else {
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_option_versions_no_update');
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_option_versions_no_delete');
        }
        $db->exec('DROP TABLE IF EXISTS prop_templates');
        $db->exec('DROP TABLE IF EXISTS prop_option_links');
        $db->exec('DROP TABLE IF EXISTS prop_option_versions');
        $db->exec('DROP TABLE IF EXISTS prop_options');
        $db->exec('DROP TABLE IF EXISTS prop_groups');
        $db->exec('DROP TABLE IF EXISTS prop_catalogs');
    }

    /**
     * A published version refuses UPDATE always, and DELETE while its
     * workspace exists. Drafts change freely; purging a workspace still works.
     */
    private static function frozenWhenPublished(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION prop_option_versions_frozen() RETURNS trigger AS $$
                BEGIN
                    IF OLD.published_at IS NULL THEN
                        IF TG_OP = 'DELETE' THEN
                            RETURN OLD;
                        END IF;
                        RETURN NEW;
                    END IF;
                    IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'prop_option_versions: a published version never changes; publish a new one instead';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_prop_option_versions_frozen ON prop_option_versions');
            $db->exec('CREATE TRIGGER trg_prop_option_versions_frozen BEFORE UPDATE OR DELETE ON prop_option_versions FOR EACH ROW EXECUTE FUNCTION prop_option_versions_frozen()');

            return;
        }
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_prop_option_versions_no_update BEFORE UPDATE ON prop_option_versions
            WHEN OLD.published_at IS NOT NULL
            BEGIN SELECT RAISE(ABORT, 'prop_option_versions: a published version never changes; publish a new one instead'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_prop_option_versions_no_delete BEFORE DELETE ON prop_option_versions
            WHEN OLD.published_at IS NOT NULL AND EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id)
            BEGIN SELECT RAISE(ABORT, 'prop_option_versions: a published version never changes; publish a new one instead'); END");
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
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
