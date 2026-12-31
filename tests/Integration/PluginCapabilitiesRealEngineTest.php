<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Plugin\HostPluginScope;
use Whity\Core\Plugin\HostWorkspaceTables;
use Whity\Core\Plugin\PluginCapabilities;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Context\Service;
use Whity\Sdk\Context\ServiceNotDeclared;
use Whity\Sdk\Contribute\PluginCapabilitiesInterface;
use Whity\Sdk\Database\TableRefused;
use Whity\Sdk\PluginInterface;

/**
 * Plugins reach only the services they declare, and their own tables only in the
 * workspace of the moment (#1693). The table handle runs real SQL on SQLite.
 */
final class PluginCapabilitiesRealEngineTest extends TestCase
{
    private PDO $pdo;

    /** @var array<string, mixed> */
    private array $savedServices = [];

    protected function setUp(): void
    {
        PluginCapabilities::reset();
        TenantContext::reset();
        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec(
            'CREATE TABLE northwind_orders (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL,
                ref TEXT, status TEXT, total INTEGER, paid BOOLEAN)'
        );
        $this->savedServices = $GLOBALS['whity_services'] ?? [];
        $pdo = $this->pdo;
        \Whity\register_service(Database::class, Database::withFactory(static fn (): PDO => $pdo));
    }

    protected function tearDown(): void
    {
        $GLOBALS['whity_services'] = $this->savedServices;
        PluginCapabilities::reset();
        TenantContext::reset();
    }

    /**
     * @param list<string>|null $services null for a plugin that declares nothing
     * @param list<string> $tables
     */
    private static function plugin(string $name, ?array $services, array $tables = []): PluginInterface
    {
        $base = new class ($name) implements PluginInterface {
            public function __construct(private string $name)
            {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getVersion(): string
            {
                return '1.0.0';
            }

            public function getRoutes(): array
            {
                return [];
            }

            public function getPermissions(): array
            {
                return [];
            }

            public function getHooks(): array
            {
                return [];
            }

            public function getMigrations(): array
            {
                return [];
            }
        };
        if ($services === null) {
            return $base;
        }

        return new class ($name, $services, $tables) implements PluginInterface, PluginCapabilitiesInterface {
            /**
             * @param list<string> $services
             * @param list<string> $tables
             */
            public function __construct(private string $name, private array $services, private array $tables)
            {
            }

            public function getName(): string
            {
                return $this->name;
            }

            public function getVersion(): string
            {
                return '1.0.0';
            }

            public function getRoutes(): array
            {
                return [];
            }

            public function getPermissions(): array
            {
                return [];
            }

            public function getHooks(): array
            {
                return [];
            }

            public function getMigrations(): array
            {
                return [];
            }

            public function getServices(): array
            {
                return $this->services;
            }

            public function getTables(): array
            {
                return $this->tables;
            }
        };
    }

    private function scalar(string $sql): mixed
    {
        $statement = $this->pdo->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private function tables(?int $workspace = 1): HostWorkspaceTables
    {
        $pdo = $this->pdo;

        return new HostWorkspaceTables('Northwind', ['northwind_orders'], static fn (): PDO => $pdo, static fn (): ?int => $workspace);
    }

    public function testADeclaringPluginGetsOnlyWhatItDeclared(): void
    {
        $scope = new HostPluginScope(self::plugin('Northwind', [Service::HTTP, Service::DATABASE], ['northwind_orders']));

        $scope->http();
        self::assertInstanceOf(HostWorkspaceTables::class, $scope->database());

        $this->expectException(ServiceNotDeclared::class);
        $this->expectExceptionMessage("'settings'");
        $scope->settings();
    }

    /** @return array<string, array{string}> */
    public static function undeclared(): array
    {
        return array_combine(
            array_diff(Service::all(), [Service::HTTP]),
            array_map(static fn (string $s): array => [$s], array_values(array_diff(Service::all(), [Service::HTTP])))
        );
    }

    #[DataProvider('undeclared')]
    public function testEveryUndeclaredServiceIsRefused(string $service): void
    {
        $scope = new HostPluginScope(self::plugin('Northwind', [Service::HTTP]));

        $this->expectException(ServiceNotDeclared::class);
        $scope->{$service}();
    }

    public function testAPluginThatDeclaresNothingKeepsItsServicesButNotTheDatabase(): void
    {
        $scope = new HostPluginScope(self::plugin('Legacy', null));
        $scope->http();

        $this->expectException(ServiceNotDeclared::class);
        $scope->database();
    }

    /** @return array<string, array{string}> */
    public static function peoplesOwn(): array
    {
        return ['calendars' => ['calendar'], 'documents' => ['documentFiles'], 'printing' => ['printing']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('peoplesOwn')]
    public function testNorWhatIsPeoplesOwn(string $service): void
    {
        $this->expectException(ServiceNotDeclared::class);
        (new HostPluginScope(self::plugin('Legacy', null)))->{$service}();
    }

    public function testTablesThatAreNotThePluginsAreDropped(): void
    {
        $first = self::plugin('Northwind', [Service::DATABASE], ['northwind_orders', 'users', 'Bad-Name', 'tenants']);
        $second = self::plugin('Copycat', [Service::DATABASE, 'root'], ['northwind_orders', 'copycat_rows']);

        $dropped = PluginCapabilities::register($first);
        self::assertCount(3, $dropped);
        self::assertSame(['services' => [Service::DATABASE], 'tables' => ['northwind_orders']], PluginCapabilities::of('Northwind'));

        $dropped = PluginCapabilities::register($second);
        self::assertContains("table 'northwind_orders' was declared first by Northwind", $dropped);
        self::assertContains("unknown service 'root'", $dropped);
        self::assertSame(['services' => [Service::DATABASE], 'tables' => ['copycat_rows']], PluginCapabilities::of('Copycat'));

        PluginCapabilities::forget('Northwind');
        PluginCapabilities::register($second);
        self::assertSame(['services' => [Service::DATABASE], 'tables' => ['northwind_orders', 'copycat_rows']], PluginCapabilities::of('Copycat'));
    }

    public function testEveryCallStaysInTheWorkspace(): void
    {
        $one = $this->tables(1);
        $two = $this->tables(2);

        $id = $one->insert('northwind_orders', ['ref' => 'A-1', 'status' => 'open', 'total' => 100, 'paid' => false]);
        self::assertNotNull($id);
        $two->insert('northwind_orders', ['ref' => 'B-1', 'status' => 'open', 'total' => 5, 'paid' => true]);

        self::assertSame(1, $one->count('northwind_orders'));
        self::assertSame('A-1', $one->first('northwind_orders', ['status' => 'open'])['ref'] ?? null);
        self::assertNull($one->first('northwind_orders', ['ref' => 'B-1']));

        // Workspace 1 cannot touch workspace 2's row, even by its id.
        $twoId = (int) $this->scalar("SELECT id FROM northwind_orders WHERE ref = 'B-1'");
        self::assertSame(0, $one->update('northwind_orders', ['status' => 'void'], ['id' => $twoId]));
        self::assertSame(0, $one->delete('northwind_orders', ['id' => $twoId]));
        self::assertSame('open', $two->first('northwind_orders', ['id' => $twoId])['status'] ?? null);

        self::assertSame(1, $one->update('northwind_orders', ['status' => 'paid', 'paid' => true], ['ref' => 'A-1']));
        self::assertSame(['A-1'], array_column($one->select('northwind_orders', ['status' => ['paid', 'void']]), 'ref'));
        self::assertSame([], $one->select('northwind_orders', ['status' => []]));
        self::assertSame(1, $one->delete('northwind_orders', ['ref' => 'A-1']));
        self::assertSame(1, $two->count('northwind_orders'));
    }

    public function testAnInsertAnswersItsOwnRowsIdOrNull(): void
    {
        $this->pdo->exec('CREATE TABLE copycat_rows (id VARCHAR(36) PRIMARY KEY, tenant_id INTEGER NOT NULL, ref VARCHAR(20))');
        $this->pdo->exec('CREATE TABLE copycat_links (tenant_id INTEGER NOT NULL, ref VARCHAR(20))');
        $tables = new HostWorkspaceTables('Copycat', ['copycat_rows', 'copycat_links'], fn (): PDO => $this->pdo, static fn (): int => 1);
        // Another table's row comes first, so there is a last id to mistake for this one's.
        $this->tables(1)->insert('northwind_orders', ['ref' => 'A-1']);

        self::assertSame('5b0c', $tables->insert('copycat_rows', ['id' => '5b0c', 'ref' => 'x']));
        self::assertNull($tables->insert('copycat_links', ['ref' => 'x']));
        self::assertSame(1, $tables->count('copycat_links'));
    }

    public function testOrderLimitOffsetAndNulls(): void
    {
        $t = $this->tables();
        foreach ([3, 1, 2] as $n) {
            $t->insert('northwind_orders', ['ref' => "R{$n}", 'total' => $n, 'status' => $n === 2 ? null : 'x']);
        }

        self::assertSame(['R3', 'R2'], array_column($t->select('northwind_orders', [], ['total' => 'desc'], 2), 'ref'));
        self::assertSame(['R2', 'R3'], array_column($t->select('northwind_orders', [], ['total' => 'asc'], null, 1), 'ref'));
        self::assertSame(['R2'], array_column($t->select('northwind_orders', ['status' => null]), 'ref'));
    }

    /** @return array<string, array{\Closure(HostWorkspaceTables): mixed, string}> */
    public static function refusals(): array
    {
        return [
            'undeclared table' => [static fn (HostWorkspaceTables $t) => $t->select('users'), TableRefused::UNDECLARED_TABLE],
            'tenant_id in a condition' => [static fn (HostWorkspaceTables $t) => $t->select('northwind_orders', ['tenant_id' => 2]), TableRefused::TENANT_COLUMN],
            'tenant_id in a row' => [static fn (HostWorkspaceTables $t) => $t->insert('northwind_orders', ['ref' => 'x', 'tenant_id' => 2]), TableRefused::TENANT_COLUMN],
            'tenant_id set' => [static fn (HostWorkspaceTables $t) => $t->update('northwind_orders', ['tenant_id' => 2], ['ref' => 'x']), TableRefused::TENANT_COLUMN],
            'injection in a column' => [static fn (HostWorkspaceTables $t) => $t->select('northwind_orders', ['ref" OR 1=1 --' => 'x']), TableRefused::BAD_NAME],
            'injection in an order' => [static fn (HostWorkspaceTables $t) => $t->select('northwind_orders', [], ['total; DROP TABLE x' => 'asc']), TableRefused::BAD_NAME],
            'update with no condition' => [static fn (HostWorkspaceTables $t) => $t->update('northwind_orders', ['status' => 'x'], []), TableRefused::EMPTY_WRITE],
            'delete with no condition' => [static fn (HostWorkspaceTables $t) => $t->delete('northwind_orders', []), TableRefused::EMPTY_WRITE],
            'empty insert' => [static fn (HostWorkspaceTables $t) => $t->insert('northwind_orders', []), TableRefused::EMPTY_WRITE],
        ];
    }

    /** @param \Closure(HostWorkspaceTables): mixed $call */
    #[DataProvider('refusals')]
    public function testRefusals(\Closure $call, string $reason): void
    {
        try {
            $call($this->tables());
            self::fail('expected a refusal');
        } catch (TableRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testNoWorkspaceNoCall(): void
    {
        try {
            $this->tables(null)->count('northwind_orders');
            self::fail('expected a refusal');
        } catch (TableRefused $e) {
            self::assertSame(TableRefused::NO_WORKSPACE, $e->reason);
        }
    }

    public function testATransactionRollsBackOnFailure(): void
    {
        $t = $this->tables();
        try {
            $t->transaction(static function (\Whity\Sdk\Database\WorkspaceTables $tx): void {
                $tx->insert('northwind_orders', ['ref' => 'T-1']);
                throw new \RuntimeException('stop');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(0, $t->count('northwind_orders'));

        self::assertSame('ok', $t->transaction(static function (\Whity\Sdk\Database\WorkspaceTables $tx): string {
            $tx->insert('northwind_orders', ['ref' => 'T-2']);

            return 'ok';
        }));
        self::assertSame(1, $t->count('northwind_orders'));
    }

    public function testTheScopesDatabaseUsesTheRequestsWorkspace(): void
    {
        TenantContext::setTenantId(7);
        $scope = new HostPluginScope(self::plugin('Northwind', [Service::DATABASE], ['northwind_orders']));
        $scope->database()->insert('northwind_orders', ['ref' => 'W7']);

        self::assertSame('7', (string) $this->scalar("SELECT tenant_id FROM northwind_orders WHERE ref = 'W7'"));
    }
}
