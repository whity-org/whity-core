<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Plugin\PluginPublicRoutes;
use Whity\Core\Plugin\Trust\CodePluginVerification;
use Whity\Core\Plugin\Trust\SignInExchangeTrust;
use Whity\Core\PluginLoader;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\CsrfGuard;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\Middleware\SignInExchangeGate;
use Whity\Sdk\Http\Response;

/**
 * A plugin's sign-in exchange, `'public' => 'token'` (WHIT-1810, issue 3033),
 * through the real gate, CSRF guard, tenant middleware, plugin loader and
 * migration-built schema.
 *
 * The handler records what it saw, so "never reaches the handler" is checked on
 * every refusal.
 */
final class SignInExchangeRouteRealEngineTest extends TestCase
{
    private const LIMIT = 3;

    private PDO $pdo;
    private string $dir;
    private string $plugin;
    private string $slug;
    private Router $router;
    private EnforceTenantIsolation $tenantMiddleware;
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $logged;

    protected function setUp(): void
    {
        PluginPublicRoutes::reset();
        TenantContext::reset();
        $GLOBALS['__exchange_seen'] = [];
        $_GET = [];

        $this->pdo = SchemaFromMigrations::make();
        $this->dir = sys_get_temp_dir() . '/whity_exchange_' . bin2hex(random_bytes(4));
        $this->plugin = 'Exch' . bin2hex(random_bytes(4));
        $this->slug = strtolower($this->plugin);
        $this->writePlugin();

        $this->logged = new \ArrayObject();
        $logger = new class ($this->logged) extends AbstractLogger {
            /** @param \ArrayObject<int, string> $lines */
            public function __construct(private readonly \ArrayObject $lines)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines->append($message . ' ' . json_encode($context));
            }
        };

