<?php

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Whity\Core\CoreVersion;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\Router;

/**
 * WHIT-587 item 6, at the loader: a plugin whose core constraint is a caret on
 * the current zero-major minor LOADS, and the loader warns that the next minor
 * release will refuse it. A constraint that survives the next minor is not
 * warned about.
 */
final class PluginLoaderZeroMajorCaretTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        if (!str_starts_with(CoreVersion::VERSION, '0.')) {
            $this->markTestSkipped('Core is past 1.0; a zero-major caret can no longer load.');
        }

        [$major, $minor] = explode('.', CoreVersion::VERSION);
        $this->dir = sys_get_temp_dir() . '/whity_zmc_' . uniqid();
        $this->writePlugin('CaretPinned', "^{$major}.{$minor}");
        $this->writePlugin('WidelyPinned', ">={$major}.{$minor} <1.0");
    }

    protected function tearDown(): void
    {
        if (isset($this->dir) && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*/Plugin.php') ?: [] as $file) {
                unlink($file);
                rmdir(dirname($file));
            }
            rmdir($this->dir);
        }
    }

    public function testCaretPinnedPluginLoadsAndIsWarnedAbout(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<array{string, string}> */
            public array $records = [];

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->records[] = [(string) $level, (string) $message];
            }
        };

        $loader = new PluginLoader($this->dir, new Router(''), null, new HookManager(), $logger);
        $loader->load();

        $names = array_map(static fn ($p): string => $p->getName(), $loader->getPlugins());
        $this->assertContains('CaretPinned', $names, 'A warning is not a quarantine: the plugin must still load');
        $this->assertContains('WidelyPinned', $names);

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r[0] === 'warning' && str_contains($r[1], 'next minor release')
        ));

        $this->assertCount(1, $warnings, 'Exactly the caret-pinned plugin is warned about: ' . json_encode($logger->records));
        $this->assertStringStartsWith('Plugin CaretPinned requires core', $warnings[0][1]);
        $this->assertStringContainsString(CoreVersion::VERSION, $warnings[0][1]);
    }

    private function writePlugin(string $name, string $coreConstraint): void
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        $constraint = var_export($coreConstraint, true);
        $route = '/api/zmc/' . strtolower($name);

        file_put_contents($this->dir . '/' . $name . '/Plugin.php', <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

use Whity\\Sdk\\Http\\Request;
use Whity\\Sdk\\Http\\Response;
use Whity\\Sdk\\PluginInterface;
use Whity\\Sdk\\PluginRequirementsInterface;

final class Plugin implements PluginInterface, PluginRequirementsInterface
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getSdkConstraint(): string { return ''; }
    public function getCoreConstraint(): string { return {$constraint}; }
    public function getPluginDependencies(): array { return []; }
    public function getRoutes(): array
    {
        return [[
            'method' => 'GET',
            'path' => '{$route}',
            'handler' => static fn (Request \$r): Response => Response::json(['plugin' => '{$name}']),
            'requiredRole' => null,
        ]];
    }
    public function getPermissions(): array { return []; }
    public function getHooks(): array { return []; }
    public function getMigrations(): array { return []; }
}
PHP);
    }
}
