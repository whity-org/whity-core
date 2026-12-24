<?php

declare(strict_types=1);

namespace Whity\Sdk\I18n;

/**
 * The Arabic names of the months, by country (SDK 1.262, WHIT-1837).
 *
 * Iraq, Jordan, Lebanon, Palestine and Syria say كانون الثاني، شباط … كانون
 * الأول. Everywhere else, and where the country isn't known, it is يناير،
 * فبراير … ديسمبر. This class is the only place that says so: the host's own
 * screens, emails and papers read it too.
 *
 * Get the workspace's from `$ctx->dates()->arabicMonths()`
 * ({@see WorkspaceDates}). Digits are always Western.
 */
final class ArabicMonths
{
    /** كانون الثاني، شباط، آذار … */
    public const LEVANT = 'levant';

    /** يناير، فبراير، مارس … */
    public const GREGORIAN = 'gregorian';

    /** The countries that use the {@see self::LEVANT} names, as ISO 3166 codes. */
    public const LEVANT_COUNTRIES = ['IQ', 'JO', 'LB', 'PS', 'SY'];

    private const NAMES = [
        self::LEVANT => [
            'كانون الثاني', 'شباط', 'آذار', 'نيسان', 'أيار', 'حزيران',
            'تموز', 'آب', 'أيلول', 'تشرين الأول', 'تشرين الثاني', 'كانون الأول',
        ],
        self::GREGORIAN => [
            'يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو',
            'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر',
        ],
    ];

    /** @param self::LEVANT|self::GREGORIAN $set */
    private function __construct(private readonly string $set)
    {
    }

    /** The names a country uses; null, or a code it doesn't know, is يناير. */
    public static function forCountry(?string $country): self
    {
        $levant = $country !== null && in_array(strtoupper(trim($country)), self::LEVANT_COUNTRIES, true);

        return new self($levant ? self::LEVANT : self::GREGORIAN);
    }

    /** One of the two sets by its key, for a value that was stored or sent; anything unknown is يناير. */
    public static function named(?string $set): self
    {
        return new self($set === self::LEVANT ? self::LEVANT : self::GREGORIAN);
    }

    /** {@see self::LEVANT} or {@see self::GREGORIAN}: what to send to a screen. */
    public function set(): string
    {
        return $this->set;
    }

    /**
     * The locale whose Arabic month names these are, for JavaScript's `Intl` or
     * PHP's IntlDateFormatter. Ask for Western digits as well: `-u-nu-latn`.
     */
    public function locale(): string
    {
        return $this->set === self::LEVANT ? 'ar-JO' : 'ar-EG';
    }

    /**
     * January first.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return self::NAMES[$this->set];
    }

    /**
     * One month's name.
     *
     * @param int $month 1 to 12
     * @throws \OutOfRangeException for any other number
     */
    public function name(int $month): string
    {
        return self::NAMES[$this->set][$month - 1]
            ?? throw new \OutOfRangeException("There is no month {$month}.");
    }

    /** A day as people write it: "6 ديسمبر 2026" or "6 كانون الأول 2026". It is read in the date's own zone. */
    public function date(\DateTimeInterface $day): string
    {
        return $day->format('j') . ' ' . $this->name((int) $day->format('n')) . ' ' . $day->format('Y');
    }
}
