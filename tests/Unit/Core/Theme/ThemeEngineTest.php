<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Theme;

use PHPUnit\Framework\TestCase;
use Whity\Core\Branding\TenantTheme;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeFonts;
use Whity\Core\Theme\ThemeLibrary;
use Whity\Core\Theme\ThemeResolver;
use Whity\Core\Theme\ThemeTweaks;
use Whity\Core\Theme\ThemeValidator;

/**
 * The theme engine (WHIT-1225, TH.1-TH.14, docs/design/30-themes.md): the
 * closed format, the compiler and its guard rails, and how a workspace's
 * settings resolve to a theme.
 */
final class ThemeEngineTest extends TestCase
{
    private const SCHEMA = __DIR__ . '/../../../../schemas/theme/v1.json';

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function theme(array $extra = []): array
    {
        return array_merge(['schemaVersion' => 1, 'id' => 'acme.test', 'version' => '1.0.0', 'name' => ['en' => 'Test']], $extra);
    }

    public function testTheValidatorListsMatchTheJsonSchema(): void
    {
        $schema = json_decode((string) file_get_contents(self::SCHEMA), true);
        $p = $schema['properties'];
        self::assertSame(ThemeValidator::SCHEMES, $p['colour']['properties']['scheme']['enum']);
        self::assertSame(ThemeValidator::NEUTRALS, $p['colour']['properties']['neutral']['enum']);
        self::assertSame(ThemeValidator::CONTRASTS, $p['colour']['properties']['contrast']['enum']);
        self::assertSame(ThemeValidator::SCALES, $p['type']['properties']['scale']['enum']);
        self::assertSame(ThemeValidator::TITLE_WEIGHTS, $p['type']['properties']['titleWeight']['enum']);
        self::assertSame(ThemeValidator::EMPHASES, $p['type']['properties']['emphasis']['enum']);
        self::assertSame(ThemeValidator::SHAPES, $schema['$defs']['shapePreset']['enum']);
        self::assertSame(['$ref' => '#/$defs/shapePreset'], $p['shape']['properties']['preset']);
        self::assertSame(ThemeValidator::COMPONENT_FAMILIES, array_keys($p['shape']['properties']['components']['properties']));
        self::assertSame(ThemeValidator::MORPHS, $p['shape']['properties']['morph']['enum']);
        self::assertSame(ThemeValidator::DENSITIES, $p['density']['enum']);
        self::assertSame(ThemeValidator::ELEVATIONS, $p['elevation']['properties']['style']['enum']);
        self::assertSame(ThemeValidator::FLOATS, $p['elevation']['properties']['float']['enum']);
        self::assertSame(ThemeValidator::MOTIONS, $p['motion']['properties']['preset']['enum']);
        self::assertSame(ThemeValidator::ACCENT_USES, $p['documents']['properties']['accentUse']['enum']);
        self::assertSame(ThemeValidator::TITLE_FACES, $p['documents']['properties']['titleFace']['enum']);
        self::assertSame(ThemeFonts::ids(), $schema['$defs']['fontId']['enum']);
    }

    public function testWhitysOwnThemesAreValidAndTheDefaultComesFirst(): void
    {
        $themes = ThemeLibrary::builtIn();
        self::assertSame(ThemeLibrary::DEFAULT_ID, array_key_first($themes));
        // A file that does not validate is skipped, so the count is what finds it.
        self::assertCount(count(glob(dirname(__DIR__, 4) . '/src/Core/Theme/themes/*.json') ?: []), $themes);
        self::assertGreaterThanOrEqual(17, count($themes));
        foreach ($themes as $theme) {
            self::assertSame([], ThemeValidator::validate($theme), (string) $theme['id']);
            self::assertNotSame('', $theme['name']['ar'] ?? '', (string) $theme['id']);
            self::assertNotSame('', $theme['description']['ar'] ?? '', (string) $theme['id']);
        }
    }

