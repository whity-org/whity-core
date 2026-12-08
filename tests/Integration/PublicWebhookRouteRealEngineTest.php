<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Plugin\PluginPublicRoutes;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\Plugin\PublicForm\PublicFormKeyRepository;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\CsrfGuard;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\Middleware\PublicFormGate;
use Whity\Sdk\Http\Response;

/**
 * A plugin's workspace webhook (WHIT-1579), through the real gate, CSRF guard,
 * tenant middleware, plugin loader and migration-built schema, on SQLite and,
 * with PHPUNIT_PG_DSN set, PostgreSQL.
 *
 * The point under test is that the key in the address, and nothing else, names
 * the workspace: a wrong, revoked or other plugin's key never reaches the
 * handler, and one workspace's address always runs as that workspace, whatever
 * the caller claims. The handler records what it saw, so "never reaches the
 * handler" is checked on every refusal.
 */
final class PublicWebhookRouteRealEngineTest extends TestCase
{
    private PDO $pdo;
    private string $dir;
    private Router $router;
    private PublicFormKeyRepository $keys;
    private DatabaseSharedStore $store;
    private BotCheck $bot;
    private EnforceTenantIsolation $tenantMiddleware;
    private string $plugin;
    private string $other;
    /** Example Bakery's address for the plugin's `orders` webhook. */
    private string $key;

    protected function setUp(): void
    {
        PluginPublicRoutes::reset();
        TenantContext::reset();
        RoleChecker::clearCache();
        $GLOBALS['__public_webhook_seen'] = [];

        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe') ON CONFLICT DO NOTHING");

        $this->keys = new PublicFormKeyRepository($this->pdo);
        $this->store = new DatabaseSharedStore($this->pdo);
        // No bot check is set up: a webhook must not depend on one.
        $this->bot = new BotCheck(new GlobalSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new \Whity\Core\Http\HttpFetcher());

        $this->dir = sys_get_temp_dir() . '/whity_hooks_' . bin2hex(random_bytes(4));
        $this->plugin = 'Hooka' . bin2hex(random_bytes(4));
        $this->other = 'Hookb' . bin2hex(random_bytes(4));
        $this->writePlugin($this->plugin);
        $this->writePlugin($this->other);

        $this->router = new Router('/v1');
        (new PluginLoader($this->dir, $this->router, new PermissionRegistry(), new HookManager()))->load();

        $this->tenantMiddleware = new EnforceTenantIsolation(new JwtParser(str_repeat('k', 40)), null, null, $this->router);
        $this->key = $this->issue(1, $this->slug($this->plugin), 'orders');
    }

    protected function tearDown(): void
    {
        PluginPublicRoutes::reset();
        TenantContext::reset();
        RoleChecker::clearCache();
        foreach ([$this->plugin, $this->other] as $name) {
            @unlink($this->dir . '/' . $name . '/Plugin.php');
            @rmdir($this->dir . '/' . $name);
        }
        @rmdir($this->dir);
        unset($GLOBALS['__public_webhook_seen']);
        $_COOKIE = [];
        unset($_SERVER['HTTP_COOKIE']);
    }

    // --- The route's shape ---------------------------------------------------------

    /** @return iterable<string, array{string, string}> */
    public static function refusedShapes(): iterable
    {
        yield 'not POST' => ['GET', '/webhooks/nope/{key}'];
        yield 'PUT' => ['PUT', '/webhooks/nope/{key}'];
        yield 'no key parameter' => ['POST', '/webhooks/nope'];
        yield 'a differently named parameter' => ['POST', '/webhooks/nope/{tenant}'];
        yield 'a bad name' => ['POST', '/webhooks/Bad_Name/{key}'];
        yield 'a deeper path' => ['POST', '/webhooks/a/b/{key}'];
        yield 'not under webhooks' => ['POST', '/hooks/nope/{key}'];
        yield 'a trailing newline' => ['POST', "/webhooks/nope/{key}\n"];
    }

    #[DataProvider('refusedShapes')]
    public function testAnyOtherShapeIsRefused(string $method, string $tail): void
    {
        self::assertNotNull(PluginPublicRoutes::webhookRefusal($this->plugin, $method, '/api/' . $this->slug($this->plugin) . $tail, null, null));
    }

