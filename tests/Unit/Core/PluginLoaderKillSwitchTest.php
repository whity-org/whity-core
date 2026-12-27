<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\PluginState;
use Whity\Core\Router;

/**
 * A plugin a signed revocation list killed is never loaded (WHIT-1338, TM-3).
 *
 * The kill already turned the plugin off at every request surface (WHIT-1277).
 * What these tests pin is the part that gate cannot reach: the plugin's own
 * code. Each fixture's file records, at top level, that it ran, so "not loaded"
 * is observed directly rather than inferred from a missing route.
 *
 * Every test makes its own plugin names: a class `require`d once stays in the
 * process, and a later test reusing the name would prove nothing.
 */
final class PluginLoaderKillSwitchTest extends TestCase
{
    private string $dir;

    /** @var list<string> */
    private array $names = [];

    /** Flipped by a test to kill a plugin after it loaded. */
    private bool $killedNow = false;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_kill_' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0755, true);
        $GLOBALS['whity_kill_switch_ran'] = [];
    }

    protected function tearDown(): void
    {
        foreach ($this->names as $name) {
            @unlink($this->dir . '/' . $name . '/Plugin.php');
            @rmdir($this->dir . '/' . $name);
            @unlink($this->dir . '/' . $name . '.php');
        }
        @rmdir($this->dir);
        unset($GLOBALS['whity_kill_switch_ran']);
    }

    public function testWithoutAKillSwitchThePluginLoadsAndItsCodeRuns(): void
    {
        // The control: proves the fixture's "I ran" marker works, so the
        // assertions below that it did NOT run mean something.
        $name = $this->plugin('Control');

        $loader = $this->loader();
        $loader->load();

        self::assertContains($name, $this->ran());
        self::assertContains($name, $this->loadedNames($loader));
    }

    public function testAKilledPluginsCodeNeverRunsAndTheOthersStillLoad(): void
    {
        $killed = $this->plugin('Killed');
        $kept = $this->plugin('Kept');

        $loader = $this->loader();
        $asked = [];
        $loader->setKillSwitch(static function (string $plugin) use ($killed, &$asked): bool {
            $asked[] = $plugin;

            return $plugin === $killed;
        });
        $loader->load();

        self::assertNotContains($killed, $this->ran(), 'the killed plugin\'s file was required');
        self::assertFalse(class_exists($killed . '\\Plugin', false), 'the killed plugin\'s class is in the process');
        self::assertNotContains($killed, $this->loadedNames($loader));
        self::assertContains($kept, $this->ran());
        self::assertContains($kept, $this->loadedNames($loader));
        self::assertContains($killed, $asked, 'discovery never asked about the killed plugin');

        // Listed, as a disabled plugin is, so the operator still sees it.
        $lifecycle = $loader->getLifecycle($killed . '\\Plugin');
        self::assertNotNull($lifecycle);
        self::assertSame(PluginState::Disabled, $lifecycle->getState());

        // And no enable path can pull its code in afterwards.
        self::assertNull($loader->getPluginInstance($killed . '\\Plugin'));
        self::assertNotContains($killed, $this->ran());
    }

    /** A plugin may be one file straight under plugins/; it is held to the same rule. */
    public function testAKilledPluginOfOneFileNeverRuns(): void
    {
        $killed = $this->filePlugin('SoloKilled');
        $kept   = $this->filePlugin('SoloKept');

        $loader = $this->loader();
        $loader->setKillSwitch(static fn (string $plugin): bool => $plugin === $killed);
        $loader->load();

        self::assertNotContains($killed, $this->ran(), 'the killed plugin\'s file was required');
        self::assertContains($kept, $this->loadedNames($loader));
        self::assertSame(PluginState::Disabled, $loader->getLifecycle('Whity\\Plugins\\' . $killed)?->getState());
        self::assertContains($killed, array_column($loader->getPluginMetadata(), 'name'), 'listed under its own name');
        self::assertFalse($loader->holdsKilledPlugin(0, 5000), 'nothing to recycle the worker for');
    }

    /** Killed after the plugin list was cached: the cached list is held to it too. */
    public function testAKilledPluginOfOneFileIsNotLoadedFromTheCachedList(): void
    {
        $name  = $this->filePlugin('SoloCached');
        $cache = sys_get_temp_dir() . '/whity_kill_cache_' . bin2hex(random_bytes(6)) . '.json';

        try {
            $before = $this->loader();
            $before->enableCache($cache);
            $before->load();
            self::assertContains($name, $this->loadedNames($before));
            self::assertFileExists($cache);

            $after = $this->loader();
            $after->enableCache($cache);
            $after->setKillSwitch(static fn (string $plugin): bool => $plugin === $name);
            $after->load();

            self::assertNotContains($name, $this->loadedNames($after));
            self::assertFalse($after->holdsKilledPlugin(0, 5000));
        } finally {
            @unlink($cache);
        }
    }

    public function testAKillSwitchThatFailsLoadsPluginsAsBefore(): void
    {
        // No database yet, a broken query: refusing every plugin would take the
        // host down, and the request-time gate still applies.
        $name = $this->plugin('Unreadable');

        $loader = $this->loader();
        $loader->setKillSwitch(static function (string $plugin): bool {
            throw new \RuntimeException('no trust tables');
        });
        $loader->load();

        self::assertContains($name, $this->loadedNames($loader));
    }

    public function testAWorkerHoldingAPluginKilledAfterItLoadedAsksToRecycle(): void
    {
        $name = $this->plugin('Late');
        $this->killedNow = false;

        $loader = $this->loader();
        $loader->setKillSwitch(function (string $plugin) use ($name): bool {
            return $this->killedNow && $plugin === $name;
        });
        $loader->load();
        self::assertContains($name, $this->loadedNames($loader));

        self::assertFalse($loader->holdsKilledPlugin(30, 1000), 'nothing killed yet');

        $this->killedNow = true;
        self::assertFalse($loader->holdsKilledPlugin(30, 1010), 'asked again before the interval passed');
        self::assertTrue($loader->holdsKilledPlugin(30, 1031), 'the kill was not noticed after the interval');
    }

    public function testWithoutAKillSwitchAWorkerNeverAsksToRecycle(): void
    {
        $this->plugin('NoSwitch');
        $loader = $this->loader();
        $loader->load();

        self::assertFalse($loader->holdsKilledPlugin(0, 5000));
    }

    private function loader(): PluginLoader
    {
        return new PluginLoader($this->dir, new Router(''), null, new HookManager());
    }

    /** Write a directory plugin whose file records that it ran; returns its name. */
    private function plugin(string $prefix): string
    {
        $name = $prefix . bin2hex(random_bytes(4));
        $this->names[] = $name;
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . '/' . $name . '/Plugin.php', <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\\Sdk\\PluginInterface;

\$GLOBALS['whity_kill_switch_ran'][] = '{$name}';

final class Plugin implements PluginInterface
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
}
PHP);

        return $name;
    }

    /** Write a plugin of one file; returns its name. */
    private function filePlugin(string $prefix): string
    {
        $name = $prefix . bin2hex(random_bytes(4));
        $this->names[] = $name;
        file_put_contents($this->dir . '/' . $name . '.php', <<<PHP
<?php
declare(strict_types=1);
namespace Whity\\Plugins;

use Whity\\Sdk\\PluginInterface;

\$GLOBALS['whity_kill_switch_ran'][] = '{$name}';

final class {$name} implements PluginInterface
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
}
PHP);

        return $name;
    }

    /** @return list<string> */
    private function ran(): array
    {
        return $GLOBALS['whity_kill_switch_ran'] ?? [];
    }

    /** @return list<string> */
    private function loadedNames(PluginLoader $loader): array
    {
        return array_values(array_map(static fn ($plugin): string => $plugin->getName(), $loader->getPlugins()));
    }
}
