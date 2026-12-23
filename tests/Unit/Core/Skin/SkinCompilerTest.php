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
        self::assertSame([], SkinValidator::validate($skin + $fonts(700)));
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
}
