<?php

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLifecycle;
use Whity\Core\PluginLoader;
use Whity\Core\PluginState;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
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
        return [['method' => 'GET', 'path' => '/api/faulty', 'handler' => static function (Request $request): Response {
            if ($request->getBody() === 'break') { throw new \RuntimeException('broken input'); }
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

    public function testOneWorkspacesFaultsLeaveThePluginOnForAnother(): void
    {
        $loader = $this->load();

        self::assertSame(200, $this->call(2)->getStatusCode());
        foreach ([500, 500, 500, 503] as $status) {
            self::assertSame($status, $this->call(1, 'break')->getStatusCode());
        }
        self::assertSame(503, $this->call(1)->getStatusCode(), 'on hold in workspace 1');
        self::assertSame(200, $this->call(2)->getStatusCode(), 'workspace 2 still uses the plugin');
        self::assertSame(PluginState::Active, $loader->getLifecycle($this->plugin . '\\Plugin')?->getState());

        $holds = $loader->takeHolds();
        self::assertCount(1, $holds, 'the operator is told once for each hold');
        self::assertSame(1, $holds[0]->workspace);
        self::assertSame('broken input', $holds[0]->getPrevious()?->getMessage());
        self::assertSame([], $loader->takeHolds());
    }

    public function testAnEventsFaultsCountForItsOwnWorkspace(): void
    {
        $loader = $this->load();
        TenantContext::setTenantId(1);
        for ($i = 0; $i < 3; $i++) {
            $this->hooks->dispatch('faulty.event', []);
        }

        self::assertTrue($loader->getLifecycle($this->plugin . '\\Plugin')?->isOnHold(1));
        self::assertSame(200, $this->call(2)->getStatusCode());
    }

    public function testAHoldEndsByItselfAndOneSuccessClearsIt(): void
    {
        $plugin = new PluginLifecycle('Faulty1994');
        $plugin->markLoaded();
        $plugin->markActive();
        $fault = new \RuntimeException('x');

        self::assertSame([false, false, true], array_map(static fn (int $at): bool => $plugin->recordFault($fault, 1, $at), [100, 101, 102]));
        self::assertTrue($plugin->isOnHold(1, 102 + PluginLifecycle::HOLD_SECONDS - 1));
        self::assertFalse($plugin->isOnHold(1, 102 + PluginLifecycle::HOLD_SECONDS));

        self::assertTrue($plugin->recordFault($fault, 1, 200), 'still broken: one fault holds it again');
        $plugin->recordSuccessIn(1);
        self::assertFalse($plugin->isOnHold(1, 201));
        self::assertFalse($plugin->recordFault($fault, 1, 300), 'and counting starts over');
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

    private function call(int $workspace, string $body = '', string $language = 'en'): Response
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
        $request = new Request('GET', '/api/faulty', [], $body);
        $request->setAttribute(Request::ATTR_LANGUAGE, $language);
        $match = $this->router->match($request);
        self::assertNotNull($match);

        return ($match['handler'])($request, []);
    }
}
