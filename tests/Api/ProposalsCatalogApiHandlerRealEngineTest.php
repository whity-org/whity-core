<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ProposalsCatalogApiHandler;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\PriceBook;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\OpenAPI\ProposalsApiSchemas;

/**
 * The proposal catalog's routes (WHIT-1472, design section 44 §12): each
 * declares the permission the design says and is registered with it; an
 * option from adding to publishing through the handler; a provider price and
 * its checks; plain refusals; another workspace's ids answer 404.
 */
final class ProposalsCatalogApiHandlerRealEngineTest extends TestCase
{
    private ProposalsCatalogApiHandler $handler;

    protected function setUp(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Whity team', 'whity-team'), (2, 'Other team', 'other-team')");
        $pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($pdo);
        $db = new InventoryDb($pdo);
        $this->handler = new ProposalsCatalogApiHandler(new Catalog($db, static fn (int $t): string => 'JOD'), new PriceBook($db));
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_GET = [];
    }

    public function testEveryRouteDeclaresTheDesignsPermissionAndIsRegisteredWithIt(): void
    {
        $constants = ['proposals:read' => 'PROPOSALS_READ', 'proposals:write' => 'PROPOSALS_WRITE', 'proposals:catalog' => 'PROPOSALS_CATALOG', 'proposals:rates' => 'PROPOSALS_RATES'];
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        $routes = array_values(array_filter(ProposalsApiSchemas::routes(), static fn (array $r): bool => !str_starts_with($r['path'], '/api/public/')));
        self::assertCount(64, $routes);
        foreach ($routes as $route) {
            $key = $route['method'] . ' ' . $route['path'];
            // Section 44 §12: reading with proposals:read; the catalog, templates and price book change with proposals:catalog.
            $import = str_starts_with($route['path'], '/api/proposals/imports/');
            // Proposals change with proposals:write, and the rate with proposals:rates.
            $rate = str_ends_with($route['path'], '/rate');
            // WHIT-1484: how the rate is made, and Calibration; both are decided with proposals:rates.
            $work = preg_match('#/hours|/tasks$|/delivered$#', $route['path']) === 1;
            // WHIT-1488: questions sent to customers.
            $setups = str_starts_with($route['path'], '/api/proposals/setups');
            $making = preg_match('#/rate/(working|setup)$|^/api/proposals/(rates/|calibration)#', $route['path']) === 1;
            $own = $rate || preg_match('#^/api/proposals(/\{id:|$)#', $route['path']) === 1;
            $expected = match (true) {
                $work => $route['method'] === 'GET' ? 'proposals:read' : 'proposals:write',
                $making => $route['path'] === '/api/proposals/calibration' ? 'proposals:read' : 'proposals:rates',
                ($route['method'] === 'GET' && !$import) || str_ends_with($route['path'], '/print') => 'proposals:read',
                $rate => 'proposals:rates',
                $own, $setups => 'proposals:write',
                default => 'proposals:catalog',
            };
            $handler = $setups ? 'proposalSetupsHandler' : ($import ? 'proposalImportHandler' : ($work ? 'proposalWorkHandler' : ($making ? 'proposalRatesHandler' : ($own ? 'proposalsHandler' : 'proposalsCatalogHandler'))));
            self::assertSame($expected, $route['requiredPermission'], $key);
            self::assertMatchesRegularExpression(
                '#\$router->register\(\'' . $route['method'] . '\',\s+\'' . preg_quote($route['path'], '#') . '\',\s+\[\$' . $handler . ', \'\w+\'\],\s+null, null, CorePermissions::' . $constants[$expected] . '\);#',
                $index,
                $key . ' is registered with its permission'
            );
        }
    }

