<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Promotions\PromotionCondition;

/**
 * A plugin's own conditions on coupons and offers, through the real
 * PluginLoader (SDK 1.197, WHIT-1520): under its own namespace only, and a
 * mistake in one drops that one while the plugin keeps loading.
 */
final class PluginLoaderPromotionConditionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_conditions_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $plugin) {
            foreach (array_diff(scandir($plugin) ?: [], ['.', '..']) as $file) {
                unlink($plugin . '/' . $file);
            }
            rmdir($plugin);
        }
        rmdir($this->dir);
    }

    public function testOnlyConditionsOfItsOwnAreKept(): void
    {
        $this->plugin('LoyaltyClub', "[new Condition('loyaltyclub.members'), new Condition('other.members'), new Condition('loyaltyclub.members'), new Condition('loyaltyclub.gold', ''), 'members']");
        $this->plugin('LoyaltyBroken', "throw new \\RuntimeException('no')");
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $loader->load();

        self::assertCount(2, $loader->getPlugins(), 'each of them still loads');
        self::assertSame(['loyaltyclub.members'], array_map(static fn (PromotionCondition $c): string => $c->key(), $loader->getPromotionConditions(1)));

        self::assertTrue($loader->disablePlugin('LoyaltyClub\Plugin'));
        self::assertSame([], $loader->getPromotionConditions(1), 'a plugin that is off has none');
    }

    private function plugin(string $name, string $conditions): void
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\PromotionConditionsInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\Promotion;
use Whity\Sdk\Promotions\PromotionCondition;

final class Plugin implements PluginInterface, PromotionConditionsInterface
{
    public function getName(): string       { return '{$name}'; }
    public function getVersion(): string    { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getPromotionConditions(): array { return {$conditions}; }
}

final class Condition implements PromotionCondition
{
    public function __construct(private string \$key, private string \$arabic = 'للأعضاء') {}
    public function key(): string { return \$this->key; }
    public function label(): array { return ['en' => 'Only for members', 'ar' => \$this->arabic]; }
    public function holds(Promotion \$promotion, Basket \$basket): bool { return true; }
}
PHP);
    }
}
