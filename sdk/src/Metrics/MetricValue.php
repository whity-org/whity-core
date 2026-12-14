<?php

declare(strict_types=1);

namespace Whity\Sdk\Metrics;

/**
 * What a {@see Metric} counted (SDK 1.221, WHIT-1511): a whole number of the
 * unit's smallest part, so nothing is ever rounded on the way.
 *
 * - {@see self::money()}: minor units of one currency.
 * - {@see self::percent()}: hundredths of a percent (25.5% is 2550).
 * - {@see self::number()}: thousandths (a count of 12 is `count(12)`).
 */
final class MetricValue
{
    public const MONEY = 'money';
    public const PERCENT = 'percent';
    public const NUMBER = 'number';

    /** @param list<string> $otherCurrencies */
    private function __construct(
        public readonly string $unit,
        public readonly int $amount,
        public readonly ?string $currency = null,
        public readonly array $otherCurrencies = [],
    ) {
    }

    /**
     * @param list<string> $otherCurrencies currencies there were amounts in that this number leaves out
     */
    public static function money(int $minor, string $currency, array $otherCurrencies = []): self
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new \InvalidArgumentException('currency is three capital letters');
        }

        return new self(self::MONEY, $minor, $currency, array_values(array_unique(array_filter($otherCurrencies, static fn (string $c): bool => $c !== $currency))));
    }

    public static function percent(int $hundredths): self
    {
        return new self(self::PERCENT, $hundredths);
    }

    public static function number(int $thousandths): self
    {
        return new self(self::NUMBER, $thousandths);
    }

    public static function count(int $count): self
    {
        return new self(self::NUMBER, $count * 1000);
    }
}
