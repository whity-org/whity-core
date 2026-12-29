<?php

declare(strict_types=1);

namespace Tests\Integration\Report;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeRewardsDataset;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ODataFeedHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\BranchedReports;
use Whity\Core\Report\Feed\FeedCursor;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Core\Report\Feed\Keys\FeedGate;
use Whity\Core\Report\Feed\Keys\FeedKeys;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\HttpKernel;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\RbacMiddleware;

/**
 * The data feed over HTTP (WHIT-1581): a request with a feed key goes through
 * the tenant isolation, the router with the routes `public/index.php`
 * registers, and the handler, for a plugin's dataset (`loyalty_plus_Rewards`),
 * a money dataset (`Invoices`) and a report (`ReportSalesByMonth`), each read
 * and counted.
 *
 * THE BUG THIS EXISTS FOR. The entity-set routes took `[A-Z][A-Za-z0-9]*`,
 * and plugins' datasets are named under their namespace (`rentals_Leases`).
 * `$metadata` and the service document listed them, the handler's own tests
 * read them, and every request for one answered 401 "Authentication
 * required": the tenant isolation did not know the path as the feed's, and
 * the router had no route for it. Only a test at this layer sees that.
 */
final class FeedRoutesRealEngineTest extends TestCase
{
    private const AMRO = 11;

    private PDO $pdo;
    private string $secret;
    private bool $pluginOn = true;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 1, 'active', 'member', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->secret = (new FeedKeys($this->pdo))->create(1, self::AMRO, 'Finance Power BI', null, FeedKeys::EXPIRY_1_YEAR)['secret'];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testIndexRegistersEveryNameTheFeedIssues(): void
    {
        $paths = self::entitySetPaths();

        self::assertSame(
            ['/odata/v1/{set:' . FeedDatasetRegistry::NAME . '}', '/odata/v1/{set:' . FeedDatasetRegistry::NAME . '}/$count'],
            $paths,
            'the entity-set routes take exactly the names the registry accepts'
        );
    }

    public function testAPluginDatasetIsReadAndCountedWithAFeedKey(): void
    {
        $kernel = $this->kernel();

        $page = $this->get($kernel, '/odata/v1/loyalty_plus_Rewards', '$count=true');
        self::assertSame(200, $page->getStatusCode(), $page->getBody());
        $body = json_decode($page->getBody(), true);
        self::assertSame(2, $body['@odata.count'], 'only this workspace\'s rows');
        self::assertSame(['Free coffee', 'Free cake'], array_column($body['value'], 'reward_name'));

        $count = $this->get($kernel, '/odata/v1/loyalty_plus_Rewards/$count');
        self::assertSame(200, $count->getStatusCode(), $count->getBody());
        self::assertSame('2', trim($count->getBody()));

        $this->pluginOn = false;
        self::assertSame(404, $this->get($kernel, '/odata/v1/loyalty_plus_Rewards')->getStatusCode(), 'off in the workspace: not there');
    }

    public function testMoneyAndReportDatasetsStillAnswer(): void
    {
        $kernel = $this->kernel();

        $invoices = $this->get($kernel, '/odata/v1/Invoices', '$count=true');
        self::assertSame(200, $invoices->getStatusCode(), $invoices->getBody());
        self::assertSame(0, json_decode($invoices->getBody(), true)['@odata.count']);
        self::assertSame('0', trim($this->get($kernel, '/odata/v1/Invoices/$count')->getBody()));

        $report = $this->get($kernel, '/odata/v1/ReportSalesByMonth', 'from=2026-01-01&to=2026-12-31');
        self::assertSame(200, $report->getStatusCode(), $report->getBody());
        self::assertContains('January', array_column(json_decode($report->getBody(), true)['value'], 'row_label'));
        $reportCount = $this->get($kernel, '/odata/v1/ReportSalesByMonth/$count', 'from=2026-01-01&to=2026-12-31');
        self::assertSame(200, $reportCount->getStatusCode(), $reportCount->getBody());
    }

    public function testOnlyTheFeedsShapesArePublicAndAKeyIsStillNeeded(): void
    {
        foreach (['/odata/v1/loyalty_plus_Rewards', '/odata/v1/rentals_Leases/$count', '/odata/v1/Invoices', '/odata/v1/ReportSalesByMonth/$count'] as $path) {
            self::assertTrue(EnforceTenantIsolation::pathBypassesTenantResolution($path), $path);
        }
        foreach (['/odata/v1/loyalty_plus_rewards', '/odata/v1/_Rewards', '/odata/v1/Loyalty_Rewards', '/odata/v1/loyalty_plus_Rewards/extra', '/odata/v1/a/b'] as $path) {
            self::assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution($path), $path);
        }

