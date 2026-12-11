<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Identity;

use PHPUnit\Framework\TestCase;
use Whity\Core\Identity\ProviderBrand;

/** WHIT-1595: a sign-in provider's name per language and its icon. */
final class ProviderBrandTest extends TestCase
{
    public function testNamesAreCleanedAndSorted(): void
    {
        self::assertSame(
            ['ar' => 'نقطة', 'en' => 'Nuqta', 'pt-br' => 'Nuqta BR'],
            ProviderBrand::names(['en' => ' Nuqta ', 'AR' => 'نقطة', 'pt-BR' => 'Nuqta BR', 'fr' => '  ']),
        );
        self::assertSame([], ProviderBrand::names(null));
        self::assertSame([], ProviderBrand::names([]));
    }

    public function testBadNamesAreRefusedInWords(): void
    {
        self::assertIsString(ProviderBrand::names('Nuqta'));
        self::assertIsString(ProviderBrand::names(['Nuqta']));
        self::assertIsString(ProviderBrand::names(['english' => 'Nuqta']));
        self::assertIsString(ProviderBrand::names(['en' => ['Nuqta']]));
        self::assertIsString(ProviderBrand::names(['en' => str_repeat('a', 256)]));
        $many = [];
        foreach (range(0, 20) as $i) {
            $many['l' . chr(97 + $i)] = 'x';
        }
        self::assertIsString(ProviderBrand::names($many));
    }

    public function testIconIsAnHttpsAddressOrAPathOnThisSite(): void
    {
        self::assertSame(['https://id.example.org/i.svg'], ProviderBrand::iconUrl('https://id.example.org/i.svg'));
        self::assertSame(['/brand/nuqta.svg'], ProviderBrand::iconUrl(' /brand/nuqta.svg '));
        self::assertSame([null], ProviderBrand::iconUrl(''));
        self::assertSame([null], ProviderBrand::iconUrl(null));
        foreach (['http://id.example.org/i.svg', '//evil.example/i.svg', 'javascript:alert(1)', 'data:image/svg+xml,x', '/a"onerror=x', '/\\evil', 42] as $bad) {
            self::assertIsString(ProviderBrand::iconUrl($bad), (string) json_encode($bad));
        }
    }

    public function testStoredNamesReadBackAndABadRowReadsAsNone(): void
    {
        $stored = ProviderBrand::encodeNames(['ar' => 'نقطة', 'en' => 'Nuqta']);
        self::assertSame('{"ar":"نقطة","en":"Nuqta"}', $stored);
        self::assertSame(['ar' => 'نقطة', 'en' => 'Nuqta'], ProviderBrand::decodeNames($stored));
        self::assertNull(ProviderBrand::encodeNames([]));
        self::assertSame([], ProviderBrand::decodeNames(null));
        self::assertSame([], ProviderBrand::decodeNames('not json'));
        self::assertSame([], ProviderBrand::decodeNames('["a"]'));
        self::assertSame(['en' => 'Nuqta'], ProviderBrand::decodeNames('{"en":"Nuqta","ar":5}'));
    }
}
