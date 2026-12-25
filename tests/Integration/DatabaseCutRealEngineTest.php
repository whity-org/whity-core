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
        } catch (PDOException|ConnectionException) {
            return;
        }
        self::fail('It must throw. ' . $message);
    }
}
