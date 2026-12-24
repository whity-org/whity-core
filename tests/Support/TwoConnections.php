<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOException;

/**
 * Two people at the same instant, on PostgreSQL: each on a connection of their
 * own, where the second waits for the first.
 *
 * @phpstan-require-extends \PHPUnit\Framework\TestCase
 */
trait TwoConnections
{
    /** @param \Closure(): mixed $act */
    private function waits(PDO $pdo, \Closure $act): void
    {
        $pdo->exec("SET statement_timeout = '300ms'");
        try {
            $act();
            self::fail('It went ahead while the other person held the route.');
        } catch (PDOException) {
            // It waited, which is the proof. Its own transaction is undone.
            self::assertFalse($pdo->inTransaction());
        } finally {
            $pdo->exec('SET statement_timeout = 0');
        }
    }

    /** A second connection to the database the first one is on, whichever the harness made. */
    private function secondConnection(PDO $first): PDO
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: '');
        $read = static function (string $sql) use ($first): string {
            $stmt = $first->query($sql);
            self::assertNotFalse($stmt);

            return (string) $stmt->fetchColumn();
        };
        $database = $read('SELECT current_database()');
        $schema = $read('SELECT current_schema()');
        $pdo = new PDO(
            preg_match('/\bdbname=/i', $dsn) === 1
                ? (string) preg_replace('/\bdbname=[^;]*/i', 'dbname=' . $database, $dsn)
                : rtrim($dsn, ';') . ';dbname=' . $database,
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
        );
        $pdo->exec('SET search_path TO "' . $schema . '", public');

        return $pdo;
    }
}
