<?php

declare(strict_types=1);

namespace Whity\Core\Branding;

use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\i18n\WorkspaceCountry;
use Whity\Storage\MimeTypes;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\SettingsValidationException;
use Whity\Core\Skin\SkinLibrary;
use Whity\Core\Skin\SkinResolver;
use Whity\Core\Theme\ThemeLibrary;
use Whity\Core\Theme\ThemeRepository;
use Whity\Core\Theme\ThemeResolver;
use Whity\Sdk\I18n\ArabicMonths;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageKey;

/**
 * The branding domain boundary (Tenant Branding). Resolves a tenant's effective
 * branding from the settings layer (tenant → global → default), builds public
 * asset URLs, and validates + stores uploaded assets. The ONLY place that knows
 * the branding key names, the favicon fallback chain, and the URL shape. Exposes
 * ONLY branding fields — never other settings.
 */
final class BrandingService
{
    public function __construct(
        private readonly SettingsService $settings,
        private readonly ?StorageDriverInterface $storage = null,
        private readonly ?BrandingAssetValidator $validator = null,
        // WHIT-932: whether the plan removes "Built on Whity". Null: it shows.
        private readonly ?EntitlementService $entitlements = null,
        // WHIT-1225: the themes a workspace imported. Null: Whity's own themes only.
        private readonly ?ThemeRepository $themes = null,
        // SDK 1.125: the themes plugins ship (PluginLoader::getPluginThemes).
        private readonly ?\Closure $pluginThemes = null,
        // WHIT-1722: the skins plugins ship. Null: a chosen skin isn't shown here.
        private readonly ?SkinLibrary $skins = null,
    ) {
    }

    /**
     * The branding as the queue worker and the command line read it: the same
     * themes, plugins' themes and skins the web shows, so an email sent later
     * looks like one sent at once.
     *
     * @param (\Closure(): list<array{plugin: string, theme: array<string, mixed>}>)|null $pluginThemes
     */
    public static function forBackground(\PDO $pdo, ?\Closure $pluginThemes = null, ?SkinLibrary $skins = null): self
    {
        return new self(
            new SettingsService(
                new \Whity\Core\Settings\GlobalSettingsRepository($pdo),
                new \Whity\Core\Settings\TenantSettingsRepository($pdo),
            ),
            entitlements: new EntitlementService(new \Whity\Core\Entitlement\TenantEntitlementRepository($pdo)),
            themes: new ThemeRepository($pdo),
            pluginThemes: $pluginThemes,
            skins: $skins,
        );
    }

    /**
     * Whether this workspace's public pages show "Built on Whity".
     *
     * The system tenant (Whity's own layer) answers true: whether its pages
     * carry the credit is the page's own choice, not a plan's.
     */
    public function showsBuiltOnWhity(int $tenantId): bool
    {
        if ($tenantId === 0 || $this->entitlements === null) {
            return true;
        }

        try {
            return !$this->entitlements->isGranted($tenantId, EntitlementRegistry::BRAND_REMOVE_BADGE);
        } catch (\Throwable) {
            return true;
        }
    }

