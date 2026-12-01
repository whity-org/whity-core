<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

/**
 * Fractional ordering keys for cards in a board column (design section 42
 * §4.1): a key between any two keys, so dropping a card writes one row.
 *
 * Keys are strings over the 36 digits 0-9 and A-Z only. With no lower case
 * and no punctuation, every collation orders them the same way as `strcmp`
 * (digits before letters), so `ORDER BY rank` agrees on PostgreSQL whatever
 * its locale, on SQLite, and in PHP. A key never ends in the lowest digit,
 * so there is always room before it.
 *
 * Pure; worker-safe.
 */
final class Rank
{
    public const DIGITS = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    public const MAX_LENGTH = 64;

    /**
     * A key strictly between `$before` and `$after`; null means the start or
     * the end of the column.
     */
    public static function between(?string $before, ?string $after): string
    {
        $before = $before ?? '';
        if ($after !== null && strcmp($before, $after) >= 0) {
            throw new \InvalidArgumentException('rank: before must sort before after');
        }
        $key = '';
        $i = 0;
        while (true) {
            $lo = $i < strlen($before) ? strpos(self::DIGITS, $before[$i]) : 0;
            $hi = $after !== null && $i < strlen($after) ? strpos(self::DIGITS, $after[$i]) : 36;
            if ($lo === false || $hi === false) {
                throw new \InvalidArgumentException('rank: keys use only the digits 0-9 and A-Z');
            }
            if ($hi - $lo > 1) {
                return $key . self::DIGITS[intdiv($lo + $hi, 2)];
            }
            // No room at this digit: keep the lower one and look further.
            $key .= self::DIGITS[$lo];
            if ($hi - $lo === 1) {
                // From here `after` no longer bounds us.
                $after = null;
            }
            $i++;
            if ($i >= self::MAX_LENGTH) {
                throw new \OverflowException('rank: the column needs its keys spread out again');
            }
        }
    }

    /**
     * `$count` keys spread evenly, for seeding or spreading a column out.
     *
     * @return list<string>
     */
    public static function spread(int $count): array
    {
        $keys = [];
        $previous = null;
        for ($n = 0; $n < $count; $n++) {
            $previous = self::between($previous, null);
            $keys[] = $previous;
        }

        return $keys;
    }

    public static function isValid(string $key): bool
    {
        return $key !== '' && strlen($key) <= self::MAX_LENGTH && strspn($key, self::DIGITS) === strlen($key) && $key[-1] !== '0';
    }
}
