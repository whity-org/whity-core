<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Branding;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ThemesApiHandler;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Skin\SkinLibrary;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Theme\ThemeRepository;

/**
 * WHIT-2332 (SK.4): who decides where the menu stands. Workspace 1 makes a
 * choice of its own, workspace 2 never does, and 0 is the installation.
 */
final class MenuStyleTest extends TestCase
{
    private const SKINS = __DIR__ . '/../../../../examples/skins/';

    private \PDO $pdo;
    private SettingsService $settings;
    private SkinLibrary $skins;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'One', 'one'), (2, 'Two', 'two')");
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->skins = new SkinLibrary(static fn (?int $workspace): array => [self::SKINS . 'fernlight', self::SKINS . 'aldermoor']);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** @phpstan-impure */
    private function menu(int $workspace, bool $withSkins = true): string
    {
        return (new BrandingService($this->settings, skins: $withSkins ? $this->skins : null))->effective($workspace)->toArray()['menuStyle'];
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    private function offered(int $workspace): array
    {
        TenantContext::setTenantId($workspace);
        $answer = (new ThemesApiHandler(new ThemeRepository($this->pdo), $this->settings, null, $this->skins))->list(new Request('GET', '/api/v1/themes'));
        TenantContext::reset();

        return json_decode($answer->getBody(), true)['data']['menu'];
    }

    public function test_nothing_changes_until_somebody_chooses(): void
    {
        self::assertSame('sidebar', $this->menu(1, false));
        foreach (['fernlight', 'aldermoor'] as $name) {
            $this->settings->setGlobal('branding_skin', 'sample.' . $name);
            $layout = (new BrandingService($this->settings, skins: $this->skins))->effective(1)->skin['shell']['layout'] ?? null;
            self::assertSame($layout, $this->menu(1), $name . ' keeps its own');
            self::assertSame($layout, $this->offered(1)['everywhere']);
        }
    }

    public function test_the_installations_choice_is_everybodys_with_or_without_a_skin(): void
    {
        $this->settings->setGlobal('branding.menu_style', 'topbar');
        self::assertSame(['topbar', 'topbar'], [$this->menu(1, false), $this->menu(2)]);

        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        foreach (['sidebar', 'topbar'] as $style) {
            $this->settings->setGlobal('branding.menu_style', $style);
            self::assertSame($style, $this->menu(1), 'over the skin');
        }
    }

    public function test_a_workspaces_choice_counts_only_while_the_installation_allows_it_and_is_kept(): void
    {
        $this->settings->setTenant(1, 'branding.menu_style', 'topbar');
        self::assertSame('sidebar', $this->menu(1), 'off until somebody turns it on');

        $this->settings->setGlobal('branding.workspace_menu', 'true');
        self::assertSame(['topbar', 'sidebar'], [$this->menu(1), $this->menu(2)]);

        $this->settings->setGlobal('branding.workspace_menu', 'false');
        self::assertSame('sidebar', $this->menu(1));
        self::assertSame(['allowed' => false, 'current' => 'topbar', 'installation' => '', 'everywhere' => 'sidebar', 'styles' => ['sidebar', 'topbar']], $this->offered(1));

        $this->settings->setGlobal('branding.workspace_menu', 'true');
        self::assertSame('topbar', $this->menu(1), 'back, as it was');
        $this->settings->setTenant(1, 'branding.menu_style', null);
        self::assertSame('sidebar', $this->menu(1));
    }

    public function test_the_switch_leaves_a_workspaces_look_alone(): void
    {
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $this->settings->setTenant(1, 'site_name', 'Example Bakery');
        $look = function (): array {
            $branding = (new BrandingService($this->settings, skins: $this->skins))->effective(1);

            return [$branding->siteName, $branding->skin['id'] ?? null, $branding->theme];
        };
        $before = $look();
        foreach (['true', 'false'] as $state) {
            $this->settings->setGlobal('branding.workspace_menu', $state);
            self::assertSame($before, $look());
        }
    }
}