    public function testAnotherPluginsPathAPermissionOrARoleIsRefused(): void
    {
        $path = '/api/' . $this->slug($this->plugin) . '/webhooks/orders/{key}';
        self::assertNull(PluginPublicRoutes::webhookRefusal($this->plugin, 'POST', $path, null, null));
        self::assertNotNull(PluginPublicRoutes::webhookRefusal($this->other, 'POST', $path, null, null));
        self::assertNotNull(PluginPublicRoutes::webhookRefusal($this->plugin, 'POST', $path, 'x:write', null));
        self::assertNotNull(PluginPublicRoutes::webhookRefusal($this->plugin, 'POST', $path, null, 'admin'));
    }

    public function testTheLoaderRegistersTheGoodWebhookAndFailsTheOthersClosed(): void
    {
        $slug = $this->slug($this->plugin);
        foreach (['gated', 'roled', 'Bad_Name', 'typo'] as $name) {
            self::assertNull($this->router->match($this->post($this->hookPath(str_repeat('0', 64), $name))), "{$name} must not be registered");
        }
        self::assertContains(['plugin' => $slug, 'form' => 'orders'], PluginPublicRoutes::forms());
        // The admin screen issues and labels webhook keys from this.
        self::assertSame(PluginPublicRoutes::KIND_WEBHOOK, PluginPublicRoutes::kindOf($slug, 'orders'));
        self::assertTrue(PluginPublicRoutes::allows('POST', '/api/v1/' . $slug . '/webhooks/orders/{key}'));
        self::assertFalse(PluginPublicRoutes::allows('GET', '/api/v1/' . $slug . '/webhooks/orders/{key}'));
        // The form kept its name; the webhook that wanted it too was registered private.
        self::assertSame(PluginPublicRoutes::KIND_FORM, PluginPublicRoutes::kindOf($slug, 'enquiry'));
        self::assertFalse(PluginPublicRoutes::allows('POST', '/api/v1/' . $slug . '/webhooks/enquiry/{key}'));
    }

    public function testAGoneAwayPluginTakesItsWebhooksWithIt(): void
    {
        PluginPublicRoutes::removeOwner($this->plugin);
        self::assertNotContains(['plugin' => $this->slug($this->plugin), 'form' => 'orders'], PluginPublicRoutes::forms());
        $this->assertRefused(401, $this->call());
    }

    // --- A good call -----------------------------------------------------------------

    public function testAGoodCallReachesTheHandlerAsTheKeysWorkspace(): void
    {
        $response = $this->call();

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(1, $this->seen()['tenant_context']);
        self::assertSame(1, $this->seen()['public_webhook']->tenantId);
        self::assertSame($this->slug($this->plugin), $this->seen()['public_webhook']->plugin);
        self::assertSame('orders', $this->seen()['public_webhook']->name);
        // The raw body reaches the handler untouched, for its signature check.
        self::assertSame('{"order":"A-1"}', $this->seen()['body']);
        self::assertArrayNotHasKey('access-control-allow-origin', array_change_key_case($response->getHeaders()));
    }

    public function testEachWorkspacesAddressRunsAsThatWorkspace(): void
    {
        $cafe = $this->issue(2, $this->slug($this->plugin), 'orders');

        self::assertSame(200, $this->call([], $cafe)->getStatusCode());
        self::assertSame(2, $this->seen()['tenant_context']);
        self::assertSame(2, $this->seen()['public_webhook']->tenantId);

        $GLOBALS['__public_webhook_seen'] = [];
        self::assertSame(200, $this->call()->getStatusCode());
        self::assertSame(1, $this->seen()['tenant_context']);
    }

    public function testCookiesAndCredentialsAreGoneAndNoCookieIsSet(): void
    {
        $_COOKIE = ['access_token' => 'a-real-session'];
        $_SERVER['HTTP_COOKIE'] = 'access_token=a-real-session';

        $response = $this->call(['Cookie' => 'access_token=a-real-session', 'Authorization' => 'Bearer a-real-token']);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame([], $_COOKIE);
        $headers = array_change_key_case($this->seen()['headers']);
        self::assertArrayNotHasKey('cookie', $headers);
        self::assertArrayNotHasKey('authorization', $headers);
        self::assertArrayNotHasKey('set-cookie', array_change_key_case($response->getHeaders()));
    }

