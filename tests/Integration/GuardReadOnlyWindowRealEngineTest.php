<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Settings\GuardReadOnlyWindow;

/**
 * WHIT-2114: a plugin's settings guard runs read-only, and on PostgreSQL a slow
 * query is cut off; either way the connection works normally afterwards. Runs
 * on PostgreSQL when PHPUNIT_PG_DSN is set (the real-engine suite), else SQLite.
 */
final class GuardReadOnlyWindowRealEngineTest extends TestCase
{
    public function testAGuardCannotWriteAndTheConnectionWorksAfterwards(): void
    {
        $pdo = SchemaFromMigrations::make();
        $window = new GuardReadOnlyWindow($pdo);

        $refused = false;
        $window->run(static function () use ($pdo, &$refused): void {
            try {
                $pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('guard-wrote', 'x')");
            } catch (\PDOException) {
                $refused = true;
            }
        });

        self::assertTrue($refused, 'the write was refused');
        self::assertFalse($pdo->inTransaction());
        $pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('after-guard', 'y')");
        $rows = $pdo->query("SELECT setting_key FROM app_settings WHERE setting_key IN ('guard-wrote', 'after-guard')");
        self::assertNotFalse($rows);
        self::assertSame(['after-guard'], $rows->fetchAll(\PDO::FETCH_COLUMN));
    }

    public function testOnPostgresASlowQueryIsCutOffAndTheConnectionWorksAfterwards(): void
    {
        $pdo = SchemaFromMigrations::make();
        if ($pdo->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('PostgreSQL only: SQLite has no statement timeout.');
        }
        $window = new GuardReadOnlyWindow($pdo, 200);

        $started = microtime(true);
        $cut = false;
        try {
            $window->run(static fn (): mixed => $pdo->query('SELECT pg_sleep(3)'));
        } catch (\PDOException $e) {
            $cut = str_contains($e->getMessage(), 'statement timeout') || $e->getCode() === '57014';
        }

        self::assertTrue($cut, 'the slow query was cut off');
        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertFalse($pdo->inTransaction());
        $slow = $pdo->query('SELECT pg_sleep(0.3)');
        self::assertNotFalse($slow, 'the timeout ended with the window');
        $pdo->exec("INSERT INTO app_settings (setting_key, value) VALUES ('after-timeout', 'z')");
        $count = $pdo->query("SELECT COUNT(*) FROM app_settings WHERE setting_key = 'after-timeout'");
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
    }
}
