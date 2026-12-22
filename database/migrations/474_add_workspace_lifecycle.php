<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * The states of a workspace that is being deleted (WHIT-1368, design section
 * 36, MW.6): active, closing, purging, deleted. Everything here is `active`
 * until an owner asks, and only the deletion page and its daily job ask.
 *
 * A trigger on `tenants` holds the order: a workspace can only become `purging`
 * from `closing`, and only once `deletion_purge_at` has passed. There is no way
 * back from `purging`. The code checks the same; this is for the day it is wrong.
 *
 * The seven ledgers refused every DELETE while their workspace exists. They now
 * also let one through while it is `purging`, and stay closed to everything else.
 *
 * Idempotent and reversible.
 */
final class AddWorkspaceLifecycle
{
    /** A workspace's rows may go when it is gone or being purged. Read as "still kept". */
    private const KEPT_NOW = "EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id AND lifecycle <> 'purging')";
    private const KEPT_BEFORE = 'EXISTS (SELECT 1 FROM tenants WHERE id = OLD.tenant_id)';

    private const COLUMNS = ['lifecycle', 'deletion_requested_at', 'deletion_requested_by_profile_id', 'deletion_purge_at', 'deletion_progress'];

    /** Each ledger, and what it says when it refuses. */
    private const LEDGERS = [
        'inv_moves' => 'inv_moves is append-only: post a reversing move instead',
        'acc_entries' => 'acc_entries is append-only: post a reversing entry instead',
        'acc_lines' => 'acc_lines is append-only: post a reversing entry instead',
        'crm_deal_moves' => 'crm_deal_moves is append-only: record a new move instead',
        'prop_option_versions' => 'prop_option_versions: a published version never changes; publish a new one instead',
        'prop_price_checks' => 'prop_price_checks is append-only: record a new check instead',
        'state_changes' => 'state_changes: what happened never changes',
        'loy_entries' => 'loy_entries is append-only: write a new entry instead',
    ];

    public static function up(Database $db): void
    {
        $db->exec("ALTER TABLE tenants ADD COLUMN IF NOT EXISTS lifecycle VARCHAR(16) NOT NULL DEFAULT 'active'");
        $db->exec('ALTER TABLE tenants ADD COLUMN IF NOT EXISTS deletion_requested_at TIMESTAMP');
        // Kept as a number, not a foreign key: the record of who asked outlives their account.
        // @reference-lint-ignore: who asked, kept in the tombstone after the person's own account may be gone
        $db->exec('ALTER TABLE tenants ADD COLUMN IF NOT EXISTS deletion_requested_by_profile_id INTEGER');
        $db->exec('ALTER TABLE tenants ADD COLUMN IF NOT EXISTS deletion_purge_at TIMESTAMP');
        // How far the deletion is, and what it waits for (JSON, by WorkspacePurge). Cleared at the end.
        $db->exec('ALTER TABLE tenants ADD COLUMN IF NOT EXISTS deletion_progress TEXT');
        // The gates ask for the few that are not open.
        $db->exec("CREATE INDEX IF NOT EXISTS idx_tenants_not_active ON tenants(lifecycle) WHERE lifecycle <> 'active'");

        self::order($db);
        self::ledgers($db, self::KEPT_NOW);
    }

    public static function down(Database $db): void
    {
        self::ledgers($db, self::KEPT_BEFORE);
        if (self::isPostgres($db)) {
            $db->exec('DROP TRIGGER IF EXISTS trg_tenants_lifecycle ON tenants');
            $db->exec('DROP FUNCTION IF EXISTS tenants_lifecycle_order()');
        } else {
            $db->exec('DROP TRIGGER IF EXISTS trg_tenants_lifecycle');
        }
        $db->exec('DROP INDEX IF EXISTS idx_tenants_not_active');
        foreach (array_reverse(self::COLUMNS) as $column) {
            $db->exec("ALTER TABLE tenants DROP COLUMN IF EXISTS {$column}");
        }
    }

    private static function order(Database $db): void
    {
        $says = 'tenants: a workspace goes from active to closing, and to purging only after its date';
        // The one order there is. System (0) never leaves active.
        $allowed = "OLD.id <> 0 AND (
                (OLD.lifecycle = 'active' AND NEW.lifecycle = 'closing' AND NEW.deletion_purge_at IS NOT NULL)
             OR (OLD.lifecycle = 'closing' AND NEW.lifecycle = 'active')
             OR (OLD.lifecycle = 'closing' AND NEW.lifecycle = 'purging'
                 AND OLD.deletion_purge_at IS NOT NULL AND OLD.deletion_purge_at <= %s)
             OR (OLD.lifecycle = 'purging' AND NEW.lifecycle = 'deleted'))";