    // --- Refusals: wrong, revoked and other-workspace keys -------------------------------

    public function testAWrongKeyIsRefused(): void
    {
        $this->assertRefused(404, $this->call([], str_repeat('a', 64)));
        $this->assertRefused(404, $this->call([], 'not-a-key'));
        // One character off a real key.
        $this->assertRefused(404, $this->call([], substr($this->key, 0, -1) . ($this->key[63] === '0' ? '1' : '0')));
        // A key with no route behind it at all: not even matched.
        $this->assertRefused(401, $this->through($this->post($this->hookPath(''))));
    }

    public function testARevokedKeyIsRefused(): void
    {
        $id = (int) $this->scalar('SELECT MAX(id) FROM public_form_keys');
        self::assertSame(200, $this->call()->getStatusCode());
        $GLOBALS['__public_webhook_seen'] = [];

        self::assertTrue($this->keys->revoke(1, $id, null));

        $this->assertRefused(404, $this->call());
    }

    public function testAnotherWorkspaceCannotRevokeOrReachThisWorkspacesKey(): void
    {
        $id = (int) $this->scalar('SELECT MAX(id) FROM public_form_keys');
        // Example Cafe cannot revoke Example Bakery's key, or read it.
        self::assertFalse($this->keys->revoke(2, $id, null));
        self::assertNull($this->keys->findForTenant(2, $id));
        self::assertSame(200, $this->call()->getStatusCode());
        self::assertSame(1, $this->seen()['tenant_context']);
    }

    public function testAKeyForAnotherPluginOrAnotherNameIsRefused(): void
    {
        // The other plugin's own key for a webhook of the same name.
        $this->assertRefused(404, $this->call([], $this->issue(1, $this->slug($this->other), 'orders')));
        // This plugin's key for another of its routes: a form's key opens no webhook.
        $this->assertRefused(404, $this->call([], $this->issue(1, $this->slug($this->plugin), 'enquiry')));
        $this->assertRefused(404, $this->call([], $this->issue(1, $this->slug($this->plugin), 'stock')));
    }

    public function testAWebhookKeyOpensNothingElse(): void
    {
        $slug = $this->slug($this->plugin);
        // The same key on the other plugin's identical address.
        $this->assertRefused(404, $this->through($this->post('/api/v1/' . $this->slug($this->other) . '/webhooks/orders/' . $this->key, [], '{}')));
        // On this plugin's other webhook.
        $this->assertRefused(404, $this->call([], $this->key, 'stock'));
        // On this plugin's form, where it would need to be a form's key.
        $gate = $this->gate();
        $form = $this->post('/api/v1/' . $slug . '/forms/enquiry/' . $this->key, ['Content-Type' => 'application/json', 'Origin' => 'https://instance-wide.example.test'], '{}');
        self::assertSame(404, $this->runThrough($gate, $form)->getStatusCode());
        self::assertSame([], $GLOBALS['__public_webhook_seen']);
    }

    public function testSpoofingTheWorkspaceChangesNothing(): void
    {
        $cafe = $this->issue(2, $this->slug($this->plugin), 'orders');
        $_GET = ['tenant' => '1', 'tenant_id' => '1'];
        $response = $this->call(['X-Tenant-Id' => '1', 'Host' => 'example-bakery.whity.test'], $cafe, 'orders', '{"tenant_id":1}');
        $_GET = [];

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(2, $this->seen()['tenant_context']);
        self::assertSame(2, $this->seen()['public_webhook']->tenantId);
        self::assertArrayNotHasKey('x-tenant-id', array_change_key_case($this->seen()['headers']));
    }

    public function testWithoutTheGateTheHandlerNeverRuns(): void
    {
        // Straight to the router's handler, as if the gate were missing: no workspace, no run.
        $request = $this->post($this->hookPath($this->key), ['Content-Type' => 'application/json'], '{}');
        $route = $this->router->match($request);
        self::assertNotNull($route);
        $this->assertRefused(404, ($route['handler'])($request, $route['params']));

        // And the tenant middleware alone does not admit it.
        self::assertFalse(PluginPublicRoutes::admits($request, $this->router, $this->hookPath($this->key)));
    }

