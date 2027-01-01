<?php
declare(strict_types=1);
namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\BrandingApiHandler;
use Whity\Auth\JwtParser;
use Whity\Core\Branding\BrandingAssetValidator;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\SvgSanitizer;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\LocalStorageDriver;

/**
 * Real-engine integration tests for GET /api/v1/branding (Task 3.1).
 *
 * Drives the REAL BrandingApiHandler + BrandingService + repositories against
 * the full migration-built schema on in-memory SQLite. Proves:
 *  - Tenant resolves by exact custom branding_host
 *  - Tenant resolves by slug subdomain of the configured base domain
 *  - Unknown host falls back to global
 *  - Authenticated TenantContext overrides host-based resolution
 *  - Only branding fields are exposed (support_email and other settings never leak)
 *  - A signed-in caller's token names the tenant even though the public route
 *    runs without TenantContext, and the answer is never cached (#1716)
 */
final class BrandingApiRealEngineTest extends TestCase
{
    private PDO $pdo;
    private const JWT_SECRET = 'branding-test-secret-0123456789abcdef';

    private BrandingApiHandler $handler;
    private BrandingService $branding;
    private HostResolver $hostResolver;
    private SettingsService $settings;
    private string $root;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->root = sys_get_temp_dir() . '/branding-http-' . bin2hex(random_bytes(6));
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, branding_host) VALUES (1, 'Acme', 'acme', 'app.acme.com')");
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setGlobal('site_name', 'Platform');
        $settings->setTenant(1, 'site_name', 'Acme');
        $settings->setTenant(1, 'support_email', 'secret@acme.com'); // must NOT leak
        $this->settings = $settings;
        $branding = new BrandingService($settings, new LocalStorageDriver($this->root), new BrandingAssetValidator(new SvgSanitizer()));
        $hostResolver = new HostResolver(new TenantHostRepository($this->pdo), 'whity.app');
        $this->branding = $branding;
        $this->hostResolver = $hostResolver;
        $this->handler = new BrandingApiHandler($branding, $hostResolver, null);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** @param array<string, string> $headers */
    private function req(string $path, array $headers = []): Request
    {
        return new Request('GET', $path, $headers, '');
    }

    public function testResolvesByCustomHostAndOmitsOtherSettings(): void
    {
        $res = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'app.acme.com']));
        self::assertSame(200, $res->getStatusCode());
        $body = json_decode($res->getBody(), true);
        self::assertSame('Acme', $body['data']['siteName']);
        self::assertSame(['siteName', 'logoWideUrl', 'logoSquareUrl', 'faviconUrl', 'mainColor', 'theme', 'installable', 'builtOnWhity', 'currency', 'themeHigh', 'homePath', 'backToProduct', 'credit', 'logoWideDarkUrl', 'logoSquareDarkUrl', 'logoWideSize', 'productName', 'workspaceSite', 'workspaceSiteName'], array_keys($body['data']));
        self::assertStringNotContainsString('secret@acme.com', $res->getBody());
    }

    public function testResolvesBySlugSubdomain(): void
    {
        $res = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'acme.whity.app']));
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('Acme', json_decode($res->getBody(), true)['data']['siteName']);
    }

    /** WHIT-2180: the browser asks before anybody is signed in, and a session elsewhere changes nothing. */
    public function testItSaysWhetherTheAddressIsAWorkspacesOwnSite(): void
    {
        $asked = fn (string $host): mixed => json_decode($this->handler->get($this->req('/api/v1/branding', ['Host' => $host]))->getBody(), true)['data']['workspaceSite'];

        self::assertTrue($asked('app.acme.com'));
        self::assertTrue($asked('acme.whity.app:443'));
        self::assertFalse($asked('whity.app'));
        TenantContext::setTenantId(1);
        self::assertFalse($asked('whity.app'));
    }

    /** WHIT-2180: the name of the workspace whose site it is: never the installation's, nor the signed-in person's own. */
    public function testItNamesTheWorkspaceWhoseSiteTheAddressIs(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Example Bakery', 'example-bakery')");
        $handler = new BrandingApiHandler($this->branding, $this->hostResolver, null, new TenantHostRepository($this->pdo));
        $asked = fn (string $host): mixed => json_decode($handler->get($this->req('/api/v1/branding', ['Host' => $host]))->getBody(), true)['data'];

        self::assertSame('Acme', $asked('app.acme.com')['workspaceSiteName']);
        self::assertSame('Platform', $asked('example-bakery.whity.app')['siteName'], 'it set no site name of its own');
        self::assertSame('Example Bakery', $asked('example-bakery.whity.app')['workspaceSiteName']);
        self::assertNull($asked('whity.app')['workspaceSiteName']);

        TenantContext::setTenantId(1);
        self::assertSame('Example Bakery', $asked('example-bakery.whity.app')['workspaceSiteName']);
        self::assertNull($asked('whity.app')['workspaceSiteName']);
    }

    public function testUnknownHostFallsBackToGlobal(): void
    {
        $res = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'whity.app']));
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('Platform', json_decode($res->getBody(), true)['data']['siteName']);
    }

    public function testAuthenticatedTenantWins(): void
    {
        TenantContext::setTenantId(1);
        // Host says global, but JWT context overrides to tenant 1
        $res = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'whity.app']));
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('Acme', json_decode($res->getBody(), true)['data']['siteName']);
    }

    public function testASignedInAnswerIsNeverKept(): void
    {
        // #1716: the answer depends on who asks, so a cached copy (the browser
        // kept one for 60s) showed the old colour after a save, and a shared
        // cache could hand one tenant's branding to another's reader.
        $res = $this->tokenAware()->get($this->req('/api/v1/branding', [
            'Host' => 'whity.app',
            'Cookie' => 'access_token=' . $this->tokenFor(1),
        ]));
        self::assertSame(200, $res->getStatusCode());
        $headers = $res->getHeaders();
        self::assertSame('no-store', $headers['cache-control'] ?? null);
        self::assertStringContainsString('Cookie', $headers['vary'] ?? '');
        self::assertNotSame('', $headers['etag'] ?? '');
    }

    public function testAnAnonymousAnswerIsKeptButCheckedEveryTime(): void
    {
        // WHIT-1597: an anonymous answer depends only on the host, so a copy
        // may be kept, but it is revalidated on every use (no-cache), so a
        // saved colour shows on the very next request (#1716 stays fixed).
        $first = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'app.acme.com']));
        $headers = $first->getHeaders();
        self::assertSame('public, no-cache', $headers['cache-control'] ?? null);
        self::assertStringContainsString('Host', $headers['vary'] ?? '');
        $etag = $headers['etag'] ?? '';
        self::assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $etag);

        // The same branding: 304, no body.
        $again = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'app.acme.com', 'If-None-Match' => $etag]));
        self::assertSame(304, $again->getStatusCode());
        self::assertSame('', $again->getBody());
        self::assertSame($etag, $again->getHeaders()['etag'] ?? null);

        // A colour saved: a new ETag and the new answer.
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');
        $changed = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'app.acme.com', 'If-None-Match' => $etag]));
        self::assertSame(200, $changed->getStatusCode());
        self::assertNotSame($etag, $changed->getHeaders()['etag'] ?? null);
        self::assertSame('#00792f', json_decode($changed->getBody(), true)['data']['mainColor']);
    }

    public function testAHandleNamesTheWorkspaceWhoeverAsks(): void
    {
        // WHIT-1597: the apps ask by @handle on the instance's own address.
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');

        $res = $this->appAware()->get($this->req('/api/v1/branding?workspace=%40acme', ['Host' => 'whity.app']));
        self::assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getBody(), true)['data'];
        self::assertSame('Acme', $data['siteName']);
        self::assertSame('#00792f', $data['mainColor']);
        self::assertSame('acme', $data['handle']);
        self::assertSame('public, no-cache', $res->getHeaders()['cache-control'] ?? null);

        // A signed-in caller asking by handle gets the same, kept the same way:
        // the handle, not the session, names the workspace.
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Other', 'other')");
        $signedIn = $this->appAware()->get($this->req('/api/v1/branding?workspace=acme', [
            'Host' => 'whity.app',
            'Authorization' => 'Bearer ' . $this->tokenFor(2),
        ]));
        self::assertSame('Acme', json_decode($signedIn->getBody(), true)['data']['siteName']);
        self::assertSame($res->getHeaders()['etag'] ?? null, $signedIn->getHeaders()['etag'] ?? null);
    }

    public function testAfterSignInTheBearerNamesThePersonsCurrentWorkspace(): void
    {
        // WHIT-1598 (desktop): after sign-in the app asks with its bearer and
        // no handle, and gets the signed-in person's current workspace, with
        // the same app fields, never kept.
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');
        $res = $this->appAware()->get($this->req('/api/v1/branding', [
            'Host' => 'whity.app',
            'Authorization' => 'Bearer ' . $this->tokenFor(1),
        ]));
        self::assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getBody(), true)['data'];
        self::assertSame('acme', $data['handle']);
        self::assertSame('#00792f', $data['mainColor']);
        self::assertSame(['en' => 'Acme'], $data['names']);
        self::assertSame('no-store', $res->getHeaders()['cache-control'] ?? null);
        self::assertNotSame('', $res->getHeaders()['etag'] ?? '');
    }

    public function testAnUnknownHandleIsA404InPlainWords(): void
    {
        $res = $this->appAware()->get($this->req('/api/v1/branding?workspace=nobody-here', ['Host' => 'whity.app']));
        self::assertSame(404, $res->getStatusCode());
        self::assertStringContainsString('no workspace with that handle', $res->getBody());
        self::assertStringNotContainsString('Platform', $res->getBody());
    }

    /**
     * WHIT-1597, as live: the request is built the way public/index.php builds
     * it (`Request::fromGlobals()`, whose path has no query string; the query
     * is in `$_GET`) and dispatched through the real Router. Reading the path
     * alone answered every handle with the instance's look.
     */
    public function testAHandleIsReadFromTheQueryStringThroughTheRealRouter(): void
    {
        $router = new \Whity\Core\Router();
        $router->register('GET', '/api/branding', [$this->appAware(), 'get'], null, null, null);

        foreach (['nobody-here-xyz', '%40nobody-here-xyz'] as $handle) {
            $res = $this->dispatchLive($router, '/api/v1/branding?workspace=' . $handle);
            self::assertSame(404, $res->getStatusCode(), "workspace={$handle}: " . $res->getBody());
            self::assertStringNotContainsString('Platform', $res->getBody());
        }

        foreach (['acme', '%40acme', 'ACME'] as $handle) {
            $res = $this->dispatchLive($router, '/api/v1/branding?workspace=' . $handle);
            self::assertSame(200, $res->getStatusCode(), "workspace={$handle}: " . $res->getBody());
            $data = json_decode($res->getBody(), true)['data'];
            self::assertSame('Acme', $data['siteName'], "workspace={$handle} is Acme's look, not the instance's");
            self::assertSame('acme', $data['handle']);
        }

        // No handle: the host decides, as before.
        $res = $this->dispatchLive($router, '/api/v1/branding');
        self::assertSame(200, $res->getStatusCode());
        self::assertSame('Platform', json_decode($res->getBody(), true)['data']['siteName']);
    }

    /** Build the request from superglobals, as live, and dispatch it through `$router`. */
    private function dispatchLive(\Whity\Core\Router $router, string $uri): \Whity\Core\Response
    {
        $server = $_SERVER;
        $get = $_GET;
        try {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['REQUEST_URI'] = $uri;
            $_SERVER['HTTP_HOST'] = 'whity.app';
            parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);
            $_GET = $query;

            $request = Request::fromGlobals();
            self::assertSame((string) parse_url($uri, PHP_URL_PATH), $request->getPath(), 'Live, the path carries no query string');
            $match = $router->match($request);
            self::assertNotNull($match, "No route for {$uri}");

            $response = ($match['handler'])($request, $match['params']);
            self::assertInstanceOf(\Whity\Core\Response::class, $response);

            return $response;
        } finally {
            $_SERVER = $server;
            $_GET = $get;
        }
    }

    public function testTheAppsGetTheNameInEachLanguageAndTheIcon(): void
    {
        // A workspace without its own product name: its name and its other-
        // language names (#821), never the instance's product name.
        $this->pdo->exec("INSERT INTO tenants (id, name, slug, name_language) VALUES (3, 'مخبز المثال', 'bakery', 'ar')");
        (new \Whity\Core\i18n\LocalizedTexts($this->pdo))->replace(3, 'tenant', 3, ['en' => 'Example Bakery']);

        $data = json_decode($this->appAware()->get($this->req('/api/v1/branding?workspace=bakery'))->getBody(), true)['data'];
        self::assertSame(['ar' => 'مخبز المثال', 'en' => 'Example Bakery'], $data['names']);
        self::assertSame('ar', $data['nameLanguage']);
        self::assertNull($data['iconUrl']);
        self::assertNull($data['iconDarkUrl']);
        self::assertSame('bakery', $data['handle']);

        // A workspace with its own product name: that, in its main language.
        $this->settings->setTenant(1, 'locale', 'ar');
        $acme = json_decode($this->appAware()->get($this->req('/api/v1/branding?workspace=acme'))->getBody(), true)['data'];
        self::assertSame(['ar' => 'Acme'], $acme['names']);

        // The instance itself: its product name, and no handle.
        $instance = json_decode($this->appAware()->get($this->req('/api/v1/branding', ['Host' => 'whity.app']))->getBody(), true)['data'];
        self::assertSame(['en' => 'Platform'], $instance['names']);
        self::assertNull($instance['handle']);
        // Still nothing but branding.
        self::assertStringNotContainsString('secret@acme.com', (string) json_encode([$data, $acme, $instance]));
    }

    public function testTheIconIsTheSquareLogoLightAndDark(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==', true);
        $this->branding->uploadAsset(1, 'logo_square', $png);

        $data = json_decode($this->appAware()->get($this->req('/api/v1/branding?workspace=acme'))->getBody(), true)['data'];
        self::assertIsString($data['iconUrl']);
        self::assertSame($data['logoSquareUrl'], $data['iconUrl']);
        // No dark logo: the light one serves dark mode too.
        self::assertSame($data['iconUrl'], $data['iconDarkUrl']);
    }

    public function testSignedInCallersTokenNamesTheTenantWithoutContext(): void
    {
        // #1716: /api/v1/branding is on the tenant-isolation public list, so
        // TenantContext is empty even for a signed-in admin. A shared host
        // (here the bare base domain) resolves to the global layer; the token
        // in the access_token cookie must win, or the workspace's saved main
        // colour is never returned and the app keeps the global one.
        $this->settings->setGlobal('branding_main_color', '#b74c05');
        $this->settings->setTenant(1, 'branding_main_color', '#0961BB');

        $res = $this->tokenAware()->get($this->req('/api/v1/branding', [
            'Host' => 'whity.app',
            'Cookie' => 'theme=dark; access_token=' . $this->tokenFor(1),
        ]));

        self::assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getBody(), true)['data'];
        self::assertSame('Acme', $data['siteName']);
        self::assertSame('#0961bb', $data['mainColor']);
        self::assertSame('#0961bb', $data['theme']['light']['primary']);
        self::assertArrayHasKey('primary', $data['theme']['dark']);
        self::assertNotSame('#0961bb', $data['theme']['dark']['primary']);
        self::assertNull(TenantContext::getTenantId(), 'a public request must not pin the tenant context');
    }

    public function testBearerTokenAlsoNamesTheTenant(): void
    {
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');

        $res = $this->tokenAware()->get($this->req('/api/v1/branding', [
            'Host' => 'whity.app',
            'Authorization' => 'Bearer ' . $this->tokenFor(1),
        ]));

        self::assertSame('#00792f', json_decode($res->getBody(), true)['data']['mainColor']);
    }

    public function testBadTokenFallsBackToTheHost(): void
    {
        $this->settings->setGlobal('branding_main_color', '#b74c05');
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');
        $forged = (new JwtParser('some-other-secret-0123456789abcdef'))->create([
            'profile_id' => 1,
            'active_tenant_id' => 1,
        ]);

        $res = $this->tokenAware()->get($this->req('/api/v1/branding', [
            'Host' => 'whity.app',
            'Cookie' => 'access_token=' . $forged,
        ]));

        $data = json_decode($res->getBody(), true)['data'];
        self::assertSame('Platform', $data['siteName']);
        self::assertSame('#b74c05', $data['mainColor']);
    }

    public function testAnonymousReaderStillResolvesByHost(): void
    {
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');

        $res = $this->tokenAware()->get($this->req('/api/v1/branding', ['Host' => 'app.acme.com']));

        self::assertSame('#00792f', json_decode($res->getBody(), true)['data']['mainColor']);
    }

    private function appAware(): BrandingApiHandler
    {
        return new BrandingApiHandler(
            $this->branding,
            $this->hostResolver,
            null,
            new TenantHostRepository($this->pdo),
            null,
            new JwtParser(self::JWT_SECRET),
            null,
            new \Whity\Core\Branding\AppBrandingFields($this->pdo, $this->branding),
        );
    }

    private function tokenAware(): BrandingApiHandler
    {
        return new BrandingApiHandler($this->branding, $this->hostResolver, null, null, null, new JwtParser(self::JWT_SECRET));
    }

    private function tokenFor(int $tenantId): string
    {
        return (new JwtParser(self::JWT_SECRET))->create([
            'profile_id' => 1,
            'active_tenant_id' => $tenantId,
        ]);
    }

    public function testNullUrlsWhenNoAssetsSet(): void
    {
        $res = $this->handler->get($this->req('/api/v1/branding', ['Host' => 'app.acme.com']));
        $data = json_decode($res->getBody(), true)['data'];
        self::assertNull($data['logoWideUrl']);
        self::assertNull($data['logoSquareUrl']);
        self::assertNull($data['faviconUrl']);
    }
}
