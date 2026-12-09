<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Theme;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Branding\TenantTheme;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeFonts;
use Whity\Core\Theme\ThemeLibrary;
use Whity\Core\Theme\ThemeRepository;
use Whity\Core\Theme\ThemeResolver;
use Whity\Core\Theme\ThemeValidator;

/**
 * WHIT-1553: what a client's brand needs from a theme, all optional inside
 * schema v1: separate vetted faces, install-wide themes, the highlight and
 * heading roles, seeds kept exactly, a kept dark primary. The brand used here
 * is an example (navy, blue, maroon and gold with crisp corners); nothing in
 * core names a client.
 */
final class ThemeFlexibilityTest extends TestCase
{
    private const BLUE = '#264c9f';
    private const NAVY = '#252468';
    private const MAROON = '#751851';
    private const GOLD = '#daa328';

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function theme(array $extra = [], string $id = 'acme.campus'): array
    {
        return array_merge(['schemaVersion' => 1, 'id' => $id, 'version' => '1.0.0', 'name' => ['en' => 'Campus']], $extra);
    }

    /**
     * The whole brand in one theme, with no override that fights the compiler.
     *
     * @return array<string, mixed>
     */
    private static function campus(): array
    {
        return self::theme([
            'colour' => [
                'seeds' => ['primary' => self::BLUE, 'secondary' => self::MAROON, 'tertiary' => self::GOLD, 'highlight' => self::GOLD],
                'scheme' => 'tonal',
                'exactSeeds' => true,
                'darkPrimary' => 'keep',
                'overrides' => [
                    'light' => ['brand' => self::NAVY, 'heading' => self::NAVY],
                    'dark' => ['brand' => self::NAVY],
                ],
            ],
            'type' => ['family' => 'source-sans', 'faces' => ['arabic' => 'noto-kufi-arabic']],
            'shape' => ['preset' => 'crisp'],
            'elevation' => ['style' => 'outline'],
        ]);
    }

    public function testTheNewFieldsAreInTheJsonSchemaAndValidated(): void
    {
        $schema = json_decode((string) file_get_contents(__DIR__ . '/../../../../schemas/theme/v1.json'), true);
        $colour = $schema['properties']['colour']['properties'];
        self::assertSame(ThemeValidator::SEEDS, array_keys($colour['seeds']['properties']));
        self::assertSame(ThemeValidator::DARK_PRIMARIES, $colour['darkPrimary']['enum']);
        self::assertSame('boolean', $colour['exactSeeds']['type']);
        $faces = $schema['properties']['type']['properties']['faces']['properties'];
        self::assertSame(ThemeFonts::LATIN_FACES, $faces['latin']['enum']);
        self::assertSame(ThemeFonts::ARABIC_FACES, $faces['arabic']['enum']);
        // The copy @whity/tokens publishes is the same file.
        self::assertSame($schema, json_decode((string) file_get_contents(__DIR__ . '/../../../../packages/tokens/generated/theme.schema.json'), true));

        self::assertSame([], ThemeValidator::validate(self::campus()));
        $text = implode(' ', ThemeValidator::validate(self::theme([
            'colour' => ['exactSeeds' => 'yes', 'darkPrimary' => 'black', 'seeds' => ['accent' => '#000000']],
            'type' => ['faces' => ['latin' => 'comic-sans', 'arabic' => 'noto-sans']],
        ])));
        self::assertStringContainsString('colour.exactSeeds must be true or false', $text);
        self::assertStringContainsString('colour.darkPrimary must be one of', $text);
        self::assertStringContainsString('colour.seeds has an unknown key "accent"', $text);
        self::assertStringContainsString('type.faces.latin', $text);
        self::assertStringContainsString('type.faces.arabic', $text);
    }

    public function testAThemeNamesALatinAndAnArabicFaceOnItsOwn(): void
    {
        $out = ThemeCompiler::compile(self::theme(['type' => ['family' => 'source-sans']]));
        self::assertStringStartsWith('var(--font-source-sans-3), var(--font-noto-sans-arabic),', $out['vars']['font-sans']);
        self::assertSame(['Source Sans 3', 'Noto Sans Arabic'], ThemeFonts::families('source-sans'));

        $faces = ThemeCompiler::compile(self::theme(['type' => ['faces' => ['latin' => 'source-sans-3', 'arabic' => 'noto-kufi-arabic']]]));
        self::assertStringStartsWith('var(--font-source-sans-3), var(--font-noto-kufi-arabic),', $faces['vars']['font-sans']);
        self::assertStringStartsWith('var(--font-source-sans-3), var(--font-noto-kufi-arabic),', $faces['vars']['font-heading']);
        self::assertSame(['latin' => 'source-sans-3', 'arabic' => 'noto-kufi-arabic'], $faces['faces'] ?? null);
        // The pair's other face stays when only one is named.
        $arabic = ThemeCompiler::compile(self::theme(['type' => ['family' => 'plex', 'faces' => ['arabic' => 'cairo']]]));
        self::assertStringStartsWith('var(--font-ibm-plex-sans), var(--font-cairo),', $arabic['vars']['font-sans']);
        self::assertArrayNotHasKey('faces', ThemeCompiler::compile(self::theme()));
    }

