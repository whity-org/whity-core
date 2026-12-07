<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * What plugins add to platforms, through the real PluginLoader (SDK 1.198,
 * WHIT-1519): a part that breaks a rule is dropped alone, a plugin that fails
 * adds nothing, and neither stops the plugin from loading.
 */
final class PluginLoaderPlatformPartsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_platform_parts_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/Plugin.php') ?: [] as $file) {
            unlink($file);
            rmdir(dirname($file));
        }
        rmdir($this->dir);
    }

    public function testOnlyWhatKeepsTheRulesIsAdded(): void
    {
        $words = "['en' => 'Fee', 'ar' => 'رسوم']";
        $this->plugin(
            'PartsBakery',
            "[new PlatformRule('partsbakery.fee', PlatformRule::INT, 1, {$words}), new PlatformRule('partsbakery.fee', PlatformRule::INT, 2, {$words}),
              new PlatformRule('commission.default', PlatformRule::INT, 9999, {$words}), 'nonsense']",
            "[new PlatformField('licence', PlatformField::TEXT, {$words}), new PlatformField('licence', PlatformField::TEXT, {$words}), 5]",
            "['no_such_screen', 7]",
        );
        $this->plugin('PartsBroken', "throw new \\RuntimeException('no')", '[]', '[]');
        $this->plugin('PartsNothing', '[]', '[]', '[]');

        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $loader->load();

        self::assertEqualsCanonicalizing(['PartsBakery', 'PartsBroken', 'PartsNothing'], array_map(static fn ($p): string => $p->getName(), $loader->getPlugins()));
        $parts = $loader->getPlatformParts();
        self::assertSame(['PartsBakery'], array_column($parts, 'plugin'));
        self::assertSame([['partsbakery.fee', 1]], array_map(static fn ($rule): array => [$rule->key, $rule->default], $parts[0]->rules));
        self::assertSame([['partsbakery.licence'], [], []], [array_keys($parts[0]->questions), $parts[0]->screens, $parts[0]->reports]);
    }

    public function testAPluginThatBreaksWhileCheckingAVendorRefusesItAndOnlyThere(): void
    {
        $this->plugin('PartsChecker', '[]', '[]', '[]', "['platform.vendor.approving' => \$break, 'platform.vendor.applied' => \$break]");
        $hooks = new HookManager();
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        (new PluginLoader($this->dir, new Router(''), $permissions, $hooks))->load();

        // Again and again: what it is given comes from another workspace, so it isn't switched off for it.
        for ($i = 0; $i < 5; $i++) {
            $refused = null;
            try {
                $hooks->dispatch('platform.vendor.approving', ['answers' => []]);
            } catch (HookVetoException $e) {
                $refused = $e->eventName();
            }
            self::assertSame('platform.vendor.approving', $refused);
        }
        self::assertSame(['vendor_id' => 1], $hooks->dispatch('platform.vendor.applied', ['vendor_id' => 1]));
        for ($i = 0; $i < 4; $i++) {
            $hooks->dispatch('platform.vendor.applied', []);
        }
        $this->expectException(HookVetoException::class); // switched off by now, and still no way in
        $hooks->dispatch('platform.vendor.approving', ['answers' => []]);
    }

    private function plugin(string $name, string $rules, string $questions, string $screens, string $hooks = '[]'): void
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\PlatformRulesInterface;
use Whity\Sdk\Contribute\PlatformScreensInterface;
use Whity\Sdk\Contribute\PlatformSignupInterface;
use Whity\Sdk\Platform\PlatformField;
use Whity\Sdk\Platform\PlatformRule;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, PlatformRulesInterface, PlatformSignupInterface, PlatformScreensInterface
{
    public function getName(): string       { return '{$name}'; }
    public function getVersion(): string    { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array
    {
        \$break = static function (array \$data): array { throw new \RuntimeException('no'); };

        return {$hooks};
    }
    public function getMigrations(): array  { return []; }
    public function getPlatformRules(): array { return {$rules}; }
    public function getPlatformSignupQuestions(): array { return {$questions}; }
    public function getPlatformScreens(): array { return {$screens}; }
}
PHP);
    }
}
