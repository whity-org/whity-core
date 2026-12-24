<?php

declare(strict_types=1);

namespace Tests\Sdk\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Sdk\I18n\ArabicMonths;

/**
 * Which Arabic month names a country reads (SDK 1.262, WHIT-1837). The table is
 * the one the web's tests read: tests/fixtures/arabic-months.json.
 */
final class ArabicMonthsTest extends TestCase
{
    /** @return array{names: array<string, list<string>>, countries: array<string, string>} */
    private static function table(): array
    {
        return json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/arabic-months.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{string, string}> */
    public static function countries(): iterable
    {
        foreach (self::table()['countries'] as $country => $set) {
            yield $country => [$country, $set];
        }
    }

    #[DataProvider('countries')]
    public function testACountryReadsItsOwnNames(string $country, string $set): void
    {
        $months = ArabicMonths::forCountry($country);

        self::assertSame($set, $months->set());
        self::assertSame(self::table()['names'][$set], $months->names());
        self::assertSame(self::table()['names'][$set][11], $months->name(12));
    }

    public function testAnUnknownCountryIsYanayir(): void
    {
        foreach ([null, '', '??', 'XX', 'JOR'] as $unknown) {
            self::assertSame('يناير', ArabicMonths::forCountry($unknown)->name(1));
        }
        self::assertSame(ArabicMonths::LEVANT, ArabicMonths::forCountry(' jo ')->set());
    }

    public function testAStoredKeyIsReadBack(): void
    {
        self::assertSame('شباط', ArabicMonths::named('levant')->name(2));
        self::assertSame('فبراير', ArabicMonths::named('gregorian')->name(2));
        self::assertSame('فبراير', ArabicMonths::named(null)->name(2));
        self::assertSame('ar-JO', ArabicMonths::named('levant')->locale());
        self::assertSame('ar-EG', ArabicMonths::named('something else')->locale());
    }

    public function testADayKeepsWesternDigitsAndItsOwnZone(): void
    {
        $day = new \DateTimeImmutable('2026-12-05T23:30:00Z');

        self::assertSame('5 ديسمبر 2026', ArabicMonths::forCountry('EG')->date($day));
        self::assertSame('6 كانون الأول 2026', ArabicMonths::forCountry('JO')->date($day->setTimezone(new \DateTimeZone('Asia/Amman'))));
    }

    public function testThereIsNoThirteenthMonth(): void
    {
        $this->expectException(\OutOfRangeException::class);
        ArabicMonths::forCountry('JO')->name(13);
    }
}
