<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Loyalty\WalletIssuers;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * Loyalty card issuers through the real PluginLoader (SDK 1.201, WHIT-1525): a
 * good one is there, and a plugin whose getter throws or offers a taken key
 * keeps loading without it.
 */
final class PluginLoaderWalletIssuersTest extends TestCase
{
    private const PLUGINS = [
        'AGoodWallet' => "return [new FakeWalletPassIssuer([7 => ['apple']])];",
        'SameWallet' => "return [new FakeWalletPassIssuer([7 => ['google']])];",
        'ThrowingWallet' => "throw new \\RuntimeException('boom');",
    ];

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_wallets_' . uniqid();
        foreach (self::PLUGINS as $name => $body) {
            mkdir($this->dir . '/' . $name, 0755, true);
            file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\PluginWalletPassIssuersInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Testing\FakeWalletPassIssuer;

final class Plugin implements PluginInterface, PluginWalletPassIssuersInterface
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getWalletPassIssuers(): array { {$body} }
}
PHP);
        }
    }

    protected function tearDown(): void
    {
        foreach (array_keys(self::PLUGINS) as $name) {
            @unlink($this->dir . "/{$name}/Plugin.php");
            @rmdir($this->dir . "/{$name}");
        }
        @rmdir($this->dir);
    }

    public function testAGoodIssuerIsTakenAndTheOthersAreLeftOut(): void
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $issuers = new WalletIssuers();
        $loader->setWalletIssuers($issuers);
        $loader->load();

        self::assertContains('SameWallet', array_map(static fn ($plugin): string => $plugin->getName(), $loader->getPlugins()));
        self::assertSame(['fake-wallet'], array_keys($issuers->on(7)));
        self::assertSame(['apple'], array_keys($issuers->forWallets(7)), 'the first plugin keeps its key');
    }
}
