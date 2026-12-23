<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Skin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Skin\SkinCompiler;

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
