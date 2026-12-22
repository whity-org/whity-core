<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Skin;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\Skin\SkinCompiler;
use Whity\Core\Skin\SkinLibrary;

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

    public function test_no_skin_is_shown_unless_the_preview_is_on(): void
    {
        $before = getenv(SkinLibrary::FLAG);
        $_GET['skin'] = 'sample.fernlight';
        try {
            putenv(SkinLibrary::FLAG . '=0');
            self::assertNull((new SkinLibrary(null, self::ROOT . 'examples/skins'))->requested());
            putenv(SkinLibrary::FLAG . '=1');
            self::assertNotNull((new SkinLibrary(null, self::ROOT . 'examples/skins'))->requested());
        } finally {
            unset($_GET['skin']);
            putenv($before === false ? SkinLibrary::FLAG : SkinLibrary::FLAG . '=' . $before);
        }
    }

    public function test_only_a_file_the_skin_names_is_served(): void
    {
        $before = getenv(SkinLibrary::FLAG);
        putenv(SkinLibrary::FLAG . '=1');
        try {
            $skins = new SkinLibrary(null, self::ROOT . 'examples/skins');
            self::assertSame('image/svg+xml', $skins->asset('sample.fernlight', 'empty.svg')['type'] ?? null);
            self::assertNull($skins->asset('sample.fernlight', '../skin.json'));
            self::assertNull($skins->asset('sample.fernlight', 'other.svg'));
            self::assertNull($skins->asset('no.such', 'empty.svg'));
        } finally {
            putenv($before === false ? SkinLibrary::FLAG : SkinLibrary::FLAG . '=' . $before);
        }
    }
}