    /**
     * WHIT-1726: a theme of ours is right as it is written. The guard rails
     * have nothing to change, and every two chart colours stay apart for
     * colour-blind readers, in both modes.
     */
    public function testTheTwelveNewerThemesNeedNoAdjustmentAndHaveSafeCharts(): void
    {
        $apart = new \ReflectionMethod(ThemeCompiler::class, 'seriesTellApart');
        foreach (['arena', 'balm', 'beacon', 'chalkboard', 'citrus', 'counsel', 'grove', 'majlis', 'poster', 'town-hall', 'velvet', 'workshop'] as $name) {
            $out = ThemeCompiler::compile(ThemeLibrary::builtIn()['whity.' . $name]);
            self::assertSame([], $out['adjustments'], $name);
            foreach (['light', 'dark'] as $mode) {
                // Group headings and Collapse are quiet text on the menu, which the guard
                // rails do not check. A dark menu by day has its own rule in brandThemeCss.
                $role = static fn (string $r): string => $out[$mode][$r] ?? ThemeCompiler::base($mode)[$r];
                if ($mode === 'dark' || TenantTheme::contrast($role('sidebar'), '#ffffff') < 4.5) {
                    foreach (['sidebar', 'sidebar-accent'] as $ground) {
                        self::assertGreaterThanOrEqual(4.5, TenantTheme::contrast($role($ground), $role('muted-foreground')), "{$name} {$mode} {$ground}");
                    }
                }
                $charts = [];
                foreach (range(1, 5) as $i) {
                    $charts[] = $out[$mode]['chart-' . $i] ?? ThemeCompiler::base($mode)['chart-' . $i];
                }
                self::assertTrue($apart->invoke(null, $charts), "{$name} {$mode}: " . implode(' ', $charts));
            }
        }
    }

    public function testAThemeIsChoicesNeverCss(): void
    {
        self::assertSame([], ThemeValidator::validate(self::theme(['colour' => ['seeds' => ['primary' => '#0b6e74'], 'scheme' => 'tonal'], 'shape' => ['preset' => 'soft']])));

        $bad = ThemeValidator::validate(self::theme([
            'css' => 'body{}',
            'colour' => ['seeds' => ['primary' => 'red'], 'overrides' => ['light' => ['background' => 'url(x)', 'success' => '#00ff00']]],
            'type' => ['family' => 'Comic Sans'],
            'density' => 'tiny',
        ]));
        $text = implode(' ', $bad);
        self::assertStringContainsString('unknown key "css"', $text);
        self::assertStringContainsString('colour.seeds.primary', $text);
        self::assertStringContainsString('background must be a #rrggbb', $text);
        self::assertStringContainsString('"success" is not a colour a theme can set', $text);
        self::assertStringContainsString('type.family', $text);
        self::assertStringContainsString('density', $text);

        self::assertNotSame([], ThemeValidator::validate(self::theme(['name' => ['en' => '<script>']])));
        self::assertNotSame([], ThemeValidator::validate(['schemaVersion' => 1, 'id' => 'NoDot', 'version' => '1', 'name' => ['en' => 'x']]));
        self::assertStringContainsString('newer Whity', implode(' ', ThemeValidator::validate(['schemaVersion' => 2] + self::theme())));
    }

    public function testTheDefaultThemeCompilesToNothing(): void
    {
        $out = ThemeCompiler::compile(ThemeLibrary::builtIn()[ThemeLibrary::DEFAULT_ID]);
        self::assertSame([], $out['light']);
        self::assertSame([], $out['dark']);
        self::assertSame([], $out['vars']);
        self::assertSame(['body' => 'noto', 'heading' => 'noto'], $out['fonts']);
    }

    /** The Calm scheme gives a main colour exactly what 2.8 gives it today. */
    public function testCalmReproducesTenantTheme(): void
    {
        foreach (['#b74c05', '#0961bb', '#00792f', '#7a1f3d'] as $colour) {
            $derived = TenantTheme::derive($colour);
            $out = ThemeCompiler::compile(self::theme(), $colour);
            foreach (['light', 'dark'] as $mode) {
                foreach ($derived[$mode] as $role => $value) {
                    self::assertSame($value, $out[$mode][$role] ?? null, "{$colour} {$mode} {$role}");
                }
            }
        }
    }

