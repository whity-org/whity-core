<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeMetric;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\KpisApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Goals\KpiCounter;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\OpenAPI\GoalsApiSchemas;
use Whity\Sdk\Metrics\MetricValue;

/**
 * The KPI routes (WHIT-1511, design section 48 §10): that each declares and is
 * registered with its permission, what a person, an agent and an API key get
 * of a number, and that an agent never types one.
 */
final class KpisApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private KpisApiHandler $handler;
    /** @var array<string, mixed> */
    private array $claims = ['profile_id' => 11];

    protected function setUp(): void
    {
        ActiveApiKey::reset();
        // Role ids repeat across test classes; never inherit another test's resolved permissions.
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->role(101, [CorePermissions::GOALS_READ, CorePermissions::GOALS_MANAGE, CorePermissions::KPIS_ENTER, CorePermissions::INVOICES_READ]);
        $this->role(102, [CorePermissions::GOALS_READ, CorePermissions::KPIS_ENTER]);
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status) VALUES (11, 1, 101, 'active'), (13, 1, 102, 'active'), (11, 2, 101, 'active')");
        SchemaFromMigrations::syncSequences($this->pdo);

        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $pdo = $this->pdo;
        $db = new InventoryDb($pdo);
        $now = static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-14 09:00:00', new \DateTimeZone('UTC'));
        $metrics = new MetricRegistry([new FakeMetric('invoiced', CorePermissions::INVOICES_READ, static fn (): MetricValue => MetricValue::money(7319425, 'USD'), MetricValue::MONEY)]);
        $kpis = new Kpis($db, $metrics, static fn (int $t): array => [], $now);
        $this->handler = new KpisApiHandler(
            $kpis,
            new KpiCounter($db, $kpis, $metrics, $now),
            new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $permissions),
            static fn (int $tenantId, int $profileId): \Closure => static fn (int $ou): bool => false,
            new BranchAccess($pdo, static fn (): array => [null]),
        );
        TenantContext::reset();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        ActiveApiKey::reset();
        RoleChecker::clearCache();
        TenantContext::reset();
        $_GET = [];
    }

    public function testEveryRouteDeclaresTheDesignsPermissionAndIsRegisteredWithIt(): void
    {
        $expected = [
            'GET /api/kpis' => 'GOALS_READ', 'POST /api/kpis' => 'GOALS_MANAGE', 'GET /api/kpis/choices' => 'GOALS_MANAGE', 'GET /api/kpis/{id:\d+}' => 'GOALS_READ',
            'PATCH /api/kpis/{id:\d+}' => 'GOALS_MANAGE', 'PUT /api/kpis/{id:\d+}/targets' => 'GOALS_MANAGE', 'GET /api/kpis/{id:\d+}/values' => 'GOALS_READ',
            'POST /api/kpis/{id:\d+}/values' => 'KPIS_ENTER', 'POST /api/kpis/{id:\d+}/count' => 'GOALS_READ',
            // WHIT-1512: every goal route needs only goals:read; who may change which goal is the service's to say.
            'GET /api/goals' => 'GOALS_READ', 'POST /api/goals' => 'GOALS_READ', 'GET /api/goals/choices' => 'GOALS_READ', 'GET /api/goals/{id:\d+}' => 'GOALS_READ',
            'PATCH /api/goals/{id:\d+}' => 'GOALS_READ', 'POST /api/goals/{id:\d+}/check-ins' => 'GOALS_READ', 'POST /api/goals/{id:\d+}/close' => 'GOALS_READ',
            'GET /api/kpis/calendars' => 'GOALS_READ', 'POST /api/kpis/calendars' => 'GOALS_MANAGE',
            'PUT /api/kpis/calendars/{id:\d+}' => 'GOALS_MANAGE', 'DELETE /api/kpis/calendars/{id:\d+}' => 'GOALS_MANAGE',
        ];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $seen = [];
        foreach (GoalsApiSchemas::routes() as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            $seen[$key] = $expected[$key] ?? 'not in the design';
            self::assertSame(constant(CorePermissions::class . '::' . $seen[$key]), $route['requiredPermission'], $key);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $route['method'] . '\',\s+\'' . preg_quote($route['path'], '#') . '\',\s+\[\$(?:kpis|goals)Handler, \'\w+\'\],\s+null, null, CorePermissions::' . $seen[$key] . '\);#',
                $index,
                $key . ' is registered with its permission'
            );
            // Section 48 §10: no agent types a number, moves a target or opens a number to everyone,
            // and no agent changes a goal (WHIT-1512).
            if (!in_array($key, ['POST /api/kpis'], true) && $route['method'] !== 'GET') {
                self::assertSame('refuse', $route['schema']['mcp']['agentPolicy'] ?? null, $key);
            }
        }
        self::assertSame(array_keys($expected), array_values(array_intersect(array_keys($expected), array_keys($seen))));
    }

    public function testANewKpiHasItsNumberAtOnceAndAReaderWithoutTheDataDoesNot(): void
    {
        $made = $this->call('create', 'POST', '/api/kpis', ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced', 'targets' => [['by_date' => '2026-12-31', 'value' => '90000']]]);
        self::assertSame(201, $made['status']);
        self::assertSame('73194.25', $made['body']['data']['latest']['value']);
        self::assertSame('90000.00', $made['body']['data']['targets'][0]['value']);
        $id = (string) $made['body']['data']['id'];

        $this->claims = ['profile_id' => 13];
        foreach ([$this->call('list', 'GET', '/api/kpis'), $this->call('show', 'GET', '/api/kpis/' . $id, null, ['id' => $id])] as $answer) {
            self::assertSame(200, $answer['status']);
            self::assertStringNotContainsString('73194', (string) json_encode($answer));
            self::assertStringNotContainsString('90000', (string) json_encode($answer));
        }
        self::assertFalse($this->call('list', 'GET', '/api/kpis')['body']['can']['create']);
        self::assertSame(403, $this->call('history', 'GET', "/api/kpis/{$id}/values", null, ['id' => $id])['status']);
        self::assertSame(403, $this->call('count', 'POST', "/api/kpis/{$id}/count", null, ['id' => $id])['status']);
    }

    public function testAnAgentSeesOnlyWhatItWasGivenAndNeverTypesANumber(): void
    {
        $id = (string) $this->call('create', 'POST', '/api/kpis', ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced'])['body']['data']['id'];
        $typed = (string) $this->call('create', 'POST', '/api/kpis', ['name' => 'Walk-ins', 'source' => 'typed', 'unit' => 'number'])['body']['data']['id'];

        $this->claims = ['profile_id' => 11, 'type' => 'mcp', 'scope' => [CorePermissions::GOALS_READ, CorePermissions::KPIS_ENTER]];
        self::assertNull($this->call('show', 'GET', '/api/kpis/' . $id, null, ['id' => $id])['body']['data']['latest']['value']);
        self::assertSame(403, $this->call('enter', 'POST', "/api/kpis/{$typed}/values", ['date' => '2026-12-01', 'value' => 5], ['id' => $typed])['status']);
    }

    public function testAnApiKeySendsNumbersAndSeesOnlyWhatItsAreasOpen(): void
    {
        $counted = (string) $this->call('create', 'POST', '/api/kpis', ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced'])['body']['data']['id'];
        $sent = (string) $this->call('create', 'POST', '/api/kpis', ['name' => 'Site visits', 'source' => 'sent', 'unit' => 'number'])['body']['data']['id'];
        self::assertSame(403, $this->call('enter', 'POST', "/api/kpis/{$sent}/values", ['date' => '2026-12-01', 'value' => 4100], ['id' => $sent])['status'], 'a person doesn\'t type a sent number');

        $this->key(['goals' => 'write']);
        $answer = $this->call('enter', 'POST', "/api/kpis/{$sent}/values", ['date' => '2026-12-01', 'value' => 4100], ['id' => $sent]);
        self::assertSame(201, $answer['status'], (string) json_encode($answer));
        self::assertSame('sent', $answer['body']['data']['latest']['source']);
        self::assertNull($this->call('show', 'GET', '/api/kpis/' . $counted, null, ['id' => $counted])['body']['data']['latest']['value'], 'invoices are another area');
    }

    public function testPlainRefusalsAndAnotherWorkspace(): void
    {
        $bad = $this->call('create', 'POST', '/api/kpis', ['name' => 'X', 'source' => 'typed', 'unit' => 'litres']);
        self::assertSame([422, 'unit'], [$bad['status'], $bad['body']['details']['field'] ?? null]);
        $id = (string) $this->call('create', 'POST', '/api/kpis', ['name' => 'Walk-ins', 'source' => 'typed', 'unit' => 'number'])['body']['data']['id'];
        $_GET = ['archived' => 'true'];
        self::assertSame([], $this->call('list', 'GET', '/api/kpis')['body']['data']);
        $_GET = [];
        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $this->call('show', 'GET', '/api/kpis/' . $id, null, ['id' => $id])['status']);
        $this->claims = [];
        self::assertSame(403, $this->call('list', 'GET', '/api/kpis')['status']);
    }

    /** @param array<string, string> $areas */
    private function key(array $areas): void
    {
        ActiveApiKey::set(new ActiveApiKey(1, 1, 11, 'personal', 'Website', $areas, null));
    }

    /**
     * WHIT-1628: RoleChecker caches a role's permissions by role id for the whole
     * process. An earlier test in the same shard that gave role 101 fewer
     * permissions must not decide what this one sees.
     */
    public function testAPermissionCacheLeftByAnEarlierTestDoesNotChangeTheAnswer(): void
    {
        RoleChecker::clearCache();
        $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = 101 AND permission_id = (SELECT id FROM permissions WHERE name = '" . CorePermissions::INVOICES_READ . "')");
        self::assertSame(422, $this->call('create', 'POST', '/api/kpis', ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced'])['status']);

        // A new test starts: fresh database with the full role, same process.
        $this->setUp();

        self::assertSame(201, $this->call('create', 'POST', '/api/kpis', ['name' => 'Invoiced', 'source' => 'counted', 'metric' => 'invoiced'])['status']);
    }

    /** @param list<string> $permissions */
    private function role(int $id, array $permissions): void
    {
        $this->pdo->exec("INSERT INTO roles (id, name) VALUES ({$id}, 'Role {$id}')");
        foreach ($permissions as $permission) {
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id) SELECT :role, id FROM permissions WHERE name = :name')->execute([':role' => $id, ':name' => $permission]);
        }
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $http, string $path, ?array $body = null, array $params = []): array
    {
        $request = new Request($http, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) $this->claims;
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
