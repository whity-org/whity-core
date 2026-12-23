<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MockRequestFactory;
use Whity\Api\AdminApiHandler;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * {@see AdminApiHandler::stats()} caches its figures per worker and per tenant
 * for about a minute (WHIT-426), so the COUNT queries run at most once a minute
 * per FrankenPHP worker. The clock is injected so the TTL can be crossed without
 * sleeping.
 */
final class AdminApiHandlerStatsCacheTest extends TestCase
{
    /** Queries the handler sent to the database. */
    public static int $queries = 0;

    private PDO $pdo;

    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        AdminApiHandler::resetStatsCache();
        self::$queries = 0;
        $this->pdo = self::makeCountingSqlite();
    }

    protected function tearDown(): void
    {
        AdminApiHandler::resetStatsCache();
        TenantContext::reset();
    }

    public function testASecondCallWithinTheTtlDoesNotQueryAgain(): void
    {
        MockRequestFactory::setTestTenant(0);

        $first = $this->respond();
        $this->assertSame(200, $first->getStatusCode(), $first->getBody());
        $queriesAfterFirst = self::$queries;
        $this->assertGreaterThan(0, $queriesAfterFirst, 'The first call gathers the figures.');

        $this->now += 59;
        $second = $this->respond();

        $this->assertSame(200, $second->getStatusCode());
        $this->assertSame($queriesAfterFirst, self::$queries, 'A call within the TTL runs no query.');
        $this->assertSame(
            json_decode($first->getBody(), true)['stats']['totals'],
            json_decode($second->getBody(), true)['stats']['totals'],
        );
        $this->assertArrayHasKey('system', json_decode($second->getBody(), true)['stats']);
    }

    public function testACallAfterTheTtlQueriesAgain(): void
    {
        MockRequestFactory::setTestTenant(0);

        $this->respond();
        $queriesAfterFirst = self::$queries;

        $this->pdo->exec("INSERT INTO tenants (id, name, created_at) VALUES (9, 'later', datetime('now'))");
        $this->now += 60;
        $response = $this->respond();

        $this->assertGreaterThan($queriesAfterFirst, self::$queries, 'A call after the TTL queries again.');
        $this->assertSame(2, json_decode($response->getBody(), true)['stats']['totals']['tenants']);
    }

    public function testEachTenantHasItsOwnEntry(): void
    {
        // Another tenant's entry, planted directly: the system tenant must never be served it.
        $cache = new \ReflectionProperty(AdminApiHandler::class, 'statsCache');
        $cache->setValue(null, [1 => [
            'expires_at' => $this->now + 60,
            'timestamp' => '2000-01-01 00:00:00',
            'stats' => ['totals' => ['tenants' => 999]],
        ]]);

        MockRequestFactory::setTestTenant(0);
        $response = $this->respond();

        $this->assertGreaterThan(0, self::$queries, 'The system tenant gathers its own figures.');
        $this->assertSame(1, json_decode($response->getBody(), true)['stats']['totals']['tenants']);
        /** @var array<int, array{stats: array{totals: array{tenants: int}}}> $entries */
        $entries = $cache->getValue();
        $this->assertSame(1, $entries[0]['stats']['totals']['tenants'], 'The system tenant has its own entry.');
        $this->assertSame(999, $entries[1]['stats']['totals']['tenants'], 'The other entry is left as it was.');

        // A workspace is still refused while the system tenant's figures are cached,
        // and nothing of them comes back.
        $queries = self::$queries;
        MockRequestFactory::setTestTenant(1);
        $refused = $this->respond();

        $this->assertSame(403, $refused->getStatusCode());
        $this->assertArrayNotHasKey('stats', json_decode($refused->getBody(), true));
        $this->assertSame($queries, self::$queries);
    }

    private function respond(): Response
    {
        $pdo = $this->pdo;
        $handler = new AdminApiHandler(
            Database::withFactory(static fn (): PDO => $pdo),
            sys_get_temp_dir(),
            fn (): int => $this->now,
        );

        return $handler->stats(new Request('GET', '/api/admin/stats', []));
    }

    private static function makeCountingSqlite(): PDO
    {
        $pdo = new class ('sqlite::memory:') extends PDO {
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                AdminApiHandlerStatsCacheTest::$queries++;
                if (str_contains($query, 'pg_size_pretty')) {
                    $query = "SELECT '1 MB'";
                } elseif (str_contains($query, 'server_version')) {
                    $query = "SELECT '16.0'";
                } else {
                    $query = (string) preg_replace("/NOW\(\)\s*-\s*INTERVAL\s*'7 days'/i", "datetime('now', '-7 days')", $query);
                }

                return $fetchMode === null
                    ? parent::query($query)
                    : parent::query($query, $fetchMode, ...$fetchModeArgs);
            }
        };

        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY, name TEXT, created_at TEXT, lifecycle TEXT NOT NULL DEFAULT 'active')");
        $pdo->exec("INSERT INTO tenants (id, name, created_at) VALUES (0, 'system', datetime('now'))");
        $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT NOT NULL, tenant_id INTEGER)');
        $pdo->exec("INSERT INTO roles (id, name) VALUES (1, 'admin')");
        $pdo->exec('CREATE TABLE permissions (id INTEGER PRIMARY KEY, name TEXT NOT NULL)');
        $pdo->exec('
            CREATE TABLE memberships (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                profile_id INTEGER NOT NULL,
                tenant_id INTEGER NOT NULL,
                role_id INTEGER NOT NULL,
                is_primary INTEGER NOT NULL DEFAULT 1,
                status TEXT NOT NULL DEFAULT \'active\',
                created_at TEXT
            )
        ');
        $pdo->exec('CREATE TABLE core_schema_migrations (id INTEGER PRIMARY KEY, name TEXT)');

        return $pdo;
    }
}
