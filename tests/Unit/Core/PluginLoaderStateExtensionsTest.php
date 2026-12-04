<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Tests\Sdk\Testing\FakeStateMachinesTest;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\States\Machine;

/**
 * States a plugin adds, through the real PluginLoader (SDK 1.195, WHIT-1520):
 * under its own namespace and permissions only, and a mistake in one drops
 * that one while the plugin keeps loading.
 */
final class PluginLoaderStateExtensionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_states_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        // Turning one off leaves a marker file beside Plugin.php.
        foreach (glob($this->dir . '/*') ?: [] as $plugin) {
            foreach (array_diff(scandir($plugin) ?: [], ['.', '..']) as $file) {
                unlink($plugin . '/' . $file);
            }
            rmdir($plugin);
        }
        rmdir($this->dir);
    }

    public function testOnlyWhatFitsCoresMachineIsKept(): void
    {
        $good = "['states' => [['key' => 'statesdelivery.out', 'label' => ['en' => 'Out', 'ar' => 'خرجت']]], 'steps' => [
            ['from' => 'ready', 'to' => 'statesdelivery.out', 'label' => ['en' => 'Send out', 'ar' => 'أرسلها'], 'permission' => 'delivery:drive'],
            ['from' => 'statesdelivery.out', 'to' => 'completed', 'label' => ['en' => 'Delivered', 'ar' => 'سُلّمت'], 'permission' => 'delivery:drive'],
        ]]";
        $this->plugin('StatesDelivery', "['order' => {$good}, 'spaceship' => {$good}]");
        $this->plugin('StatesGreedy', "['order' => " . str_replace(['statesdelivery.', 'delivery:drive'], ['statesgreedy.', 'users:write'], $good) . ']');
        $this->plugin('StatesBroken', "throw new \\RuntimeException('no')");

        $loader = $this->loader();
        $loader->useStateMachines(static fn (string $subject): ?Machine => $subject === 'order' ? FakeStateMachinesTest::orderMachine() : null);
        $loader->load();

        self::assertCount(3, $loader->getPlugins(), 'each of them still loads');
        $extensions = $loader->getStateMachineExtensions(1);
        self::assertCount(1, $extensions);
        self::assertSame('statesdelivery', $extensions[0]['plugin']);
        self::assertSame(['delivery:drive'], $extensions[0]['permissions']);
        self::assertSame(['order'], array_keys($extensions[0]['subjects']));

        self::assertTrue($loader->disablePlugin('StatesDelivery\Plugin'));
        self::assertSame([], $loader->getStateMachineExtensions(1), 'a plugin that is off adds nothing');
    }

    public function testWithoutStateMachinesNothingIsAdded(): void
    {
        $this->plugin('StatesAlone', '[]');
        $loader = $this->loader();
        $loader->load();

        self::assertSame([], $loader->getStateMachineExtensions(1));
    }

    private function loader(): PluginLoader
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();

        return new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
    }

    private function plugin(string $name, string $extensions): void
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\StateMachineExtensions;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, StateMachineExtensions
{
    public function getName(): string       { return '{$name}'; }
    public function getVersion(): string    { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return ['delivery:drive']; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getStateMachineExtensions(): array { return {$extensions}; }
}
PHP);
    }
}
