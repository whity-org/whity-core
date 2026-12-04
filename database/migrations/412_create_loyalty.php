<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Core\RBAC\CorePermissions;
use Whity\Database\Database;

/**
 * CreateLoyalty: stamps, points, tiers and rewards for one workspace
 * (WHIT-1522, design section 45 §11, register MK.16 and MK.29).
 *
 * - `loy_programs`: what a workspace's customers collect. `kind` is stamps or
 *   points; `status` is draft, live, paused (nothing new is earned) or ended.
 *   `earn_rules` is JSON: `most_at_once`, and `spend` for points that a purchase
 *   earns (`points`, `per_amount_minor`, `currency`). `tiers` is a JSON list of
 *   `{names, from, earn_percent}`, by how many were ever collected.
 * - `loy_rewards`: what they are exchanged for, with its cost. Never money.
 * - `loy_accounts`: one customer in one programme. The customer is a contact,
 *   so someone with no sign-in collects too; `code` is what they say or show at
 *   the counter. `balance`, `lifetime`, `next_expires_at` and `next_expires`
 *   are a projection of the entries.
 * - `loy_entries`: the ledger: earn, redeem, expire, adjust, reverse. A trigger
 *   refuses to change one, and to delete one while its workspace exists; only
 *   who and where it names may be blanked, when a profile or a branch is
 *   deleted. `ou_id` is the branch of who wrote it, then. `external_ref` makes
 *   a repeated request count once. `subject_type` and `subject_id` are for what
 *   it was earned on (an order, later).
 *
 * `platform_id` and `funded_by_tenant_id` are for a platform's programme across
 * vendors (MK14) and stay null until then.
 *
 * `loyalty:read` and `loyalty:write` go to the roles that hold `contacts:read`,
 * `loyalty:manage` to the roles that run the workspace (`settings:write`).
 *
 * Idempotent and reversible.
 */
final class CreateLoyalty
{
    /** @var array<string, array{0: string, 1: string}> permission => [description, what its first holders hold] */
    private const PERMISSIONS = [
        CorePermissions::LOYALTY_READ => ['See loyalty programmes, who collects and what they have', CorePermissions::CONTACTS_READ],
        CorePermissions::LOYALTY_WRITE => ['Add stamps and points, hand over rewards, and undo your own', CorePermissions::CONTACTS_READ],
        CorePermissions::LOYALTY_MANAGE => ['Set up loyalty programmes and rewards, correct a balance, and undo anyone\'s entry', CorePermissions::SETTINGS_WRITE],
    ];

    /** Every column of an entry that never changes. */
    private const KEPT = 'id, tenant_id, account_id, kind, points, reward_id, reward_names, reverses_entry_id, expires_at, note, subject_type, subject_id, external_ref, created_at';

