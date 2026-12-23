<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * Four kinds of splash screen from the operator (WHIT-1804, design section 52 §3).
 *
 * - `splashes.kind` was `news` or `service`. It is now `required`, `new`, `tips`
 *   or `offers`, and null while the operator has not chosen, and always for a
 *   workspace's own. What was `service` becomes `required`; the operator's
 *   `news`, which was marketing, becomes `offers`.
 * - `splashes.notice_for`: what a required notice is about, and
 *   `splashes.reason`: why everybody must see it, in the operator's words.
 * - The free plan doesn't let a workspace choose the kinds it shows. The plan is
 *   found as in migration 334, and one an operator has already decided stays.
 *
 * PostgreSQL swaps the check; SQLite, which can't change one, makes the table
 * again with every row, as in migration 448.
 *
 * Idempotent and reversible.
 */
final class AddSplashKinds
{
    private const OLD_CHECK = "CHECK (kind IN ('news', 'service'))";
    private const NEW_CHECK = "CHECK (kind IN ('required', 'new', 'tips', 'offers'))";
    private const NOTICE_FOR = "VARCHAR(12) CHECK (notice_for IN ('security', 'maintenance', 'terms', 'payment'))";
    private const REASON = "VARCHAR(240) NOT NULL DEFAULT ''";

    /** `news` from the operator was marketing; a workspace's own has no kind. */
    private const NEW_KIND = "CASE WHEN tenant_id <> 0 THEN NULL WHEN kind = 'service' THEN 'required' WHEN kind = 'news' THEN 'offers' ELSE kind END";
    private const OLD_KIND = "CASE WHEN kind = 'required' THEN 'service' ELSE 'news' END";

    public static function up(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE splashes DROP CONSTRAINT IF EXISTS splashes_kind_check');
            $db->exec('ALTER TABLE splashes ALTER COLUMN kind DROP DEFAULT');
            $db->exec('ALTER TABLE splashes ALTER COLUMN kind DROP NOT NULL');
            // migration-lint: allow unbatched-backfill (a handful of rows: the table is new and has no screen yet)
            $db->exec('UPDATE splashes SET kind = ' . self::NEW_KIND);
            // migration-lint: allow constraint-not-valid (a handful of rows, the table is days old: the check is instant)
            $db->exec('ALTER TABLE splashes ADD CONSTRAINT splashes_kind_check ' . self::NEW_CHECK);
            $db->exec('ALTER TABLE splashes ADD COLUMN IF NOT EXISTS notice_for ' . self::NOTICE_FOR);
            $db->exec('ALTER TABLE splashes ADD COLUMN IF NOT EXISTS reason ' . self::REASON);
        } else {
            self::rebuildOnSqlite($db);
        }

