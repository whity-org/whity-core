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

    private const MOST_NAMES = 100;

    /** A secret shorter than this is taken out only where it stands as a word. */
    private const SHORT = 4;

    private const NAMES = '/password|passwd|passphrase|passcode|credential(?!s_revoked)|secret(?!ar)|token|(?:^|_)hash(?:es)?(?:_|$)|hash$'
        . '|(?:^|_)(?:authori[sz]ation|cookies?|connection_string|dsn|pwd|otp|totp|pin|cvv|cvc|bearer|api_?key|(?:private|access|signing|encryption)_key)$|_pass$/';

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
     * as it was shown is the one that was asked for. Null when the dots can't be
     * told for certain: in a list that was changed around them, moved to another
     * field, or typed. Then nothing may run: one secret would stand for another,
     * or dots would be saved as one.
     *
     * @param array<array-key, mixed> $edited
     * @param array<array-key, mixed> $asked
     * @param list<string>            $marked
     * @return array<array-key, mixed>|null
     */
    public static function restore(array $edited, array $asked, array $marked = []): ?array
    {
        $sure = true;
        $whole = self::restoreFrom($edited, $asked, self::cover($asked, $marked), $sure);

        return $sure ? $whole : null;
    }

    /**
     * An operation's answer without the secrets it was given, for what is kept
     * and shown: an error may repeat the password it refused.
     *
     * @param array<array-key, mixed> $given the arguments
     * @param list<string>            $marked
     */
    public static function without(mixed $answer, array $given, array $marked = []): mixed
    {
        $long = $short = [];
        foreach (self::secretsIn($given, $marked) as $secret) {
            if (mb_strlen($secret) < self::SHORT) {
                $short[] = '/(?<![\p{L}\p{N}])' . preg_quote($secret, '/') . '(?![\p{L}\p{N}])/u';
                continue;
            }
            $written = [$secret, rawurlencode($secret), htmlspecialchars($secret, ENT_QUOTES)];
            // Up to three deep: an answer in JSON quotes an error that quotes what was sent.
            foreach ([0, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
                $text = $secret;
                for ($deep = 0; $deep < 3; $deep++) {
                    $written[] = $text = substr((string) json_encode($text, $flags | JSON_INVALID_UTF8_SUBSTITUTE), 1, -1);
                }
            }
            $long += array_fill_keys(array_filter($written, static fn (string $one): bool => $one !== ''), self::COVERED);
        }

        return $long === [] && $short === [] ? $answer : self::replaceIn($answer, $long, $short);
    }

    /**
     * Which of an operation's own fields a caller sent, for the activity log, and
     * how many others: a name the operation doesn't declare is text from outside,
     * like a value. A field inside another reads `lines.quantity`.
     *
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $schema the operation's input schema
     * @return array{fields: list<string>, other_fields?: int}
     */
    public static function sent(array $values, array $schema): array
    {
        $names = [];
        $other = 0;
        self::collect($values, $schema, '', $names, $other);

        return ['fields' => array_slice(array_keys($names), 0, self::MOST_NAMES)] + ($other > 0 ? ['other_fields' => $other] : []);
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
    private static function restoreFrom(array $edited, array $asked, array $shown, bool &$sure): array
    {
        // A place in a list names nothing: an entry with dots is taken only when
        // the list is as long as it was and the entry is as it was shown there.
        $list = $edited !== [] && (array_is_list($edited) || array_is_list($shown));
        foreach ($edited as $key => $value) {
            if (array_key_exists($key, $shown) && self::same($value, $shown[$key])
                && (!$list || count($edited) === count($shown) || !self::hasDots($value))) {
                $edited[$key] = self::same($shown[$key], $asked[$key]) ? $value : $asked[$key];
            } elseif (!self::hasDots($value)) {
                continue;
            } elseif (!$list && array_key_exists($key, $shown) && is_array($value) && is_array($asked[$key]) && is_array($shown[$key])) {
                $edited[$key] = self::restoreFrom($value, $asked[$key], $shown[$key], $sure);
            } else {
                $sure = false;
            }
        }

        return $edited;
    }

    /** The same value, whatever order its fields came back in. */
    private static function same(mixed $one, mixed $other): bool
    {
        return $one === $other || (is_array($one) && is_array($other) && json_encode(self::sorted($one)) === json_encode(self::sorted($other)));
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function sorted(array $values): array
    {
        if (!array_is_list($values)) {
            ksort($values);
        }

        return array_map(static fn (mixed $one): mixed => is_array($one) ? self::sorted($one) : $one, $values);
    }

    /** Whether the cover stands anywhere in it, also in JSON kept as text. */
    private static function hasDots(mixed $value): bool
    {
        if (is_array($value)) {
            foreach ($value as $one) {
                if (self::hasDots($one)) {
                    return true;
                }
            }

            return false;
        }
        if (!is_string($value)) {
            return false;
        }

        return str_contains($value, self::COVERED) || (($inside = self::jsonIn($value)) !== null && self::hasDots($inside));
    }

    /**
     * @param array<array-key, mixed> $values
     * @param list<string>            $marked
     * @return list<string>
     */
    private static function secretsIn(array $values, array $marked, bool $all = false): array
    {
        $found = [];
        foreach ($values as $key => $value) {
            $secret = $all || (is_string($key) && (self::isSecret($key) || in_array($key, $marked, true)));
            $inside = is_array($value) ? $value : (is_string($value) ? self::jsonIn($value) : null);
            if ($inside !== null) {
                $found = [...$found, ...self::secretsIn($inside, $marked, $secret)];
            }
            if ($secret && (is_string($value) || is_int($value) || is_float($value)) && trim((string) $value) !== '') {
                $found[] = (string) $value;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * @param array<string, string> $long
     * @param list<string>          $short
     */
    private static function replaceIn(mixed $answer, array $long, array $short): mixed
    {
        if (is_array($answer)) {
            return array_map(static fn (mixed $one): mixed => self::replaceIn($one, $long, $short), $answer);
        }
        if (!is_string($answer)) {
            return $answer;
        }
        $clean = $long === [] ? $answer : strtr($answer, $long);

        return $short === [] ? $clean : (preg_replace($short, self::COVERED, $clean) ?? self::COVERED);
    }

    /** @return array<array-key, mixed>|null the JSON kept in a text */
    private static function jsonIn(string $text): ?array
    {
        if (!in_array(ltrim($text)[0] ?? '', ['{', '['], true)) {
            return null;
        }
        $inside = json_decode($text, true);

        return is_array($inside) ? $inside : null;
    }

    /**
     * @param array<array-key, mixed> $values
     * @param array<array-key, mixed> $schema
     * @param array<string, true>     $names
     */
    private static function collect(array $values, array $schema, string $under, array &$names, int &$other): void
    {
        if (array_is_list($values)) {
            foreach ($values as $item) {
                if (is_array($item)) {
                    self::collect($item, is_array($schema['items'] ?? null) ? $schema['items'] : [], $under, $names, $other);
                }
            }

            return;
        }
        $declared = self::declaredIn($schema);
        foreach ($values as $name => $value) {
            if (!isset($declared[$name])) {
                $other++;
                continue;
            }
            $names[$under . $name] = true;
            if (is_array($value)) {
                self::collect($value, $declared[$name], $under . $name . '.', $names, $other);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $schema
     * @return array<array-key, array<array-key, mixed>>
     */
    private static function declaredIn(array $schema): array
    {
        $declared = is_array($schema['properties'] ?? null) ? array_map(static fn (mixed $one): array => is_array($one) ? $one : [], $schema['properties']) : [];
        foreach (['allOf', 'anyOf', 'oneOf'] as $kind) {
            foreach (is_array($schema[$kind] ?? null) ? $schema[$kind] : [] as $part) {
                $declared += is_array($part) ? self::declaredIn($part) : [];
            }
        }

        return $declared;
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
        $inside = is_string($value) ? self::jsonIn($value) : null;
        if ($inside === null) {
            return $value;
        }
        $shown = self::cover($inside, $marked);

        return $shown === $inside ? $value : (string) json_encode($shown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