    public function testEveryPairPassesTheGuardRails(): void
    {
        $cases = [
            [self::theme(), '#f2b036', 'standard'],
            [self::theme(['colour' => ['scheme' => 'vibrant']]), '#ffd84d', 'standard'],
            [self::theme(['colour' => ['scheme' => 'expressive', 'neutral' => 'warm']]), '#8a2a86', 'high'],
            [self::theme(['colour' => ['scheme' => 'monochrome']]), null, 'high'],
            [self::theme(['colour' => ['overrides' => ['light' => ['background' => '#777777', 'primary-foreground' => '#eeeeee']]]]), '#0961bb', 'standard'],
        ];
        $pairs = [
            ['background', 'foreground', 4.5], ['card', 'card-foreground', 4.5], ['primary', 'primary-foreground', 4.5],
            ['card', 'muted-foreground', 4.5], ['background', 'muted-foreground', 4.5], ['primary-tint', 'primary-tint-foreground', 4.5],
            ['tertiary', 'tertiary-foreground', 4.5], ['primary-container', 'on-primary-container', 4.5], ['card', 'input', 3.0], ['background', 'ring', 3.0],
        ];
        foreach ($cases as [$theme, $seed, $contrast]) {
            $out = ThemeCompiler::compile($theme, $seed, [], $contrast);
            foreach (['light', 'dark'] as $mode) {
                $base = ThemeCompiler::base($mode);
                foreach ($pairs as [$bg, $fg, $min]) {
                    $min = $contrast === 'high' ? ($min === 3.0 ? 4.5 : 7.0) : $min;
                    $b = $out[$mode][$bg] ?? $base[$bg] ?? null;
                    $f = $out[$mode][$fg] ?? $base[$fg] ?? null;
                    if ($b === null || $f === null) {
                        continue;
                    }
                    self::assertGreaterThanOrEqual($min, TenantTheme::contrast($b, $f), "{$mode} {$bg}/{$fg} ({$seed}, {$contrast})");
                }
            }
        }
    }

    public function testAFailingOverrideIsDroppedAndSaysSo(): void
    {
        $out = ThemeCompiler::compile(self::theme(), null, ['light' => ['background' => '#777777']]);
        self::assertArrayNotHasKey('background', $out['light']);
        self::assertContains(['mode' => 'light', 'role' => 'background', 'change' => 'override-dropped'], $out['adjustments']);

        $kept = ThemeCompiler::compile(self::theme(), null, ['light' => ['background' => '#f4f1ea']]);
        self::assertSame('#f4f1ea', $kept['light']['background']);
    }

    public function testStatusColoursAreNeverThemed(): void
    {
        $out = ThemeCompiler::compile(self::theme(['colour' => ['scheme' => 'expressive']]), '#cc2827');
        foreach (['success', 'warning', 'error', 'destructive', 'info'] as $role) {
            self::assertArrayNotHasKey($role, $out['light']);
            self::assertArrayNotHasKey($role, $out['dark']);
        }
        self::assertNotContains('success', ThemeCompiler::overridableRoles());
    }

    public function testShapeDensityTypeAndMotionBecomeVariables(): void
    {
        $out = ThemeCompiler::compile(self::theme([
            'type' => ['family' => 'plex', 'headingFamily' => 'readex', 'scale' => 'large'],
            'shape' => ['preset' => 'round'],
            'density' => 'comfortable',
            'motion' => ['preset' => 'expressive'],
        ]));
        $vars = $out['vars'];
        self::assertStringStartsWith('var(--font-ibm-plex-sans), var(--font-ibm-plex-sans-arabic)', $vars['font-sans']);
        self::assertStringStartsWith('var(--font-readex-pro),', $vars['font-heading']);
        self::assertSame('1.0625rem', $vars['text-sm']);
        self::assertSame('44px', $vars['control-h']);
        // Round's pill is half the control height (44px comfortable), so a
        // control that grows keeps that corner (WHIT-1225).
        self::assertSame('22px', $vars['wy-radius-control']);
        self::assertSame('20px', $vars['wy-radius-card']);
        self::assertMatchesRegularExpression('/^linear\(0(, -?\d+(\.\d+)?)+\)$/', $vars['ease-out']);
        self::assertSame('200ms', $vars['dur-fast']);

        // Compact never goes below A.1: 32px small controls, 15px body.
        $compact = ThemeCompiler::compile(self::theme(['density' => 'compact']))['vars'];
        self::assertSame('32px', $compact['control-h-sm']);
        self::assertSame('36px', $compact['control-h']);
    }