        // The one switch of before had no screen yet.
        // migration-lint: allow unbatched-backfill (one key nobody could set from a screen: no rows, or a few)
        $db->exec("DELETE FROM tenant_settings WHERE setting_key = 'splash.hide_news'");
        self::freePlanShowsEveryKind($db->getPdo());
    }

    public static function down(Database $db): void
    {
        if (self::isPostgres($db)) {
            $db->exec('ALTER TABLE splashes DROP COLUMN IF EXISTS reason');
            $db->exec('ALTER TABLE splashes DROP COLUMN IF EXISTS notice_for');
            $db->exec('ALTER TABLE splashes DROP CONSTRAINT IF EXISTS splashes_kind_check');
            $db->exec('UPDATE splashes SET kind = ' . self::OLD_KIND);
            $db->exec("ALTER TABLE splashes ALTER COLUMN kind SET DEFAULT 'news'");
            // migration-lint: allow set-not-null (every row was just given a kind, and there are few)
            $db->exec('ALTER TABLE splashes ALTER COLUMN kind SET NOT NULL');
            // migration-lint: allow constraint-not-valid (as in up)
            $db->exec('ALTER TABLE splashes ADD CONSTRAINT splashes_kind_check ' . self::OLD_CHECK);
        } else {
            foreach (['reason', 'notice_for'] as $column) {
                $db->exec("ALTER TABLE splashes DROP COLUMN {$column}");
            }
            self::rebuildOnSqlite($db, back: true);
        }
        $db->exec("DELETE FROM tenant_settings WHERE setting_key IN ('splash.show_new', 'splash.show_tips', 'splash.show_offers')");
        // The free plan keeps its answer: by then an operator may count on it.
    }

    /**
     * The table is made again from its own definition, and every row is copied.
     * Foreign keys are off and renaming is the old kind while it happens, so
     * `splash_roles` and `splash_answers` keep pointing at `splashes`.
     */
    private static function rebuildOnSqlite(Database $db, bool $back = false): void
    {
        $stmt = $db->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'splashes'");
        $sql = (string) $stmt->fetchColumn();
        $stmt->closeCursor();
        [$from, $to] = $back ? [self::NEW_CHECK, self::OLD_CHECK] : [self::OLD_CHECK, self::NEW_CHECK];
        if (str_contains($sql, $to)) {
            return;
        }
        $ddl = str_replace($from, $to, $sql, $checks);
        $ddl = $back
            ? (string) preg_replace('/\bkind TEXT(?=\s*,)/', "kind TEXT NOT NULL DEFAULT 'news'", $ddl, -1, $columns)
            : (string) preg_replace("/\\bkind\\s+\\S+\\s+NOT NULL DEFAULT 'news'/", 'kind TEXT', $ddl, -1, $columns);
        if ($checks !== 1 || $columns !== 1) {
            throw new \RuntimeException('splashes has a kind this migration does not know; nothing was changed');
        }
        $names = 'id, tenant_id, status, audience, reach, place, texts, link, picture, starts_on, ends_on, published_at, ended_at, created_by_profile_id, created_at, updated_at';
        $pdo = $db->getPdo();
        $fk = $db->query('PRAGMA foreign_keys');
        $foreignKeys = (int) $fk->fetchColumn();
        $fk->closeCursor();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('PRAGMA legacy_alter_table = ON');
        try {
            $pdo->exec('DROP TABLE IF EXISTS splashes_old_486');
            $pdo->exec('ALTER TABLE splashes RENAME TO splashes_old_486');
            $pdo->exec($ddl);
            $pdo->exec("INSERT INTO splashes ({$names}, kind) SELECT {$names}, " . ($back ? self::OLD_KIND : self::NEW_KIND) . ' FROM splashes_old_486');
            $pdo->exec('DROP TABLE splashes_old_486');
        } finally {
            $pdo->exec('PRAGMA legacy_alter_table = OFF');
            $pdo->exec('PRAGMA foreign_keys = ' . ($foreignKeys === 1 ? 'ON' : 'OFF'));
        }
        if (!$back) {
            // migration-lint: allow not-idempotent (SQLite only, on the table just made again, which has neither)
            $db->exec('ALTER TABLE splashes ADD COLUMN notice_for ' . self::NOTICE_FOR);
            // migration-lint: allow not-idempotent (as above)
            $db->exec('ALTER TABLE splashes ADD COLUMN reason ' . self::REASON);
        }
        // migration-lint: allow index-not-concurrent (SQLite only, on the table just made again: nothing else writes to it meanwhile)
        $db->exec('CREATE INDEX IF NOT EXISTS splashes_tenant_idx ON splashes (tenant_id, status)');
    }

    private static function freePlanShowsEveryKind(PDO $pdo): void
    {
        $setting = $pdo->prepare('SELECT value FROM app_settings WHERE setting_key = :key');
        $setting->execute([':key' => 'billing.default_plan']);
        $defaultKey = trim((string) ($setting->fetchColumn() ?: ''));
        $setting->closeCursor();
        $find = $pdo->prepare('SELECT id FROM plans WHERE plan_key = :plan_key');
        foreach (array_filter([$defaultKey, 'free']) as $planKey) {
            $find->execute([':plan_key' => $planKey]);
            $planId = $find->fetchColumn();
            $find->closeCursor();
            if ($planId !== false) {
                $pdo->prepare(
                    "INSERT INTO plan_entitlements (plan_id, entitlement_key, value) VALUES (:plan_id, 'splash.hide_news', 'false')
                     ON CONFLICT (plan_id, entitlement_key) DO NOTHING"
                )->execute([':plan_id' => (int) $planId]);

                return;
            }
        }
    }

    private static function isPostgres(Database $db): bool
    {
        return (string) $db->getPdo()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }
}
