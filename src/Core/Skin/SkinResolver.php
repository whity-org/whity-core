<?php

declare(strict_types=1);

namespace Whity\Core\Skin;

use Whity\Core\Settings\SettingsRegistry as Keys;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeLibrary;
use Whity\Core\Theme\ThemeTweaks;
use Whity\Core\Theme\ThemeValidator;

/**
 * The skin a workspace shows (50-skins section 7): the one it chose, else the
 * installation's, with everything it set itself on top. The shell and the
 * menus always come from the installation's skin (SK.4), so a workspace's
 * choice changes how the product looks, never how it works.
 */
final class SkinResolver
{
    /** The skin's own logos, by the setting that replaces them. */
    private const LOGOS = [
        Keys::BRANDING_LOGO_WIDE => ['logo', 'light'],
        Keys::BRANDING_LOGO_WIDE_DARK => ['logo', 'dark'],
        Keys::BRANDING_LOGO_SQUARE => ['mark', 'light'],
        Keys::BRANDING_LOGO_SQUARE_DARK => ['mark', 'dark'],
    ];

    /** What makes up the product's own brand: a workspace's plan says whether it may replace these. */
    public const BRAND = [
        Keys::SITE_NAME,
        Keys::BRANDING_LOGO_WIDE,
        Keys::BRANDING_LOGO_WIDE_DARK,
        Keys::BRANDING_LOGO_SQUARE,
        Keys::BRANDING_LOGO_SQUARE_DARK,
        Keys::BRANDING_FAVICON,
    ];

    /**
     * Null when no skin is chosen, or the chosen one can't be used: the caller
     * then answers exactly what it did before skins.
     *
     * @param array<string, string> $values The workspace's effective settings.
     * @param bool $keepBrand The installation's name and logos stay, whatever the workspace set or chose
     *                        ({@see \Whity\Core\Branding\BrandingService::keepsProductBrand()}); `$values` has the installation's.
     * @param string|null $look The look this person has while looks are compared (WHIT-1819), in place of the
     *                          installation's; its name and logos stay the installation's.
     * @return array{
     *   payload: array<string, mixed>,
     *   theme: array<string, mixed>,
     *   high: array{light: array<string, string>, dark: array<string, string>},
     *   mainColor: ?string,
     *   name: ?string,
     *   logos: array<string, ?string>,
     *   documents: array<string, mixed>
     * }|null
     */
    public static function resolve(int $tenantId, array $values, SettingsService $settings, SkinLibrary $library, ThemeLibrary $themes, bool $keepBrand = false, ?string $look = null): ?array
    {
        $chosen = trim($values[Keys::BRANDING_SKIN] ?? '');
        if ($chosen === '' && $library->isEmpty()) {
            return null; // Nearly every installation: no skin anywhere, no further reads.
        }
        try {
            $overridden = $settings->overriddenKeys($tenantId);
            $installation = trim($settings->getGlobal()[Keys::BRANDING_SKIN] ?? '');
            $product = $installation === '' ? null : $library->find($installation);
            $own = $chosen !== '' && $chosen !== $installation && in_array(Keys::BRANDING_SKIN, $overridden, true)
                ? $library->find($chosen, $tenantId)
                : null;
            $given = $look !== null && $own === null && $product !== null && $look !== $installation ? $library->find($look, $tenantId) : null;
            $skin = $own ?? $given ?? $product;
            if ($skin === null) {
                return null;
            }

            // What was set by hand at the skin's own level or closer to the person wins over the skin.
            $set = $own !== null ? $overridden : [...$overridden, ...array_keys($settings->storedGlobals())];
            if ($keepBrand) {
                $set = [...array_diff($set, self::BRAND), ...array_intersect(self::BRAND, array_keys($settings->storedGlobals()))];
            }
            $byHand = static fn (string $key): bool => in_array($key, $set, true) && trim($values[$key] ?? '') !== '';

            return self::compile($skin, $product, $values, $byHand, $library, $themes, $tenantId, $given !== null || ($keepBrand && $own !== null) ? $product : null, $given !== null);
        } catch (\Throwable $e) {
            $library->report("skin {$chosen} can't be used: " . $e->getMessage());

            return null;
        }
    }

    /**
     * The skin with the fonts the workspace chose instead of its own. The
     * weights go too: only the skin's own files have the heavy ones.
     *
     * @param array<string, mixed> $skin
     * @return array<string, mixed>
     */
    private static function withoutFaces(array $skin): array
    {
        unset($skin['typography']['body'], $skin['typography']['heading'], $skin['typography']['labels'], $skin['typography']['headingWeight'], $skin['typography']['labelWeight']);

        return $skin;
    }

