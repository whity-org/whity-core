<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use Whity\Core\Money\Currency;
use Whity\Core\Money\MoneyException;

/**
 * Reading the cells other tools write (WHIT-1585): dates in their many
 * forms, amounts with currency signs and thousands separators, and yes or
 * no. Each answers null for an empty cell and throws
 * {@see \InvalidArgumentException} with a sentence for the skipped-row reason
 * when a cell can't be read.
 */
final class SourceValues
{
    /** `Y-m-d`, from `2026-12-31`, `2026-12-31 10:00`, `12/31/2026` (`mdy`) or `31/12/2026` (`dmy`). */
    public static function date(string $raw, string $order = 'mdy'): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[ T].*)?$/', $raw, $m) === 1) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{2,4})(?:[ T].*)?$/', $raw, $m) === 1) {
            [$a, $b, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
            $y = $y < 100 ? 2000 + $y : $y;
            [$mo, $d] = $order === 'dmy' ? [$b, $a] : [$a, $b];
        } else {
            $at = \DateTimeImmutable::createFromFormat('!d M Y', $raw) ?: \DateTimeImmutable::createFromFormat('!M d, Y', $raw);
            if ($at === false) {
                throw new \InvalidArgumentException('The date ' . $raw . ' isn’t one Whity can read');
            }

            return $at->format('Y-m-d');
        }
        if (!checkdate($mo, $d, $y)) {
            throw new \InvalidArgumentException('The date ' . $raw . ' isn’t a real date; check how dates are written');
        }

        return sprintf('%04d-%02d-%02d', $y, $mo, $d);
    }

    /**
     * Minor units of `$currency`, from `1,250.50`, `$1,250.50`, `JOD 12.5`,
     * `(30.00)` or `-30`. Commas are thousands separators, as every one of
     * these tools writes them in an English export.
     */
    public static function amount(string $raw, string $currency): ?int
    {
        $text = trim($raw);
        if ($text === '') {
            return null;
        }
        $negative = false;
        if (preg_match('/^\((.*)\)$/', $text, $m) === 1) {
            $negative = true;
            $text = $m[1];
        }
        $text = (string) preg_replace('/[^\d.\-]/u', '', $text);
        if (str_starts_with($text, '-')) {
            $negative = !$negative;
            $text = substr($text, 1);
        }
        if ($text === '' || preg_match('/^\d+(\.\d+)?$/', $text) !== 1) {
            throw new \InvalidArgumentException('The amount ' . trim($raw) . ' isn’t a number Whity can read');
        }
        // Trailing zeros past the currency's decimals say nothing ("12.500" in USD).
        if (str_contains($text, '.')) {
            $text = rtrim(rtrim($text, '0'), '.');
        }
        try {
            $minor = Currency::parse($text === '' ? '0' : $text, $currency);
        } catch (MoneyException) {
            throw new \InvalidArgumentException('The amount ' . trim($raw) . ' has more decimals than ' . $currency . ' has');
        }

        return $negative ? -$minor : $minor;
    }

    /** true for yes, 1, true, x and their Arabic; false for no, 0, false; null for an empty cell. */
    public static function yes(string $raw): ?bool
    {
        $w = mb_strtolower(trim($raw));
        if ($w === '') {
            return null;
        }
        if (in_array($w, ['yes', 'y', 'true', '1', 'x', 'نعم', 'company', 'شركة'], true)) {
            return true;
        }
        if (in_array($w, ['no', 'n', 'false', '0', 'لا', 'individual', 'person', 'فرد'], true)) {
            return false;
        }
        if (is_numeric($w)) {
            return (float) $w > 0;
        }

        return null;
    }
}
