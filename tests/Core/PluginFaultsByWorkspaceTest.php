<?php

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Observability\HandledServerError;
use Whity\Core\PluginLifecycle;
use Whity\Core\PluginLoader;
use Whity\Core\PluginState;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\HttpKernel;
use Whity\Http\RbacMiddleware;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/** A plugin's faults in one workspace, seen from another (WHIT-1994). */
final class PluginFaultsByWorkspaceTest extends TestCase
{
    private string $dir;
    private string $plugin;
    private Router $router;
    private HookManager $hooks;

    protected function setUp(): void
    {
        // A class of its own for each test: PHP can't load the same one twice.
        $this->plugin = 'Faulty' . uniqid();
        $this->dir = sys_get_temp_dir() . '/whity_1994_' . $this->plugin;
        mkdir($this->dir . '/' . $this->plugin, 0755, true);
        file_put_contents($this->dir . '/' . $this->plugin . '/Plugin.php', str_replace('Faulty1994', $this->plugin, <<<'PHP'
<?php
declare(strict_types=1);
namespace Faulty1994;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\PluginInterface;
final class Plugin implements PluginInterface
{
    public function getName(): string { return 'Faulty1994'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array
    {
        return [['method' => 'GET', 'path' => '/api/other', 'handler' => static fn (): Response => Response::json(['ok' => true]), 'requiredRole' => null],
            ['method' => 'GET', 'path' => '/api/faulty', 'handler' => static function (Request $request): Response {
            if ($request->getBody() === 'break') { throw new \RuntimeException('broken input'); }
            if ($request->getBody() === 'database') { throw new \PDOException('SQLSTATE[08006] could not connect to the server'); }
            if ($request->getBody() === 'records') { throw \Whity\Sdk\Database\TableRefused::because('no_workspace', 'none'); }
            if ($request->getBody() === 'settings') { throw new \Whity\Core\Plugin\NoWorkspaceInScope('none'); }
            return Response::json(['ok' => true]);
        }, 'requiredRole' => null]];
    }
    public function getPermissions(): array { return []; }
    public function getHooks(): array
    {
        return ['faulty.event' => static function (array $data): array {
            throw new \RuntimeException('broken event');
        }];
    }
    public function getMigrations(): array { return []; }
}
PHP));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        unlink($this->dir . '/' . $this->plugin . '/Plugin.php');
        rmdir($this->dir . '/' . $this->plugin);
        @unlink($this->dir . '/plugin_manifest.json');
        @rmdir($this->dir);
    }

    /** @return list<array{string}> */
    public static function faults(): array
    {
        return [['break'], ['database']];
    }

    #[DataProvider('faults')]
    public function testAFaultOnOnePageReachesNoOtherRequest(string $fault): void
    {
        $loader = $this->load();

        for ($i = 0; $i < 10; $i++) {
            self::assertSame(500, $this->call(1, $fault)->getStatusCode());
        }
        self::assertSame(200, $this->call(1, path: '/api/other')->getStatusCode(), 'someone on another page of the same workspace');
        self::assertSame(200, $this->call(1)->getStatusCode(), 'the same page, as soon as the cause is gone');
        self::assertSame(200, $this->call(2)->getStatusCode(), 'another workspace');
        self::assertSame(PluginState::Active, $loader->getLifecycle($this->plugin . '\\Plugin')?->getState());
        self::assertSame([], $loader->takeFaults(), "the kernel reports a route's 500");
    }

    public function testTheErrorListGetsTheRouteAndTheCause(): void
    {
        $this->load();
        $seen = [];
        $kernel = new HttpKernel($this->router, $this->createStub(RbacMiddleware::class));
        $kernel->recordServerErrors(static function (HandledServerError $error) use (&$seen): void {
            $seen[] = [$error->getMessage(), $error->getPrevious()?->getMessage()];
        });
        foreach (['en', 'ar'] as $language) {
            $request = new Request('GET', '/api/faulty', [], 'break');
            $request->setAttribute(Request::ATTR_LANGUAGE, $language);
            $kernel->handle($request);
        }

        $entry = ['GET /api/faulty answered 500: Internal plugin error', 'broken input'];
        self::assertSame([$entry, $entry], $seen, 'the same entry in both languages');
    }

    public function testAFailedPageSaysSoInPlainWords(): void
    {
        $loader = $this->load();
        $says = fn (string $language): string => json_decode($this->call(1, 'break', $language)->getBody(), true)['error'];

        self::assertSame('This page has a problem. Try again in a moment.', $says('en'));
        $loader->setFaultsAreCollected(static fn (): bool => true);
        self::assertSame("This page has a problem. We've been told. Try again in a moment.", $says('en'));
        self::assertSame('في هذه الصفحة مشكلة. وصلنا إشعار بها. حاول مجددًا بعد قليل.', $says('ar'));
    }

    public function testAFailingHookIsSkippedAndReportedOnce(): void
    {
        $loader = $this->load();
        TenantContext::setTenantId(1);
        for ($i = 0; $i < 10; $i++) {
            self::assertSame(['a' => 1], $this->hooks->dispatch('faulty.event', ['a' => 1]));
        }

        self::assertSame(200, $this->call(1)->getStatusCode());
        self::assertSame(200, $this->call(2)->getStatusCode());
        $faults = $loader->takeFaults();
        self::assertCount(1, $faults, 'one report an hour, however often it runs');
        self::assertSame('broken event', $faults[0]['error']->getMessage());
        self::assertSame(1, $faults[0]['workspace']);
        self::assertSame([], $loader->takeFaults());
    }

    public function testWhatItRemembersHasAFixedSize(): void
    {
        $loader = $this->load();
        $keep = new \ReflectionMethod($loader, 'keepForErrorList');
        for ($i = 0; $i < 300; $i++) {
            $keep->invoke($loader, 'fault ' . $i, new \RuntimeException((string) $i));
        }

        self::assertCount(100, (new \ReflectionProperty($loader, 'reportedFaults'))->getValue($loader));
        self::assertCount(10, $loader->takeFaults());
        $keep->invoke($loader, 'fault 299', new \RuntimeException('299'));
        self::assertSame([], $loader->takeFaults(), 'the newest are the ones remembered');
    }

    public function testOnlyAPluginStillLoadingIsSwitchedOffByErrors(): void
    {
        $loading = new PluginLifecycle('loading');
        $loading->markLoaded();
        $running = new PluginLifecycle('running');
        $running->markLoaded();
        $running->markActive();
        for ($i = 0; $i < 3; $i++) {
            $loading->recordError(new \RuntimeException('x'));
            $running->recordError(new \RuntimeException('x'));
        }

        self::assertTrue($loading->isFailed());
        self::assertFalse($running->isFailed());
    }

    public function testAPluginThatNeedsAWorkspaceSaysSoInSystemAndIsNotFaulted(): void
    {
        $loader = $this->load();
        foreach (['records', 'settings', 'records', 'settings'] as $body) {
            $answer = $this->call(0, $body);
            self::assertSame(409, $answer->getStatusCode());
            self::assertSame(['error' => 'Open this in a workspace.', 'details' => ['reason' => 'workspace_needed']], json_decode($answer->getBody(), true));
            self::assertSame('1', $answer->getHeaders()['x-whity-workspace-needed'] ?? null);
        }
        self::assertSame('افتح هذا في مساحة عمل.', json_decode($this->call(0, 'records', 'ar')->getBody(), true)['error']);
        self::assertSame(0, $loader->getLifecycle($this->plugin . '\\Plugin')?->getConsecutiveErrors());

        self::assertSame(500, $this->call(1, 'records')->getStatusCode(), 'inside a workspace it is a fault');
    }

    private function load(): PluginLoader
    {
        $this->router = new Router('');
        $this->hooks = new HookManager();
        $loader = new PluginLoader($this->dir, $this->router, null, $this->hooks);
        $loader->load();

        return $loader;
    }

    private function call(int $workspace, string $body = '', string $language = 'en', string $path = '/api/faulty'): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
        $request = new Request('GET', $path, [], $body);
        $request->setAttribute(Request::ATTR_LANGUAGE, $language);
        $match = $this->router->match($request);
        self::assertNotNull($match);

        return ($match['handler'])($request, []);
    }
}
