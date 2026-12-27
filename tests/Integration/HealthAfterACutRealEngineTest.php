<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Api\HealthApiHandler;
use Whity\Core\Request;
use Whity\Database\Database;

/** What /api/health says when Postgres cuts the connection the pages were built with (WHIT-2138). */
final class HealthAfterACutRealEngineTest extends TestCase
{
    public function testItSaysSoAndTheWorkerKnowsThatItShouldEnd(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if ($dsn === null) {
            self::markTestSkipped('PHPUNIT_PG_DSN is not set; only Postgres cuts a connection.');
        }
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER'));
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD'));
        $open = static fn (): PDO => new PDO((string) $dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

        // Asked at once, and asked when the wrapper pings before it answers.
        foreach ([3600, 0] as $pingInterval) {
            $db = Database::withFactory($open);
            $db->setPingIntervalSeconds($pingInterval);
            $kept = $db->getPdo();
            $health = new HealthApiHandler($db, null, null, $kept);
            $ask = static fn (): int => $health->handle(new Request('GET', '/api/health'))->getStatusCode();
            self::assertSame(200, $ask());
            $db->resetSessionState();
            self::assertFalse($db->firstConnectionIsGone());

            $pid = $kept->query('SELECT pg_backend_pid()');
            self::assertNotFalse($pid);
            $open()->exec('SELECT pg_terminate_backend(' . (int) $pid->fetchColumn() . ')');
            usleep(200_000);

            self::assertSame(503, $ask());
            self::assertSame(1, (int) $db->query('SELECT 1')->fetchColumn(), 'the wrapper works again');
            self::assertSame(503, $ask(), 'and still, while the pages hold the dead one');
            $db->resetSessionState();
            self::assertTrue($db->firstConnectionIsGone(), 'the worker ends after this request');
            $db->disconnect();
        }
    }
}
