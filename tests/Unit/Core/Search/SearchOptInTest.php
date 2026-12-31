<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Search;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Api\SearchApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\DataType\DataTypeRegistry;
use Whity\Core\DataType\InvalidDataTypeException;
use Whity\Core\Request;
use Whity\Core\Search\DataTypeSearchSource;
use Whity\Core\Search\SearchContext;
use Whity\Core\Search\SearchHit;
use Whity\Core\Search\SearchService;
use Whity\Core\Search\SearchSource;
use Whity\Core\Tenant\TableOwnershipRegistry;
use Whity\Core\Tenant\TenantContext;

/**
 * Plugin records in `GET /api/search` (WHIT-783): the data-type `search`
 * opt-in, and the handler's refusals.
 */
final class SearchOptInTest extends TestCase
{
    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testATypeThatOptsInIsSearchedOnItsOwnTableAndPermission(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE acme_records (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, code TEXT, state TEXT)');
        $pdo->exec("INSERT INTO acme_records VALUES (1, 1, 'Example Bakery flour', 'F-1', 'active'),
                                                    (2, 1, 'Example Bakery sugar', 'S-1', 'trashed'),
                                                    (3, 2, 'Example Bakery salt', 'X-1', 'active')");

        $registry = $this->registry([
            'table' => 'acme_records',
            'label' => ['en' => 'Supplies', 'ar' => 'المواد'],
            'lifecycle' => ['column' => 'state', 'states' => ['active', 'trashed'], 'default_state' => 'active', 'trashable' => true],
            'permissions' => ['read' => 'acme:read', 'trash' => 'acme:manage', 'restore' => 'acme:manage'],
            'search' => ['title' => 'name', 'subtitle' => 'code', 'url' => '/acme/records/{id}'],
        ]);
        $sources = DataTypeSearchSource::fromRegistry($pdo, $registry);
        self::assertCount(1, $sources);

        $service = new SearchService(static fn (): array => $sources);
        $granted = new SearchContext(1, 9, static fn (string $p): bool => $p === 'acme:read');
        $denied  = new SearchContext(1, 9, static fn (string $p): bool => false);

        $groups = $service->search($granted, 'example bakery');
        self::assertSame('acme:record', $groups[0]['type']);
        // Not the trashed one, and not the other tenant's.
        self::assertCount(1, $groups[0]['results']);
        self::assertSame(['type' => 'acme:record', 'id' => '1', 'title' => 'Example Bakery flour', 'subtitle' => 'F-1', 'url' => '/acme/records/1'], array_slice($groups[0]['results'][0], 0, 5));
        self::assertSame('1', $service->search($granted, 'flour exmaple')[0]['results'][0]['id'], 'a plugin gets the better search without a change');
        self::assertSame([], $service->search($denied, 'example bakery'));
    }

    /** A source written for the first interface knows only patterns. It must keep working. */
    public function testAnOlderSourceIsAskedWordByWord(): void
    {
        $source = new class implements SearchSource {
            public function type(): string
            {
                return 'old';
            }

            public function label(): array
            {
                return ['en' => 'Old', 'ar' => 'قديم'];
            }

            public function permission(): string
            {
                return 'old:read';
            }

            public function search(SearchContext $context, string $pattern, int $limit): array
            {
                $hits = [new SearchHit('old', '1', 'Delivery van'), new SearchHit('old', '2', 'Oven service'), new SearchHit('old', '3', 'Oven, second hand')];

                return array_values(array_filter($hits, static fn (SearchHit $hit): bool => str_contains(mb_strtolower($hit->title), trim($pattern, '%'))));
            }
        };
        $service = new SearchService(static fn (): array => [$source]);
        $context = new SearchContext(1, 9, static fn (string $p): bool => true);

        self::assertSame(['2'], array_column($service->search($context, 'service oven')[0]['results'], 'id'));
        self::assertSame(['1'], array_column($service->search($context, 'توصيل')[0]['results'], 'id'));
        self::assertSame([], $service->search($context, 'helicopter'));
    }

    public function testATypeWhoseSearchFailsLeavesTheOthersFound(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE acme_records (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT)');
        $pdo->exec("INSERT INTO acme_records VALUES (1, 1, 'Example Bakery flour')");
        $type = ['table' => 'acme_records', 'permissions' => ['read' => 'acme:read'], 'search' => ['title' => 'name']];
        $sources = [
            ...DataTypeSearchSource::fromRegistry($pdo, $this->registry(['search' => ['title' => 'no_such_column']] + $type)),
            ...DataTypeSearchSource::fromRegistry($pdo, $this->registry($type)),
        ];
        $log = ini_set('error_log', '/dev/null');
        $groups = (new SearchService(static fn (): array => $sources))->search(new SearchContext(1, 9, static fn (string $p): bool => true), 'example');
        ini_set('error_log', (string) $log);

        self::assertCount(1, $groups);
        self::assertSame('Example Bakery flour', $groups[0]['results'][0]['title']);
    }

    public function testATypeOfAPluginThatIsOffInTheWorkspaceIsNotSearched(): void
    {
        $registry = $this->registry(['table' => 'acme_records', 'permissions' => ['read' => 'acme:read'], 'search' => ['title' => 'name']]);
        $pdo = new PDO('sqlite::memory:');

        self::assertSame([], DataTypeSearchSource::fromRegistry($pdo, $registry, static fn (string $plugin): bool => $plugin !== 'Acme'));
        self::assertCount(1, DataTypeSearchSource::fromRegistry($pdo, $registry, static fn (string $plugin): bool => $plugin === 'Acme'));
    }

    public function testATypeWithoutTheOptInIsNotSearched(): void
    {
        $registry = $this->registry(['table' => 'acme_records', 'permissions' => ['read' => 'acme:read']]);

        self::assertSame([], DataTypeSearchSource::fromRegistry(new PDO('sqlite::memory:'), $registry));
        self::assertNull($registry->get('acme:record')?->search());
    }

    public function testSearchWithoutAReadPermissionIsRefused(): void
    {
        $this->expectException(InvalidDataTypeException::class);
        $this->registry(['table' => 'acme_records', 'search' => ['title' => 'name']]);
    }

    public function testBadSearchColumnsAndUrlsAreRefused(): void
    {
        foreach ([['title' => 'name; DROP TABLE x'], ['title' => 'name', 'url' => 'https://evil.example/{id}'], ['title' => 'name', 'url' => '/no-placeholder']] as $search) {
            try {
                $this->registry(['table' => 'acme_records', 'permissions' => ['read' => 'acme:read'], 'search' => $search]);
                self::fail('accepted ' . json_encode($search));
            } catch (InvalidDataTypeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheHandlerNeedsASignedInCallerAndAQuery(): void
    {
        $handler = new SearchApiHandler(new SearchService(static fn (): array => []), $this->createMock(RoleChecker::class));

        self::assertSame(401, $handler->search(new Request('GET', '/api/search?q=example'))->getStatusCode());

        TenantContext::setTenantId(1);
        $request       = new Request('GET', '/api/search');
        $request->user = (object) ['profile_id' => 9];
        self::assertSame(422, $handler->search($request)->getStatusCode());

        $request       = new Request('GET', '/api/search?q=example');
        $request->user = (object) ['profile_id' => 9];
        self::assertSame(200, $handler->search($request)->getStatusCode());
    }

    /** @param array<string, mixed> $declaration */
    private function registry(array $declaration): DataTypeRegistry
    {
        $tables = new TableOwnershipRegistry();
        $tables->register('Acme', ['acme_records' => TableOwnershipRegistry::SCOPE_TENANT]);
        $registry = new DataTypeRegistry($tables);
        $registry->register('Acme', ['record' => $declaration]);

        return $registry;
    }
}
