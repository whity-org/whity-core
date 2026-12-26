<?php

declare(strict_types=1);

namespace Tests\Database;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Whity\Database\Database;

/** A web worker asks after each request whether it should end (WHIT-2122). */
final class FirstConnectionIsGoneTest extends TestCase
{
    /** While the database is away, one short try and then a pause: the next requests don't wait for it. */
    public function testItLooksForTheDatabaseOnlyNowAndThen(): void
    {
        $server = new \ArrayObject(['away' => false]);
        $tries = [];
        $db = Database::withFactory(static function (?int $timeout = null) use ($server, &$tries): PDO {
            $tries[] = $timeout;

            return $server['away'] ? throw new PDOException('SQLSTATE[08006] could not connect') : new PDO('sqlite::memory:');
        }, 1800, 3600);
        $db->getPdo();
        self::assertFalse($db->firstConnectionIsGone());

        $server['away'] = true;
        $db->disconnect();
        for ($request = 0; $request < 20; $request++) {
            self::assertFalse($db->firstConnectionIsGone(), 'a new worker would not find it either');
        }
        self::assertSame([null, 2], $tries);

        $server['away'] = false;
        (new \ReflectionProperty(Database::class, 'quietUntil'))->setValue($db, 0.0);
        self::assertTrue($db->firstConnectionIsGone());
        self::assertTrue($db->firstConnectionIsGone(), 'and it stays so');
        self::assertSame([null, 2, 2], $tries);
    }
}
