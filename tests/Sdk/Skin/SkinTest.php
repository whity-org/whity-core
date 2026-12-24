<?php

declare(strict_types=1);

namespace Tests\Sdk\Skin;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Skin\Skin;
use Whity\Sdk\Skin\SkinValidator;

/** The PHP half of the skin tools (WHIT-1722). */
final class SkinTest extends TestCase
{
    public function test_a_small_skin_is_good(): void
    {
        $skin = Skin::make('orbit.one', 'Orbit', 'أوربت')->colour('#1b5e8c')->components(button: 'tonal');

        self::assertSame([], SkinValidator::validate($skin->toArray()));
        self::assertSame($skin->toJson(), Skin::from($skin->toArray())->toJson());
    }

    public function test_a_wrong_variant_says_where_and_how_to_fix_it(): void
    {
        $problems = SkinValidator::validate(Skin::make('orbit.one', 'Orbit')->components(button: 'shiny')->toArray());

        self::assertSame('components.button', $problems[0]['path']);
        self::assertStringContainsString('tonal', $problems[0]['fix']);
    }

    public function test_a_commercial_font_needs_a_licence_holder(): void
    {
        $skin = Skin::make('orbit.one', 'Orbit')->font('own', 'Own Face', ['latin'], [['path' => 'assets/own.woff2', 'weight' => 400, 'script' => 'latin']], ['id' => 'commercial']);

        self::assertSame('fonts[0].licence', SkinValidator::validate($skin->toArray())[0]['path']);
    }

    public function test_artwork_with_a_script_is_refused(): void
    {
        $folder = sys_get_temp_dir() . '/skin-' . bin2hex(random_bytes(4));
        mkdir($folder . '/assets', 0777, true);
        try {
            file_put_contents($folder . '/assets/empty.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>1</script></svg>');
            Skin::make('orbit.one', 'Orbit')->emptyArt('assets/empty.svg')->save($folder);

            self::assertSame('art.empty', SkinValidator::folder($folder)[0]['path']);
        } finally {
            @unlink($folder . '/assets/empty.svg');
            @unlink($folder . '/skin.json');
            @rmdir($folder . '/assets');
            @rmdir($folder);
        }
    }

    public function test_a_logo_has_a_version_for_a_language_and_one_file_is_written_as_before(): void
    {
        $skin = Skin::make('orbit.one', 'Orbit')->emptyArt('assets/empty.svg')
            ->logo('assets/logo.svg', 'assets/logo-dark.svg')
            ->logo('assets/logo-ar.svg', language: 'ar');

        self::assertSame(['light' => 'assets/logo.svg', 'dark' => 'assets/logo-dark.svg', 'ar' => ['light' => 'assets/logo-ar.svg']], $skin->toArray()['brand']['logo']);
        self::assertSame('assets/empty.svg', $skin->toArray()['art']['empty']);
        self::assertSame([], SkinValidator::validate($skin->toArray()));
        self::assertSame('assets/logo-ar.svg', SkinValidator::assets($skin->toArray())['brand.logo.ar.light']);

        $wrong = $skin->emptyArt('assets/empty.svg', 'https://example.com/dark.svg');
        self::assertSame('art.empty.dark', SkinValidator::validate($wrong->toArray())[0]['path']);
    }
}
