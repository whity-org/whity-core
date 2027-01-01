<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Core\Money\Currency;
use Whity\Sdk\Metrics\MetricValue;

/**
 * A KPI's number between the whole number kept in the database and the
 * decimal text of the API (WHIT-1511): `JOD` 312000 is "312.000", a percentage
 * 2550 is "25.5", a count 12000 is "12".
 */
final class KpiAmount
{
    /** Past this a number is a mistake, and the sums around it stay inside BIGINT. */
    private const MAX = 1_000_000_000_000_000;

    public static function decimals(string $unit, ?string $currency): int
    {
        return match ($unit) {
            MetricValue::MONEY => Currency::exponentFor((string) $currency),
            MetricValue::PERCENT => 2,
            default => 3,
        };
    }

    public static function text(int $amount, string $unit, ?string $currency): string
    {
        $decimals = self::decimals($unit, $currency);
        $digits = str_pad((string) abs($amount), $decimals + 1, '0', STR_PAD_LEFT);
        $whole = substr($digits, 0, strlen($digits) - $decimals);
        $part = $decimals === 0 ? '' : substr($digits, -$decimals);
        if ($unit !== MetricValue::MONEY) {
            $part = rtrim($part, '0');
        }

        return ($amount < 0 ? '-' : '') . $whole . ($part === '' ? '' : '.' . $part);
    }

    public static function parse(mixed $value, string $unit, ?string $currency, string $field): int
    {
        if (is_int($value)) {
            $value = (string) $value;
        } elseif (is_float($value)) {
            $value = rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
        }
        if (!is_string($value) || preg_match('/^(-?)(\d{1,16})(?:\.(\d{1,6}))?$/', trim($value), $m) !== 1) {
            throw GoalsRejectedException::field($field, 'Give a number, such as 1250 or 12.5', code: 'number');
        }
        $decimals = self::decimals($unit, $currency);
        $part = rtrim($m[3] ?? '', '0');
        if (strlen($part) > $decimals) {
            throw GoalsRejectedException::field($field, $decimals === 0 ? 'This number has no decimals' : "Use at most {$decimals} decimals", code: $decimals === 0 ? 'no_decimals' : 'fewer_decimals', values: ['max' => $decimals]);
        }
        $amount = (int) $m[2] * (10 ** $decimals) + ($decimals === 0 ? 0 : (int) str_pad($part, $decimals, '0'));
        if ((int) $m[2] > self::MAX || $amount > self::MAX) {
            throw GoalsRejectedException::field($field, 'This number is too large', code: 'number_large');
        }

        return $m[1] === '-' ? -$amount : $amount;
    }
}