    public function testAnOptionFromAddingToPublishing(): void
    {
        $catalog = $this->call('createCatalog', 'POST', '/api/proposals/catalogs', ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات'], 'round_to_minor' => 5000]);
        self::assertSame(201, $catalog['status']);
        $id = (string) $catalog['body']['data']['id'];
        $group = $this->call('createGroup', 'POST', "/api/proposals/catalogs/{$id}/groups", ['key' => 'core', 'name' => 'Core platform', 'is_phase' => true], ['id' => $id]);
        self::assertSame(201, $group['status']);

        $option = $this->call('createOption', 'POST', "/api/proposals/catalogs/{$id}/options", [
            'key' => 'android', 'group_id' => $group['body']['data']['id'], 'name' => 'Android app', 'default_minutes' => 300,
        ], ['id' => $id]);
        self::assertSame(201, $option['status']);
        $optionId = (string) $option['body']['data']['id'];

        $refused = $this->call('publish', 'POST', "/api/proposals/options/{$optionId}/publish", ['note' => ''], ['id' => $optionId]);
        self::assertSame(422, $refused['status']);
        self::assertSame('needs_both_languages', $refused['body']['details']['code'] ?? null);

        $this->call('saveDraft', 'PATCH', "/api/proposals/options/{$optionId}/draft", ['name' => ['en' => 'Android app', 'ar' => 'تطبيق Android']], ['id' => $optionId]);
        $published = $this->call('publish', 'POST', "/api/proposals/options/{$optionId}/publish", ['note' => 'First version'], ['id' => $optionId]);
        self::assertSame(200, $published['status']);
        self::assertSame(1, $published['body']['data']['current']['version']);

        $shown = $this->call('catalogShow', 'GET', "/api/proposals/catalogs/{$id}", null, ['id' => $id]);
        self::assertSame('android', $shown['body']['data']['options'][0]['key']);
        self::assertSame(300, $shown['body']['data']['options'][0]['current']['default_minutes']);
        $this->call('saveDraft', 'PATCH', "/api/proposals/options/{$optionId}/draft", ['default_minutes' => 360], ['id' => $optionId]);
        $discarded = $this->call('discardDraft', 'DELETE', "/api/proposals/options/{$optionId}/draft", null, ['id' => $optionId]);
        self::assertSame(200, $discarded['status']);
        self::assertNull($discarded['body']['data']['draft']);
    }

    public function testAProviderPriceAndItsChecks(): void
    {
        $created = $this->call('createPrice', 'POST', '/api/proposals/price-book', ['provider' => 'Hostinger', 'item' => 'KVM 2 server', 'currency' => 'USD', 'price_minor' => 899, 'checked_on' => '2026-12-01']);
        self::assertSame(201, $created['status']);
        $id = (string) $created['body']['data']['id'];
        $this->call('updatePrice', 'PATCH', "/api/proposals/price-book/{$id}", ['price_minor' => 999], ['id' => $id]);
        $checks = $this->call('priceChecks', 'GET', "/api/proposals/price-book/{$id}/checks", null, ['id' => $id]);
        self::assertCount(2, $checks['body']['data']);
        $_GET = ['stale' => 'true'];
        $list = $this->call('priceBook', 'GET', '/api/proposals/price-book');
        self::assertSame(200, $list['status']);
        self::assertArrayHasKey('missing', $list['body']);

        $bad = $this->call('createPrice', 'POST', '/api/proposals/price-book', ['provider' => '', 'item' => 'x', 'currency' => 'USD']);
        self::assertSame(422, $bad['status']);
        self::assertSame('provider', $bad['body']['details']['field'] ?? null);
    }

    public function testAnotherWorkspacesIdsAnswerNotFound(): void
    {
        $catalog = $this->call('createCatalog', 'POST', '/api/proposals/catalogs', ['name' => 'Apps']);
        $id = (string) $catalog['body']['data']['id'];
        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame(404, $this->call('catalogShow', 'GET', "/api/proposals/catalogs/{$id}", null, ['id' => $id])['status']);
        self::assertSame(404, $this->call('updateCatalog', 'PATCH', "/api/proposals/catalogs/{$id}", ['name' => 'Mine'], ['id' => $id])['status']);
    }

    /**
     * @param array<string, mixed>|null $body
     * @param array<string, string> $params
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $http, string $path, ?array $body = null, array $params = []): array
    {
        $request = new Request($http, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => 11];
        $response = $params === [] ? $this->handler->{$method}($request) : $this->handler->{$method}($request, $params);
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }
}