    public function testTheHighlightAndHeadingRolesAreOnlyWrittenWhenAThemeSetsThem(): void
    {
        $plain = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['primary' => self::BLUE]]]));
        foreach (['light', 'dark'] as $mode) {
            self::assertArrayNotHasKey('highlight', $plain[$mode]);
            self::assertArrayNotHasKey('heading', $plain[$mode]);
        }

        $out = ThemeCompiler::compile(self::theme(['colour' => [
            'seeds' => ['primary' => self::BLUE, 'highlight' => self::MAROON],
            'overrides' => ['light' => ['heading' => self::NAVY], 'dark' => ['heading' => '#e8e6ff']],
        ]]));
        self::assertSame(self::MAROON, $out['light']['highlight']);
        // On dark, the seed's hue lightened, as the primary is (2.8b).
        self::assertSame(TenantTheme::onDark(self::MAROON), $out['dark']['highlight']);
        self::assertSame(self::NAVY, $out['light']['heading']);
        self::assertSame('#e8e6ff', $out['dark']['heading']);
        // A colour set for light mode only never reaches dark mode.
        $lightOnly = ThemeCompiler::compile(self::theme(), null, ['light' => ['heading' => self::NAVY, 'highlight' => self::MAROON]]);
        self::assertSame(ThemeCompiler::base('dark')['foreground'], $lightOnly['dark']['heading']);
        self::assertSame(ThemeCompiler::base('dark')['primary'], $lightOnly['dark']['highlight']);
        self::assertContains('highlight', ThemeCompiler::overridableRoles());
        self::assertContains('heading', ThemeCompiler::overridableRoles());
    }

    public function testTheHighlightAndHeadingPassTheContrastCheck(): void
    {
        // A pale highlight on the page fails 3:1, so the guard rails move it.
        $pale = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['highlight' => '#f3ecd0']]]));
        foreach (['background', 'card', 'sidebar'] as $surface) {
            $bg = $pale['light'][$surface] ?? ThemeCompiler::base('light')[$surface];
            self::assertGreaterThanOrEqual(3.0, TenantTheme::contrast($bg, $pale['light']['highlight']), $surface);
        }
        // A heading colour too light to read is dropped, as any override is.
        $heading = ThemeCompiler::compile(self::theme(), null, ['light' => ['heading' => '#c8c8c8']]);
        self::assertArrayNotHasKey('heading', $heading['light']);
        self::assertContains(['mode' => 'light', 'role' => 'heading', 'change' => 'override-dropped'], $heading['adjustments']);
    }

    public function testExactSeedsStayExactInLightModeAndTheirLabelsChangeInstead(): void
    {
        // A mid yellow fails 4.5:1 with white, and 2.8a would darken it.
        $yellow = '#c9a227';
        $derived = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['primary' => $yellow]]]));
        $exact = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['primary' => $yellow, 'tertiary' => self::GOLD], 'exactSeeds' => true]]));

        self::assertSame($yellow, $exact['light']['primary']);
        self::assertSame($yellow, $exact['light']['brand']);
        self::assertSame(self::GOLD, $exact['light']['tertiary']);
        self::assertGreaterThanOrEqual(4.5, TenantTheme::contrast($exact['light']['primary'], $exact['light']['primary-foreground']));
        self::assertGreaterThanOrEqual(4.5, TenantTheme::contrast($exact['light']['tertiary'], $exact['light']['tertiary-foreground']));
        // Containers and on-colours are still built around the seed.
        self::assertSame($derived['light']['primary-container'] ?? null, $exact['light']['primary-container'] ?? null);
        // Dark mode is not exact: it is still 2.8b.
        self::assertSame($derived['dark']['primary'], $exact['dark']['primary']);
        // The workspace's main colour is a seed too.
        self::assertSame($yellow, ThemeCompiler::compile(self::theme(['colour' => ['exactSeeds' => true]]), $yellow)['light']['primary']);
    }

    public function testAKeptHighlightIsNeverMovedButSaysSo(): void
    {
        $out = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['highlight' => '#f3ecd0'], 'exactSeeds' => true]]));
        self::assertSame('#f3ecd0', $out['light']['highlight']);
        self::assertContains(['mode' => 'light', 'role' => 'highlight', 'change' => 'seed-kept'], $out['adjustments']);
        // The surfaces under it are not moved for it.
        self::assertArrayNotHasKey('background', $out['light']);
        // A person's Higher contrast still wins.
        $high = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['highlight' => '#f3ecd0'], 'exactSeeds' => true]]), null, [], 'high');
        self::assertNotSame('#f3ecd0', $high['light']['highlight']);
    }

    public function testADarkPrimaryCanBeKeptWithItsLabelFixed(): void
    {
        $lighter = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['primary' => self::NAVY]]]));
        self::assertNotSame(self::NAVY, $lighter['dark']['primary']);

        $kept = ThemeCompiler::compile(self::theme(['colour' => ['seeds' => ['primary' => self::NAVY], 'darkPrimary' => 'keep']]));
        self::assertSame(self::NAVY, $kept['dark']['primary']);
        self::assertSame(self::NAVY, $kept['dark']['brand']);
        self::assertSame('#ffffff', $kept['dark']['primary-foreground']);
        self::assertGreaterThanOrEqual(4.5, TenantTheme::contrast($kept['dark']['primary'], $kept['dark']['primary-foreground']));
        // The focus ring still shows on the dark page.
        $bg = $kept['dark']['background'] ?? ThemeCompiler::base('dark')['background'];
        self::assertGreaterThanOrEqual(3.0, TenantTheme::contrast($bg, $kept['dark']['ring']));

        // A dark override is kept too, with its label fixed instead of being dropped.
        $override = ThemeCompiler::compile(self::theme(['colour' => ['darkPrimary' => 'keep', 'overrides' => ['dark' => ['primary' => self::MAROON]]]]));
        self::assertSame(self::MAROON, $override['dark']['primary']);
        self::assertSame('#ffffff', $override['dark']['primary-foreground']);
        self::assertNotContains(['mode' => 'dark', 'role' => 'primary', 'change' => 'override-dropped'], $override['adjustments']);
    }

    public function testTheWholeBrandCompilesWithEveryPairReadable(): void
    {
        $out = ThemeCompiler::compile(self::campus());
        self::assertSame(self::BLUE, $out['light']['primary']);
        self::assertSame(self::NAVY, $out['light']['brand']);
        self::assertSame(self::GOLD, $out['light']['tertiary']);
        self::assertSame(self::NAVY, $out['light']['heading']);
        self::assertSame(self::BLUE, $out['dark']['primary']);
        self::assertSame(self::NAVY, $out['dark']['brand']);
        self::assertNotContains('override-dropped', array_column($out['adjustments'], 'change'));

        $pairs = [['primary', 'primary-foreground', 4.5], ['brand', 'brand-foreground', 4.5], ['tertiary', 'tertiary-foreground', 4.5],
            ['background', 'heading', 4.5], ['card', 'heading', 4.5], ['background', 'highlight', 3.0], ['card', 'highlight', 3.0]];
        foreach (['light', 'dark'] as $mode) {
            $base = ThemeCompiler::base($mode);
            foreach ($pairs as [$bg, $fg, $min]) {
                $b = $out[$mode][$bg] ?? $base[$bg] ?? null;
                $f = $out[$mode][$fg] ?? $base[$fg] ?? null;
                if ($b !== null && $f !== null && !in_array(['mode' => $mode, 'role' => $fg, 'change' => 'seed-kept'], $out['adjustments'], true)) {
                    self::assertGreaterThanOrEqual($min, TenantTheme::contrast($b, $f), "{$mode} {$bg}/{$fg}");
                }
            }
        }
    }

    public function testTheSystemWorkspacesThemeIsTheInstallDefault(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->exec("INSERT INTO tenants (id, name) SELECT 0, 'system' WHERE NOT EXISTS (SELECT 1 FROM tenants WHERE id = 0)");
        $pdo->exec("INSERT INTO tenants (id, name) VALUES (5, 'Example Bakery')");
        $repository = new ThemeRepository($pdo);
        $repository->save(0, self::campus(), 'import', false, null);
        $repository->save(5, self::theme(['shape' => ['preset' => 'soft']], 'bakery.own'), 'import', false, null);
        $library = new ThemeLibrary($repository);

        // Pages with no workspace (sign-in) resolve it from the global setting.
        self::assertSame('acme.campus', $library->find(0, 'acme.campus')['id'] ?? null);
        $resolved = ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'acme.campus'], $library, 0);
        self::assertSame('acme.campus', $resolved['theme']['id'] ?? null);
        self::assertSame(self::BLUE, $resolved['theme']['light']['primary'] ?? null);

        // A workspace that follows the installation gets it, and may choose it.
        self::assertSame('acme.campus', ThemeResolver::resolve([SettingsRegistry::BRANDING_THEME => 'acme.campus'], $library, 5)['theme']['id'] ?? null);
        $sources = [];
        foreach ($library->available(5) as $entry) {
            $sources[(string) $entry['theme']['id']] = $entry['source'];
        }
        self::assertSame('install', $sources['acme.campus'] ?? null);
        self::assertSame('import', $sources['bakery.own'] ?? null);

        // The system workspace lists its own imports as its own, not another workspace's.
        $system = array_map(static fn (array $e): string => (string) $e['theme']['id'], $library->available(0));
        self::assertContains('acme.campus', $system);
        self::assertNotContains('bakery.own', $system);
        self::assertNull($library->find(0, 'bakery.own'));
    }
}
