<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Payments\CashGateway;
use Whity\Core\Payments\Gateways;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;

/**
 * SDK 1.193 (WHIT-1518): the loader hands a plugin's payment gateways to core.
 * Payments are kept under a gateway's key, so nobody takes another's, and one
 * plugin that gets it wrong doesn't stop the others.
 */
final class PluginLoaderPaymentGatewaysTest extends TestCase
{
    private static string $dir;
    private static string $tag;

    /** name => what getPaymentGateways() does */
    private const PLUGINS = [
        'AaCard' => "return [new FakePaymentGateway('card')];",
        'BbCopy' => "return [new FakePaymentGateway('card'), new FakePaymentGateway('cash'), new FakePaymentGateway('Bad key'), new FakePaymentGateway('second')];",
        'CcBroken' => "throw new \RuntimeException('boom');",
        'DdOther' => "return [new FakePaymentGateway('other')];",
    ];

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/whity_gateways_' . uniqid();
        self::$tag = 'R' . bin2hex(random_bytes(4));
        foreach (self::PLUGINS as $base => $body) {
            $name = $base . self::$tag;
            mkdir(self::$dir . '/' . $name, 0755, true);
            file_put_contents(self::$dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};
use Whity\Sdk\Contribute\PluginPaymentGatewaysInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Testing\FakePaymentGateway;
final class Plugin implements PluginInterface, PluginPaymentGatewaysInterface
{
    public function getName(): string    { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getPaymentGateways(): array { {$body} }
}
PHP);
        }
    }

    public static function tearDownAfterClass(): void
    {
        foreach (array_keys(self::PLUGINS) as $base) {
            @unlink(self::$dir . '/' . $base . self::$tag . '/Plugin.php');
            @rmdir(self::$dir . '/' . $base . self::$tag);
        }
        @rmdir(self::$dir);
    }

    public function testEachKeyBelongsToTheFirstPluginThatOffersIt(): void
    {
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader(self::$dir, new Router(''), $permissions, new HookManager());
        $gateways = new Gateways(new AccountingDb(new PDO('sqlite::memory:')));
        $loader->setPaymentGateways($gateways);
        $loader->load();

        self::assertInstanceOf(CashGateway::class, $gateways->get('cash'));
        self::assertNotNull($gateways->get('card'));
        self::assertNotNull($gateways->get('second'), 'a refused one doesn\'t take the plugin\'s others with it');
        self::assertNotNull($gateways->get('other'), 'nor does another plugin that throws');
        self::assertNull($gateways->get('Bad key'));
        self::assertSame(['cash', 'card', 'second', 'other'], array_keys($gateways->labels()));
    }
}
