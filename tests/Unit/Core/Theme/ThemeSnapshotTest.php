<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Theme;

use PHPUnit\Framework\TestCase;
use Whity\Core\Theme\ThemeCompiler;
use Whity\Core\Theme\ThemeLibrary;

/**
 * WHIT-1553: every theme that compiled before the theme-flexibility options
 * (highlight, heading, exact seeds, dark primary, separate faces) compiles to
 * exactly the same tokens after them. The snapshot was written from develop
 * before those options existed; a change here means an existing theme's look
 * changed, which an additive schema v1 field must never do.
 *
 * Regenerate only on purpose: WHITY_UPDATE_THEME_SNAPSHOT=1 vendor/bin/phpunit --filter ThemeSnapshotTest
 */
final class ThemeSnapshotTest extends TestCase
{
    private const SNAPSHOT = __DIR__ . '/fixtures/compiled-themes.json';

    /** @return array<string, array<string, mixed>> */
    private static function compiled(): array
    {
        $themes = ThemeLibrary::builtIn();
        $base = ['schemaVersion' => 1, 'id' => 'acme.snapshot', 'version' => '1.0.0', 'name' => ['en' => 'Snapshot']];
        // A spread of what a workspace's theme can already say, including the
        // overrides that the guard rails drop and the ones they keep.
        $themes['acme.tonal'] = $base + ['colour' => ['seeds' => ['primary' => '#264c9f', 'secondary' => '#751851', 'tertiary' => '#daa328'], 'scheme' => 'tonal']];
        $themes['acme.vibrant'] = $base + ['colour' => ['seeds' => ['primary' => '#252468'], 'scheme' => 'vibrant', 'neutral' => 'cool'], 'shape' => ['preset' => 'crisp'], 'elevation' => ['style' => 'outline']];
        $themes['acme.overrides'] = $base + ['colour' => ['overrides' => [
            'light' => ['brand' => '#252468', 'background' => '#777777', 'primary-foreground' => '#eeeeee'],
            'dark' => ['primary' => '#252468', 'card' => '#101010'],
        ]]];
        $themes['acme.fonts'] = $base + ['type' => ['family' => 'plex', 'headingFamily' => 'readex', 'scale' => 'roomy']];

        $out = [];
        foreach ($themes as $id => $theme) {
            foreach ([null, '#264c9f', '#daa328'] as $seed) {
                foreach (['standard', 'high'] as $contrast) {
                    $out[$id . '|' . ($seed ?? 'none') . '|' . $contrast] = ThemeCompiler::compile($theme, $seed, [], $contrast);
                }
            }
        }

        return $out;
    }

    public function testExistingThemesCompileExactlyAsBefore(): void
    {
        $compiled = json_decode((string) json_encode(self::compiled()), true);
        if (getenv('WHITY_UPDATE_THEME_SNAPSHOT') === '1') {
            if (!is_dir(dirname(self::SNAPSHOT))) {
                mkdir(dirname(self::SNAPSHOT), 0777, true);
            }
            file_put_contents(self::SNAPSHOT, json_encode($compiled, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
            self::markTestSkipped('Snapshot written.');
        }
        $snapshot = json_decode((string) file_get_contents(self::SNAPSHOT), true);
        self::assertIsArray($snapshot);
        foreach ($snapshot as $key => $expected) {
            self::assertSame($expected, $compiled[$key] ?? null, $key);
        }
    }
}