    /**
     * Whether the product's own logo, name and icon stay, whatever this
     * workspace set (WHIT-1808): the installation has a skin and the
     * workspace's plan doesn't include `brand.replace_product`. What it set
     * stays stored, prints on its papers, and comes back with the feature.
     */
    public function keepsProductBrand(int $tenantId): bool
    {
        if ($tenantId <= 0 || $this->entitlements === null) {
            return false;
        }
        try {
            $skin = trim($this->settings->getGlobal()[SettingsRegistry::BRANDING_SKIN] ?? '');

            return $skin !== ''
                && ($this->skins === null || $this->skins->find($skin) !== null)
                && !$this->entitlements->isGranted($tenantId, EntitlementRegistry::BRAND_REPLACE_PRODUCT);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * What Settings › Branding says where the product's brand stays: whose it
     * is, and the workspace's own files, which its papers use. Null where the
     * workspace may replace it.
     *
     * @return array{name: string, own: array{logoWideUrl: ?string, logoSquareUrl: ?string}}|null
     */
    public function productBrand(int $tenantId): ?array
    {
        if (!$this->keepsProductBrand($tenantId)) {
            return null;
        }
        $values = $this->settings->effective($tenantId);

        return [
            'name' => $this->effective($tenantId)->siteName,
            'own' => [
                'logoWideUrl' => $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_WIDE] ?? ''),
                'logoSquareUrl' => $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_SQUARE] ?? ''),
            ],
        ];
    }

    /**
     * The effective branding for a tenant. site_name resolves tenant→global→
     * default; each logo/favicon resolves independently; favicon falls back to
     * the square logo, then null. The main colour (2.8) resolves the same way,
     * and the light and dark token sets are derived from it (TenantTheme).
     */
    public function effective(int $tenantId, ?string $look = null): Branding
    {
        $values = $this->settings->effective($tenantId);
        $productBrand = $this->keepsProductBrand($tenantId);
        if ($productBrand) {
            $values = [...$values, ...array_intersect_key($this->settings->getGlobal(), array_flip(SkinResolver::BRAND))];
        }

        $wide = $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_WIDE] ?? '');
        $square = $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_SQUARE] ?? '');
        $favicon = $this->urlOrNull($values[SettingsRegistry::BRANDING_FAVICON] ?? '');
        $wideDark = $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_WIDE_DARK] ?? '');
        $squareDark = $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_SQUARE_DARK] ?? '');
        $wideSize = $values[SettingsRegistry::BRANDING_LOGO_WIDE_SIZE] ?? 'standard';

        // WHIT-1225: the chosen theme, the main colour as its primary seed and
        // the overrides, compiled with the guard rails (ThemeResolver).
        $library = new ThemeLibrary($this->themes, $this->pluginThemes);
        $skin = $this->skins === null ? null : SkinResolver::resolve($tenantId, $values, $this->settings, $this->skins, $library, $productBrand, $look);
        $resolved = $skin ?? ThemeResolver::resolve($values, $library, $tenantId);
        $mainColor = $resolved['mainColor'];
        $theme = $resolved['theme'];
        if ($skin !== null) {
            $logo = static fn (string $key, ?string $url): ?string => array_key_exists($key, $skin['logos']) ? $skin['logos'][$key] : $url;
            $wide = $logo(SettingsRegistry::BRANDING_LOGO_WIDE, $wide);
            $wideDark = $logo(SettingsRegistry::BRANDING_LOGO_WIDE_DARK, $wideDark);
            $square = $logo(SettingsRegistry::BRANDING_LOGO_SQUARE, $square);
            $squareDark = $logo(SettingsRegistry::BRANDING_LOGO_SQUARE_DARK, $squareDark);
            $favicon = $logo(SettingsRegistry::BRANDING_FAVICON, $favicon);
        }

        return new Branding(
            siteName: $skin['name'] ?? $values[SettingsRegistry::SITE_NAME] ?? SettingsRegistry::defaultFor(SettingsRegistry::SITE_NAME),
            logoWideUrl: $wide,
            logoSquareUrl: $square,
            faviconUrl: $favicon ?? $square,
            mainColor: $mainColor,
            theme: $theme,
            themeHigh: $resolved['high'],
            installable: self::installableFrom(
                $this->settings->storedGlobals()[SettingsRegistry::APP_INSTALLABLE] ?? null,
                $_ENV['PWA_ENABLED'] ?? getenv('PWA_ENABLED'),
            ),
            builtOnWhity: $this->showsBuiltOnWhity($tenantId),
            currency: self::currencyFrom($values[SettingsRegistry::BILLING_DEFAULT_CURRENCY] ?? ''),
            homePath: \Whity\Core\Navigation\HomeLinks::homePath($this->settings),
            backToProduct: \Whity\Core\Navigation\HomeLinks::backToProduct($this->settings),
            credit: OperatorCredit::fromSettings($this->settings),
            logoWideDarkUrl: $wideDark,
            logoSquareDarkUrl: $squareDark,
            logoWideSize: in_array($wideSize, SettingsRegistry::LOGO_WIDE_SIZES, true) ? $wideSize : 'standard',
            productName: $this->productName(),
            skin: $skin['payload'] ?? null,
            documents: $resolved['documents'],
        );
    }

    /**
     * PI.1: the installation's product name, the instance's `site_name` (else
     * the registry default, Whity). A workspace's own name brands its pages,
     * but the product the strings talk about stays the installation's.
     */
    public function productName(): string
    {
        $name = trim((string) ($this->settings->getGlobal()[SettingsRegistry::SITE_NAME] ?? ''));

        return $name !== '' ? $name : (string) SettingsRegistry::defaultFor(SettingsRegistry::SITE_NAME);
    }

    /** The workspace currency as an upper-case ISO code, or the registry default for anything else. */
    private static function currencyFrom(string $value): string
    {
        $code = strtoupper(trim($value));

        return preg_match('/^[A-Z]{3}$/', $code) === 1
            ? $code
            : (string) SettingsRegistry::defaultFor(SettingsRegistry::BILLING_DEFAULT_CURRENCY);
    }

    /**
     * What a workspace is called on its public pages: its own site name when
     * it set one and may use it, else its name. Never the installation's.
     */
    public function nameForPublicPage(int $tenantId, string $workspaceName, ?Branding $effective = null): string
    {
        return $this->hasOwnSiteName($tenantId) ? ($effective ?? $this->effective($tenantId))->siteName : $workspaceName;
    }

    /**
     * The brand a workspace's public pages show a visitor (WHIT-1014): the
     * name, the logos, the main colour and the token sets derived from it.
     * Public by nature (the same values the branding endpoint serves on the
     * workspace's own host), and nothing else.
     *
     * The name is the workspace's own site name when it set one, else the
     * workspace's name, never the instance's: a visitor booking a bakery on a
     * shared host should read the bakery's name, not the operator's. Logos and
     * the colour resolve as everywhere else (workspace, then global default).
     *
     * `built_on_whity` is false when the workspace's plan removes the credit
     * (`brand.remove_badge`, WHIT-932), so a page shown in the workspace's
     * brand on any host (verify, join, booking) drops it as the workspace's
     * own host does.
     *
     * @return array{name: string, logo_wide_url: ?string, logo_square_url: ?string, main_color: ?string, theme: array<string, mixed>|null, built_on_whity: bool, country: ?string, arabic_months: string, theme_high?: array{light?: array<string, string>, dark?: array<string, string>}, skin?: array<string, mixed>}
     */
    public function forPublicPage(int $tenantId, string $workspaceName): array
    {
        $effective = $this->effective($tenantId);

        $brand = [
            'name' => $this->nameForPublicPage($tenantId, $workspaceName, $effective),
            'logo_wide_url' => $effective->logoWideUrl,
            'logo_square_url' => $effective->logoSquareUrl,
            'main_color' => $effective->brandColour(),
            'theme' => $effective->theme,
            'built_on_whity' => $effective->builtOnWhity,
            // WHIT-1837: the page may be on another workspace's address, so its
            // dates can't take the names from there.
            'country' => $country = (new WorkspaceCountry($this->settings))->country($tenantId),
            'arabic_months' => ArabicMonths::forCountry($country)->set(),
        ];

        // WHIT-2312: the reader's Higher contrast (TH.12), when this theme changes for it.
        $high = array_filter($effective->themeHigh);
        if ($high !== []) {
            $brand['theme_high'] = $high;
        }

        // Only with a skin, so the answer without one is what it always was.
        return $effective->skin === null ? $brand : [...$brand, 'skin' => $effective->skin];
    }

    /** Which Arabic month names the workspace uses (WHIT-1837), for a public page that shows no brand. */
    public function arabicMonths(int $tenantId): string
    {
        return (new WorkspaceCountry($this->settings))->arabicMonths($tenantId)->set();
    }

    /**
     * Whether the workspace set its own product name (`site_name`), rather
     * than showing the instance's (WHIT-1597). The instance itself (0) says no.
     */
    public function hasOwnSiteName(int $tenantId): bool
    {
        if ($tenantId === 0 || $this->keepsProductBrand($tenantId)) {
            return false;
        }

        return in_array(SettingsRegistry::SITE_NAME, $this->settings->overriddenKeys($tenantId), true)
            && trim($this->settings->effective($tenantId)[SettingsRegistry::SITE_NAME] ?? '') !== '';
    }

    /**
     * The workspace's main language (`locale`, else the instance's), as a
     * lower-case code such as `en` or `ar` (WHIT-1597).
     */
    public function mainLanguage(int $tenantId): string
    {
        $locale = strtolower(trim((string) ($this->settings->effective($tenantId)[SettingsRegistry::LOCALE] ?? '')));
        $code = str_replace('_', '-', $locale);

        return preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $code) === 1 ? $code : 'en';
    }

    /**
     * Whether the web app is installable (#1733), from the value an operator
     * STORED on the settings screen, else the `PWA_ENABLED` environment
     * variable, else on.
     *
     * The stored value is read without registry defaults on purpose: against
     * the merged view the default 'true' would always be "set", and the
     * environment variable could never turn an installation off. An env value
     * that is not a boolean is ignored rather than guessed at.
     *
     * @param string|null       $stored The stored global, or null when never set.
     * @param string|false|null $env    The environment value, false/null when unset.
     */
    public static function installableFrom(?string $stored, string|false|null $env): bool
    {
        if ($stored !== null && $stored !== '') {
            return $stored === 'true';
        }
        if (is_string($env) && trim($env) !== '') {
            $parsed = filter_var(trim($env), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        return true;
    }

    /**
     * Build the public asset-route URL for a stored branding key:
     *   tenants/{tid}/branding/{name}  ->  /api/v1/branding/asset/{tid}/{name}
     */
    public function assetUrl(string $storageKey): string
    {
        $tenantId = StorageKey::tenantId($storageKey);
        $name = basename($storageKey);
        return sprintf('/api/v1/branding/asset/%d/%s', $tenantId ?? 0, $name);
    }

    /**
     * Validate + store an uploaded asset and update the reference. tenantId 0
     * writes the GLOBAL default; any other tenant writes its override. Returns
     * the new content-addressed storage key. Replaces any previous object (only
     * if the previous object belongs to this tenant — never deletes global objects
     * when clearing a tenant override).
     *
     * @throws \LogicException When constructed without storage/validator.
     * @throws \InvalidArgumentException When the asset key is unknown.
     * @throws BrandingAssetRejectedException Via the validator.
     * @throws SettingsValidationException When the settings layer rejects the key/scope.
     */
    public function uploadAsset(int $tenantId, string $assetKey, string $rawBytes): string
    {
        if ($this->storage === null || $this->validator === null) {
            throw new \LogicException('BrandingService was constructed without storage/validator.');
        }
        if (!BrandingAssetKind::isValid($assetKey)) {
            throw new \InvalidArgumentException("Unknown branding asset key: {$assetKey}");
        }

        $validated = $this->validator->validate($assetKey, $rawBytes);
        $hash = substr(hash('sha256', $validated->bytes), 0, 16);
        $name = sprintf('%s-%s.%s', $assetKey, $hash, $validated->ext);
        $storageKey = StorageKey::build($tenantId, 'branding', $name);

        $settingKey = BrandingAssetKind::settingKey($assetKey);
        $previous = $this->currentStorageKey($tenantId, $settingKey);

        // The content type must be supplied HERE, not derived on read: an object
        // store bakes it into the stored object, so a missing one is permanent
        // (#786). `$validated->ext` is the authoritative extension — the
        // validator decides it from magic bytes, not from the client's filename.
        $this->storage->put($storageKey, $validated->bytes, [
            'ContentType' => MimeTypes::forExtension($validated->ext),
        ]);
        $this->writeReference($tenantId, $settingKey, $storageKey);

        if (
            $previous !== null
            && $previous !== $storageKey
            && StorageKey::tenantId($previous) === $tenantId
            && $this->storage->exists($previous)
        ) {
            $this->storage->delete($previous);
        }

        return $storageKey;
    }

    /**
     * Clear an asset reference and delete its stored object (if any). Only
     * deletes the object if it belongs to this tenant (never deletes a global
     * default when clearing a tenant override).
     *
     * @throws \LogicException When constructed without storage.
     * @throws \InvalidArgumentException When the asset key is unknown.
     * @throws SettingsValidationException When the settings layer rejects the key/scope.
     */
    public function clearAsset(int $tenantId, string $assetKey): void
    {
        if ($this->storage === null) {
            throw new \LogicException('BrandingService was constructed without storage.');
        }
        if (!BrandingAssetKind::isValid($assetKey)) {
            throw new \InvalidArgumentException("Unknown branding asset key: {$assetKey}");
        }
        $settingKey = BrandingAssetKind::settingKey($assetKey);
        $previous = $this->currentStorageKey($tenantId, $settingKey);
        $this->writeReference($tenantId, $settingKey, null);
        if (
            $previous !== null
            && StorageKey::tenantId($previous) === $tenantId
            && $this->storage->exists($previous)
        ) {
            $this->storage->delete($previous);
        }
    }

    /** The currently-referenced storage key for this scope, or null. */
    private function currentStorageKey(int $tenantId, string $settingKey): ?string
    {
        $value = $tenantId === SettingsService::SYSTEM_TENANT_ID
            ? ($this->settings->getGlobal()[$settingKey] ?? '')
            : ($this->settings->effective($tenantId)[$settingKey] ?? '');
        return $value === '' ? null : $value;
    }

    private function writeReference(int $tenantId, string $settingKey, ?string $storageKey): void
    {
        if ($tenantId === SettingsService::SYSTEM_TENANT_ID) {
            $this->settings->setGlobalAsset($settingKey, $storageKey);
        } else {
            $this->settings->setTenantAsset($tenantId, $settingKey, $storageKey);
        }
    }

    /**
     * Only the workspace's square logo, light and dark, for a list that shows
     * many workspaces (WHIT-1365): {@see self::effective()} also compiles the theme.
     *
     * @return array{0: ?string, 1: ?string}
     */
    public function squareLogo(int $tenantId): array
    {
        $values = $this->settings->effective($tenantId);

        return [
            $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_SQUARE] ?? ''),
            $this->urlOrNull($values[SettingsRegistry::BRANDING_LOGO_SQUARE_DARK] ?? ''),
        ];
    }

    private function urlOrNull(string $storageKey): ?string
    {
        return $storageKey === '' ? null : $this->assetUrl($storageKey);
    }
}