        $this->router = new Router('/v1');
        $this->router->register('POST', '/api/' . $this->slug . '/auth/taken', static fn (): Response => Response::json(['core' => true]));
        (new PluginLoader($this->dir, $this->router, new PermissionRegistry(), new HookManager(), $logger))->load();
        $this->tenantMiddleware = new EnforceTenantIsolation(new JwtParser(str_repeat('k', 40)), null, null, $this->router);
    }

    protected function tearDown(): void
    {
        PluginPublicRoutes::reset();
        TenantContext::reset();
        RoleChecker::clearCache();
        @unlink($this->dir . '/' . $this->plugin . '/Plugin.php');
        @rmdir($this->dir . '/' . $this->plugin);
        @rmdir($this->dir);
        unset($GLOBALS['__exchange_seen']);
        $_GET = [];
        $_COOKIE = [];
    }

    // --- The route's shape ---------------------------------------------------------

    /** @return iterable<string, array{string, string, mixed, mixed, mixed}> */
    public static function refusedDeclarations(): iterable
    {
        yield 'GET' => ['GET', '/auth/token', null, null, 5];
        yield 'PUT' => ['PUT', '/auth/token', null, null, 5];
        yield 'not under auth' => ['POST', '/token', null, null, 5];
        yield 'a parameter' => ['POST', '/auth/{provider}', null, null, 5];
        yield 'a deeper path' => ['POST', '/auth/a/b', null, null, 5];
        yield 'a bad name' => ['POST', '/auth/Bad_Name', null, null, 5];
        yield 'a trailing newline' => ['POST', "/auth/token\n", null, null, 5];
        yield 'a permission' => ['POST', '/auth/token', 'x:write', null, 5];
        yield 'a role' => ['POST', '/auth/token', null, 'admin', 5];
        yield 'no limit' => ['POST', '/auth/token', null, null, null];
        yield 'a limit of zero' => ['POST', '/auth/token', null, null, 0];
        yield 'a limit that is text' => ['POST', '/auth/token', null, null, '5'];
        yield 'a limit above the most' => ['POST', '/auth/token', null, null, PluginPublicRoutes::TOKEN_MAX_PER_MINUTE + 1];
    }

    #[DataProvider('refusedDeclarations')]
    public function testAnyOtherDeclarationIsRefused(string $method, string $tail, mixed $permission, mixed $role, mixed $limit): void
    {
        self::assertNotNull(PluginPublicRoutes::tokenRefusal('Example', $method, '/api/example' . $tail, $permission, $role, $limit));
    }

    public function testOnlyThePluginsOwnPathIsAccepted(): void
    {
        self::assertNull(PluginPublicRoutes::tokenRefusal('Example', 'POST', '/api/example/auth/token', null, null, 5));
        self::assertNotNull(PluginPublicRoutes::tokenRefusal('Other', 'POST', '/api/example/auth/token', null, null, 5));
        self::assertNotNull(PluginPublicRoutes::tokenRefusal('Example', 'POST', '/api/auth/token', null, null, 5));
        self::assertNotNull(PluginPublicRoutes::tokenRefusal('Example', 'POST', '/api/login', null, null, 5));
    }

    public function testTheLoaderDoesNotRegisterABadDeclaration(): void
    {
        foreach (['nolimit', 'high'] as $name) {
            self::assertNull($this->router->match($this->post($name)), $name);
        }
        self::assertTrue(PluginPublicRoutes::allows('POST', $this->path('token')));
        self::assertFalse(PluginPublicRoutes::allows('GET', $this->path('token')));
    }

    public function testARouteCoreAlreadyHasStaysCores(): void
    {
        self::assertFalse(PluginPublicRoutes::allows('POST', $this->path('taken')));
        $this->assertRefused(401, $this->call('taken'));
    }

    // --- A good call -----------------------------------------------------------------

    public function testACallWithoutASessionReachesTheHandler(): void
    {
        $response = $this->call();

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame('{"code":"one-time"}', $this->seen()['body']);
        self::assertNull($this->seen()['tenant']);
        self::assertNull($this->seen()['user']);
        $headers = array_change_key_case($response->getHeaders());
        self::assertSame('no-store', $headers['cache-control']);
        self::assertArrayNotHasKey('set-cookie', $headers);
    }

    public function testNothingThatIdentifiesAnybodyReachesTheHandler(): void
    {
        $_COOKIE = ['access_token' => 'a-real-session'];
        $response = $this->call('token', ['Cookie' => 'access_token=a-real-session', 'Authorization' => 'Bearer x', 'X-Tenant-Id' => '1']);

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame([], $_COOKIE);
        self::assertSame([], array_intersect(['cookie', 'authorization', 'x-tenant-id'], array_keys(array_change_key_case($this->seen()['headers']))));
        self::assertNull($this->seen()['tenant']);
    }

    // --- Refusals ---------------------------------------------------------------------

    public function testARouteThatDidNotAskStaysPrivate(): void
    {
        $this->assertRefused(401, $this->call('private'));
    }

    public function testOnlyThePostIsOpen(): void
    {
        $this->assertRefused(401, $this->through(new Request('GET', $this->path('token'), [], '')));
    }

    public function testWithoutTheGateNothingOpensIt(): void
    {
        $this->assertRefused(401, $this->tenantMiddleware->handle($this->post('token'), fn (Request $r): Response => $this->dispatch($r)));
        // Even past the tenant middleware, the handler's own wrapper refuses.
        $this->assertRefused(404, $this->dispatch($this->post('token')));
    }

    public function testTheLimitIsPerAddressAndHolds(): void
    {
        for ($i = 0; $i < self::LIMIT; $i++) {
            self::assertSame(200, $this->call()->getStatusCode());
        }
        $GLOBALS['__exchange_seen'] = [];
        $limited = $this->call();

        $this->assertRefused(429, $limited);
        self::assertArrayHasKey('retry-after', array_change_key_case($limited->getHeaders()));
    }

    public function testTheLimitCountsTheAddressTheServerChecked(): void
    {
        // The header is believed only from a trusted proxy, so changing it gains nothing.
        for ($i = 0; $i <= self::LIMIT; $i++) {
            $request = $this->post('token', [ClientIp::HEADER => '203.0.113.' . $i]);
            ClientIp::authenticate($request, ['REMOTE_ADDR' => '198.51.100.7'], ['APP_ENV' => 'production']);
            $GLOBALS['__exchange_seen'] = [];
            $response = $this->through($request);
        }

        $this->assertRefused(429, $response);
    }

    public function testOneIpv6NetworkIsOneVisitor(): void
    {
        for ($i = 0; $i < self::LIMIT; $i++) {
            self::assertSame(200, $this->call('token', [ClientIp::HEADER => '2001:db8:1:1::' . $i])->getStatusCode());
        }
        self::assertSame(200, $this->call('token', [ClientIp::HEADER => '2001:db8:1:2::1'])->getStatusCode());
        $GLOBALS['__exchange_seen'] = [];
        $this->assertRefused(429, $this->call('token', [ClientIp::HEADER => '2001:db8:1:1:ffff::9']));
    }

    public function testRefusedCallsCountTowardsTheLimit(): void
    {
        for ($i = 0; $i < self::LIMIT; $i++) {
            $this->assertRefused(415, $this->call('token', ['Content-Type' => 'text/plain']));
        }
        $this->assertRefused(429, $this->call());
    }

    public function testOnlySmallJsonWithNothingInTheAddressIsAccepted(): void
    {
        $this->assertRefused(415, $this->call('token', ['Content-Type' => 'application/x-www-form-urlencoded']));
        $this->assertRefused(413, $this->call('token', [], '{"a":"' . str_repeat('a', SignInExchangeGate::MAX_BODY_BYTES) . '"}'));
        $_GET = ['code' => 'one-time'];
        $this->assertRefused(400, $this->call());
    }

    public function testAnotherSitesPageIsRefusedAndThisSiteIsNot(): void
    {
        $this->assertRefused(403, $this->call('token', ['Origin' => 'https://elsewhere.example.test', 'Host' => 'whity.example.test']));
        $this->assertRefused(403, $this->call('token', ['Origin' => 'null', 'Host' => 'whity.example.test']));
        self::assertSame(200, $this->call('token', ['Origin' => 'https://whity.example.test', 'Host' => 'whity.example.test'])->getStatusCode());
    }

    // --- Which plugins ------------------------------------------------------------------

    public function testAStorePluginNeedsALiveMark(): void
    {
        $this->install('store');
        $this->assertRefused(403, $this->call());

        $this->pdo->exec("INSERT INTO plugin_version_marks (plugin_name, version, package_sha256, manifest_hash, source, attestation, granted_at)
            VALUES ('{$this->plugin}', '1.0.0', '" . str_repeat('a', 64) . "', 'm', 'whity', '{}', CURRENT_TIMESTAMP)");
        self::assertSame(200, $this->call()->getStatusCode());

        // Withdrawn: the next call is refused, with no reload.
        $GLOBALS['__exchange_seen'] = [];
        $this->pdo->exec('UPDATE plugin_version_marks SET revoked_at = CURRENT_TIMESTAMP');
        $this->assertRefused(403, $this->call());
    }

    public function testAPluginTheOperatorUploadedMay(): void
    {
        $this->install('upload');
        self::assertSame(200, $this->call()->getStatusCode());
    }

    public function testAStorePluginCannotGetInUnderAnotherName(): void
    {
        $this->install('store');
        $trust = new SignInExchangeTrust($this->pdo, new CodePluginVerification($this->pdo));

        self::assertFalse($trust->allows('Whity Sign-in', $this->plugin));
        self::assertFalse($trust->allows($this->plugin, 'Something'));
        self::assertTrue($trust->allows('Shipped', 'Shipped'));
    }

    /** A plugin of one file shares its namespace with every other, so the file's name is what identifies it. */
    public function testAOneFileStorePluginCannotGetInUnderAnotherName(): void
    {
        $this->install('store');
        $renamed = 'Other' . bin2hex(random_bytes(4));
        $file = $this->dir . '/' . $this->plugin . '.php';
        $source = str_replace(
            ['namespace ' . $this->plugin . ';', 'final class Plugin ', "return '" . $this->plugin . "';", '/api/' . $this->slug . '/'],
            ['namespace Whity\\Plugins;', 'final class ' . $this->plugin . ' ', "return '" . $renamed . "';", '/api/' . strtolower($renamed) . '/'],
            (string) file_get_contents($this->dir . '/' . $this->plugin . '/Plugin.php')
        );
        @unlink($this->dir . '/' . $this->plugin . '/Plugin.php');
        @rmdir($this->dir . '/' . $this->plugin);
        file_put_contents($file, $source);

        try {
            $this->router = new Router('/v1');
            (new PluginLoader($this->dir, $this->router, new PermissionRegistry(), new HookManager()))->load();
            $this->slug = strtolower($renamed);
            self::assertTrue(PluginPublicRoutes::allows('POST', $this->path('token')));
            $this->assertRefused(403, $this->call());
        } finally {
            @unlink($file);
        }
    }

    public function testWhenTheCheckFailsTheCallIsRefused(): void
    {
        $gate = new SignInExchangeGate($this->router, new DatabaseSharedStore($this->pdo), static fn (): bool => throw new \RuntimeException('down'), static fn (): array => []);
        $this->assertRefused(503, $this->through($this->post('token'), $gate));
    }

    // --- Nothing secret is kept ---------------------------------------------------------

    public function testAThrowingHandlerLeavesNoCodeInTheLogOrTheAnswer(): void
    {
        $response = $this->call('boom', [], '{"code":"very-secret-code"}');

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('very-secret-code', $response->getBody());
        $log = implode("\n", $this->logged->getArrayCopy());
        self::assertStringContainsString('sign-in exchange', $log);
        self::assertStringNotContainsString('very-secret-code', $log);
    }

    public function testAServerErrorsOwnTextIsReplaced(): void
    {
        $response = $this->call('five', [], '{"code":"very-secret-code"}');

        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('very-secret-code', $response->getBody());
    }

    // --- Helpers --------------------------------------------------------------------------

    private function path(string $name): string
    {
        return '/api/v1/' . $this->slug . '/auth/' . $name;
    }

    /** @param array<string, string> $headers */
    private function post(string $name, array $headers = [], string $body = '{"code":"one-time"}'): Request
    {
        return new Request('POST', $this->path($name), $headers + ['Content-Type' => 'application/json'], $body);
    }

    /** @param array<string, string> $headers */
    private function call(string $name = 'token', array $headers = [], string $body = '{"code":"one-time"}'): Response
    {
        return $this->through($this->post($name, $headers, $body));
    }

    private function through(Request $request, ?SignInExchangeGate $gate = null): Response
    {
        $gate ??= new SignInExchangeGate(
            $this->router,
            new DatabaseSharedStore($this->pdo),
            (new SignInExchangeTrust($this->pdo, new CodePluginVerification($this->pdo)))->allows(...),
            static fn (): array => ['https://allowed.example.test'],
        );
        $csrf = new CsrfGuard();

        return $gate->handle($request, fn ($r) => $csrf->handle($r, fn ($r2) => $this->tenantMiddleware->handle($r2, fn ($r3) => $this->dispatch($r3))));
    }

    private function dispatch(Request $request): Response
    {
        $route = $this->router->match($request);

        return $route === null ? Response::error('Not Found', 404) : ($route['handler'])($request, $route['params']);
    }

    private function assertRefused(int $status, Response $response): void
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        self::assertSame([], $GLOBALS['__exchange_seen'], 'The handler must not have run');
    }

    /** @return array<string, mixed> */
    private function seen(): array
    {
        return $GLOBALS['__exchange_seen'];
    }

    private function install(string $source): void
    {
        $this->pdo->prepare(
            "INSERT INTO plugin_installs (plugin_name, source, version, package_sha256, permissions, outside_domains, installed_at, updated_at)
             VALUES (?, ?, '1.0.0', ?, '[]', '[]', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        )->execute([$this->plugin, $source, str_repeat('a', 64)]);
    }

    private function writePlugin(): void
    {
        $source = <<<'PHP'
<?php
declare(strict_types=1);
namespace __NAME__;

use Whity\Core\Tenant\TenantContext;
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
            $GLOBALS['__exchange_seen'] = ['body' => $r->getBody(), 'headers' => $r->getHeaders(), 'tenant' => TenantContext::getTenantId(), 'user' => $r->user ?? null];
            return (Response::json(['token' => 't']))->withHeaders(['Set-Cookie' => 'a=b', 'cache-control' => 'public']);
        };
        $boom = function (Request $r): Response { throw new \RuntimeException('bad code ' . $r->getBody()); };
        $five = fn (Request $r): Response => Response::error('upstream said ' . $r->getBody(), 502);
        $at = '/api/__SLUG__/auth/';
        return [
            ['method' => 'POST', 'path' => $at . 'token', 'handler' => $ok, 'public' => 'token', 'rateLimit' => 3],
            ['method' => 'POST', 'path' => $at . 'boom', 'handler' => $boom, 'public' => 'token', 'rateLimit' => 3],
            ['method' => 'POST', 'path' => $at . 'five', 'handler' => $five, 'public' => 'token', 'rateLimit' => 3],
            ['method' => 'POST', 'path' => $at . 'nolimit', 'handler' => $ok, 'public' => 'token'],
            ['method' => 'POST', 'path' => $at . 'high', 'handler' => $ok, 'public' => 'token', 'rateLimit' => 61],
            ['method' => 'POST', 'path' => $at . 'taken', 'handler' => $ok, 'public' => 'token', 'rateLimit' => 3],
            ['method' => 'POST', 'path' => $at . 'private', 'handler' => $ok],
        ];
    }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
}
PHP;
        mkdir($this->dir . '/' . $this->plugin, 0755, true);
        file_put_contents($this->dir . '/' . $this->plugin . '/Plugin.php', str_replace(['__NAME__', '__SLUG__'], [$this->plugin, $this->slug], $source));
    }
}
