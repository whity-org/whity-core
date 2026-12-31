<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Whity\Database\Database;
use Whity\Core\Http\Outcome;
use Whity\Database\LongWork;
use Whity\Database\QueryLimits;
use Whity\Sdk\Http\Request;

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

    /** WHIT-2049: what stays, however it was sent, is told apart from what is undone. */
    public function testItKnowsWhatStays(): void
    {
        $pdo = Database::connectForWeb()->getPdo();
        $pdo->exec('CREATE TEMP TABLE kept (word TEXT)');
        $post = new Request('POST', '/api/v1/things');
        $cases = [
            'exec' => [true, static fn () => $pdo->exec("INSERT INTO kept VALUES ('a')")],
            'query' => [true, static fn () => $pdo->query("UPDATE kept SET word = 'b' RETURNING word")],
            'prepared' => [true, static fn () => $pdo->prepare('DELETE FROM kept WHERE word = ?')->execute(['b'])],
            'with' => [true, static fn () => $pdo->exec("WITH n AS (INSERT INTO kept VALUES ('c') RETURNING word) SELECT word FROM n")],
            'commit' => [true, static function () use ($pdo): void {
                $pdo->beginTransaction();
                $pdo->exec("INSERT INTO kept VALUES ('d')");
                $pdo->commit();
            }],
            'rollback' => [false, static function () use ($pdo): void {
                $pdo->beginTransaction();
                $pdo->exec("INSERT INTO kept VALUES ('e')");
                $pdo->rollBack();
            }],
            'read' => [false, static fn () => $pdo->query('SELECT word FROM kept')],
            'read with' => [false, static fn () => $pdo->query('WITH n AS (SELECT word FROM kept) SELECT word FROM n')],
            'stopped' => [false, static fn () => self::assertStopped(static fn () => $pdo->exec("INSERT INTO kept SELECT 'f' FROM pg_sleep(5)"), 'insert')],
        ];
        foreach ($cases as $name => [$stays, $do]) {
            Outcome::start();
            $do();
            self::assertSame($stays, Outcome::mayBeDone($post), $name);
            self::assertFalse(Outcome::mayBeDone(new Request('GET', '/api/v1/things')), $name);
        }
        Outcome::start();
    }

    /** WHIT-2049: PHP's own stop, in a process of its own. */
    public function testAStopAfterTheSaveSaysToCheckAndNothingHalfSavedRemains(): void
    {
        $table = 'stopped_' . bin2hex(random_bytes(4));
        $pdo = Database::connect()->getPdo();
        $pdo->exec("CREATE TABLE {$table} (word TEXT)");
        try {
            foreach (['saved', 'halfway'] as $when) {
                $env = getenv();
                foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $name) {
                    $env[$name] = (string) ($_ENV[$name] ?? '');
                }
                $process = proc_open(
                    [PHP_BINARY, '-d', 'memory_limit=48M', '-d', 'display_errors=0', '-d', 'log_errors=0', dirname(__DIR__) . '/Support/StoppedRequest.php', $table, $when],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    $env
                );
                self::assertIsResource($process);
                $said = (string) stream_get_contents($pipes[1]);
                $errors = (string) stream_get_contents($pipes[2]);
                proc_close($process);

                $body = json_decode($said, true);
                self::assertIsArray($body, $when . ': ' . $said . $errors);
                self::assertSame('This was stopped. Check whether it was saved before you try again.', $body['error']);
                self::assertSame(['reason' => 'too_much', 'outcome' => 'unknown'], $body['details']);
                $words = $pdo->query("SELECT word FROM {$table}");
                self::assertNotFalse($words);
                self::assertSame(['whole'], $words->fetchAll(PDO::FETCH_COLUMN), $when);
                $pdo->exec("DELETE FROM {$table}");
            }
        } finally {
            $pdo->exec("DROP TABLE {$table}");
        }
    }

    /** #3446: PostgreSQL rolls such a transaction back and says nothing. */
    public function testATransactionPostgresGaveUpIsNotReportedAsSaved(): void
    {
        $pdo = Database::connectForWeb()->getPdo();
        $pdo->exec('CREATE TEMPORARY TABLE kept (word TEXT)');
        $fail = static function () use ($pdo): void {
            try {
                $pdo->exec('SELECT * FROM not_there');
                self::fail('the table is there');
            } catch (PDOException) {
            }
        };

        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO kept VALUES ('lost')");
        $fail();
        self::assertStopped(static fn () => $pdo->commit(), 'the commit', '25P02');
        self::assertFalse($pdo->inTransaction());

        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO kept VALUES ('saved')");
        $pdo->exec('SAVEPOINT here');
        $fail();
        $pdo->exec('ROLLBACK TO SAVEPOINT here');
        self::assertTrue($pdo->commit());
        self::assertSame('saved', self::value($pdo, 'SELECT word FROM kept'));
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