    private const REFUSES = 'loy_entries is append-only: write a new entry instead';

    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS loy_programs (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                -- @reference-lint-ignore: the platform layer adds the foreign key with a platform\'s programmes (MK14); unused until then
                platform_id           INTEGER,
                kind                  VARCHAR(10)   NOT NULL CHECK (kind IN (\'stamps\', \'points\')),
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL,
                descriptions          TEXT          NOT NULL DEFAULT \'{}\',
                status                VARCHAR(10)   NOT NULL DEFAULT \'draft\' CHECK (status IN (\'draft\', \'live\', \'paused\', \'ended\')),
                earn_rules            TEXT          NOT NULL,
                tiers                 TEXT          NOT NULL DEFAULT \'[]\',
                points_expire_days    INTEGER,
                created_by_profile_id INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_loy_programs_tenant ON loy_programs(tenant_id, status)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS loy_rewards (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                program_id            INTEGER       NOT NULL REFERENCES loy_programs(id) ON DELETE CASCADE,
                name                  VARCHAR(100)  NOT NULL,
                names                 TEXT          NOT NULL,
                cost_points           INTEGER       NOT NULL CHECK (cost_points > 0),
                archived_at           TIMESTAMP,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_loy_rewards_program ON loy_rewards(tenant_id, program_id, cost_points)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS loy_accounts (
                id                    SERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                program_id            INTEGER       NOT NULL REFERENCES loy_programs(id) ON DELETE CASCADE,
                contact_id            INTEGER       NOT NULL REFERENCES contacts(id),
                code                  VARCHAR(12)   NOT NULL,
                balance               INTEGER       NOT NULL DEFAULT 0 CHECK (balance >= 0),
                lifetime              INTEGER       NOT NULL DEFAULT 0,
                next_expires_at       TIMESTAMP,
                next_expires          INTEGER       NOT NULL DEFAULT 0,
                last_entry_at         TIMESTAMP,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_loy_accounts_contact ON loy_accounts(program_id, contact_id)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_loy_accounts_code ON loy_accounts(tenant_id, code)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_loy_accounts_contact ON loy_accounts(tenant_id, contact_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_loy_accounts_expiring ON loy_accounts(next_expires_at) WHERE next_expires_at IS NOT NULL');

        $db->exec('
            CREATE TABLE IF NOT EXISTS loy_entries (
                id                    BIGSERIAL PRIMARY KEY,
                tenant_id             INTEGER       NOT NULL REFERENCES tenants(id)      ON DELETE CASCADE,
                account_id            INTEGER       NOT NULL REFERENCES loy_accounts(id) ON DELETE CASCADE,
                kind                  VARCHAR(10)   NOT NULL CHECK (kind IN (\'earn\', \'redeem\', \'expire\', \'adjust\', \'reverse\')),
                points                INTEGER       NOT NULL CHECK (points <> 0),
                reward_id             INTEGER                REFERENCES loy_rewards(id),
                reward_names          TEXT,
                reverses_entry_id     BIGINT                 REFERENCES loy_entries(id),
                expires_at            TIMESTAMP,
                note                  VARCHAR(300)  NOT NULL DEFAULT \'\',
                subject_type          VARCHAR(40),
                -- @reference-lint-ignore: names a row of whatever subject_type says
                subject_id            INTEGER,
                funded_by_tenant_id   INTEGER                REFERENCES tenants(id)      ON DELETE SET NULL,
                external_ref          VARCHAR(128),
                ou_id                 INTEGER                REFERENCES organizational_units(id) ON DELETE SET NULL,
                created_by_profile_id INTEGER                REFERENCES profiles(id)     ON DELETE SET NULL,
                created_at            TIMESTAMP     NOT NULL DEFAULT NOW()
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_loy_entries_account ON loy_entries(tenant_id, account_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_loy_entries_created ON loy_entries(tenant_id, created_at)');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_loy_entries_reverses ON loy_entries(reverses_entry_id) WHERE reverses_entry_id IS NOT NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_loy_entries_external_ref ON loy_entries(tenant_id, external_ref) WHERE external_ref IS NOT NULL');

        self::appendOnly($db);

        foreach (self::PERMISSIONS as $name => [$description, $audience]) {
            $db->query(
                'INSERT INTO permissions (name, description, created_at)
                 VALUES (:name, :description, NOW())
                 ON CONFLICT (name) DO NOTHING',
                [':name' => $name, ':description' => $description]
            );
            $db->query(
                'INSERT INTO role_permissions (role_id, permission_id, created_at)
                 SELECT rp.role_id, added.id, NOW()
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
        $db->exec('DROP TABLE IF EXISTS loy_entries');
        $db->exec('DROP TABLE IF EXISTS loy_accounts');
        $db->exec('DROP TABLE IF EXISTS loy_rewards');
        $db->exec('DROP TABLE IF EXISTS loy_programs');
        if (self::isPostgres($db)) {
            $db->exec('DROP FUNCTION IF EXISTS loy_entries_append_only()');
        }
    }

    /**
     * An entry never changes, and is deleted only with its whole workspace. The
     * person, the branch and the funding workspace on it can only become blank, which is
     * what deleting them does.
     */
    private static function appendOnly(Database $db): void
    {
        $kept = self::KEPT;
        $says = self::REFUSES;
        if (self::isPostgres($db)) {
            $db->exec("
                CREATE OR REPLACE FUNCTION loy_entries_append_only() RETURNS trigger AS \$\$
                BEGIN
                    IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION '{$says}';
                END;
                \$\$ LANGUAGE plpgsql
            ");
            $db->exec('DROP TRIGGER IF EXISTS trg_loy_entries_kept ON loy_entries');
            $db->exec("CREATE TRIGGER trg_loy_entries_kept BEFORE DELETE OR UPDATE OF {$kept} ON loy_entries FOR EACH ROW EXECUTE FUNCTION loy_entries_append_only()");
            $db->exec('DROP TRIGGER IF EXISTS trg_loy_entries_who ON loy_entries');
            $db->exec('CREATE TRIGGER trg_loy_entries_who BEFORE UPDATE ON loy_entries FOR EACH ROW
                WHEN ((NEW.created_by_profile_id IS NOT NULL AND NEW.created_by_profile_id IS DISTINCT FROM OLD.created_by_profile_id)
                   OR (NEW.ou_id IS NOT NULL AND NEW.ou_id IS DISTINCT FROM OLD.ou_id)
                   OR (NEW.funded_by_tenant_id IS NOT NULL AND NEW.funded_by_tenant_id IS DISTINCT FROM OLD.funded_by_tenant_id))
                EXECUTE FUNCTION loy_entries_append_only()');

            return;
        }

        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_loy_entries_no_update BEFORE UPDATE OF {$kept} ON loy_entries
            BEGIN SELECT RAISE(ABORT, '{$says}'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_loy_entries_who BEFORE UPDATE ON loy_entries
            WHEN (NEW.created_by_profile_id IS NOT NULL AND NEW.created_by_profile_id IS NOT OLD.created_by_profile_id)
              OR (NEW.ou_id IS NOT NULL AND NEW.ou_id IS NOT OLD.ou_id)
              OR (NEW.funded_by_tenant_id IS NOT NULL AND NEW.funded_by_tenant_id IS NOT OLD.funded_by_tenant_id)
            BEGIN SELECT RAISE(ABORT, '{$says}'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_loy_entries_no_delete BEFORE DELETE ON loy_entries
            WHEN EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id)
            BEGIN SELECT RAISE(ABORT, '{$says}'); END");
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
