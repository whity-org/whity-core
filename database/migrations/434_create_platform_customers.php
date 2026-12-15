<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * CreatePlatformCustomers: one customer across workspaces (WHIT-1593, design
 * section 45 §5, milestone MK2).
 *
 * - `platform_customers`: a person's place on a platform, made the first time
 *   they become a customer of the platform's owner or of one of its vendors.
 *   One row per pair. `marketing_consent_at` and `share_consent` are what the
 *   person last said to the PLATFORM (§5.3); the record of every answer is in
 *   `customer_consents`. `status` is active or blocked. The platform's owner
 *   reads its own customers by `platform_id` (purpose fulfil, for support), so
 *   the table is a platform table (PlatformSharedTables, PLATFORM_ROWS); the
 *   person reads their own rows by `profile_id`.
 * - `customer_consents`: every consent given or withdrawn, APPEND-ONLY. What
 *   counts is a person's latest row for a scope and a purpose. The scope is a
 *   platform (`scope_platform_id`) or one workspace (`scope_tenant_id`),
 *   exactly one of the two. The rows are the PERSON's: every read binds the
 *   person, and a workspace asking "may I?" binds itself as the scope too, so
 *   one vendor never learns what a person said to another. Triggers refuse
 *   UPDATE; a row goes only with the person, the platform or the workspace.
 *
 * Deleting a person deletes both; deleting a platform or a workspace deletes
 * its rows.
 *
 * Idempotent and reversible.
 */
final class CreatePlatformCustomers
{
    public static function up(Database $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS platform_customers (
                id                      SERIAL PRIMARY KEY,
                platform_id             INTEGER       NOT NULL REFERENCES platforms(id) ON DELETE CASCADE,
                profile_id              INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                status                  VARCHAR(16)   NOT NULL DEFAULT \'active\',
                joined_at               TIMESTAMP     NOT NULL DEFAULT NOW(),
                marketing_consent_at    TIMESTAMP,
                share_consent           BOOLEAN       NOT NULL DEFAULT FALSE,
                updated_at              TIMESTAMP     NOT NULL DEFAULT NOW(),
                UNIQUE (platform_id, profile_id),
                CHECK (status IN (\'active\', \'blocked\'))
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_customers_profile ON platform_customers(profile_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_platform_customers_list ON platform_customers(platform_id, joined_at, id)');

        $db->exec('
            CREATE TABLE IF NOT EXISTS customer_consents (
                id                      SERIAL PRIMARY KEY,
                profile_id              INTEGER       NOT NULL REFERENCES profiles(id) ON DELETE CASCADE,
                scope_platform_id       INTEGER                REFERENCES platforms(id) ON DELETE CASCADE,
                scope_tenant_id         INTEGER                REFERENCES tenants(id) ON DELETE CASCADE,
                purpose                 VARCHAR(80)   NOT NULL,
                granted                 BOOLEAN       NOT NULL,
                text_version            VARCHAR(40)   NOT NULL,
                answered_at             TIMESTAMP     NOT NULL DEFAULT NOW(),
                CHECK ((scope_platform_id IS NULL) <> (scope_tenant_id IS NULL)),
                CHECK (scope_tenant_id IS NULL OR scope_tenant_id <> 0)
            )
        ');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_customer_consents_profile ON customer_consents(profile_id, purpose, id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_customer_consents_platform ON customer_consents(scope_platform_id)');
        $db->exec('CREATE INDEX IF NOT EXISTS idx_customer_consents_tenant ON customer_consents(scope_tenant_id)');
        self::appendOnly($db);
    }

    public static function down(Database $db): void
    {
        $db->exec('DROP TABLE IF EXISTS customer_consents');
        if (self::isPostgres($db)) {
            $db->exec('DROP FUNCTION IF EXISTS customer_consents_append_only()');
        }
        $db->exec('DROP TABLE IF EXISTS platform_customers');
    }

    /** A consent is never changed: a new answer is a new row. */
    private static function appendOnly(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec(<<<'SQL'
                CREATE OR REPLACE FUNCTION customer_consents_append_only() RETURNS trigger AS $$
                BEGIN
                    RAISE EXCEPTION 'customer_consents: a consent never changes; record a new answer';
                END;
                $$ LANGUAGE plpgsql
                SQL);
            $db->exec('DROP TRIGGER IF EXISTS trg_customer_consents_append_only ON customer_consents');
            $db->exec('CREATE TRIGGER trg_customer_consents_append_only BEFORE UPDATE ON customer_consents FOR EACH ROW EXECUTE FUNCTION customer_consents_append_only()');

            return;
        }
        $db->exec("CREATE TRIGGER IF NOT EXISTS trg_customer_consents_no_update BEFORE UPDATE ON customer_consents
            BEGIN SELECT RAISE(ABORT, 'customer_consents: a consent never changes; record a new answer'); END");
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
