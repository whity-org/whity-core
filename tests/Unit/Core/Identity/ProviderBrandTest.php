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
            ['ar' => 'مدار', 'en' => 'Orbit', 'pt-br' => 'Orbit BR'],
            ProviderBrand::names(['en' => ' Orbit ', 'AR' => 'مدار', 'pt-BR' => 'Orbit BR', 'fr' => '  ']),
        );
        self::assertSame([], ProviderBrand::names(null));
        self::assertSame([], ProviderBrand::names([]));
    }

    public function testBadNamesAreRefusedInWords(): void
    {
        self::assertIsString(ProviderBrand::names('Orbit'));
        self::assertIsString(ProviderBrand::names(['Orbit']));
        self::assertIsString(ProviderBrand::names(['english' => 'Orbit']));
        self::assertIsString(ProviderBrand::names(['en' => ['Orbit']]));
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
        self::assertSame(['/brand/orbit.svg'], ProviderBrand::iconUrl(' /brand/orbit.svg '));
        self::assertSame([null], ProviderBrand::iconUrl(''));
        self::assertSame([null], ProviderBrand::iconUrl(null));
        foreach (['http://id.example.org/i.svg', '//evil.example/i.svg', 'javascript:alert(1)', 'data:image/svg+xml,x', '/a"onerror=x', '/\\evil', 42] as $bad) {
            self::assertIsString(ProviderBrand::iconUrl($bad), (string) json_encode($bad));
        }
    }

    public function testStoredNamesReadBackAndABadRowReadsAsNone(): void
    {
        $stored = ProviderBrand::encodeNames(['ar' => 'مدار', 'en' => 'Orbit']);
        self::assertSame('{"ar":"مدار","en":"Orbit"}', $stored);
        self::assertSame(['ar' => 'مدار', 'en' => 'Orbit'], ProviderBrand::decodeNames($stored));
        self::assertNull(ProviderBrand::encodeNames([]));
        self::assertSame([], ProviderBrand::decodeNames(null));
        self::assertSame([], ProviderBrand::decodeNames('not json'));
        self::assertSame([], ProviderBrand::decodeNames('["a"]'));
        self::assertSame(['en' => 'Orbit'], ProviderBrand::decodeNames('{"en":"Orbit","ar":5}'));
    }
}