        $kernel = $this->kernel();
        $noKey = new Request('GET', '/odata/v1/loyalty_plus_Rewards', ['Host' => 'localhost', 'X-Forwarded-Proto' => 'https']);
        $refused = $kernel->handle($noKey);
        self::assertSame(401, $refused->getStatusCode());
        self::assertStringContainsString('Sign in with a feed key', $refused->getBody(), 'refused by the feed, not by the tenant isolation');
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function kernel(): HttpKernel
    {
        $feed = FeedDatasetRegistry::core($this->pdo);
        $rewards = new FakeRewardsDataset();
        $rewards->add(1, 'Free coffee', '2026-12-01 09:00:00');
        $rewards->add(1, 'Free cake', '2026-12-02 09:00:00', '3.000');
        $rewards->add(2, 'Other bakery\'s coffee', '2026-12-01 09:00:00');
        self::assertSame([], $feed->registerPlugin(
            'loyalty_plus',
            [$rewards],
            ['loyalty_plus:read'],
            static fn (string $p): bool => in_array($p, CorePermissions::all(), true),
            fn (int $tenantId): bool => $this->pluginOn && $tenantId === 1,
        ));
        self::assertSame([], $feed->registerReports(new class () implements \Whity\Sdk\Contribute\WorkspaceReports {
            public function keys(): array
            {
                return ['sales_by_month'];
            }

            public function label(string $key, string $language): string
            {
                return $language === 'ar' ? 'المبيعات حسب الشهر' : 'Sales by month';
            }

            public function permission(string $key): string
            {
                return CorePermissions::INVOICES_READ;
            }

            public function queryKeys(string $key): array
            {
                return ['from', 'to', 'ou_id'];
            }

            public function sheet(string $key, \Whity\Sdk\Accounting\ReportQuery $query, string $language): \Whity\Sdk\Accounting\ReportSheet
            {
                return new \Whity\Sdk\Accounting\ReportSheet('Sales', [
                    ['key' => 'month', 'label' => 'Month', 'type' => 'text'],
                    ['key' => 'total', 'label' => 'Total', 'type' => 'amount'],
                ], [
                    ['month' => 'January', 'total' => '116.000'],
                    ['month' => 'February', 'total' => '58.000'],
                ], 'JOD');
            }
        }, 'Report', new BranchedReports(new BranchAccess($this->pdo, static fn (): array => [null]))));

        $granted = [CorePermissions::FEED_USE, CorePermissions::INVOICES_READ, 'loyalty_plus:read'];
        $gate = new FeedGate(
            $this->pdo,
            new FeedKeys($this->pdo),
            new FeedAccess(new ArraySharedStore(), str_repeat('p', 32)),
            static fn (int $profile, int $tenant): callable => static fn (string $permission, ?int $ou = null): bool => in_array($permission, $granted, true),
            static fn (int $tenant): bool => true,
            static fn (int $tenant): string => '2026-12-02',
            static fn (int $tenant): ?array => null,
            static function (int $tenant, int $rows): void {
            },
            null,
        );
        $handler = new ODataFeedHandler(
            $feed,
            new FeedCursor(str_repeat('k', 40)),
            $gate,
            static fn (int $t, int $p): callable => static fn (int $o): bool => true,
        );

        $router = new Router('');
        [$entitySet, $count] = self::entitySetPaths();
        $router->registerUnversioned('GET', '/odata/v1/$metadata', [$handler, 'metadata']);
        $router->registerUnversioned('GET', $entitySet, [$handler, 'entitySet']);
        $router->registerUnversioned('GET', $count, [$handler, 'count']);

        $kernel = new HttpKernel($router, new RbacMiddleware($this->createStub(JwtParser::class), $this->createStub(RoleChecker::class)));
        $kernel->use(new EnforceTenantIsolation($this->createStub(JwtParser::class), router: $router));

        return $kernel;
    }

    /**
     * The entity-set and `$count` paths exactly as `public/index.php` registers
     * them, so this test follows the real routes.
     *
     * @return list<string>
     */
    private static function entitySetPaths(): array
    {
        $index = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        preg_match_all("#registerUnversioned\\('GET', '(/odata/v1/\\{set:[^']+)', \\[\\\$odataFeedHandler, '(?:entitySet|count)'\\]\\)#", $index, $m);

        return $m[1];
    }

    /**
     * A GET as the server hands it over: the path alone, the query in
     * `QUERY_STRING` (as `Request::fromGlobals()` leaves it).
     */
    private function get(HttpKernel $kernel, string $path, string $query = ''): \Whity\Sdk\Http\Response
    {
        $_SERVER['QUERY_STRING'] = $query;
        try {
            return $kernel->handle($this->request($path));
        } finally {
            unset($_SERVER['QUERY_STRING']);
        }
    }

    private function request(string $path): Request
    {
        return new Request('GET', $path, [
            'Host' => 'localhost',
            'X-Forwarded-Proto' => 'https',
            'Authorization' => 'Basic ' . base64_encode('key:' . $this->secret),
        ]);
    }
}
