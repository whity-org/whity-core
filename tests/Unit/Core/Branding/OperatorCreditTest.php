<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Branding;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Branding\OperatorCredit;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;

/**
 * The operator's credit beside "Built on Whity" (branding.credit_label / _url).
 */
final class OperatorCreditTest extends TestCase
{
    private SettingsService $settings;

    protected function setUp(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $this->settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
    }

    protected function tearDown(): void
    {
        foreach ([OperatorCredit::LABEL_ENV, OperatorCredit::URL_ENV] as $name) {
            unset($_ENV[$name]);
            putenv($name);
        }
    }

    public function testNoCreditByDefault(): void
    {
        self::assertNull(OperatorCredit::fromSettings($this->settings));
        self::assertNull(OperatorCredit::fromSettings(null));
    }

    public function testStoredLabelAndUrl(): void
    {
        $this->settings->setGlobal(SettingsRegistry::BRANDING_CREDIT_LABEL, 'Enabled by Example Partner');
        self::assertSame(['label' => 'Enabled by Example Partner', 'url' => null], OperatorCredit::fromSettings($this->settings));

        $this->settings->setGlobal(SettingsRegistry::BRANDING_CREDIT_URL, 'https://partner.example');
        self::assertSame(
            ['label' => 'Enabled by Example Partner', 'url' => 'https://partner.example'],
            OperatorCredit::fromSettings($this->settings),
        );
    }

    public function testEnvironmentIsTheFallbackAndBadValuesAreDropped(): void
    {
        putenv(OperatorCredit::LABEL_ENV . '=Enabled by Example Partner');
        putenv(OperatorCredit::URL_ENV . '=javascript:alert(1)');
        self::assertSame(['label' => 'Enabled by Example Partner', 'url' => null], OperatorCredit::fromSettings($this->settings));

        putenv(OperatorCredit::LABEL_ENV . '=<script>');
        self::assertNull(OperatorCredit::fromSettings($this->settings));
    }

    public function testValidation(): void
    {
        self::assertNull(OperatorCredit::validateLabel(''));
        self::assertNotNull(OperatorCredit::validateLabel(str_repeat('a', 61)));
        self::assertNotNull(OperatorCredit::validateUrl('http://partner.example'));
        self::assertNull(OperatorCredit::validateUrl(''));
    }
}
