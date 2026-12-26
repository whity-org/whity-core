<?php

declare(strict_types=1);

namespace Database\Migrations;

use PDO;
use Whity\Database\Database;

/**
 * A job whose worker was gone before it finished is `stopped` (WHIT-2033): kept
 * with its key, run again only when the operator says so, unless its kind is safe to repeat.
 *
 * And what lets a job that is cut off go on without doing anything twice: when
 * a message or a notification began to be sent, and what is still to be told
 * about a final document.
 *
 * Reversible: going back, a stopped job becomes `dead`, so nothing runs because
 * of it.
 */
final class AddStoppedToJobs
{
    private const WITHOUT = "'pending', 'reserved', 'dead', 'completed'";
    private const WITH = self::WITHOUT . ", 'stopped'";

    public static function up(Database $db): void
    {
        self::allow($db, self::WITHOUT, self::WITH);
        $db->exec('ALTER TABLE messages ADD COLUMN IF NOT EXISTS send_started_at TIMESTAMP');
        $db->exec('ALTER TABLE notification_deliveries ADD COLUMN IF NOT EXISTS send_started_at TIMESTAMP');
        $db->exec('ALTER TABLE route_finalisations ADD COLUMN IF NOT EXISTS tell_owed BOOLEAN NOT NULL DEFAULT FALSE');
        $db->exec('ALTER TABLE route_finalisations ADD COLUMN IF NOT EXISTS number_owed BOOLEAN NOT NULL DEFAULT FALSE');
    }

    public static function down(Database $db): void
    {
        $db->exec('ALTER TABLE route_finalisations DROP COLUMN IF EXISTS number_owed');
        $db->exec('ALTER TABLE route_finalisations DROP COLUMN IF EXISTS tell_owed');
        $db->exec('ALTER TABLE notification_deliveries DROP COLUMN IF EXISTS send_started_at');
        $db->exec('ALTER TABLE messages DROP COLUMN IF EXISTS send_started_at');
        $db->exec("UPDATE jobs SET status = 'dead', reserved_at = NULL WHERE status = 'stopped'");
        self::allow($db, self::WITH, self::WITHOUT);
    }

    private static function allow(Database $db, string $from, string $to): void
    {
        $pdo = $db->getPdo();
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $db->exec('ALTER TABLE jobs DROP CONSTRAINT IF EXISTS jobs_status_check');
            $db->exec("ALTER TABLE jobs ADD CONSTRAINT jobs_status_check CHECK (status IN ({$to})) NOT VALID");
            $db->exec('ALTER TABLE jobs VALIDATE CONSTRAINT jobs_status_check');

            return;
        }
        // SQLite can't change a CHECK: the same table again, with the other list.
        $made = $pdo->query("SELECT name, sql FROM sqlite_master WHERE tbl_name = 'jobs' AND sql IS NOT NULL ORDER BY type DESC");
        $all = $made === false ? [] : $made->fetchAll(PDO::FETCH_KEY_PAIR);
        $table = str_replace($from, $to, (string) ($all['jobs'] ?? ''));
        unset($all['jobs']);
        if (!str_contains($table, "({$to})")) {
            return; // Already so.
        }
        $pdo->exec('ALTER TABLE jobs RENAME TO jobs_before503');
        $pdo->exec($table);
        $pdo->exec('INSERT INTO jobs SELECT * FROM jobs_before503');
        $pdo->exec('DROP TABLE IF EXISTS jobs_before503');
        foreach ($all as $index) {
            $pdo->exec((string) $index);
        }
    }
}
