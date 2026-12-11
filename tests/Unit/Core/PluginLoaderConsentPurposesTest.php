<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use Whity\Core\Customers\ConsentPurposes;
use Whity\Core\Hooks\HookManager;
use Whity\Core\PluginLoader;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Sdk\Customers\ConsentPurpose;
use Whity\Sdk\Customers\Consents;
use Whity\Sdk\Testing\FakeConsents;

/**
 * What a plugin may ask a customer (SDK 1.220, WHIT-1593), through the real
 * PluginLoader: under its own namespace, in English and Arabic, with a version
 * and a scope core knows. A mistake drops that purpose alone; core's own
 * purposes can't be taken.
 */
final class PluginLoaderConsentPurposesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/whity_consents_' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $plugin) {
            foreach (array_diff(scandir($plugin) ?: [], ['.', '..']) as $file) {
                unlink($plugin . '/' . $file);
            }
            rmdir($plugin);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    public function testOnlyWellFormedPurposesOfItsOwnAreKept(): void
    {
        $this->plugin('ConsentClub', "[
            self::p('consentclub.offers'),
            self::p('consentclub.offers'),
            self::p('marketing'),
            self::p('other.offers'),
            self::p('consentclub.no_text', text: ['en' => 'Offers', 'ar' => '']),
            self::p('consentclub.no_version', version: ' '),
            self::p('consentclub.odd_scope', scope: 'everywhere'),
            self::p('consentclub.points', scope: ConsentPurpose::PLATFORM),
            'consentclub.string',
        ]");
        $this->plugin('ConsentBroken', "throw new \\RuntimeException('no')");
        $permissions = new PermissionRegistry();
        $permissions->registerCorePermissions();
        $loader = new PluginLoader($this->dir, new Router(''), $permissions, new HookManager());
        $loader->load();

        self::assertCount(2, $loader->getPlugins(), 'each of them still loads');
        self::assertSame(['consentclub.offers', 'consentclub.points'], array_map(static fn (ConsentPurpose $p): string => $p->key(), $loader->getConsentPurposes(1)));

        $purposes = new ConsentPurposes(static fn (int $tenantId): array => $loader->getConsentPurposes($tenantId));
        self::assertSame([Consents::MARKETING, 'consentclub.offers'], array_keys($purposes->forWorkspace(1)));
        self::assertSame([Consents::MARKETING, Consents::PROFILE_SHARE, 'consentclub.points'], array_keys($purposes->forPlatform(1)));

        self::assertTrue($loader->disablePlugin('ConsentClub\Plugin'));
        self::assertSame([], $loader->getConsentPurposes(1), 'a plugin that is off asks nothing');
    }

    public function testCorePurposesAreWrittenInBothLanguages(): void
    {
        foreach (ConsentPurposes::core() as $key => $purpose) {
            self::assertSame($key, $purpose->key());
            self::assertNotSame('', $purpose->label()['ar']);
            self::assertNotSame('', $purpose->text()['ar']);
            self::assertSame(ConsentPurposes::CORE_VERSION, $purpose->version);
            self::assertStringNotContainsString('ويتي', $purpose->text()['ar'], 'Whity stays in Latin letters');
        }
        self::assertArrayNotHasKey(Consents::FULFIL, ConsentPurposes::core(), 'fulfilling an order is not a choice');
    }

    public function testTheFakeAnswersLikeTheHost(): void
    {
        $vendor = new FakeConsents();
        self::assertFalse($vendor->allows(7, Consents::MARKETING), 'never asked is a no');
        $vendor->answer(7, Consents::MARKETING, true);
        $vendor->answer(7, Consents::MARKETING, false);
        self::assertFalse($vendor->allows(7, Consents::MARKETING), 'the latest answer counts');
        $vendor->answer(7, Consents::MARKETING, true, onPlatform: true);
        self::assertFalse($vendor->allowsOnPlatform(7, Consents::MARKETING), 'a vendor is not the platform');
        $vendor->fulfils(7);
        self::assertTrue($vendor->allows(7, Consents::FULFIL));

        $owner = new FakeConsents(ownsPlatform: true);
        $owner->answer(7, Consents::MARKETING, true, onPlatform: true);
        self::assertTrue($owner->allowsOnPlatform(7, Consents::MARKETING));
        self::assertFalse($owner->allows(7, Consents::MARKETING), 'yes to the platform is not yes here');
    }

    private function plugin(string $name, string $purposes): void
    {
        mkdir($this->dir . '/' . $name, 0755, true);
        file_put_contents($this->dir . "/{$name}/Plugin.php", <<<PHP
<?php
declare(strict_types=1);
namespace {$name};

use Whity\Sdk\Contribute\ConsentPurposesInterface;
use Whity\Sdk\Customers\ConsentPurpose;
use Whity\Sdk\PluginInterface;

final class Plugin implements PluginInterface, ConsentPurposesInterface
{
    public function getName(): string       { return '{$name}'; }
    public function getVersion(): string    { return '1.0.0'; }
    public function getRoutes(): array      { return []; }
    public function getPermissions(): array { return []; }
    public function getHooks(): array       { return []; }
    public function getMigrations(): array  { return []; }
    public function getConsentPurposes(): array { return {$purposes}; }

    /** @param array{en: string, ar: string} \$text */
    private static function p(string \$key, array \$text = ['en' => 'Offers that use your points.', 'ar' => 'عروض تستخدم نقاطك.'], string \$version = '2027-01', string \$scope = ConsentPurpose::WORKSPACE): ConsentPurpose
    {
        return new ConsentPurpose(\$key, ['en' => 'Offers', 'ar' => 'العروض'], \$text, \$version, \$scope);
    }
}
PHP);
    }
}