    /**
     * @param array<string, mixed> $skin
     * @param array<string, mixed>|null $product The installation's skin.
     * @param array<string, string> $values
     * @param \Closure(string): bool $byHand
     * @param array<string, mixed>|null $brandOf The skin whose name and logos show, when not this one's.
     * @param bool $given It is the person's look in a comparison: the colour of the menu is part of it.
     * @return array{payload: array<string, mixed>, theme: array<string, mixed>, high: array{light: array<string, string>, dark: array<string, string>}, mainColor: ?string, name: ?string, logos: array<string, ?string>, documents: array<string, mixed>}
     */
    private static function compile(array $skin, ?array $product, array $values, \Closure $byHand, SkinLibrary $library, ThemeLibrary $themes, int $tenantId, ?array $brandOf = null, bool $given = false): array
    {
        $files = $skin;
        $theme = $byHand(Keys::BRANDING_THEME) ? $themes->find($tenantId, trim($values[Keys::BRANDING_THEME])) : null;
        if ($theme !== null) {
            $skin['theme'] = array_diff_key($theme, array_flip(['schemaVersion', 'id', 'version', 'name', 'description', 'author']));
            unset($skin['brand']['colour']);
            $skin = self::withoutFaces($skin);
        }
        $colour = strtolower(trim($values[Keys::BRANDING_MAIN_COLOR] ?? ''));
        if ($byHand(Keys::BRANDING_MAIN_COLOR) && preg_match(ThemeValidator::HEX_RE, $colour) === 1) {
            $skin['brand']['colour'] = $colour;
            $skin['theme']['colour']['seeds']['primary'] = $colour;
        }
        $overrides = $byHand(Keys::BRANDING_THEME_OVERRIDES) ? json_decode($values[Keys::BRANDING_THEME_OVERRIDES], true) : null;
        $overrides = is_array($overrides) && ThemeValidator::validateOverrides($overrides) === [] ? $overrides : [];
        $skin['theme'] = ThemeTweaks::apply($skin['theme'] ?? [], $overrides);
        if (isset($overrides['font'])) {
            $skin = self::withoutFaces($skin);
        }
        $skin['shell'] = ($given ? array_intersect_key($skin['shell'] ?? [], ['tone' => 1]) : []) + ($product['shell'] ?? []);
        unset($skin['extends']); // Merged by the library already.

        $url = static fn (string $path): string => $library->url($files, $path);
        $standard = SkinCompiler::compile($skin, $url, null, $overrides);
        $high = SkinCompiler::compile($skin, $url, null, $overrides, 'high')['theme'];
        if ($brandOf !== null) {
            $standard['payload']['brand'] = SkinCompiler::compile(array_diff_key($brandOf, ['extends' => 1]), static fn (string $path): string => $library->url($brandOf, $path))['payload']['brand'];
        }
        $diff = static fn (string $mode): array => array_diff_assoc($high[$mode], $standard['theme'][$mode]);

        $logos = [];
        foreach (self::LOGOS as $key => [$art, $mode]) {
            // A logo set by hand replaces the pair: its own dark version, never the skin's.
            $light = $art === 'logo' ? Keys::BRANDING_LOGO_WIDE : Keys::BRANDING_LOGO_SQUARE;
            if (!$byHand($light)) {
                $logos[$key] = $standard['payload']['brand'][$art][$mode] ?? null;
            }
        }
        // The page shows what the settings decided, so a skin's own logo or name can't hide them.
        foreach (['logo' => Keys::BRANDING_LOGO_WIDE, 'mark' => Keys::BRANDING_LOGO_SQUARE] as $art => $key) {
            if ($byHand($key)) {
                $standard['payload']['brand'][$art] = null;
            }
        }
        // SDK 1.256: the pictures that go with them.
        if ($byHand(Keys::BRANDING_LOGO_WIDE)) {
            $standard['payload']['brand']['standalone'] = null;
        }
        if ($byHand(Keys::BRANDING_LOGO_SQUARE)) {
            $standard['payload']['brand']['icon'] = null;
        }
        $icon = $standard['payload']['brand']['icon'] ?? null;
        if ($icon !== null && !$byHand(Keys::BRANDING_FAVICON)) {
            $logos[Keys::BRANDING_FAVICON] = $icon['tab'] ?? $icon['app'];
        }
        $name = ($brandOf ?? $skin)['brand']['name'] ?? ($brandOf ?? $skin)['name'];
        $named = $byHand(Keys::SITE_NAME) || \Whity\Core\Settings\ProductFile::value(Keys::SITE_NAME) !== null;
        if ($named && $values[Keys::SITE_NAME] !== $name['en']) {
            $standard['payload']['brand']['name'] = null;
            $name = null;
        }

        return [
            'payload' => $standard['payload'],
            'theme' => $standard['theme'] + ['adjustments' => $standard['adjustments']],
            'high' => ['light' => $diff('light'), 'dark' => $diff('dark')],
            'mainColor' => $standard['theme']['light']['brand'] ?? $standard['theme']['light']['primary'] ?? null,
            'name' => $name['en'] ?? null,
            'logos' => $logos,
            'documents' => is_array($skin['theme']['documents'] ?? null) ? $skin['theme']['documents'] : [],
        ];
    }
}
