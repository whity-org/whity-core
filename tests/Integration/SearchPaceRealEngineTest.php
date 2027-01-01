<?php

declare(strict_types=1);

namespace Tests\Integration;

use Closure;
use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Api\SearchApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Request;
use Whity\Core\Search\SearchContext;
use Whity\Core\Search\SearchHit;
use Whity\Core\Search\SearchPace;
use Whity\Core\Search\SearchService;
use Whity\Core\Search\SearchSource;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\QueryLimits;
use Whity\Database\WebPdo;

/** WHIT-2300: one slow search doesn't hold up the server, and nobody's answer is worked out after they typed on. */
final class SearchPaceRealEngineTest extends TestCase
{
    /** @var list<string> */
    private array $asked = [];

    protected function setUp(): void
    {
        TenantContext::setTenantId(3);
        QueryLimits::takeStopped();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        QueryLimits::takeStopped();
    }

    public function testASlowQueryIsStoppedAndTheRestIsStillFound(): void
    {
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        if ($dsn === null) {
            self::markTestSkipped('PHPUNIT_PG_DSN is not set; stopping a query is PostgreSQL\'s own.');
        }
        $read = static fn (string $name): string => (string) ($_ENV[$name] ?? getenv($name));
        $pdo = new WebPdo((string) $dsn, $read('PHPUNIT_PG_USER'), $read('PHPUNIT_PG_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION], new QueryLimits(25_000, 5_000));
        $started = microtime(true);
        $log = ini_set('error_log', '/dev/null');
        try {
            $body = $this->ask($pdo, ['slow' => static fn () => $pdo->query('SELECT pg_sleep(20)'), 'quick' => null]);
        } finally {
            ini_set('error_log', (string) $log);
        }

        self::assertLessThan(3, microtime(true) - $started);
        self::assertSame(['quick'], $body['found']);
        self::assertTrue($body['incomplete']);
        $timeout = $pdo->query('SHOW statement_timeout');
        self::assertNotFalse($timeout);
        self::assertSame('25s', $timeout->fetchColumn(), 'only the search has the lower limit');
    }

    public function testANewerSearchFromTheSameFieldEndsTheOlderOne(): void
    {
        $store = new ArraySharedStore();
        $slow = static function (): void {
            usleep(120_000);
        };
        $newer = static function (string $field) use ($slow, $store): Closure {
            return static function () use ($slow, $store, $field): void {
                $slow();
                $store->increment("search:3:7:{$field}", 600);
            };
        };
        $pdo = new PDO('sqlite::memory:');

        self::assertSame([[], true, ['first']], $this->after($pdo, $store, ['first' => $newer('field-one-1'), 'second' => null]));
        // Another window, and somebody who types nothing more, are left alone.
        self::assertSame([['second'], false, ['first', 'second']], $this->after($pdo, $store, ['first' => $newer('field-two-2'), 'second' => null]));
        self::assertSame([['second'], false, ['first', 'second']], $this->after($pdo, $store, ['first' => $slow, 'second' => null]));
        // A name that isn't one, such as another person's key, counts for nothing.
        self::assertSame([['second'], false, ['first', 'second']], $this->after($pdo, $store, ['first' => $newer('field-one-1'), 'second' => null], '4:8:field-one-1'));
    }

    /** One that broke is said too, or its silence would read as "there is none". */
    public function testASourceThatBreaksDoesNotLookLikeNothingFound(): void
    {
        $breaks = static function (): void {
            throw new \RuntimeException('no such column');
        };

        self::assertSame(['found' => ['second'], 'incomplete' => true], $this->ask(new PDO('sqlite::memory:'), ['first' => $breaks, 'second' => null]));
        self::assertSame(['found' => [], 'incomplete' => true], $this->ask(new PDO('sqlite::memory:'), ['first' => $breaks]));
    }

    public function testNoStepBeginsAfterTheTime(): void
    {
        $pace = new SearchPace(new PDO('sqlite::memory:'), totalMs: 50);
        self::assertTrue($pace->goesOn());
        usleep(60_000);
        self::assertFalse($pace->goesOn());
        self::assertTrue($pace->isCutShort());
    }

    /**
     * @param array<string, (Closure(): mixed)|null> $sources
     * @return array{list<string>, bool, list<string>} what was found, whether something is missing, and what was asked
     */
    private function after(PDO $pdo, ArraySharedStore $store, array $sources, string $field = 'field-one-1'): array
    {
        $this->asked = [];
        $body = $this->ask($pdo, $sources, $store, $field);

        return [$body['found'], $body['incomplete'], array_values(array_unique($this->asked))];
    }

    /**
     * @param array<string, (Closure(): mixed)|null> $sources by type: what happens before it answers; without that it finds one record
     * @return array{found: list<string>, incomplete: bool}
     */
    private function ask(PDO $pdo, array $sources, ?ArraySharedStore $store = null, ?string $field = null): array
    {
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $all = [];
        foreach ($sources as $type => $before) {
            $all[] = $this->source($type, $before);
        }
        $request = new Request('GET', '/api/search?q=orbit', $field === null ? [] : [SearchApiHandler::FIELD => $field], '');
        $request->user = (object) ['profile_id' => 7, 'active_tenant_id' => 3];
        $response = (new SearchApiHandler(new SearchService(static fn (): array => $all), $roles, $pdo, $store))->search($request);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);

        return ['found' => array_column($body['data'], 'type'), 'incomplete' => $body['incomplete'] ?? false];
    }

    /** @param (Closure(): mixed)|null $before */
    private function source(string $type, ?Closure $before): SearchSource
    {
        $asked = function () use ($type): void {
            $this->asked[] = $type;
        };

        return new class ($type, $before, $asked) implements SearchSource {
            /** @param (Closure(): mixed)|null $before */
            public function __construct(private readonly string $type, private ?Closure $before, private readonly Closure $asked)
            {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function label(): array
            {
                return ['en' => $this->type, 'ar' => $this->type];
            }

            public function permission(): string
            {
                return 'x:read';
            }

            public function search(SearchContext $context, string $pattern, int $limit): array
            {
                ($this->asked)();
                if ($this->before === null) {
                    return [new SearchHit($this->type, '1', 'Orbit', '', '/x/1')];
                }
                $before = $this->before;
                $this->before = static fn (): null => null;
                $before();

                return [];
            }
        };
    }
}