    public function testElevationStylesKeepAPlaneToShow(): void
    {
        $soft = ThemeCompiler::compile(self::theme(['elevation' => ['style' => 'soft']]));
        self::assertMatchesRegularExpression('/^0 2px 6px 0 #[0-9a-f]{8}$/', $soft['light']['plane-rest']);
        $flat = ThemeCompiler::compile(self::theme(['elevation' => ['style' => 'flat']]), '#b74c05');
        self::assertMatchesRegularExpression('/^0 0 0 2px #[0-9a-f]{6}$/', $flat['dark']['plane-primary-rest']);
    }

    public function testTheResolverUsesTheChosenThemeTheMainColourAndHigherContrast(): void
    {
        $library = new ThemeLibrary();
        $none = ThemeResolver::resolve([], $library, 1);
        self::assertNull($none['theme']);
        self::assertNotSame([], $none['high']['light']);

        $harbour = ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'whity.harbour'], $library, 1);
        self::assertNotNull($harbour['theme']);
        self::assertSame('whity.harbour', $harbour['theme']['id']);
        self::assertSame('#0b6e74', $harbour['theme']['light']['primary']);
        self::assertSame('plex', $harbour['theme']['fonts']['body']);

        $seeded = ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'whity.harbour', SettingsRegistry::BRANDING_MAIN_COLOR => '#B74C05'], $library, 1);
        self::assertNotNull($seeded['theme']);
        self::assertSame('#b74c05', $seeded['theme']['light']['primary']);
        self::assertSame('#b74c05', $seeded['mainColor']);

        $missing = ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'acme.gone'], $library, 1);
        self::assertNotNull($missing['theme']);
        self::assertSame(ThemeLibrary::DEFAULT_ID, $missing['theme']['id']);
        self::assertContains('theme-missing', array_column($missing['theme']['adjustments'], 'change'));
    }

    /** SDK 1.125: plugin themes join the list after Whity's own, never replacing them. */
    public function testPluginThemesAreListedAndResolvable(): void
    {
        $plugin = ['schemaVersion' => 1, 'id' => 'acme.sea', 'version' => '1.0.0', 'name' => ['en' => 'Sea'], 'colour' => ['seeds' => ['primary' => '#006d77']]];
        $clash = ['schemaVersion' => 1, 'id' => 'whity.harbour', 'version' => '9.0.0', 'name' => ['en' => 'Fake']];
        $library = new ThemeLibrary(null, static fn (): array => [
            ['plugin' => 'acme', 'theme' => $plugin],
            ['plugin' => 'evil', 'theme' => $clash],
        ]);

        $available = $library->available(1);
        $sea = array_values(array_filter($available, static fn (array $e): bool => $e['theme']['id'] === 'acme.sea'));
        self::assertCount(1, $sea);
        self::assertSame('plugin', $sea[0]['source']);
        self::assertSame('acme', $sea[0]['plugin']);
        $harbour = $library->find(1, 'whity.harbour');
        self::assertNotNull($harbour);
        self::assertSame('1.0.0', $harbour['version']);
        self::assertCount(1, array_filter($available, static fn (array $e): bool => $e['theme']['id'] === 'whity.harbour'));

        $resolved = ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'acme.sea'], $library, 1);
        self::assertNotNull($resolved['theme']);
        self::assertSame('#006d77', $resolved['theme']['light']['primary']);

        $broken = new ThemeLibrary(null, static fn (): array => throw new \RuntimeException('loader down'));
        self::assertSame(ThemeLibrary::DEFAULT_ID, $broken->available(1)[0]['theme']['id']);
    }

    /** No preset ever emits a radius larger than half the control it sits on. */
    public function testNoShapePresetTurnsAGrowingControlIntoAStadium(): void
    {
        foreach (ThemeValidator::SHAPES as $shape) {
            foreach (ThemeValidator::DENSITIES as $density) {
                $vars = ThemeCompiler::compile(self::theme(['shape' => ['preset' => $shape], 'density' => $density]))['vars'];
                foreach (['control-sm' => 'control-h-sm', 'control' => 'control-h', 'control-lg' => 'control-h-lg'] as $radius => $height) {
                    $r = (int) ($vars['wy-radius-' . $radius] ?? 0);
                    $h = (int) ($vars[$height] ?? ['control-h-sm' => 32, 'control-h' => 40, 'control-h-lg' => 44][$height]);
                    self::assertLessThanOrEqual(intdiv($h, 2), $r, "{$shape}/{$density} {$radius}");
                }
            }
        }
    }

    /**
     * The browser check (packages/ui/scripts/shape-clip-check.mjs) runs every
     * preset from this file, so it must match what the compiler emits. Run
     * with UPDATE_SHAPE_PRESETS=1 to rewrite it.
     */
    public function testTheShapeCheckPresetsMatchTheCompiler(): void
    {
        $file = __DIR__ . '/../../../../packages/ui/scripts/shape-presets.json';
        $presets = [];
        foreach (ThemeValidator::SHAPES as $shape) {
            foreach (['standard', 'compact', 'comfortable'] as $density) {
                $vars = ThemeCompiler::compile(self::theme(['shape' => ['preset' => $shape], 'density' => $density]))['vars'];
                $presets[$density === 'standard' ? $shape : "{$shape}-{$density}"] = self::shapeVars($vars);
            }
        }
        // TH.21: every family on a preset other than the theme's, both ways
        // round, so the check sees mixed corners meet (a table in a card, a
        // field in a dialog) as well as each preset on its own.
        foreach (self::MIXED_SHAPES as $name => $shape) {
            foreach (['standard', 'compact'] as $density) {
                $vars = ThemeCompiler::compile(self::theme(['shape' => $shape, 'density' => $density]))['vars'];
                $presets[$density === 'standard' ? $name : "{$name}-{$density}"] = self::shapeVars($vars);
            }
        }
        $json = json_encode($presets, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
        if (getenv('UPDATE_SHAPE_PRESETS') === '1') {
            file_put_contents($file, $json);
        }
        self::assertFileExists($file);
        self::assertSame($json, str_replace("\r\n", "\n", (string) file_get_contents($file)), 'Run UPDATE_SHAPE_PRESETS=1 vendor/bin/phpunit --filter ShapeCheckPresets');
    }

    /** Two mixes for the shape check: every family away from the theme's preset. */
    private const MIXED_SHAPES = [
        'mixed-round' => ['preset' => 'round', 'components' => ['buttons' => 'square', 'fields' => 'cut', 'chips' => 'crisp', 'cards' => 'whity', 'dialogs' => 'soft', 'tables' => 'square', 'navigation' => 'pebble']],
        'mixed-square' => ['preset' => 'square', 'components' => ['buttons' => 'round', 'fields' => 'round', 'chips' => 'pebble', 'cards' => 'round', 'dialogs' => 'cut', 'tables' => 'round', 'navigation' => 'soft']],
    ];

    /**
     * @param array<string, string> $vars
     */
    private static function shapeVars(array $vars): object
    {
        $keep = array_filter(
            $vars,
            static fn (string $k): bool => (str_starts_with($k, 'wy-') && (str_contains($k, 'radius-') || str_ends_with($k, 'corner-shape'))) || str_starts_with($k, 'control-h') || $k === 'row-h',
            ARRAY_FILTER_USE_KEY
        );
        ksort($keep);

        return (object) $keep;
    }

    /** TH.21: a family takes its own preset, by name only, with its own morph and corner. */
    public function testAComponentFamilyHasItsOwnShape(): void
    {
        self::assertSame([], ThemeValidator::validate(self::theme(['shape' => ['preset' => 'soft', 'components' => ['buttons' => 'round', 'cards' => 'crisp']]])));
        self::assertSame([], ThemeValidator::validate(self::theme(['shape' => ['components' => []]])));
        self::assertSame(['shape.components has an unknown key "avatars".'], ThemeValidator::validate(self::theme(['shape' => ['components' => ['avatars' => 'square']]])));
        self::assertSame(['shape.components.cards must be one of: ' . implode(', ', ThemeValidator::SHAPES) . '.'], ThemeValidator::validate(self::theme(['shape' => ['components' => ['cards' => '12px']]])));
        self::assertSame(['shape.components must be an object.'], ThemeValidator::validate(self::theme(['shape' => ['components' => ['round']]])));
        self::assertSame(['shape has an unknown key "radius".'], ThemeValidator::validate(self::theme(['shape' => ['radius' => 4]])));

        $vars = ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'soft', 'components' => ['buttons' => 'round', 'cards' => 'crisp', 'fields' => 'cut', 'dialogs' => 'soft']]]))['vars'];
        // Buttons: Round's pill at each control height, morphing by default.
        self::assertSame('16px', $vars['wy-buttons-radius-control-sm']);
        self::assertSame('20px', $vars['wy-buttons-radius-control']);
        self::assertSame('10px', $vars['wy-buttons-radius-control-pressed']);
        self::assertSame('8px', $vars['wy-buttons-radius-control-selected']);
        self::assertSame('round', $vars['wy-buttons-corner-shape']);
        // Cards: Crisp's, not morphing, so pressed is the control's own radius.
        self::assertSame('6px', $vars['wy-cards-radius-card']);
        self::assertSame($vars['wy-cards-radius-control'], $vars['wy-cards-radius-control-pressed']);
        self::assertSame('bevel', $vars['wy-fields-corner-shape']);
        // The theme's own preset needs nothing more, and other families follow it.
        self::assertArrayNotHasKey('wy-dialogs-radius-dialog', $vars);
        self::assertArrayNotHasKey('wy-tables-radius-card', $vars);
        self::assertSame('16px', $vars['wy-radius-card']);

        // Density moves a family's control radius with its height.
        $compact = ThemeCompiler::compile(self::theme(['density' => 'compact', 'shape' => ['components' => ['buttons' => 'round']]]))['vars'];
        self::assertSame('18px', $compact['wy-buttons-radius-control']);
        // The theme's morph setting holds for its families too.
        $off = ThemeCompiler::compile(self::theme(['shape' => ['morph' => 'off', 'components' => ['buttons' => 'round']]]))['vars'];
        self::assertSame('20px', $off['wy-buttons-radius-control-pressed']);

        // Each family's own corners are a change a newer version says in words.
        self::assertSame(
            [['field' => 'shape.components.cards', 'from' => null, 'to' => 'crisp']],
            ThemeTweaks::changes(self::theme(['shape' => ['preset' => 'soft']]), self::theme(['shape' => ['preset' => 'soft', 'components' => ['cards' => 'crisp']]]))
        );
    }

    /** TH.15: shape, density and the font pair on top of the theme, saved with the colour overrides. */
    public function testTheFreeTweaksApplyOnTopOfTheChosenTheme(): void
    {
        self::assertSame([], ThemeValidator::validateOverrides(['shape' => 'round', 'density' => 'compact', 'font' => 'cairo', 'light' => ['background' => '#f4f1ea']]));
        self::assertNotSame([], ThemeValidator::validateOverrides(['shape' => 'blob']));
        self::assertNotSame([], ThemeValidator::validateOverrides(['font' => 'comic-sans']));
        self::assertNotSame([], ThemeValidator::validateOverrides(['radius' => '999px']));

        $library = new ThemeLibrary();
        $settings = [
            SettingsRegistry::BRANDING_THEME => 'whity.harbour',
            SettingsRegistry::BRANDING_THEME_OVERRIDES => '{"shape":"round","density":"comfortable","font":"cairo"}',
        ];
        $tweaked = ThemeResolver::resolve($settings, $library, 1)['theme'];
        $plain = ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'whity.harbour'], $library, 1)['theme'];
        self::assertNotNull($tweaked);
        self::assertNotNull($plain);
        self::assertSame('cairo', $tweaked['fonts']['body']);
        self::assertSame('cairo', $tweaked['fonts']['heading']);
        self::assertNotSame($plain['vars']['wy-radius-control'] ?? null, $tweaked['vars']['wy-radius-control'] ?? null);
        self::assertSame($plain['light']['primary'], $tweaked['light']['primary']);

        // A tweak replaces a heading face the theme set, as one pair.
        $kufi = ThemeTweaks::apply(self::theme(['type' => ['family' => 'noto', 'headingFamily' => 'kufi', 'scale' => 'roomy']]), ['font' => 'plex']);
        self::assertEquals(['scale' => 'roomy', 'family' => 'plex'], $kufi['type']);
        self::assertSame(['shape' => null, 'density' => 'compact', 'font' => null], ThemeTweaks::chosen(['density' => 'compact', 'shape' => 'blob']));
    }

    /** TH.16: the export is a valid theme file that gives the same look when imported. */
    public function testTheExportFoldsInEverythingTheWorkspaceSet(): void
    {
        $harbour = ThemeLibrary::builtIn()['whity.harbour'];
        $overrides = ['shape' => 'round', 'font' => 'readex', 'light' => ['background' => '#f4f1ea']];
        $file = ThemeTweaks::export($harbour, '#B74C05', $overrides, 'Example Bakery');

        self::assertSame([], ThemeValidator::validate($file));
        self::assertSame('workspace.harbour', $file['id']);
        self::assertSame('#b74c05', $file['colour']['seeds']['primary']);
        self::assertSame('#f4f1ea', $file['colour']['overrides']['light']['background']);
        self::assertSame('round', $file['shape']['preset']);
        self::assertSame('readex', $file['type']['family']);
        self::assertSame(['name' => 'Example Bakery'], $file['author']);
        self::assertSame('workspace.whity', ThemeTweaks::export(ThemeLibrary::builtIn()[ThemeLibrary::DEFAULT_ID], null, [])['id']);

        // Imported as-is, the file compiles to the workspace's look with no adjustments left to apply.
        $direct = ThemeCompiler::compile(ThemeTweaks::apply($harbour, $overrides), '#b74c05', $overrides);
        $again = ThemeCompiler::compile($file);
        self::assertSame($direct['light'], $again['light']);
        self::assertSame($direct['dark'], $again['dark']);
        self::assertSame($direct['vars'], $again['vars']);

        // An imported theme keeps its own id.
        self::assertSame('acme.test', ThemeTweaks::export(self::theme(), null, [])['id']);
    }

    /** TH.16: a newer version says what it changes before it replaces the old one. */
    public function testANewerVersionListsWhatItChanges(): void
    {
        $old = self::theme(['shape' => ['preset' => 'soft'], 'colour' => ['seeds' => ['primary' => '#0b6e74']]]);
        $new = self::theme(['version' => '1.1.0', 'shape' => ['preset' => 'round'], 'density' => 'compact', 'colour' => ['seeds' => ['primary' => '#0b6e74'], 'overrides' => ['light' => ['background' => '#f4f1ea']]]]);
        self::assertSame([
            ['field' => 'shape.preset', 'from' => 'soft', 'to' => 'round'],
            ['field' => 'density', 'from' => null, 'to' => 'compact'],
            ['field' => 'colour.overrides', 'from' => '0', 'to' => '1'],
        ], ThemeTweaks::changes($old, $new));
        self::assertSame([], ThemeTweaks::changes($old, $old));
    }

    /** TH.17: Pebble is Soft with pill controls; Cut is Crisp with bevelled corners. */
    public function testPebbleAndCutShapes(): void
    {
        $pebble = ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'pebble']]))['vars'];
        $soft = ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'soft']]))['vars'];
        self::assertSame('20px', $pebble['wy-radius-control']);
        self::assertSame($soft['wy-radius-card'], $pebble['wy-radius-card']);
        self::assertSame($soft['wy-radius-dialog'], $pebble['wy-radius-dialog']);

        $cut = ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'cut']]))['vars'];
        $crisp = ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'crisp']]))['vars'];
        self::assertSame('bevel', $cut['wy-corner-shape']);
        self::assertArrayNotHasKey('wy-corner-shape', $crisp);
        unset($cut['wy-corner-shape']);
        self::assertSame($crisp, $cut);
    }

    /** TH.18: morph is on by default with pill controls, and a theme can turn it on or off. */
    public function testShapeMorph(): void
    {
        $round = ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'round']]))['vars'];
        self::assertSame('10px', $round['wy-radius-control-pressed']);
        self::assertSame('8px', $round['wy-radius-control-selected']);
        self::assertArrayHasKey('wy-radius-control-pressed', ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'pebble']]))['vars']);
        self::assertArrayNotHasKey('wy-radius-control-pressed', ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'round', 'morph' => 'off']]))['vars']);
        self::assertArrayNotHasKey('wy-radius-control-pressed', ThemeCompiler::compile(self::theme(['shape' => ['preset' => 'soft']]))['vars']);
        self::assertSame('5px', ThemeCompiler::compile(self::theme(['shape' => ['morph' => 'on']]))['vars']['wy-radius-control-pressed']);
    }

    /** TH.19: outline draws borders instead of shadows; brisk is standard at 0.8 of the time. */
    public function testOutlineElevationAndBriskMotion(): void
    {
        $outline = ThemeCompiler::compile(self::theme(['elevation' => ['style' => 'outline', 'float' => 'strong']]));
        foreach (['light', 'dark'] as $mode) {
            self::assertMatchesRegularExpression('/^0 0 0 1px #[0-9a-f]{6}$/', $outline[$mode]['shadow-float']);
            self::assertMatchesRegularExpression('/^0 0 0 2px #/', $outline[$mode]['plane-rest']);
        }

        $standard = ThemeCompiler::compile(self::theme(['motion' => ['preset' => 'standard']]))['vars'];
        $brisk = ThemeCompiler::compile(self::theme(['motion' => ['preset' => 'brisk']]))['vars'];
        foreach (['dur-fast', 'dur-base', 'dur-slow'] as $key) {
            self::assertEqualsWithDelta((int) $standard[$key] * 0.8, (int) $brisk[$key], 10, $key);
        }
        self::assertSame($standard['ease-out'], $brisk['ease-out']);
    }

    /** TH.20: every pair's faces are loaded by the web app, and ibm-kufi heads in Kufi. */
    public function testEveryFontPairIsLoadedByTheWebApp(): void
    {
        $layout = (string) file_get_contents(__DIR__ . '/../../../../web/app/layout.tsx');
        foreach (ThemeFonts::ids() as $id) {
            foreach ([ThemeFonts::stack($id), ThemeFonts::stack($id, true)] as $stack) {
                preg_match_all('/var\(--(font-[a-z0-9-]+)\)/', $stack, $m);
                foreach ($m[1] as $var) {
                    self::assertStringContainsString("variable: \"--{$var}\"", $layout, "{$id} needs {$var} in web/app/layout.tsx");
                }
            }
        }
        self::assertSame(['noto', 'plex', 'readex', 'cairo', 'kufi', 'rubik', 'alexandria', 'naskh', 'ibm-kufi', 'source-sans'], ThemeFonts::ids());
        // WHIT-1553: every face a theme may name on its own is loaded too.
        foreach ([...ThemeFonts::LATIN_FACES, ...ThemeFonts::ARABIC_FACES] as $face) {
            self::assertStringContainsString("variable: \"--font-{$face}\"", $layout, "{$face} needs --font-{$face} in web/app/layout.tsx");
        }

        $vars = ThemeCompiler::compile(self::theme(['type' => ['family' => 'ibm-kufi']]))['vars'];
        self::assertStringContainsString('--font-ibm-plex-sans-arabic', $vars['font-sans']);
        self::assertStringNotContainsString('kufi', $vars['font-sans']);
        self::assertStringContainsString('--font-noto-kufi-arabic', $vars['font-heading']);
        self::assertStringContainsString('--font-ibm-plex-sans)', $vars['font-heading']);
        self::assertStringContainsString('--font-noto-naskh-arabic', ThemeFonts::stack('naskh'));
    }

    public function testAThemeWithItsOwnFacesIsNamedByThem(): void
    {
        self::assertSame('Noto Serif and Noto Naskh Arabic', ThemeFonts::name('naskh'));
        self::assertSame('Source Sans 3 and Noto Naskh Arabic', ThemeFonts::name('naskh', false, ['latin' => 'source-sans-3']));
        self::assertSame('Source Sans 3 and Noto Kufi Arabic', ThemeFonts::name('kufi', true, ['latin' => 'source-sans-3']));
    }
}