    public function testAnUndeclaredRouteOfTheSameShapeStillNeedsSignIn(): void
    {
        $key = $this->issue(1, $this->slug($this->plugin), 'private');
        $this->assertRefused(401, $this->call([], $key, 'private'));
    }

    public function testAGetIsNotAdmitted(): void
    {
        $this->assertRefused(401, $this->through(new Request('GET', $this->hookPath($this->key), [], '')));
    }

    public function testAPreflightGetsNothingThatOpensItToAPage(): void
    {
        $response = $this->gate()->preflight(new Request('OPTIONS', $this->hookPath($this->key), ['Origin' => 'https://instance-wide.example.test'], ''));

        self::assertNotNull($response);
        self::assertSame(204, $response->getStatusCode());
        self::assertArrayNotHasKey('access-control-allow-origin', array_change_key_case($response->getHeaders()));
        self::assertTrue($this->gate()->ownsCors($this->post($this->hookPath($this->key))));
    }

    public function testAnOversizedBodyIsRefusedBeforeTheKey(): void
    {
        $body = str_repeat('x', PublicFormGate::MAX_WEBHOOK_BODY_BYTES + 1);
        $this->assertRefused(413, $this->call([], str_repeat('a', 64), 'orders', $body));
    }

    public function testOneAddressHitsItsLimitBeforeTheKeyIsLookedAt(): void
    {
        $bucket = 'pluginwebhook:ip:' . $this->slug($this->plugin) . ':orders:203.0.113.7';
        for ($i = 0; $i < PublicFormGate::WEBHOOK_IP_MAX; $i++) {
            $this->store->increment($bucket, PublicFormGate::WINDOW_SECONDS);
        }
        $ip = ['X-Whity-Client-Ip' => '203.0.113.7'];

        $this->assertRefused(429, $this->call($ip));
        $this->assertRefused(429, $this->call($ip, str_repeat('a', 64)));
        self::assertSame(200, $this->call(['X-Whity-Client-Ip' => '203.0.113.8'])->getStatusCode());
    }

    public function testTheCeilingHoldsAcrossAddressesAndOnlyForItsWorkspace(): void
    {
        $cafe = $this->issue(2, $this->slug($this->plugin), 'orders');
        $bucket = 'pluginwebhook:webhook:1:' . $this->slug($this->plugin) . ':orders';
        for ($i = 0; $i < PublicFormGate::WEBHOOK_MAX - 1; $i++) {
            $this->store->increment($bucket, PublicFormGate::WINDOW_SECONDS);
        }

        self::assertSame(200, $this->call(['X-Whity-Client-Ip' => '198.51.100.1'])->getStatusCode());
        $GLOBALS['__public_webhook_seen'] = [];
        $this->assertRefused(429, $this->call(['X-Whity-Client-Ip' => '198.51.100.2']));
        // Example Cafe's calls are not held up by Example Bakery's.
        self::assertSame(200, $this->call(['X-Whity-Client-Ip' => '198.51.100.3'], $cafe)->getStatusCode());
        self::assertSame(2, $this->seen()['tenant_context']);
    }

    public function testAThrowingHandlerDoesNotQuarantineThePlugin(): void
    {
        $response = $this->call([], null, 'orders', '{"throw":true}');
        self::assertSame(500, $response->getStatusCode());
        // An anonymous caller can't switch the plugin off: the next call still runs.
        $GLOBALS['__public_webhook_seen'] = [];
        for ($i = 0; $i < 10; $i++) {
            $this->call([], null, 'orders', '{"throw":true}');
        }
        self::assertSame(200, $this->call()->getStatusCode());
    }

    // --- Helpers ---------------------------------------------------------------------

