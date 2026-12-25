<?php

declare(strict_types=1);

namespace Whity\Core\Audit;

/**
 * The one rule for what counts as a secret field, and how it is covered when a
 * person reads it (WHIT-2052): in the activity log, on an approvals card and in
 * an export. The name stays, so the person sees that something was sent.
 */
final class SecretFields
{
    public const COVERED = '•••';

    /** Longest name that is a field's; anything else was not named by a form. */
    private const LONGEST_NAME = 64;

    private const NAMES = '/password|passwd|passphrase|passcode|secret(?!ar)|token|(?:^|_)hash(?:es)?(?:_|$)|hash$'
        . '|(?:^|_)(?:credentials?|pwd|otp|totp|pin|cvv|cvc|bearer|api_?key|(?:private|access|signing|encryption)_key)$|_pass$/';

    /** A code only when it lets somebody in or is worth money: never a currency, country or reason code. */
    private const CODES = '/(?:^|_)(?:backup|recovery|verification|verify|confirmation|auth|authori[sz]ation|login|sign_?in|sms|otp|totp|mfa|2fa|two_factor|factor'
        . '|one_time|security|access|reset|unlock|pairing|device|invite|invitation|join|activation|claim|gift|gift_card|voucher)_codes?$/';

    public static function isSecret(string $name): bool
    {
        $plain = strtolower((string) preg_replace(['/(?<=[a-z0-9])(?=[A-Z])/', '/[\s.\-]+/'], '_', trim($name)));

        return preg_match(self::NAMES, $plain) === 1 || preg_match(self::CODES, $plain) === 1;
    }

    /**
     * The values with every secret one covered, however deep, also in JSON kept as text.
     *
     * @param array<array-key, mixed> $values
     * @param list<string>            $marked names an operation's own description marks as secret
     * @return array<array-key, mixed>
     */
    public static function cover(array $values, array $marked = []): array
    {
        foreach ($values as $key => $value) {
            $values[$key] = is_string($key) && (self::isSecret($key) || in_array($key, $marked, true))
                ? self::covered($value)
                : self::coverInside($value, $marked);
        }

        return $values;
    }

    /**
     * A preview's rows (`{label|field, before, after}`): the row's name decides.
     * Anything but a list of rows is a plan core wrote itself, and stays.
     *
     * @param list<string> $marked
     */
    public static function coverRows(mixed $diff, array $marked = []): mixed
    {
        if (!is_array($diff) || !array_is_list($diff)) {
            return $diff;
        }
        foreach ($diff as $i => $row) {
            if (!is_array($row)) {
                continue;
            }
            $secret = false;
            foreach ([$row['field'] ?? null, $row['label'] ?? null] as $name) {
                foreach (is_array($name) ? $name : [$name] as $one) {
                    $secret = $secret || (is_string($one) && (self::isSecret($one) || in_array($one, $marked, true)));
                }
            }
            foreach (['before', 'after'] as $side) {
                if (array_key_exists($side, $row)) {
                    $diff[$i][$side] = $secret ? self::covered($row[$side]) : self::coverInside($row[$side], $marked);
                }
            }
        }

        return $diff;
    }

    /**
     * What a person sent back after editing what they were shown: a value still
     * as it was shown is the one that was asked for, so a covered one is never
     * saved as dots.
     *
     * @param array<array-key, mixed> $edited
     * @param array<array-key, mixed> $asked
     * @param list<string>            $marked
     * @return array<array-key, mixed>
     */
    public static function restore(array $edited, array $asked, array $marked = []): array
    {
        return self::restoreFrom($edited, $asked, self::cover($asked, $marked));
    }

    /**
     * The names a caller sent, for the activity log: never a value, nor a key
     * that is itself data, such as an address.
     *
     * @param array<array-key, mixed> $values
     * @return list<string>
     */
    public static function names(array $values): array
    {
        $names = [];
        foreach (array_keys($values) as $name) {
            $known   = is_string($name) && strlen($name) <= self::LONGEST_NAME && preg_match('/^[A-Za-z_][A-Za-z_\-]*\d{0,2}$/D', $name) === 1;
            $names[] = $known ? $name : 'other';
        }

        return array_slice(array_values(array_unique($names)), 0, 100);
    }

    /**
     * The names a JSON schema marks as secret (`writeOnly`, or the `password` format).
     *
     * @param array<array-key, mixed> $schema
     * @return list<string>
     */
    public static function markedIn(array $schema): array
    {
        $marked = [];
        foreach ($schema as $key => $part) {
            if (!is_array($part)) {
                continue;
            }
            if ($key === 'properties') {
                foreach ($part as $name => $property) {
                    if (is_array($property) && (($property['writeOnly'] ?? false) === true || ($property['format'] ?? null) === 'password')) {
                        $marked[] = (string) $name;
                    }
                }
            }
            $marked = [...$marked, ...self::markedIn($part)];
        }

        return array_values(array_unique($marked));
    }

    /**
     * @param array<array-key, mixed> $edited
     * @param array<array-key, mixed> $asked
     * @param array<array-key, mixed> $shown
     * @return array<array-key, mixed>
     */
    private static function restoreFrom(array $edited, array $asked, array $shown): array
    {
        foreach ($edited as $key => $value) {
            if (!array_key_exists($key, $asked)) {
                continue;
            }
            if ($value === $shown[$key]) {
                $edited[$key] = $asked[$key];
            } elseif (is_array($value) && is_array($asked[$key]) && is_array($shown[$key])) {
                $edited[$key] = self::restoreFrom($value, $asked[$key], $shown[$key]);
            }
        }

        return $edited;
    }

    /** Empty, yes and no say nothing secret, and the person has to see them. */
    private static function covered(mixed $value): mixed
    {
        return $value === null || $value === '' || $value === [] || is_bool($value) ? $value : self::COVERED;
    }

    /** @param list<string> $marked */
    private static function coverInside(mixed $value, array $marked): mixed
    {
        if (is_array($value)) {
            return self::cover($value, $marked);
        }
        if (!is_string($value) || !in_array(ltrim($value)[0] ?? '', ['{', '['], true)) {
            return $value;
        }
        $inside = json_decode($value, true);
        if (!is_array($inside)) {
            return $value;
        }
        $shown = self::cover($inside, $marked);

        return $shown === $inside ? $value : (string) json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