        if (self::isPostgres($db)) {
            // UTC, as every timestamp here is written.
            $rule = sprintf($allowed, "(CURRENT_TIMESTAMP AT TIME ZONE 'UTC')");
            $db->exec("
                CREATE OR REPLACE FUNCTION tenants_lifecycle_order() RETURNS trigger AS \$\$
                BEGIN
                    IF NEW.lifecycle = OLD.lifecycle OR ({$rule}) THEN
                        RETURN NEW;
                    END IF;
                    RAISE EXCEPTION '{$says}';
                END;
                \$\$ LANGUAGE plpgsql
            ");
            $db->exec('DROP TRIGGER IF EXISTS trg_tenants_lifecycle ON tenants');
            $db->exec('CREATE TRIGGER trg_tenants_lifecycle BEFORE UPDATE OF lifecycle ON tenants FOR EACH ROW EXECUTE FUNCTION tenants_lifecycle_order()');

            return;
        }
        $rule = sprintf($allowed, "datetime('now')");
        $db->exec('DROP TRIGGER IF EXISTS trg_tenants_lifecycle');
        $db->exec("CREATE TRIGGER trg_tenants_lifecycle BEFORE UPDATE OF lifecycle ON tenants
            WHEN NOT (NEW.lifecycle = OLD.lifecycle OR ({$rule}))
            BEGIN SELECT RAISE(ABORT, '{$says}'); END");
    }

    private static function ledgers(Database $db, string $kept): void
    {
        if (!self::isPostgres($db)) {
            foreach (self::LEDGERS as $table => $says) {
                $when = $table === 'prop_option_versions' ? "OLD.published_at IS NOT NULL AND {$kept}" : $kept;
                $db->exec("DROP TRIGGER IF EXISTS trg_{$table}_no_delete");
                $db->exec("CREATE TRIGGER trg_{$table}_no_delete BEFORE DELETE ON {$table}
                    WHEN {$when}
                    BEGIN SELECT RAISE(ABORT, '{$says}'); END");
            }

            return;
        }

        // The triggers stay; only what their functions let through changes.
        foreach (['inv_moves', 'crm_deal_moves', 'prop_price_checks', 'loy_entries'] as $table) {
            self::replace($db, "{$table}_append_only", $kept, "RAISE EXCEPTION '" . self::LEDGERS[$table] . "';");
        }
        self::replace($db, 'acc_ledger_append_only', $kept, "RAISE EXCEPTION '% is append-only: post a reversing entry instead', TG_TABLE_NAME;");
        self::replace(
            $db,
            'prop_option_versions_frozen',
            $kept,
            "RAISE EXCEPTION '" . self::LEDGERS['prop_option_versions'] . "';",
            "IF OLD.published_at IS NULL THEN
                        IF TG_OP = 'DELETE' THEN
                            RETURN OLD;
                        END IF;
                        RETURN NEW;
                    END IF;",
        );
        // Forgetting a person clears only who it was, as before (migration 408).
        self::replace(
            $db,
            'state_changes_append_only',
            $kept,
            "RAISE EXCEPTION '" . self::LEDGERS['state_changes'] . "';",
            "IF TG_OP = 'UPDATE' THEN
                        IF NEW.profile_id IS NULL
                            AND (to_jsonb(NEW) - 'profile_id') = (to_jsonb(OLD) - 'profile_id') THEN
                            RETURN NEW;
                        END IF;
                    END IF;",
        );
    }

    private static function replace(Database $db, string $function, string $kept, string $refuse, string $first = ''): void
    {
        $db->exec("
                CREATE OR REPLACE FUNCTION {$function}() RETURNS trigger AS \$\$
                BEGIN
                    {$first}
                    IF TG_OP = 'DELETE' THEN
                        IF NOT {$kept} THEN
                            RETURN OLD;
                        END IF;
                    END IF;
                    {$refuse}
                END;
                \$\$ LANGUAGE plpgsql
        ");
    }

    private static function isPostgres(Database $db): bool
    {
        return $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
