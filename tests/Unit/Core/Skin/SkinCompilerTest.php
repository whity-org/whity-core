<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Skin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Skin\SkinCompiler;
use Whity\Sdk\Skin\SkinValidator;

/**
 * WHIT-1722: the app's compiler and the SDK's (packages/plugin-sdk/src/skin)
 * give one answer, so a skin checked offline looks the same in the app. The
 * fixture is written by packages/plugin-sdk/test/skin.test.ts.
 */
final class SkinCompilerTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../../../';

    /** @return array<string, array{string, string}> */
    public static function samples(): array
    {
        return [
            'fernlight' => ['fernlight', 'examples/skins/fernlight'],
            'aldermoor' => ['aldermoor', 'examples/skins/aldermoor'],
            'quillhouse' => ['quillhouse', 'examples/skins/quillhouse'],
            'sunnyside' => ['sunnyside', 'examples/skins/sunnyside'],
            'comet' => ['comet', 'examples/plugins/CometSkin/skin'],
        ];
    }

    #[DataProvider('samples')]
    public function test_a_sample_compiles_as_the_sdk_compiles_it(string $name, string $folder): void
    {
        $skin = json_decode((string) file_get_contents(self::ROOT . $folder . '/skin.json'), true, 32, JSON_THROW_ON_ERROR);
        $expected = json_decode((string) file_get_contents(self::ROOT . 'tests/fixtures/skin/compiled.json'), true, 32, JSON_THROW_ON_ERROR)[$name];

        $out = SkinCompiler::compile($skin, static fn (string $path): string => sprintf('/api/v1/skins/%s/%s?v=%s', $skin['id'], substr($path, 7), $skin['version']));

        $payload = json_decode((string) json_encode($out['payload']), true);
        self::assertEquals($expected['payload'], $payload);
        self::assertEquals($expected['light'], $out['theme']['light']);
        self::assertEquals($expected['dark'], $out['theme']['dark']);
        self::assertEquals($expected['vars'], $out['theme']['vars']);
    }

    /** The answers of the same cases in packages/plugin-sdk/test/skin.test.ts. */
    /** SDK 1.253: the same cases as packages/plugin-sdk/test/skin.test.ts. */
    public function test_ink_bold_headings_and_a_brands_own_label(): void
    {
        $skin = ['schemaVersion' => 1, 'id' => 'orbit.one', 'version' => '1.0.0', 'name' => ['en' => 'Orbit'], 'brand' => ['colour' => '#0c95d4', 'ink' => '#032230']];
        $url = static fn (string $path): string => $path;
        $light = SkinCompiler::compile($skin, $url)['theme']['light'];
        self::assertSame(['#032230', '#032230'], [$light['ink'], $light['brand-foreground']]);

        $light = SkinCompiler::compile([...$skin, 'brand' => ['colour' => '#123456', 'ink' => '#032230']], $url)['theme']['light'];
        self::assertSame('#ffffff', $light['brand-foreground'], 'ink that does not read is not used');

        $own = static fn (string $hex): array => ['theme' => ['colour' => ['overrides' => ['light' => ['brand-foreground' => $hex]]]]];
        self::assertSame('#001018', SkinCompiler::compile($skin + $own('#001018'), $url)['theme']['light']['brand-foreground']);
        self::assertSame('#032230', SkinCompiler::compile($skin + $own('#ffffff'), $url)['theme']['light']['brand-foreground']);

        $fonts = static fn (int $weight): array => [
            'fonts' => [['id' => 'own', 'family' => 'Own', 'scripts' => ['latin'], 'files' => [['path' => 'assets/own.woff2', 'weight' => $weight]], 'licence' => ['id' => 'OFL-1.1', 'file' => 'assets/own.txt']]],
            'typography' => ['heading' => ['latin' => 'skin:own']],
        ];
        self::assertSame('bold', SkinCompiler::compile($skin + $fonts(700), $url)['payload']['attributes']['heading-weight']);
        self::assertSame('standard', SkinCompiler::compile($skin + $fonts(600), $url)['payload']['attributes']['heading-weight']);
        self::assertSame('600', SkinCompiler::compile([...$skin, 'typography' => ['headingWeight' => 600]], $url)['payload']['attributes']['heading-weight']);
        self::assertSame([], SkinValidator::validate($skin + $fonts(700)));
    }

    /** SDK 1.257: the same cases as packages/plugin-sdk/test/skin.test.ts. */
    public function test_icons_labels_weights_and_a_marked_title(): void
    {
        $url = static fn (string $path): string => $path;
        $own = ['latin' => 'skin:heavy', 'arabic' => 'skin:heavy'];
        $skin = ['schemaVersion' => 1, 'id' => 'orbit.one', 'version' => '1.0.0', 'name' => ['en' => 'Orbit'], 'brand' => ['colour' => '#0c95d4', 'ink' => '#032230'],
            'theme' => ['colour' => ['overrides' => ['light' => ['highlighter' => '#0ce466', 'on-highlighter' => '#032230']]]],
            'fonts' => [['id' => 'heavy', 'family' => 'Heavy', 'scripts' => ['latin', 'arabic'], 'files' => [['path' => 'assets/h8.woff2', 'weight' => 800], ['path' => 'assets/h9.woff2', 'weight' => 900]], 'licence' => ['id' => 'OFL-1.1', 'file' => 'assets/heavy.txt']]],
            'typography' => ['heading' => $own, 'labels' => $own, 'headingWeight' => 900, 'labelWeight' => 800, 'headingMark' => 'marker'],
            'icons' => ['weight' => 'bold', 'container' => 'circle', 'files' => ['home' => 'assets/home.svg']],
            'components' => ['stat' => 'circle']];
        self::assertSame([], SkinValidator::validate($skin));
        self::assertSame('assets/home.svg', SkinValidator::assets($skin)['icons.files.home'] ?? null);
        $out = SkinCompiler::compile($skin, $url);
        $a = $out['payload']['attributes'];
        self::assertSame(['900', '800', 'marker', 'bold', 'circle', 'circle', 'line'], [$a['heading-weight'], $a['label-weight'], $a['heading-mark'], $a['icon-weight'], $a['icon-container'], $a['stat'], $a['tab']]);
        self::assertStringStartsWith('var(--font-skin-heavy), ', $out['theme']['vars']['font-label']);
        self::assertSame(['home' => 'assets/home.svg'], $out['payload']['icons']);

        $dark = ['colour' => ['overrides' => ['light' => ['highlighter' => '#10384a', 'on-highlighter' => '#ffffff']]]];
        self::assertSame('block', SkinCompiler::compile([...$skin, 'theme' => $dark], $url)['payload']['attributes']['heading-mark']);
        self::assertSame(['typography.headingWeight'], array_column(SkinValidator::validate([...$skin, 'typography' => ['headingWeight' => 900]]), 'path'));
        self::assertNotSame([], SkinValidator::validate([...$skin, 'icons' => ['files' => ['home' => 'assets/home.png']]]));
    }

    /** SDK 1.256: the same cases as packages/plugin-sdk/test/skin.test.ts. */
    public function test_the_apps_icon_the_standalone_logo_a_loader_and_drawings(): void
    {
        $url = static fn (string $path): string => $path;
        $base = ['schemaVersion' => 1, 'id' => 'orbit.base', 'version' => '1.0.0', 'name' => ['en' => 'Orbit'],
            'brand' => ['logo' => ['light' => 'assets/logo.svg'], 'mark' => ['light' => 'assets/mark.svg'], 'standalone' => ['light' => 'assets/full.svg'],
                'icon' => ['app' => 'assets/icon.png', 'maskable' => 'assets/icon-maskable.png'], 'loader' => ['light' => 'assets/loader.svg']],
            'art' => ['error' => 'assets/error.svg', 'home' => ['light' => 'assets/home.svg']]];
        self::assertSame([], SkinValidator::validate($base));
        $payload = SkinCompiler::compile($base, $url)['payload'];
        self::assertSame(['app' => 'assets/icon.png', 'maskable' => 'assets/icon-maskable.png', 'tab' => null], $payload['brand']['icon']);
        self::assertSame('assets/loader.svg', $payload['brand']['loader']['light']);
        self::assertSame([null, 'assets/error.svg', 'assets/home.svg'], [$payload['art']['empty'], $payload['art']['error']['light'], $payload['art']['home']['light']]);
        self::assertNotSame([], SkinValidator::validate([...$base, 'brand' => ['icon' => ['app' => 'assets/icon.webp']]]));

        // A child with its own logo and mark is not signed in to, or installed, as its base.
        $child = static fn (array $brand): array => SkinCompiler::compile(['id' => 'orbit.child', 'version' => '1.0.0', 'name' => ['en' => 'Orbit'], 'brand' => $brand], $url, $base)['payload']['brand'];
        self::assertSame('assets/full.svg', $child(['colour' => '#123456'])['standalone']['light'] ?? null);
        $own = $child(['logo' => ['light' => 'assets/own.svg'], 'mark' => ['light' => 'assets/own-mark.svg']]);
        self::assertSame([null, null], [$own['standalone'], $own['icon']]);
        self::assertNull($child(['icon' => ['app' => 'assets/own.png']])['icon']['maskable']);
    }

    public function test_a_picture_carries_its_version_for_a_language(): void
    {
        $skin = ['id' => 'orbit.one', 'version' => '1.0.0', 'name' => ['en' => 'Orbit'],
            'brand' => ['logo' => ['light' => 'assets/logo.svg', 'dark' => 'assets/logo-dark.svg', 'ar' => ['light' => 'assets/logo-ar.svg']]],
            'art' => ['empty' => 'assets/empty.svg']];
        $payload = SkinCompiler::compile($skin, static fn (string $path): string => "/{$path}")['payload'];

        self::assertSame(['light' => '/assets/logo.svg', 'dark' => '/assets/logo-dark.svg', 'ar' => ['light' => '/assets/logo-ar.svg', 'dark' => null]], $payload['brand']['logo']);
        self::assertSame(['light' => '/assets/empty.svg', 'dark' => null], $payload['art']['empty']);

        $child = SkinCompiler::resolve(['brand' => ['logo' => ['light' => 'assets/own.svg']]], $skin);
        self::assertSame(['light' => 'assets/own.svg'], $child['brand']['logo']);
    }

    /** SDK 1.299: the same cases as packages/plugin-sdk/test/skin.test.ts. */
    public function test_a_featured_cards_button_takes_the_brands_colour_only_where_it_shows(): void
    {
        $blush = ['highlighter' => '#f5d0d6', 'on-highlighter' => '#032230'];
        $look = static fn (array $components): string => SkinCompiler::compile([
            'schemaVersion' => 1, 'id' => 'orbit.one', 'version' => '1.0.0', 'name' => ['en' => 'Orbit'], 'brand' => ['colour' => '#0c95d4', 'ink' => '#032230'],
            'theme' => ['colour' => ['overrides' => ['light' => $blush, 'dark' => $blush]]], 'components' => $components,
        ], static fn (string $path): string => $path)['payload']['attributes']['action'];
        self::assertSame('plain', $look([]));
        self::assertSame('highlighter', $look(['featured' => 'ink', 'action' => 'highlighter']));
        self::assertSame('plain', $look(['featured' => 'tint', 'action' => 'highlighter']));
        self::assertSame('plain', $look(['featured' => 'brand', 'action' => 'brand']));
    }
}
