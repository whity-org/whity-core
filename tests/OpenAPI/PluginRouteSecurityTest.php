<?php

declare(strict_types=1);

namespace Whity\Tests\OpenAPI;

use PHPUnit\Framework\TestCase;
use Whity\Core\Plugin\PluginPublicRoutes;
use Whity\Core\PluginLoader;
use Whity\Core\Router;
use Whity\OpenAPI\SchemaGenerator;
use Whity\Sdk\PluginInterface;

/**
 * WHIT-1629: a plugin route needs a signed-in session unless its SDK
 * declaration made it public, so the spec must say so.
 *
 * The generator used to add `security` only when a route declared a role or a
 * permission. A plugin route with neither is still refused without a session
 * at runtime, so the published document described it as open and a generated
 * client called it without a token. The published-spec side of this is
 * {@see OpenApiSpecDriftTest::testEveryPluginRouteThatNeedsASessionDeclaresSecurity()}.
 */
final class PluginRouteSecurityTest extends TestCase
{
    private const PLUGIN_NAMESPACE = 'Whity\\Plugins\\Acme';

    protected function setUp(): void
    {
        PluginPublicRoutes::reset();
    }

    protected function tearDown(): void
    {
        PluginPublicRoutes::reset();
    }

    public function testPluginRouteWithNoPermissionStillDeclaresBearerSecurity(): void
    {
        $router = new Router('');
        $router->register('GET', '/api/acme/things', static fn () => null, null, self::PLUGIN_NAMESPACE);

        $operation = $this->generate($router)['paths']['/api/acme/things']['get'];

        $this->assertSame([['bearerAuth' => []]], $operation['security'] ?? null);
        $this->assertArrayHasKey('401', $operation['responses']);
        // No permission was declared, so there is no 403 to advertise.
        $this->assertArrayNotHasKey('403', $operation['responses']);
    }

    public function testPluginRouteWithAPermissionDeclaresBearerSecurityAnd403(): void
    {
        $router = new Router('');
        $router->register('POST', '/api/acme/things', static fn () => null, null, self::PLUGIN_NAMESPACE, 'acme:things:create');

        $operation = $this->generate($router)['paths']['/api/acme/things']['post'];

        $this->assertSame([['bearerAuth' => []]], $operation['security'] ?? null);
        $this->assertArrayHasKey('401', $operation['responses']);
        $this->assertArrayHasKey('403', $operation['responses']);
    }

    public function testPluginRouteTheLoaderMadePublicDeclaresNoSecurity(): void
    {
        $router = new Router('');
        $router->register('POST', '/api/acme/webhooks/paid', static fn () => null, null, self::PLUGIN_NAMESPACE);
        PluginPublicRoutes::add(self::PLUGIN_NAMESPACE, 'POST', '/api/acme/webhooks/paid');

        $operation = $this->generate($router)['paths']['/api/acme/webhooks/paid']['post'];

        $this->assertArrayNotHasKey('security', $operation);
        $this->assertArrayNotHasKey('401', $operation['responses']);
    }

    public function testPluginKeyedPublicFormDeclaresNoSecurity(): void
    {
        $router = new Router('');
        $router->register('POST', '/api/acme/forms/signup/{key}', static fn () => null, null, self::PLUGIN_NAMESPACE);
        PluginPublicRoutes::addForm(self::PLUGIN_NAMESPACE, 'Acme', '/api/acme/forms/signup/{key}', '/api/acme/forms/signup/{key}');

        $operation = $this->generate($router)['paths']['/api/acme/forms/signup/{key}']['post'];

        $this->assertArrayNotHasKey('security', $operation);
    }

    public function testPublicRegistrationDoesNotOpenAnotherMethodOnTheSamePath(): void
    {
        $router = new Router('');
        $router->register('POST', '/api/acme/webhooks/paid', static fn () => null, null, self::PLUGIN_NAMESPACE);
        $router->register('GET', '/api/acme/webhooks/paid', static fn () => null, null, self::PLUGIN_NAMESPACE);
        PluginPublicRoutes::add(self::PLUGIN_NAMESPACE, 'POST', '/api/acme/webhooks/paid');

        $path = $this->generate($router)['paths']['/api/acme/webhooks/paid'];

        $this->assertArrayNotHasKey('security', $path['post']);
        $this->assertSame([['bearerAuth' => []]], $path['get']['security'] ?? null);
    }

    public function testCoreRouteWithoutRoleOrPermissionIsUnchanged(): void
    {
        // Core routes carry no namespace; their security still follows the
        // declared role or permission, exactly as before WHIT-1629.
        $router = new Router('');
        $router->register('GET', '/api/public/ping', static fn () => null);

        $operation = $this->generate($router)['paths']['/api/public/ping']['get'];

        $this->assertArrayNotHasKey('security', $operation);
    }

    public function testLegacyModeReadsThePublicKeyFromTheSdkDeclaration(): void
    {
        $plugin = $this->createMock(PluginInterface::class);
        $plugin->method('getName')->willReturn('Acme');
        $plugin->method('getRoutes')->willReturn([
            ['method' => 'GET', 'path' => '/api/acme/things', 'handler' => static fn () => null],
            ['method' => 'POST', 'path' => '/api/acme/webhooks/paid', 'handler' => static fn () => null, 'public' => true],
            ['method' => 'GET', 'path' => '/api/acme/other', 'handler' => static fn () => null, 'public' => false],
        ]);
        $loader = $this->createMock(PluginLoader::class);
        $loader->method('getPlugins')->willReturn([$plugin]);

        $paths = (new SchemaGenerator('Whity API', '1.0.0', $loader))->generate()['paths'];

        $this->assertSame([['bearerAuth' => []]], $paths['/api/acme/things']['get']['security'] ?? null);
        $this->assertSame([['bearerAuth' => []]], $paths['/api/acme/other']['get']['security'] ?? null);
        $this->assertArrayNotHasKey('security', $paths['/api/acme/webhooks/paid']['post']);
    }

    /**
     * @return array<string, mixed>
     */
    private function generate(Router $router): array
    {
        $loader = $this->createMock(PluginLoader::class);
        $loader->method('getPlugins')->willReturn([]);

        return (new SchemaGenerator('Whity API', '1.0.0', $loader, $router, false))->generate();
    }
}
