<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Settings;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Entitlement\EntitlementRegistry;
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

    /** @phpstan-impure the file changes between calls */
    private function siteName(): string
    {
        return $this->settings->getGlobal()[SettingsRegistry::SITE_NAME];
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

    /** WHIT-1808: below a plan and an operator's own choice, above Whity's default. */
    public function testItSaysWhatAWorkspaceWithoutAPlanHas(): void
    {
        $feature = EntitlementRegistry::BRAND_REPLACE_PRODUCT;
        self::assertSame('true', EntitlementRegistry::defaultFor($feature));

        $this->product(['name' => 'Learnco', 'plan' => [$feature => false, 'members.max' => 25, 'ai.enabled_typo' => true]]);
        self::assertSame('false', EntitlementRegistry::defaultFor($feature));
        self::assertSame('25', EntitlementRegistry::defaultFor(EntitlementRegistry::MEMBERS_MAX));

        $this->product(['name' => 'Learnco', 'plan' => [$feature => 'perhaps']]);
        self::assertSame('true', EntitlementRegistry::defaultFor($feature), 'a value it would refuse is left out');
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

    /**
     * Every installation that isn't a product: no file and no WHITY_PRODUCT_FILE.
     * Each reader the product file touches must answer as it did before the file
     * existed, so what is expected here comes from Whity's own table of defaults.
     */
    public function testAnInstallationWithoutTheFileIsUnchanged(): void
    {
        unset($_ENV[ProductFile::ENV]);
        ProductFile::forget();
        self::assertFileDoesNotExist(dirname(__DIR__, 4) . '/product.json', 'Whity itself must not ship one');
        $log = (string) tempnam(sys_get_temp_dir(), 'log');
        $before = (string) ini_set('error_log', $log);

        try {
            /** @var array<string, string> $own */
            $own = (new \ReflectionClassConstant(SettingsRegistry::class, 'DEFAULTS'))->getValue();
            self::assertSame($own, SettingsRegistry::defaults(), 'every setting, in the same order');
            foreach ($own as $key => $value) {
                self::assertSame($value, SettingsRegistry::defaultFor($key), $key);
            }
            self::assertEquals($own + ['learnco:mode' => 'simple'], $this->settings->getGlobal());

            // What reads a setting, then an environment variable: '' when neither is set.
            foreach (['NAVIGATION_HOME_PATH', 'NAVIGATION_BACK_TO_PRODUCT_URL', 'NAVIGATION_BACK_TO_PRODUCT_LABEL', 'BRANDING_CREDIT_LABEL', 'BRANDING_CREDIT_URL'] as $name) {
                $key = constant(SettingsRegistry::class . '::' . $name);
                self::assertSame('', HomeLinks::pick($this->settings, $key, 'WHITY_TEST_UNSET'), $key);
                self::assertSame('', HomeLinks::pick(null, $key, 'WHITY_TEST_UNSET'), $key);
            }
            self::assertSame(HomeLinks::DEFAULT_HOME, HomeLinks::homePath($this->settings));
            self::assertSame([], HiddenNavIds::all($this->settings));

            self::assertSame('Whity', (new BrandingService($this->settings))->productName());
            $this->settings->setGlobal(SettingsRegistry::SITE_NAME, 'Example Academy');
            self::assertSame('Example Academy', (new BrandingService($this->settings))->productName());
            self::assertSame('Example Academy', $this->siteName());
            self::assertSame('', file_get_contents($log), 'nothing is logged');
        } finally {
            ini_set('error_log', $before);
            unlink($log);
        }
    }

    public function testABrokenOrMissingFileLeavesWhitysDefaults(): void
    {
        file_put_contents($this->path, '{ not json');
        ProductFile::forget();
        self::assertSame('Whity', $this->siteName());

        unlink($this->path);
        ProductFile::forget();
        self::assertSame('Whity', $this->siteName());
    }

    public function testARunningAppReadsTheFileAgainOnlyInDevelopment(): void
    {
        $this->product(['name' => 'Learnco']);
        self::assertSame('Learnco', $this->siteName());

        file_put_contents($this->path, '{"name": "Learnco Two"}');
        self::assertSame('Learnco', $this->siteName());

        $_ENV['APP_ENV'] = 'development';
        sleep(1);
        self::assertSame('Learnco Two', $this->siteName());
    }
}
