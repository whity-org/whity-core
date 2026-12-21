<?php

declare(strict_types=1);

namespace Tests\Integration\DesktopPlugins;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\DesktopModuleSettingsApiHandler;
use Whity\Api\DesktopPluginsApiHandler;
use Whity\Core\DesktopPlugins\DesktopModuleDefaults;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-1699: a workspace's admin sets where each desktop module starts, and the
 * workspace's devices read it on the catalogue they already read.
 *
 * FrontDesk and Labels have a desktop release and are on; Closed has a release
 * but is off for the workspace; Gone has a release but is no longer loaded.
 */
final class DesktopModuleDefaultsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SettingsService $settings;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        foreach (['FrontDesk', 'Labels', 'Closed', 'Gone'] as $name) {
            $this->pdo->exec(
                "INSERT INTO desktop_plugin_releases (plugin_name, version, sha256, size_bytes, storage_path)
                 VALUES ('{$name}', '1.0.0', '" . str_repeat('a', 64) . "', 1, '{$name}/1.0.0/package.zip')"
            );
        }
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        TenantContext::reset();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAWorkspaceThatNeverSetOneSaysNothing(): void
    {
        self::assertSame(['Closed' => null, 'FrontDesk' => null, 'Gone' => null, 'Labels' => null], $this->catalogue());
        $modules = $this->call('show')['body']['data']['modules'];
        self::assertSame(
            [
                ['name' => 'FrontDesk', 'label' => ['en' => 'Front desk', 'ar' => 'الاستقبال'], 'start' => null],
                ['name' => 'Labels', 'label' => ['en' => 'Labels', 'ar' => 'Labels'], 'start' => null],
            ],
            $modules,
            'only released modules that are loaded and on here'
        );
    }

    public function testAnAdminsChoiceReachesTheWorkspacesDevicesAndNoOthers(): void
    {
        $saved = $this->call('update', ['modules' => ['FrontDesk' => 'allowed', 'Labels' => 'off']]);
        self::assertSame(200, $saved['status']);
        self::assertSame(['allowed', 'off'], array_column($saved['body']['data']['modules'], 'start'));
        self::assertSame('allowed', $this->catalogue()['FrontDesk']);

        // One module changes; the other keeps its setting, and null takes one back.
        $this->call('update', ['modules' => ['FrontDesk' => null]]);
        self::assertSame(['FrontDesk' => null, 'Labels' => 'off'], array_intersect_key($this->catalogue(), ['FrontDesk' => 1, 'Labels' => 1]));

        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertNull($this->catalogue()['Labels'], 'another workspace is untouched');
    }

    public function testNamesThatAreNotTheWorkspacesModulesAreIgnored(): void
    {
        $saved = $this->call('update', ['modules' => ['Never' => 'allowed', 'Closed' => 'allowed', 'Gone' => 'off', 'Labels' => 'allowed']]);
        self::assertSame(200, $saved['status']);
        self::assertSame('{"Labels":"allowed"}', $this->stored());

        // A choice stored before its plugin went away is kept, and listed nowhere.
        $this->settings->setTenant(1, SettingsRegistry::DESKTOP_MODULE_DEFAULTS, '{"Removed":"allowed"}');
        self::assertArrayNotHasKey('Removed', $this->catalogue());
        self::assertNotContains('Removed', array_column($this->call('show')['body']['data']['modules'], 'name'));
        $this->call('update', ['modules' => ['Labels' => 'off']]);
        self::assertSame('{"Labels":"off","Removed":"allowed"}', $this->stored());
    }

    public function testAnUnknownStartIsRefusedAndNothingChanges(): void
    {
        foreach (['always', true, ['off'], ''] as $bad) {
            self::assertSame(422, $this->call('update', ['modules' => ['Labels' => 'off', 'FrontDesk' => $bad]])['status']);
        }
        self::assertSame(422, $this->call('update', ['modules' => 'off'])['status']);
        self::assertSame(422, $this->call('update', [])['status']);
        self::assertSame('{}', $this->stored());

        self::assertNull(SettingsRegistry::validate(SettingsRegistry::DESKTOP_MODULE_DEFAULTS, '{}'));
        foreach (['', '[]', '{"Labels":"always"}', '{"../x":"off"}', 'off'] as $bad) {
            self::assertNotNull(SettingsRegistry::validate(SettingsRegistry::DESKTOP_MODULE_DEFAULTS, $bad), $bad);
        }
        self::assertTrue(SettingsRegistry::isOwnScreen(SettingsRegistry::DESKTOP_MODULE_DEFAULTS), 'never on the generic settings API');
    }

    public function testAStoredValueThisVersionDoesNotKnowReadsAsNotSet(): void
    {
        $this->pdo->exec(
            "INSERT INTO tenant_settings (tenant_id, setting_key, value) VALUES (1, 'desktop.module_defaults', '{\"FrontDesk\":\"sometimes\",\"Labels\":\"off\"}')"
        );
        self::assertSame([null, 'off'], [$this->catalogue()['FrontDesk'], $this->catalogue()['Labels']]);
    }

    public function testTheSystemTenantHasNone(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(0);
        self::assertSame(404, $this->call('show')['status']);
        self::assertSame(404, $this->call('update', ['modules' => ['Labels' => 'off']])['status']);
    }

    private function stored(): string
    {
        return $this->settings->effective(1)[SettingsRegistry::DESKTOP_MODULE_DEFAULTS];
    }

    /** @return array<string, string|null> what a device of the current workspace reads */
    private function catalogue(): array
    {
        $handler = new DesktopPluginsApiHandler('/nowhere', $this->pdo, new DesktopModuleDefaults($this->settings));
        $response = $handler->catalog(new Request('GET', '/api/desktop-plugins'));
        self::assertSame(200, $response->getStatusCode());

        return array_column(json_decode($response->getBody(), true)['data'], 'moduleDefault', 'name');
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, ?array $body = null): array
    {
        $handler = new DesktopModuleSettingsApiHandler(
            $this->pdo,
            new DesktopModuleDefaults($this->settings),
            static fn (string $name): bool => $name !== 'Closed',
            static fn (): array => [
                'FrontDesk' => ['en' => 'Front desk', 'ar' => 'الاستقبال'],
                'Labels' => ['en' => 'Labels', 'ar' => 'Labels'],
                'Closed' => ['en' => 'Closed', 'ar' => 'Closed'],
                'NoRelease' => ['en' => 'NoRelease', 'ar' => 'NoRelease'],
            ],
        );
        $request = new Request($body === null ? 'GET' : 'PUT', '/api/settings/desktop-modules', [], $body === null ? '' : (string) json_encode($body));
        $response = $handler->{$method}($request);

        return ['status' => $response->getStatusCode(), 'body' => json_decode($response->getBody(), true) ?? []];
    }
}
