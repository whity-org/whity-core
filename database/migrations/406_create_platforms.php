<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * CreatePlatforms: a platform is one workspace running a marketplace over many
 * vendor workspaces (WHIT-1519, design section 45 §4.1, register MK.2–MK.6).
 *
 * - `platforms`: one per owner workspace. It is found by the owner's @handle,
 *   so it has no handle of its own, and its owner never changes: that would
 *   hand its vendors to another workspace. `status` is draft, live or paused;
 *   `join_mode` is closed (invitations only), approval or open.
 * - `platform_rules`: rules for the whole platform, and the commission of a
 *   plan or a vendor. APPEND-ONLY: a change is a new row from a date on, so a
 *   past order can still show the rule it was made under. Triggers refuse
 *   UPDATE, TRUNCATE, and DELETE while the platform exists, and a rule can't
 *   start before it was made.
 * - `platform_plans`: what a platform sells its vendors. A plan someone is on
 *   never changes its price; it is archived and a new one made.
 * - `platform_categories`: the browse tree.
 * - `platform_vendors`: a workspace's place on a platform. One row per pair,
 *   kept when it leaves. `status` is invited, applied, approved, suspended,
 *   refused or left. A workspace is on ONE platform at a time (Q10), which a
 *   partial unique index holds even when two applications race; an invitation
 *   nobody accepted does not count.
 * - `platform_applications`: each time a workspace applied, with its form
 *   answers (a submission in the OWNER's workspace) and how it was decided.
 *
 * Deleting a workspace deletes the platform it owns with everything in it, and
 * its own place and applications on another: nothing of it stays behind.
 *
 * ISOLATION. `platform_vendors` and `platform_applications` carry the vendor's
 * `tenant_id` AND the `platform_id` its owner reads them by, and are listed in
 * PlatformSharedTables with the platform's own tables. The composite foreign
 * keys make the two agree: a vendor can't be on another platform's plan, and an
 * application can't name one workspace and belong to another's row.
 *
 * Idempotent and reversible.
 */
final class CreatePlatforms
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS platforms (
                id                      SERIAL PRIMARY KEY,
                owner_tenant_id         INTEGER       NOT NULL UNIQUE REFERENCES tenants(id) ON DELETE CASCADE,
                name                    TEXT          NOT NULL,
                status                  VARCHAR(16)   NOT NULL DEFAULT \'draft\',
                join_mode               VARCHAR(16)   NOT NULL DEFAULT \'approval\',
                currency                VARCHAR(3)    NOT NULL,
                settings                TEXT          NOT NULL DEFAULT \'{}\',
                created_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (owner_tenant_id <> 0),
                CHECK (status IN (\'draft\', \'live\', \'paused\')),
                CHECK (join_mode IN (\'closed\', \'approval\', \'open\'))
            )
        ');

        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_rules (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                key                     VARCHAR(120)  NOT NULL,
                value                   TEXT          NOT NULL,
                effective_from          TIMESTAMP     NOT NULL,
                -- @reference-lint-ignore: who made the rule, kept for the trail even after the person is gone; the row never changes
                created_by_profile_id   INTEGER,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                UNIQUE (id, platform_id),
                CHECK (effective_from >= created_at)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_rules_key ON platform_rules(platform_id, key, effective_from, id)');
        self::fixed($db);

        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_plans (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                key                     VARCHAR(60)   NOT NULL,
                name                    TEXT          NOT NULL,
                price_minor             BIGINT        NOT NULL DEFAULT 0,
                currency                VARCHAR(3)    NOT NULL,
                interval                VARCHAR(16)   NOT NULL DEFAULT \'month\',
                limits                  TEXT          NOT NULL DEFAULT \'{}\',
                commission_rule_id      INTEGER,
                sort                    INTEGER       NOT NULL DEFAULT 0,
                archived_at             TIMESTAMP,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                UNIQUE (id, platform_id),
                UNIQUE (platform_id, key),
                CHECK (price_minor >= 0),
                CHECK (interval IN (\'month\', \'year\')),
                FOREIGN KEY (commission_rule_id, platform_id) REFERENCES platform_rules(id, platform_id)
            )
        ');

        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_categories (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                parent_id               INTEGER,
                key                     VARCHAR(60)   NOT NULL,
                name                    TEXT          NOT NULL,
                sort                    INTEGER       NOT NULL DEFAULT 0,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                UNIQUE (id, platform_id),
                UNIQUE (platform_id, key),
                FOREIGN KEY (parent_id, platform_id) REFERENCES platform_categories(id, platform_id)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_categories_tree ON platform_categories(platform_id, parent_id, sort, id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_vendors (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                status                  VARCHAR(16)   NOT NULL,
                plan_id                 INTEGER,
                category_ids            TEXT          NOT NULL DEFAULT \'[]\',
                commission_rule_id      INTEGER,
                applied_at              TIMESTAMP,
                decided_at              TIMESTAMP,
                decided_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                reason                  VARCHAR(1000),
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                UNIQUE (platform_id, tenant_id),
                UNIQUE (id, platform_id, tenant_id),
                CHECK (tenant_id <> 0),
                CHECK (status IN (\'invited\', \'applied\', \'approved\', \'suspended\', \'refused\', \'left\')),
                FOREIGN KEY (plan_id, platform_id) REFERENCES platform_plans(id, platform_id),
                FOREIGN KEY (commission_rule_id, platform_id) REFERENCES platform_rules(id, platform_id)
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_platform_vendors_one_platform ON platform_vendors(tenant_id) WHERE status IN (\'applied\', \'approved\', \'suspended\')');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_vendors_status ON platform_vendors(platform_id, status, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_vendors_plan ON platform_vendors(plan_id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_applications (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                tenant_id               INTEGER       NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
                platform_vendor_id      INTEGER       NOT NULL REFERENCES platform_vendors(id) ON DELETE CASCADE,
                applicant_profile_id    INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                form_submission_id      BIGINT                 REFERENCES form_submissions(id) ON DELETE SET NULL,
                answers                 TEXT          NOT NULL DEFAULT \'{}\',
                outcome                 VARCHAR(16),
                reason                  VARCHAR(1000),
                decided_at              TIMESTAMP,
                decided_by_profile_id   INTEGER                REFERENCES profiles(id) ON DELETE SET NULL,
                created_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK (outcome IS NULL OR outcome IN (\'approved\', \'refused\', \'withdrawn\')),
                FOREIGN KEY (platform_vendor_id, platform_id, tenant_id) REFERENCES platform_vendors(id, platform_id, tenant_id) ON DELETE CASCADE
            )
        ');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_platform_applications_waiting ON platform_applications(platform_vendor_id) WHERE outcome IS NULL');
        $db->exec('CREATE UNIQUE INDEX IF NOT EXISTS uq_platform_applications_submission ON platform_applications(form_submission_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_applications_vendor ON platform_applications(platform_id, platform_vendor_id, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_applications_tenant ON platform_applications(tenant_id, id)');
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS platform_applications');
        $db->exec('DROP TABLE IF EXISTS platform_vendors');
        $db->exec('DROP TABLE IF EXISTS platform_categories');
        $db->exec('DROP TABLE IF EXISTS platform_plans');
        $db->exec('DROP TABLE IF EXISTS platform_rules');
        if (self::isPostgres($db)) {
            $db->exec('DROP FUNCTION IF EXISTS platform_rules_append_only()');
        }
        $db->exec('DROP TABLE IF EXISTS platforms');
        if (self::isPostgres($db)) {
            $db->exec('DROP FUNCTION IF EXISTS platforms_keep_owner()');
        }
    }

    /** A rule never changes and goes only when its whole platform does; a platform keeps its owner. */
    private static function fixed(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION platform_rules_append_only() RETURNS trigger AS $$
                BEGIN
                    IF TG_OP = 'DELETE' AND NOT EXISTS (SELECT 1 FROM platforms WHERE id = OLD.platform_id) THEN
                        RETURN OLD;
                    END IF;
                    RAISE EXCEPTION 'platform_rules: a rule never changes; add a new one from a date on';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_platform_rules_append_only ON platform_rules');
            $db->exec('CREATE TRIGGER trg_platform_rules_append_only BEFORE UPDATE OR DELETE ON platform_rules FOR EACH ROW EXECUTE FUNCTION platform_rules_append_only()');
            $db->exec('DROP TRIGGER IF EXISTS trg_platform_rules_no_truncate ON platform_rules');
            $db->exec('CREATE TRIGGER trg_platform_rules_no_truncate BEFORE TRUNCATE ON platform_rules FOR EACH STATEMENT EXECUTE FUNCTION platform_rules_append_only()');
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION platforms_keep_owner() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'platforms: a platform keeps its owner';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_platforms_keep_owner ON platforms');
            $db->exec('CREATE TRIGGER trg_platforms_keep_owner BEFORE UPDATE ON platforms FOR EACH ROW WHEN (NEW.owner_tenant_id <> OLD.owner_tenant_id) EXECUTE FUNCTION platforms_keep_owner()');

            return;
        }
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_platform_rules_no_update BEFORE UPDATE ON platform_rules
            BEGIN SELECT RAISE(ABORT, 'platform_rules: a rule never changes; add a new one from a date on'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_platform_rules_no_delete BEFORE DELETE ON platform_rules
            WHEN EXISTS (SELECT 1 FROM platforms WHERE id = OLD.platform_id)
            BEGIN SELECT RAISE(ABORT, 'platform_rules: a rule never changes; add a new one from a date on'); END");
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_platforms_keep_owner BEFORE UPDATE OF owner_tenant_id ON platforms
            WHEN NEW.owner_tenant_id <> OLD.owner_tenant_id
            BEGIN SELECT RAISE(ABORT, 'platforms: a platform keeps its owner'); END");
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