    private function assertRefused(int $status, Response $response): void
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        self::assertSame([], $GLOBALS['__public_webhook_seen'], 'A refusal must never reach the handler');
    }

    /** @return array<string, mixed> */
    private function seen(): array
    {
        return $GLOBALS['__public_webhook_seen'];
    }

    private function issue(int $tenantId, string $plugin, string $name): string
    {
        return (string) $this->keys->issue($tenantId, $plugin, $name, 'Point of sale', [], null)['key'];
    }

    private function slug(string $name): string
    {
        return strtolower($name);
    }

    private function hookPath(string $key, string $name = 'orders'): string
    {
        return '/api/v1/' . $this->slug($this->plugin) . '/webhooks/' . $name . '/' . $key;
    }

    /** @param array<string, string> $headers */
    private function post(string $path, array $headers = [], string $body = ''): Request
    {
        return new Request('POST', $path, $headers, $body);
    }

    private function gate(): PublicFormGate
    {
        return new PublicFormGate(
            $this->router,
            $this->keys,
            $this->store,
            $this->bot,
            static fn (): array => ['https://instance-wide.example.test'],
            false,
        );
    }

    /** @param array<string, string> $headers */
    private function call(array $headers = [], ?string $key = null, string $name = 'orders', string $body = '{"order":"A-1"}'): Response
    {
        return $this->through($this->post($this->hookPath($key ?? $this->key, $name), $headers + ['Content-Type' => 'application/json'], $body));
    }

    private function through(Request $request): Response
    {
        return $this->runThrough($this->gate(), $request);
    }

    /**
     * Through the real gate, CSRF guard and tenant middleware into the router's
     * handler. Each call starts as a new request does, with no workspace.
     */
    private function runThrough(PublicFormGate $gate, Request $request): Response
    {
        TenantContext::reset();
        $csrf = new CsrfGuard();

        return $gate->handle($request, fn ($r) => $csrf->handle($r, fn ($r) => $this->tenantMiddleware->handle($r, function ($r): Response {
            $route = $this->router->match($r);
            if ($route === null) {
                return Response::error('Not Found', 404);
            }

            return ($route['handler'])($r, $route['params']);
        })));
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    private function writePlugin(string $name): void
    {
        $slug = $this->slug($name);
        mkdir($this->dir . '/' . $name, 0755, true);
        $source = <<<'PHP'
<?php
declare(strict_types=1);
namespace __NAME__;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\PublicWebhook;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface
{
    public function getName(): string    { return '__NAME__'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array
    {
        $ok = function (Request $r): Response {
            if (str_contains($r->getBody(), '"throw"')) {
                throw new \RuntimeException('bad input');
            }
            $GLOBALS['__public_webhook_seen'] = [
                'tenant_context' => TenantContext::getTenantId(),
                'public_webhook' => PublicWebhook::from($r),
                'headers' => $r->getHeaders(),
                'body' => $r->getBody(),
            ];
            return Response::json(['received' => true])->withHeaders(['Set-Cookie' => 'session=x']);
        };
        return [
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/orders/{key}', 'handler' => $ok, 'public' => 'webhook'],
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/stock/{key}', 'handler' => $ok, 'public' => 'webhook'],
            // Not declared public: same shape, still private.
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/private/{key}', 'handler' => $ok],
            // A form, then a webhook that wants the form's name: the webhook stays private.
            ['method' => 'POST', 'path' => '/api/__SLUG__/forms/enquiry/{key}', 'handler' => $ok, 'public' => 'form'],
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/enquiry/{key}', 'handler' => $ok, 'public' => 'webhook'],
            // Refused: a permission, a role, a bad name, and a value that isn't 'webhook'.
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/gated/{key}', 'handler' => $ok, 'public' => 'webhook', 'requiredPermission' => '__SLUG__:write'],
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/roled/{key}', 'handler' => $ok, 'public' => 'webhook', 'requiredRole' => 'admin'],
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/Bad_Name/{key}', 'handler' => $ok, 'public' => 'webhook'],
            ['method' => 'POST', 'path' => '/api/__SLUG__/webhooks/typo/{key}', 'handler' => $ok, 'public' => 'webhooks'],
        ];
    }
    public function getPermissions(): array { return ['__SLUG__:write']; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
}
PHP;
        file_put_contents($this->dir . '/' . $name . '/Plugin.php', str_replace(['__NAME__', '__SLUG__'], [$name, $slug], $source));
    }
}
