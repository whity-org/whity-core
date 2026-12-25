<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Whity\Database\Database;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;

/**
 * WHIT-2032, on a real Postgres: a web connection never runs without its
 * limits, whatever happened before, and no other connection has them.
 */
final class WebQueryLimitsRealEngineTest extends TestCase
{
    /** @var array<array-key, mixed> */
    private array $env = [];

    protected function setUp(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if ($dsn === null) {
            self::markTestSkipped('PHPUNIT_PG_DSN is not set; the limits are Postgres\'s own.');
        }
        $this->env = $_ENV;
        preg_match_all('/(host|port|dbname)=([^;]+)/', (string) $dsn, $m, PREG_SET_ORDER);
        foreach ($m as [, $key, $value]) {
            $_ENV[['host' => 'DB_HOST', 'port' => 'DB_PORT', 'dbname' => 'DB_NAME'][$key]] = $value;
        }
        $_ENV['DB_USER'] = $_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER');
        $_ENV['DB_PASSWORD'] = $_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD');
        $_ENV[QueryLimits::QUERY_SETTING] = '300ms';
        $_ENV[QueryLimits::LOCK_SETTING] = '200ms';
        QueryLimits::takeStopped();
    }

    protected function tearDown(): void
    {
        if ($this->env !== []) {
            $_ENV = $this->env;
        }
        QueryLimits::takeStopped();
    }

    public function testOnlyTheWebConnectionHasLimits(): void
    {
        self::assertSame(['300ms', '200ms'], self::limits(Database::connectForWeb()->getPdo()));
        self::assertSame(['0', '0'], self::limits(Database::connect()->getPdo()));

        unset($_ENV[QueryLimits::QUERY_SETTING], $_ENV[QueryLimits::LOCK_SETTING]);
        self::assertSame(['25s', '5s'], self::limits(Database::connectForWeb()->getPdo()));

        $_ENV[QueryLimits::QUERY_SETTING] = $_ENV[QueryLimits::LOCK_SETTING] = '0';
        self::assertSame(['0', '0'], self::limits(Database::connectForWeb()->getPdo()));
    }

    public function testALongQueryIsStoppedHoweverItIsSent(): void
    {
        $pdo = Database::connectForWeb()->getPdo();
        $ways = [
            'exec' => static fn () => $pdo->exec('SELECT pg_sleep(5)'),
            'query' => static fn () => $pdo->query('SELECT pg_sleep(5)'),
            'prepare' => static fn () => $pdo->prepare('SELECT pg_sleep(?)')->execute([5]),
        ];
        foreach ($ways as $name => $send) {
            $started = microtime(true);
            self::assertStopped($send, $name);
            self::assertLessThan(3, microtime(true) - $started, $name);
            $stopped = QueryLimits::takeStopped();
            self::assertNotNull($stopped, $name . ' tells the kernel');
            self::assertSame([false, 300], [$stopped->waitedForLock, $stopped->limitMs], $name);
        }
    }

    public function testTheLimitsAreBackAfterARollbackAResetAndAReconnect(): void
    {
        $db = Database::connectForWeb();
        $pdo = $db->getPdo();

        $pdo->beginTransaction();
        $pdo->exec('SET statement_timeout = 0');
        $pdo->exec('SET LOCAL lock_timeout = 0');
        $pdo->rollBack();
        self::assertSame(['300ms', '200ms'], self::limits($pdo), 'after a rollback');

        $pdo->exec('SET statement_timeout = 0');
        $pdo->exec('SET lock_timeout = 0');
        $db->resetSessionState();
        self::assertSame(['300ms', '200ms'], self::limits($db->getPdo()), 'after the reset between requests');

        // A statement that fails inside a transaction the handler leaves open.
        $pdo->beginTransaction();
        self::assertStopped(static fn () => $pdo->exec('SELECT pg_sleep(5)'), 'in a transaction');
        $db->resetSessionState();
        self::assertSame(['300ms', '200ms'], self::limits($db->getPdo()), 'after a failed transaction');

        $gone = (int) self::value($pdo, 'SELECT pg_backend_pid()');
        Database::connect()->getPdo()->exec("SELECT pg_terminate_backend({$gone})");
        usleep(300_000);
        // The health check finds it gone, as it does for a connection that died between requests.
        $db->setPingIntervalSeconds(0);
        $new = (int) $db->query('SELECT pg_backend_pid()')->fetchColumn();
        self::assertNotSame($gone, $new, 'it is another connection');
        self::assertSame(['300ms', '200ms'], self::limits($db->getPdo()), 'after a reconnect');
    }

    public function testLongWorkRunsWithItsOwnLimitAndGivesItBack(): void
    {
        $db = Database::connectForWeb();
        $pdo = $db->getPdo();

        self::assertSame(['1min', '30s'], QueryLimits::during($pdo, LongWork::Imports, static fn (): array => self::limits($pdo)));
        self::assertSame(['300ms', '200ms'], self::limits($pdo));
        try {
            QueryLimits::during($pdo, LongWork::Imports, static fn () => throw new \LogicException('broke'));
        } catch (\LogicException) {
        }
        self::assertSame(['300ms', '200ms'], self::limits($pdo), 'also when the work breaks');

        // The work leaves a failed transaction open: nothing can be set in it.
        try {
            QueryLimits::during($pdo, LongWork::Imports, static function () use ($pdo): void {
                $pdo->beginTransaction();
                $pdo->exec('SELECT 1 / 0');
            });
        } catch (PDOException) {
        }
        $db->resetSessionState();
        self::assertSame(['300ms', '200ms'], self::limits($db->getPdo()), 'also when a transaction is left open');

        foreach (['commit', 'rollBack'] as $end) {
            $pdo->beginTransaction();
            QueryLimits::duringTransaction($pdo, LongWork::Payments);
            self::assertSame(['1min', '30s'], self::limits($pdo));
            $pdo->$end();
            self::assertSame(['300ms', '200ms'], self::limits($pdo), $end);
            self::assertStopped(static fn () => $pdo->exec('SELECT pg_sleep(5)'), $end);
            self::assertSame(300, QueryLimits::takeStopped()?->limitMs, 'the log names the limit that was in force');
        }

        $job = Database::connect()->getPdo();
        self::assertSame(['0', '0'], QueryLimits::during($job, LongWork::Imports, static fn (): array => self::limits($job)), 'a job is never limited');
    }

    public function testWaitingForALockEndsEarlier(): void
    {
        $holder = Database::connect()->getPdo();
        $pdo = Database::connectForWeb()->getPdo();
        $holder->beginTransaction();
        $holder->exec('SELECT pg_advisory_xact_lock(20322032)');
        try {
            self::assertStopped(static fn () => $pdo->exec('SELECT pg_advisory_lock(20322032)'), 'lock', '55P03');
        } finally {
            $holder->rollBack();
        }
        self::assertTrue(QueryLimits::takeStopped()?->waitedForLock);
    }

    private static function assertStopped(callable $send, string $what, string $state = '57014'): void
    {
        try {
            $send();
        } catch (PDOException $e) {
            self::assertSame($state, $e->errorInfo[0] ?? null, $what);

            return;
        }
        self::fail($what . ' was not stopped.');
    }

    /** @return array{string, string} */
    private static function limits(PDO $pdo): array
    {
        return [self::value($pdo, 'SHOW statement_timeout'), self::value($pdo, 'SHOW lock_timeout')];
    }

    private static function value(PDO $pdo, string $sql): string
    {
        $answer = $pdo->query($sql);
        self::assertNotFalse($answer);

        return (string) $answer->fetchColumn();
    }
}
