<?php

declare(strict_types=1);

namespace Tests\Core\i18n;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\i18n\HostWorkspaceDates;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\I18n\ArabicMonths;

/** The one place that says which country a workspace is in (WHIT-1837). */
final class WorkspaceCountryTest extends TestCase
{
    protected function setUp(): void
    {
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheCountryIsTheArabicLanguagesElseTheTimeZones(): void
    {
        $table = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/arabic-months.json'), true, 512, JSON_THROW_ON_ERROR);

        foreach ($table['workspaces'] as $row) {
            $country = WorkspaceCountry::of([SettingsRegistry::LOCALE => $row['locale'], SettingsRegistry::TIMEZONE => $row['timezone']]);
            self::assertSame($row['country'], $country, "{$row['locale']} in {$row['timezone']}");
            self::assertSame($row['months'], ArabicMonths::forCountry($country)->set(), "{$row['locale']} in {$row['timezone']}");
        }
        self::assertNull(WorkspaceCountry::of([]));
    }

    public function testTheZonesTheSettingsScreenListsAreTheOnesTheRuleGives(): void
    {
        $zones = WorkspaceCountry::levantZones();

        self::assertContains('Asia/Amman', $zones);
        self::assertContains('Asia/Hebron', $zones);
        foreach (\DateTimeZone::listIdentifiers() as $zone) {
            $months = ArabicMonths::forCountry(WorkspaceCountry::of([SettingsRegistry::TIMEZONE => $zone]))->set();
            self::assertSame(in_array($zone, $zones, true), $months === ArabicMonths::LEVANT, $zone);
        }

        $byKey = array_column(SettingsRegistry::describeTenantText(), null, 'key');
        self::assertSame($zones, $byKey[SettingsRegistry::TIMEZONE]['levantMonthZones'] ?? null);
        self::assertArrayNotHasKey('levantMonthZones', $byKey[SettingsRegistry::LOCALE]);
    }

    public function testAPluginReadsTheWorkspaceItRunsIn(): void
    {
        $pdo = SchemaFromMigrations::make();
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (71, 'Example Bakery', 'example-bakery'), (72, 'Example Cafe', 'example-cafe')");
        $settings = new SettingsService(new GlobalSettingsRepository($pdo), new TenantSettingsRepository($pdo));
        $settings->setTenant(71, SettingsRegistry::TIMEZONE, 'Asia/Amman');
        $settings->setTenant(72, SettingsRegistry::TIMEZONE, 'Africa/Cairo');
        $dates = new HostWorkspaceDates(new WorkspaceCountry($settings));
        $day = new \DateTimeImmutable('2026-12-06');

        TenantContext::setTenantId(71);
        self::assertSame('JO', $dates->country());
        self::assertSame('6 كانون الأول 2026', $dates->arabicMonths()->date($day));

        TenantContext::reset();
        TenantContext::setTenantId(72);
        self::assertSame('EG', $dates->country());
        self::assertSame('6 ديسمبر 2026', $dates->arabicMonths()->date($day));

        TenantContext::reset();
        self::assertNull($dates->country(), 'the installation is on UTC');
        self::assertSame('6 ديسمبر 2026', $dates->arabicMonths()->date($day));
    }

    public function testWithoutSettingsItIsYanayir(): void
    {
        self::assertNull((new WorkspaceCountry(null))->country(1));
        self::assertSame('يناير', (new WorkspaceCountry(null))->arabicMonths(1)->name(1));
    }
}
