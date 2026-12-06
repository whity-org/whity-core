<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Catalogue\ListingPricing;

/**
 * A plugin's ways to price what a workspace sells, through the real
 * PluginLoader (SDK 1.196, WHIT-1520): under its own namespace only, and a
 * mistake in one drops that one while the plugin keeps loading.
 */
final class PluginLoaderListingPricingTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_pricing_' . bin2hex(random_bytes(6));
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

    public function testOnlyRulesOfItsOwnAreKept(): void
    {
        $this->plugin('PricingRentals', "[new Rule('pricingrentals.per_day'), new Rule('other.per_day'), new Rule('pricingrentals.per_day'), new Rule('pricingrentals.per_hour', ''), 'per_week']");
        $this->plugin('PricingBroken', "throw new \\RuntimeException('no')");
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $loader->load();

        self::assertCount(2, $loader->getPlugins(), 'each of them still loads');
        self::assertSame(['pricingrentals.per_day'], array_map(static fn (ListingPricing $r): string => $r->key(), $loader->getListingPricing(1)));

        self::assertTrue($loader->disablePlugin('PricingRentals\Plugin'));
        self::assertSame([], $loader->getListingPricing(1), 'a plugin that is off prices nothing');
    }

    private function plugin(string $name, string $rules): void
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Catalogue\ListingPrice;
use Whity\Sdk\Catalogue\ListingPriceRequest;
use Whity\Sdk\Catalogue\ListingPricing;
use Whity\Sdk\Contribute\ListingPricingInterface;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, ListingPricingInterface
{
    public function getName(): string       { return '{$name}'; }
    public function getVersion(): string    { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getListingPricing(): array { return {$rules}; }
}

final class Rule implements ListingPricing
{
    public function __construct(private string \$key, private string \$arabic = 'لليوم') {}
    public function key(): string { return \$this->key; }
    public function label(): array { return ['en' => 'Per day', 'ar' => \$this->arabic]; }
    public function price(ListingPriceRequest \$request): ListingPrice { return new ListingPrice(1); }
}
PHP);
    }
}
