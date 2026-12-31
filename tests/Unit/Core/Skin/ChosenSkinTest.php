<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Skin;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\BrandingApiHandler;
use Whity\Api\ThemesApiHandler;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Mail\EmailBranding;
use Whity\Core\Notification\Push\PushBranding;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\ProductFile;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Skin\HostWorkspaceSkin;
use Whity\Core\Skin\SkinLibrary;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeRepository;
use Whity\Sdk\Skin\Skin;

/**
 * WHIT-1722 (SK.1-SK.7): who gets which skin. Workspace 1 chooses for itself,
 * workspace 2 never does, and 0 is the installation.
 */
final class ChosenSkinTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../';
    private const FERNLIGHT = self::ROOT . 'examples/skins/fernlight';
    private const ALDERMOOR = self::ROOT . 'examples/skins/aldermoor';

    private \PDO $pdo;
    private SettingsService $settings;
    private string $temp;

    protected function setUp(): void
    {
        TenantContext::reset();
        ProductFile::forget();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'One', 'one'), (2, 'Two', 'two')");
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->temp = sys_get_temp_dir() . '/skins-' . bin2hex(random_bytes(5));
        mkdir($this->temp . '/assets', 0777, true);
        ini_set('error_log', $this->temp . '/log');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        ProductFile::forget();
        unset($_ENV[ProductFile::ENV]);
        ini_restore('error_log');
        foreach (['/skin.json', '/product.json', '/log'] as $file) {
            @unlink($this->temp . $file);
        }
        @rmdir($this->temp . '/assets');
        @rmdir($this->temp);
    }

    /** @param (\Closure(?int): list<string>)|null $folders */
    private function branding(?\Closure $folders = null): BrandingService
    {
        return new BrandingService($this->settings, skins: new SkinLibrary($folders ?? static fn (?int $workspace): array => [self::FERNLIGHT, self::ALDERMOOR]));
    }

    /**
     * What a page gets, read afresh each time.
     *
     * @return array<string, mixed>
     * @phpstan-impure
     */
    private static function shown(BrandingService $branding, int $workspace): array
    {
        return $branding->effective($workspace)->toArray();
    }

    /**
     * @return array<string, mixed>
     * @phpstan-impure
     */
    private static function publicPage(BrandingService $branding, int $workspace): array
    {
        return $branding->forPublicPage($workspace, 'Two');
    }

    public function test_installed_skins_change_nothing_until_one_is_chosen(): void
    {
        $this->settings->setTenant(2, 'branding_main_color', '#b74c05');
        $this->settings->setTenant(2, 'branding_theme', 'whity.harbour');
        $before = new BrandingService($this->settings);
        foreach ([0, 1, 2] as $workspace) {
            self::assertSame($before->effective($workspace)->toArray(), $this->branding()->effective($workspace)->toArray());
            self::assertSame($before->forPublicPage($workspace, 'Name'), $this->branding()->forPublicPage($workspace, 'Name'));
        }
    }

    /** WHIT-2312: a reader with Higher contrast gets it in the page's own colours. */
    public function test_a_public_page_carries_its_own_higher_contrast(): void
    {
        $this->settings->setTenant(2, 'branding_theme', 'whity.harbour');
        $branding = $this->branding();
        $high = array_filter($branding->effective(2)->themeHigh);
        self::assertNotSame([], $high);
        self::assertSame($high, self::publicPage($branding, 2)['theme_high'] ?? null);
    }

    public function test_the_installations_skin_reaches_every_workspace(): void
    {
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');

        foreach ([0, 1, 2] as $workspace) {
            $shown = $this->branding()->effective($workspace);
            self::assertSame('sample.fernlight', $shown->skin['id'] ?? null);
            self::assertSame('sample.fernlight', $shown->theme['id'] ?? null);
        }
        self::assertSame('Whity', $this->branding()->effective(0)->productName, 'PI.3: only site_name names the product');
    }

    public function test_a_products_file_chooses_the_installations_skin(): void
    {
        file_put_contents($this->temp . '/product.json', json_encode(['name' => 'Learnco', 'skin' => 'sample.fernlight']));
        $_ENV[ProductFile::ENV] = $this->temp . '/product.json';
        ProductFile::forget();

        $shown = $this->branding()->effective(1);
        self::assertSame('sample.fernlight', $shown->skin['id'] ?? null);
        self::assertSame('Learnco', $shown->siteName);
        self::assertSame([], $this->settings->storedGlobals(), 'nothing is written');

        $this->settings->setGlobal('branding_skin', '');
        self::assertNull($this->branding()->effective(1)->skin, 'an administrator can turn it off');
    }

    /** SDK 1.256: the skin's icon is the browser tab's too, until the workspace sets a square logo or a favicon itself. */
    public function test_an_icon_and_a_standalone_logo_follow_a_logo_set_by_hand(): void
    {
        $skin = Skin::make('orbit.one', 'Orbit')->logo('assets/a.svg', mark: 'assets/a.svg')->standaloneLogo('assets/a.svg')->icon('assets/icon.svg', tab: 'assets/tab.svg');
        file_put_contents($this->temp . '/skin.json', json_encode($skin->toArray()));
        foreach (['a', 'icon', 'tab'] as $file) {
            file_put_contents($this->temp . "/assets/{$file}.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
        }
        $this->settings->setGlobal('branding_skin', 'orbit.one');
        $folder = $this->temp;
        $shown = fn (): array => self::shown($this->branding(static fn (?int $workspace): array => [$folder]), 1);

        self::assertStringContainsString('/tab.svg', (string) $shown()['faviconUrl']);
        self::assertStringContainsString('/icon.svg', (string) $shown()['skin']['brand']['icon']['app']);
        self::assertNotNull($shown()['skin']['brand']['standalone']);

        $this->settings->setTenantAsset(1, 'branding_favicon', 'tenants/1/branding/favicon-ab.png');
        self::assertSame('/api/v1/branding/asset/1/favicon-ab.png', $shown()['faviconUrl']);
        $this->settings->setTenantAsset(1, 'branding_logo_square', 'tenants/1/branding/logo_square-ab.png');
        $this->settings->setTenantAsset(1, 'branding_logo_wide', 'tenants/1/branding/logo_wide-ab.png');
        $brand = $shown()['skin']['brand'];
        self::assertSame([null, null], [$brand['icon'], $brand['standalone']]);

        array_map('unlink', glob($this->temp . '/assets/*.svg') ?: []);
    }

    /**
     * WHIT-1808: the product's file turns the feature off for the workspaces that are already there,
     * with whatever they set and whatever plan they have, and a plan that sells it turns it on.
     */
    public function test_a_products_file_locks_the_brand_of_workspaces_that_already_exist(): void
    {
        $this->pdo->exec("INSERT INTO plans (id, plan_key, name) VALUES (11, 'team', 'Team'), (12, 'white-label', 'White label')");
        $this->pdo->exec("INSERT INTO plan_entitlements (plan_id, entitlement_key, value) VALUES (11, 'members.max', '25'), (12, 'brand.replace_product', 'true')");
        // Before the product's file came: one without a plan, one on a plan, both with logos and a theme set by hand.
        $this->pdo->exec('INSERT INTO tenant_plan (tenant_id, plan_id) VALUES (2, 11)');
        foreach ([1, 2] as $workspace) {
            $this->settings->setTenant($workspace, 'site_name', 'Orbit');
            $this->settings->setTenant($workspace, 'branding_theme', 'whity.harbour');
            $this->settings->setTenantAsset($workspace, 'branding_logo_wide', "tenants/{$workspace}/branding/logo_wide-ab.png");
        }
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (3, 'Never chose', 'three')");

        file_put_contents($this->temp . '/product.json', json_encode(['name' => 'Learnco', 'skin' => 'sample.fernlight', 'plan' => ['brand.replace_product' => false]]));
        $_ENV[ProductFile::ENV] = $this->temp . '/product.json';
        ProductFile::forget();
        $branding = new BrandingService(
            $this->settings,
            entitlements: new EntitlementService(new TenantEntitlementRepository($this->pdo)),
            skins: new SkinLibrary(static fn (?int $workspace): array => [self::FERNLIGHT]),
        );

        $product = self::shown($branding, 3);
        self::assertSame('Learnco', $product['siteName']);
        $locked = static function (int $workspace) use ($branding, $product): void {
            $shown = self::shown($branding, $workspace);
            self::assertTrue($branding->keepsProductBrand($workspace));
            self::assertSame(['Learnco', $product['logoWideUrl'], $product['logoSquareUrl'], 'sample.fernlight'], [$shown['siteName'], $shown['logoWideUrl'], $shown['logoSquareUrl'], $shown['skin']['id']]);
        };
        $locked(1);
        $locked(2);
        $locked(3);

        // To the plan that has it, and back.
        $this->pdo->exec('UPDATE tenant_plan SET plan_id = 12 WHERE tenant_id = 2');
        $own = self::shown($branding, 2);
        self::assertSame(['Orbit', '/api/v1/branding/asset/2/logo_wide-ab.png'], [$own['siteName'], $own['logoWideUrl']]);
        $this->pdo->exec('UPDATE tenant_plan SET plan_id = 11 WHERE tenant_id = 2');
        $locked(2);
        $this->pdo->exec('DELETE FROM tenant_plan WHERE tenant_id = 2');
        $locked(2);
    }

    /** WHIT-1808: without `brand.replace_product` the product's own logo, name and icon stay, whatever a workspace set. */
    public function test_the_products_brand_stays_without_the_plan_feature(): void
    {
        $entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $skins = new SkinLibrary(static fn (?int $workspace): array => [self::FERNLIGHT, self::ALDERMOOR]);
        $branding = new BrandingService($this->settings, entitlements: $entitlements, skins: $skins);
        $this->settings->setTenant(1, 'site_name', 'Orbit');
        $this->settings->setTenant(1, 'branding_main_color', '#b74c05');
        $this->settings->setTenantAsset(1, 'branding_logo_wide', 'tenants/1/branding/logo_wide-ab.png');
        $this->settings->setTenantAsset(1, 'branding_logo_square', 'tenants/1/branding/logo_square-ab.png');
        $this->settings->setTenantAsset(1, 'branding_favicon', 'tenants/1/branding/favicon-ab.png');
        $wide = '/api/v1/branding/asset/1/logo_wide-ab.png';

        // No product skin: the feature means nothing here.
        $entitlements->set(1, EntitlementRegistry::BRAND_REPLACE_PRODUCT, 'false');
        self::assertFalse($branding->keepsProductBrand(1));
        self::assertSame($wide, $branding->effective(1)->logoWideUrl);

        // A product, and the feature granted: the workspace's own, as before.
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        $entitlements->set(1, EntitlementRegistry::BRAND_REPLACE_PRODUCT, 'true');
        self::assertNull($branding->productBrand(1));
        $own = self::shown($branding, 1);
        self::assertSame(['Orbit', $wide], [$own['siteName'], $own['logoWideUrl']]);

        // Without it: the product's, and only the colour is the workspace's.
        $entitlements->set(1, EntitlementRegistry::BRAND_REPLACE_PRODUCT, 'false');
        $product = self::shown($branding, 2);
        $kept = self::shown($branding, 1);
        foreach (['siteName', 'logoWideUrl', 'logoWideDarkUrl', 'logoSquareUrl', 'logoSquareDarkUrl', 'faviconUrl'] as $field) {
            self::assertSame($product[$field], $kept[$field], $field);
        }
        self::assertSame($product['skin']['brand'], $kept['skin']['brand']);
        self::assertSame('#b74c05', $kept['mainColor']);
        self::assertSame('One', $branding->forPublicPage(1, 'One')['name']);
        self::assertSame($product['siteName'], EmailBranding::forTenant($this->settings, $branding, 1)->siteName);
        self::assertSame($wide, $branding->productBrand(1)['own']['logoWideUrl'] ?? null, 'still there, for its papers');

        // Another skin changes the look, not whose product it is.
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $other = self::shown($branding, 1);
        self::assertSame('sample.aldermoor', $other['skin']['id']);
        self::assertSame($product['skin']['brand'], $other['skin']['brand']);
        self::assertSame($product['logoWideUrl'], $other['logoWideUrl']);
        self::assertSame($product['siteName'], $other['siteName']);

        // The operator's own is never the workspace's to lose, and the workspace's comes back.
        self::assertFalse($branding->keepsProductBrand(0));
        $this->settings->setTenant(1, 'branding_skin', null);
        $entitlements->set(1, EntitlementRegistry::BRAND_REPLACE_PRODUCT, 'true');
        self::assertSame($own, self::shown($branding, 1));
    }

    public function test_one_workspaces_choice_stays_its_own(): void
    {
        $plain = (new BrandingService($this->settings))->effective(2)->toArray();
        $public = (new BrandingService($this->settings))->forPublicPage(2, 'Two');
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $branding = $this->branding();

        self::assertSame('sample.aldermoor', $branding->effective(1)->skin['id'] ?? null);
        self::assertSame($plain, self::shown($branding, 2));
        self::assertSame($public, self::publicPage($branding, 2));

        // Signed in to 1 and looking at a public page of 2: still 2's look, and the other way round.
        TenantContext::setTenantId(1);
        self::assertSame($public, self::publicPage($branding, 2));
        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame('sample.aldermoor', $branding->forPublicPage(1, 'One')['skin']['id'] ?? null);
    }

    public function test_a_kept_answer_is_never_another_workspaces(): void
    {
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $handler = new BrandingApiHandler($this->branding(), new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'), null);
        $ask = static fn (string $host, array $more = []) => $handler->get(new Request('GET', '/api/v1/branding', ['Host' => $host] + $more, ''));

        $one = $ask('one.whity.test');
        $two = $ask('two.whity.test');
        self::assertSame('sample.aldermoor', json_decode($one->getBody(), true)['data']['skin']['id']);
        self::assertArrayNotHasKey('skin', json_decode($two->getBody(), true)['data']);
        self::assertSame('public, no-cache', $two->getHeaders()['cache-control'], 'asked again on every use');
        self::assertStringContainsString('Host', $two->getHeaders()['vary']);
        // One's copy held against two's address is not taken for two's.
        self::assertSame(200, $ask('two.whity.test', ['If-None-Match' => $one->getHeaders()['etag']])->getStatusCode());

        // The same address after the skin is taken away: the old copy no longer matches.
        $this->settings->setTenant(1, 'branding_skin', null);
        $after = $ask('one.whity.test', ['If-None-Match' => $one->getHeaders()['etag']]);
        self::assertSame(200, $after->getStatusCode());
        self::assertArrayNotHasKey('skin', json_decode($after->getBody(), true)['data']);
    }

    public function test_a_workspace_keeps_the_products_shell_and_menu(): void
    {
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $product = $this->branding()->effective(2)->skin;
        $own = $this->branding()->effective(1)->skin;

        self::assertNotNull($product);
        self::assertNotNull($own);
        self::assertSame('sample.aldermoor', $own['id'] ?? null);
        self::assertSame($product['shell'] ?? null, $own['shell'] ?? null);
        self::assertSame($product['attributes']['tone'], $own['attributes']['tone']);
        self::assertNotSame($product['attributes']['table'], $own['attributes']['table'], 'its look is its own');

        // An empty choice doesn't step out of the product either.
        $this->settings->setTenant(1, 'branding_skin', '');
        self::assertSame('sample.fernlight', $this->branding()->effective(1)->skin['id'] ?? null);
    }

    public function test_what_a_workspace_set_itself_wins_over_the_skin(): void
    {
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        $this->settings->setTenant(1, 'site_name', 'Acme');
        $this->settings->setTenantAsset(1, 'branding_logo_wide', 'tenants/1/branding/logo_wide-a.png');
        $this->settings->setTenant(1, 'branding_main_color', '#B74C05');
        $this->settings->setTenant(1, 'branding_theme_overrides', '{"shape":"square","font":"cairo"}');

        $shown = $this->branding()->effective(1);
        self::assertNotNull($shown->skin);
        self::assertNotNull($shown->theme);
        self::assertSame('Acme', $shown->siteName);
        self::assertNull($shown->skin['brand']['name'], 'the page writes the name the workspace set');
        self::assertSame('/api/v1/branding/asset/1/logo_wide-a.png', $shown->logoWideUrl);
        self::assertNull($shown->skin['brand']['logo']);
        self::assertSame('#b74c05', $shown->mainColor);
        self::assertSame('#b74c05', $shown->theme['light']['brand'] ?? null, 'kept exactly');
        self::assertStringContainsString('cairo', $shown->theme['vars']['font-sans'] ?? '');
        self::assertNotSame($this->branding()->effective(2)->theme['vars'] ?? null, $shown->theme['vars']);
    }

    public function test_higher_contrast_still_works_in_a_skin(): void
    {
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');

        self::assertNotSame([], $this->branding()->effective(0)->themeHigh['light']);
    }

    /** WHIT-2201: the reason was only a line in the log. */
    public function test_a_skin_that_is_left_out_says_why(): void
    {
        $folder = $this->temp . '/orbit';
        mkdir($folder);
        file_put_contents($folder . '/skin.json', '{"id":"orbit.one"}');
        $dropped = ['plugin' => 'Northwind', 'skin' => 'skin', 'problem' => 'It is not a path.'];
        $library = new SkinLibrary(static fn (): array => [$folder], static fn (): array => [$dropped]);

        $problems = $library->problems();
        self::assertSame($dropped, $problems[0]);
        self::assertSame('orbit', $problems[1]['skin']);
        self::assertNotSame('', $problems[1]['problem']);

        Skin::make('orbit.one', 'Orbit')->colour('#1b5e8c')->save($folder);
        self::assertSame([$dropped], $library->problems(), 'gone once it is repaired');
    }

    /** WHIT-2201: `border` threw in dark mode, and a role no skin set threw in both. */
    public function test_a_plugin_gets_every_role_in_both_modes(): void
    {
        $skin = new HostWorkspaceSkin($this->branding());
        foreach (['', 'sample.fernlight'] as $chosen) {
            $this->settings->setGlobal('branding_skin', $chosen);
            foreach ([...ThemeCompiler::overridableRoles(), 'border', 'divider', 'sidebar-border', 'overlay'] as $role) {
                foreach (['light', 'dark'] as $mode) {
                    self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $skin->colour($role, $mode), "{$role} {$mode}");
                }
            }
        }
        $this->settings->setGlobal('branding_skin', '');
        self::assertSame('#232323', $skin->colour('border', 'dark'), 'a tenth of white on the page');
        self::assertSame($skin->colour('primary'), $skin->colour('link'));
    }

    /** WHIT-2201: the product's name stood beside Whity's blue. */
    public function test_the_instances_emails_take_the_skins_colour_until_one_is_set(): void
    {
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        $main = $this->branding()->effective(0)->mainColor;
        self::assertNotNull($main);
        self::assertSame($main, EmailBranding::forTenant($this->settings, $this->branding(), 0)->brandColor);

        $this->settings->setGlobal('mail.brand_color', '#112233');
        self::assertSame('#112233', EmailBranding::forTenant($this->settings, $this->branding(), 0)->brandColor);
    }

    /** @phpstan-impure */
    private static function colour(BrandingService $branding, int $workspace): ?string
    {
        return $branding->effective($workspace)->brandColour();
    }

    /** WHIT-2264: where there is room for one colour, a workspace on a theme isn't Whity's blue. */
    public function test_a_theme_or_skin_gives_its_colour_to_emails_notifications_and_links(): void
    {
        $branding = $this->branding();
        self::assertNull(self::colour($branding, 2));
        self::assertSame(EmailBranding::DEFAULT_COLOR, EmailBranding::forTenant($this->settings, $branding, 2)->brandColor);

        $this->settings->setTenant(2, 'branding_theme', 'whity.harbour');
        $colour = (string) self::colour($branding, 2);
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $colour);
        self::assertNull($branding->effective(2)->mainColor, 'Settings still says that no colour was set by hand');
        self::assertSame($colour, self::publicPage($branding, 2)['main_color']);
        self::assertSame($colour, EmailBranding::forTenant($this->settings, $branding, 2)->brandColor);
        self::assertStringContainsString('c=' . substr($colour, 1), PushBranding::fromPdo($this->pdo)->forWorkspace(2)['icon']);

        $this->settings->setTenant(2, 'branding_main_color', '#b74c05');
        self::assertSame('#b74c05', EmailBranding::forTenant($this->settings, $branding, 2)->brandColor, 'a colour set by hand wins');
    }

    /** WHIT-2264: what the queue sends looks like what the web sends. */
    public function test_the_background_knows_the_same_themes_and_skins(): void
    {
        $theme = ['schemaVersion' => 1, 'id' => 'orbit.night', 'version' => '1.0.0', 'name' => ['en' => 'Night'], 'colour' => ['seeds' => ['primary' => '#7a1fa2']]];
        $this->settings->setTenant(1, 'branding_theme', 'orbit.night');
        $this->settings->setTenant(2, 'branding_skin', 'sample.fernlight');
        $background = BrandingService::forBackground(
            $this->pdo,
            static fn (): array => [['plugin' => 'Orbit', 'theme' => $theme]],
            new SkinLibrary(static fn (?int $workspace): array => [self::FERNLIGHT]),
        );

        self::assertSame('orbit.night', $background->effective(1)->theme['id'] ?? null);
        self::assertSame('sample.fernlight', $background->effective(2)->skin['id'] ?? null);
        self::assertSame($this->branding()->effective(2)->brandColour(), EmailBranding::forTenant($this->settings, $background, 2)->brandColor);
    }

    public function test_a_skin_that_is_gone_or_broken_leaves_todays_look_and_one_line_in_the_log(): void
    {
        $plain = (new BrandingService($this->settings))->effective(1)->toArray();
        $this->settings->setGlobal('branding_skin', 'orbit.one');

        $gone = $this->branding();
        self::assertSame($plain, self::shown($gone, 1));
        self::assertSame($plain, self::shown($gone, 1));
        self::assertSame(1, substr_count((string) file_get_contents($this->temp . '/log'), 'orbit.one'));

        Skin::make('orbit.one', 'Orbit')->colour('#1b5e8c')->save($this->temp);
        $folder = $this->temp;
        $branding = $this->branding(static fn (?int $workspace): array => [$folder]);
        self::assertSame('orbit.one', $branding->effective(1)->skin['id'] ?? null);

        // Broken while the app runs, then removed.
        file_put_contents($folder . '/skin.json', '{"id": "orbit.one", ');
        self::assertSame($plain, self::shown($branding, 1));
        unlink($folder . '/skin.json');
        self::assertSame($plain, self::shown($branding, 1));

        $throws = $this->branding(static fn (?int $workspace): array => throw new \RuntimeException('no plugins'));
        self::assertSame($plain, self::shown($throws, 1));
    }

    public function test_a_workspace_can_only_choose_a_skin_whose_plugin_is_on_there(): void
    {
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $branding = $this->branding(static fn (?int $workspace): array => $workspace === null ? [self::ALDERMOOR] : []);

        self::assertNull($branding->effective(1)->skin);
    }

    public function test_only_a_file_the_skin_names_is_served_and_its_address_follows_its_bytes(): void
    {
        $skins = new SkinLibrary(static fn (?int $workspace): array => [self::FERNLIGHT]);
        $asset = $skins->asset('sample.fernlight', 'empty.svg');
        self::assertSame('image/svg+xml', $asset['type'] ?? null);
        self::assertNull($skins->asset('sample.fernlight', '../skin.json'));
        self::assertNull($skins->asset('sample.fernlight', 'other.svg'));
        self::assertNull($skins->asset('no.such', 'empty.svg'));

        $skin = $skins->find('sample.fernlight') ?? [];
        self::assertSame('/api/v1/skins/sample.fernlight/empty.svg?v=' . $asset['mark'], $skins->url($skin, 'assets/empty.svg'));
    }

    public function test_plugin_code_reads_the_look_of_its_own_workspace(): void
    {
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $skin = new HostWorkspaceSkin($this->branding());

        TenantContext::setTenantId(1);
        self::assertSame('sample.aldermoor', $skin->current()['id']);
        self::assertSame('Clients', $skin->word('admin:contacts.title', 'en'));
        TenantContext::reset();
        TenantContext::setTenantId(2);
        self::assertSame('whity.default', $skin->current()['id']);
        self::assertNull($skin->word('admin:contacts.title', 'en'));
    }

    /** @return array{current: string, installation: string, items: list<array<string, mixed>>} */
    private function offered(int $workspace, SkinLibrary $library): array
    {
        TenantContext::reset();
        TenantContext::setTenantId($workspace);
        $answer = (new ThemesApiHandler(new ThemeRepository($this->pdo), $this->settings, null, $library))->list(new Request('GET', '/api/themes'));

        return json_decode($answer->getBody(), true)['data']['skins'];
    }

    public function test_settings_offers_the_skins_a_workspace_can_use(): void
    {
        // Fernlight's plugin is off in workspace 2.
        $library = new SkinLibrary(static fn (?int $workspace): array => $workspace === 2 ? [self::ALDERMOOR] : [self::FERNLIGHT, self::ALDERMOOR]);
        $this->settings->setGlobal('branding_skin', 'sample.fernlight');
        $this->settings->setTenant(1, 'branding_skin', 'sample.aldermoor');
        $this->settings->setTenant(2, 'branding_skin', 'sample.fernlight');

        $platform = $this->offered(0, $library);
        self::assertSame('sample.fernlight', $platform['current']);
        self::assertSame(['sample.fernlight', 'sample.aldermoor'], array_column($platform['items'], 'id'));
        self::assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', $platform['items'][0]['preview']['dark']['primary']);

        $one = $this->offered(1, $library);
        self::assertSame(['sample.aldermoor', 'sample.fernlight'], [$one['current'], $one['installation']]);

        $two = $this->offered(2, $library);
        self::assertSame(['sample.aldermoor'], array_column($two['items'], 'id'));
        self::assertSame('', $two['current'], 'one that is off here is not in use');
    }

    public function test_settings_offers_nothing_where_no_plugin_ships_a_skin(): void
    {
        self::assertSame(['current' => '', 'installation' => '', 'items' => [], 'problems' => []], $this->offered(1, new SkinLibrary()));
    }

    public function test_a_brand_in_two_alphabets_reaches_plugins_and_emails(): void
    {
        foreach (['logo', 'logo-ar', 'mark'] as $file) {
            file_put_contents($this->temp . "/assets/{$file}.svg", '<svg xmlns="http://www.w3.org/2000/svg"/>');
        }
        Skin::make('orbit.one', 'Orbit', 'أوربت')->productName('Orbit', 'أوربت')
            ->logo('assets/logo.svg', mark: 'assets/mark.svg')->logo('assets/logo-ar.svg', language: 'ar')->save($this->temp);
        $this->settings->setGlobal('branding_skin', 'orbit.one');
        $folder = $this->temp;
        $branding = $this->branding(static fn (?int $workspace): array => [$folder]);

        try {
            TenantContext::setTenantId(1);
            $brand = (new HostWorkspaceSkin($branding))->current()['brand'];
            self::assertSame(['en' => 'Orbit', 'ar' => 'أوربت'], $brand['names']);
            self::assertStringContainsString('/logo-ar.svg', $brand['logo']['ar']['light'] ?? '');
            self::assertStringContainsString('/logo.svg', (string) $brand['logoUrl']);

            foreach ([0, 1] as $workspace) {
                $email = EmailBranding::forTenant($this->settings, $branding, $workspace);
                self::assertSame('Orbit', $email->siteName);
                self::assertSame('أوربت', $email->in('ar')->siteName);
                self::assertSame('Orbit', $email->in('ar')->in('en')->siteName);
            }

            // What a workspace set by hand has one form and stays.
            $this->settings->setTenant(1, 'site_name', 'Acme');
            $this->settings->setTenantAsset(1, 'branding_logo_wide', 'tenants/1/branding/logo_wide-a.png');
            self::assertSame('Acme', EmailBranding::forTenant($this->settings, $branding, 1)->in('ar')->siteName);
            self::assertSame(['light' => '/api/v1/branding/asset/1/logo_wide-a.png', 'dark' => null], (new HostWorkspaceSkin($branding))->current()['brand']['logo']);
        } finally {
            array_map(unlink(...), glob($this->temp . '/assets/*.svg') ?: []);
        }
    }
}
