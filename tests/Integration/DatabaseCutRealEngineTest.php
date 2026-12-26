<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Whity\Database\Database;
use Whity\Database\ConnectionException;

/** What happens to a statement when Postgres cuts the connection (WHIT-2088). */
final class DatabaseCutRealEngineTest extends TestCase
{
    private PDO $other;
    private Database $db;

    protected function setUp(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if ($dsn === null) {
            self::markTestSkipped('PHPUNIT_PG_DSN is not set; only Postgres cuts a connection.');
        }
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER'));
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD'));
        $open = static fn (): PDO => new PDO((string) $dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->other = $open();
        $this->other->exec('DROP TABLE IF EXISTS database_cut_test');
        $this->other->exec('CREATE TABLE database_cut_test (a INTEGER)');
        $this->db = Database::withFactory($open);
        $this->db->setPingIntervalSeconds(3600);
    }

    protected function tearDown(): void
    {
        if (isset($this->other)) {
            $this->db->disconnect();
            $this->other->exec('DROP TABLE IF EXISTS database_cut_test');
        }
    }

    /** WHIT-2122: what a web worker built at its start fails for good, so it ends once the database is there again. */
    public function testAWorkerKnowsThatItsFirstConnectionIsGone(): void
    {
        self::assertFalse($this->db->firstConnectionIsGone(), 'none opened yet');
        $builtAtTheStart = $this->db->getPdo();
        self::assertFalse($this->db->firstConnectionIsGone());
        $this->db->resetSessionState();
        self::assertFalse($this->db->firstConnectionIsGone(), 'an ordinary request');

        // Only that handle was used in this request: the reset between requests finds it.
        $this->cut();
        self::assertFails(static fn () => $builtAtTheStart->query('SELECT 1'));
        $this->db->resetSessionState();
        self::assertTrue($this->db->firstConnectionIsGone());
        self::assertSame(0, $this->rows(), 'the wrapper works again');
        self::assertFails(static fn () => $builtAtTheStart->query('SELECT 1'));
    }

    public function testAReadIsSentAgain(): void
    {
        $gone = $this->cut();
        self::assertNotSame($gone, (int) $this->db->query('SELECT pg_backend_pid()')->fetchColumn());
    }

    public function testAWriteIsNotAndTheNextStatementWorks(): void
    {
        foreach ([fn () => $this->db->query('INSERT INTO database_cut_test (a) VALUES (?)', [1]), fn () => $this->db->exec('INSERT INTO database_cut_test (a) VALUES (1)')] as $write) {
            $this->cut();
            self::assertFails($write);
            self::assertSame(0, $this->rows());
        }
        $this->db->exec('INSERT INTO database_cut_test (a) VALUES (2)');
        self::assertSame(1, $this->rows());
    }

    public function testNothingOfATransactionGoesOnAlone(): void
    {
        $this->db->getPdo()->beginTransaction();
        $this->db->exec('INSERT INTO database_cut_test (a) VALUES (1)');
        $this->cut();
        self::assertFails(fn () => $this->db->query('SELECT 1'));
        self::assertFails(fn () => $this->db->exec('INSERT INTO database_cut_test (a) VALUES (2)'), 'nor what follows');
        self::assertSame(0, $this->rows());

        // Whoever caught that may go on for longer than the health check waits.
        $this->db->setPingIntervalSeconds(0);
        self::assertFails(fn () => $this->db->exec('INSERT INTO database_cut_test (a) VALUES (3)'), 'alone, on a new connection');
        self::assertFails(fn () => $this->db->getPdo(), 'nor by the handle');
        self::assertFails(fn () => $this->db->forceConnect());
        self::assertSame(0, $this->rows());

        // The request or job is over.
        $this->db->resetSessionState();
        $this->db->exec('INSERT INTO database_cut_test (a) VALUES (4)');
        self::assertSame(1, $this->rows());
    }

    /** The caller works on the handle itself, and it finds the cut. */
    public function testNorWhenTheHandleFoundTheCut(): void
    {
        $pdo = $this->db->getPdo();
        $pdo->beginTransaction();
        $this->cut();
        self::assertFails(fn () => $pdo->exec('INSERT INTO database_cut_test (a) VALUES (1)'));
        $this->db->setPingIntervalSeconds(0);
        self::assertFails(fn () => $this->db->exec('INSERT INTO database_cut_test (a) VALUES (2)'));
        self::assertSame(0, $this->rows());

        $this->db->disconnect();
        $this->db->exec('INSERT INTO database_cut_test (a) VALUES (3)');
        self::assertSame(1, $this->rows());
    }

    /** Statements on the handle itself: none goes through once it is cut, and there is nothing to commit. */
    public function testTheHandleItselfNeverGoesOn(): void
    {
        $pdo = $this->db->getPdo();
        $ready = $pdo->prepare('INSERT INTO database_cut_test (a) VALUES (?)');
        $pdo->beginTransaction();
        $ready->execute([1]);
        $this->cut();
        self::assertFails(fn () => $ready->execute([2]), 'prepared before the cut');
        self::assertFails(fn () => $pdo->prepare('INSERT INTO database_cut_test (a) VALUES (3)')->execute(), 'prepared after it');
        self::assertFails(fn () => $pdo->exec('INSERT INTO database_cut_test (a) VALUES (4)'));
        self::assertFails(fn () => $pdo->commit(), 'nothing to commit');
        self::assertSame(0, $this->rows());
    }

    /** What locks or counts on is sent once: the caller hears of the cut. */
    public function testASelectThatDoesSomethingIsNotSentAgain(): void
    {
        $this->other->exec('CREATE SEQUENCE IF NOT EXISTS database_cut_test_seq');
        try {
            foreach (["SELECT nextval('database_cut_test_seq')", 'SELECT a FROM database_cut_test FOR UPDATE', 'SELECT pg_try_advisory_lock(20880)'] as $sql) {
                $this->cut();
                self::assertFails(fn () => $this->db->query($sql), $sql);
            }
        } finally {
            $this->other->exec('DROP SEQUENCE IF EXISTS database_cut_test_seq');
        }
    }

    public function testATransactionOutlivesTheConnectionsAge(): void
    {
        $this->db->getPdo()->beginTransaction();
        $this->db->exec('INSERT INTO database_cut_test (a) VALUES (1)');
        $this->db->setMaxLifetimeSeconds(0);
        $this->db->exec('INSERT INTO database_cut_test (a) VALUES (2)');
        $this->db->getPdo()->commit();
        self::assertSame(2, $this->rows());
    }

    /** End the connection from outside. Returns its process id. */
    private function cut(): int
    {
        $pid = (int) $this->db->query('SELECT pg_backend_pid()')->fetchColumn();
        $this->other->exec("SELECT pg_terminate_backend({$pid})");
        $until = microtime(true) + 5;
        do {
            usleep(20_000);
            $still = $this->other->query("SELECT COUNT(*) FROM pg_stat_activity WHERE pid = {$pid}");
        } while ($still !== false && (int) $still->fetchColumn() > 0 && microtime(true) < $until);

        return $pid;
    }

    private function rows(): int
    {
        $stmt = $this->other->query('SELECT COUNT(*) FROM database_cut_test');

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    private static function assertFails(\Closure $send, string $message = ''): void
    {
        try {
            $send();
        } catch (PDOException|ConnectionException $e) {
            self::assertNotSame('', $e->getMessage());

            return;
        }
        self::fail('It must throw. ' . $message);
    }
}
