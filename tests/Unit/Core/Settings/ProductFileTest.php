<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Settings;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Core\Navigation\HiddenNavIds;
use Whity\Core\Navigation\HomeLinks;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\PluginSettingsRegistry;
use Whity\Core\Settings\ProductFile;
use Whity\Core\Settings\SettingsCatalog;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/** product.json sets defaults: below everything a person or the deployment chose (WHIT-1723). */
final class ProductFileTest extends TestCase
{
    private string $path;
    private PDO $pdo;
    private SettingsService $settings;

    protected function setUp(): void
    {
        $this->path = (string) tempnam(sys_get_temp_dir(), 'product');
        $_ENV[ProductFile::ENV] = $this->path;

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->sqliteCreateFunction('NOW', static fn (): string => date('Y-m-d H:i:s'), 0);
        $this->pdo->exec('CREATE TABLE app_settings (id INTEGER PRIMARY KEY, setting_key TEXT NOT NULL UNIQUE, value TEXT, updated_at TEXT)');
        $this->pdo->exec('CREATE TABLE tenant_settings (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, setting_key TEXT NOT NULL, value TEXT, updated_at TEXT, UNIQUE (tenant_id, setting_key))');

        $plugins = new PluginSettingsRegistry();
        $plugins->register('Learnco', ['mode' => ['type' => 'enum', 'options' => ['simple', 'full'], 'default' => 'simple']]);
        $this->settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo),
            new SettingsCatalog($plugins),
        );
    }

    protected function tearDown(): void
    {
        unset($_ENV[ProductFile::ENV], $_ENV[HomeLinks::HOME_ENV], $_ENV['APP_ENV']);
        ProductFile::forget();
        @unlink($this->path);
    }

    /** @param array<string, mixed> $file */
    private function product(array $file): void
    {
        file_put_contents($this->path, json_encode($file, JSON_THROW_ON_ERROR));
        ProductFile::forget();
    }

    public function testItsValuesAreTheInstallationsDefaults(): void
    {
        $this->product([
            'name' => 'Learnco',
            'home' => '/admin/x/learnco-courses',
            'hide' => ['boards', 'sales'],
            'theme' => 'learnco.brand',
            'settings' => ['timezone' => 'Europe/Amsterdam', 'mcp.enabled' => true, 'learnco:mode' => 'full'],
        ]);

        $global = $this->settings->getGlobal();
        self::assertSame('Learnco', $global[SettingsRegistry::SITE_NAME]);
        self::assertSame('learnco.brand', $global[SettingsRegistry::BRANDING_THEME]);
        self::assertSame('Europe/Amsterdam', $this->settings->effective(7)[SettingsRegistry::TIMEZONE]);
        self::assertSame('true', $global[SettingsRegistry::MCP_ENABLED]);
        self::assertSame('full', $global['learnco:mode']);
        self::assertSame('/admin/x/learnco-courses', HomeLinks::homePath($this->settings));
        self::assertSame(['boards', 'sales'], HiddenNavIds::all($this->settings));
        self::assertSame([], $this->settings->storedGlobals(), 'nothing is written');
    }

    public function testAnAdministratorsChoiceWinsAndClearingItBringsTheProductsBack(): void
    {
        $this->product(['name' => 'Learnco', 'hide' => ['boards'], 'home' => '/tasks']);

        $this->settings->setGlobal(SettingsRegistry::SITE_NAME, 'Example Academy');
        $this->settings->setGlobal(SettingsRegistry::NAVIGATION_HIDDEN_IDS, '');
        $this->product(['name' => 'Learnco 2', 'hide' => ['boards', 'sales'], 'home' => '/tasks']);
        self::assertSame('Example Academy', $this->settings->getGlobal()[SettingsRegistry::SITE_NAME]);
        self::assertSame([], HiddenNavIds::all($this->settings), 'an emptied list stays empty');

        $this->settings->setGlobal(SettingsRegistry::SITE_NAME, null);
        self::assertSame('Learnco 2', $this->settings->getGlobal()[SettingsRegistry::SITE_NAME]);
    }

    public function testTheEnvironmentWinsOverTheFile(): void
    {
        $this->product(['name' => 'Learnco', 'home' => '/tasks']);
        $_ENV[HomeLinks::HOME_ENV] = '/calendar';

        self::assertSame('/calendar', HomeLinks::homePath($this->settings));
    }

    public function testAValueTheSettingRefusesIsLeftOutAndTheRestKept(): void
    {
        $this->product([
            'name' => 'Learnco',
            'home' => 'https://elsewhere.example',
            'settings' => ['timezone' => 'Mars/Olympus', 'branding_logo_wide' => 'x.png', 'learnco:mode' => 'other', 'locale' => ['en' => 1]],
        ]);

        $global = $this->settings->getGlobal();
        self::assertSame('Learnco', $global[SettingsRegistry::SITE_NAME]);
        self::assertSame(HomeLinks::DEFAULT_HOME, HomeLinks::homePath($this->settings));
        self::assertSame('UTC', $global[SettingsRegistry::TIMEZONE]);
        self::assertSame('', $global[SettingsRegistry::BRANDING_LOGO_WIDE]);
        self::assertSame('simple', $global['learnco:mode']);
        self::assertSame('en', $global[SettingsRegistry::LOCALE]);
    }

    public function testABrokenOrMissingFileLeavesWhitysDefaults(): void
    {
        file_put_contents($this->path, '{ not json');
        ProductFile::forget();
        self::assertSame('Whity', $this->settings->getGlobal()[SettingsRegistry::SITE_NAME]);

        unlink($this->path);
        ProductFile::forget();
        self::assertSame('Whity', $this->settings->getGlobal()[SettingsRegistry::SITE_NAME]);
    }

    public function testARunningAppReadsTheFileAgainOnlyInDevelopment(): void
    {
        $this->product(['name' => 'Learnco']);
        self::assertSame('Learnco', SettingsRegistry::defaultFor(SettingsRegistry::SITE_NAME));

        file_put_contents($this->path, '{"name": "Learnco Two"}');
        self::assertSame('Learnco', SettingsRegistry::defaultFor(SettingsRegistry::SITE_NAME));

        $_ENV['APP_ENV'] = 'development';
        sleep(1);
        self::assertSame('Learnco Two', SettingsRegistry::defaultFor(SettingsRegistry::SITE_NAME));
    }
}
