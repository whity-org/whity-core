<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\i18n\LocalizedTextRejected;

/** What a platform's services read from a request, checked (WHIT-1519). */
final class PlatformInput
{
    /**
     * Required text in English, Arabic or both. A bare string changes the
     * English alone and keeps the Arabic there was.
     *
     * @param array<string, string> $existing
     * @return array<string, string>
     */
    public static function name(mixed $raw, string $field, array $existing = [], int $max = 120): array
    {
        try {
            $text = LocalizedText::label($raw, $field);
        } catch (LocalizedTextRejected $e) {
            throw PlatformRejectedException::field($field, $e->getMessage(), code: $e->details['code'] ?? null, values: isset($e->details['max']) ? ['max' => $e->details['max']] : []);
        }
        if (is_string($raw)) {
            $text += $existing;
        }
        foreach ($text as $value) {
            if (mb_strlen($value) > $max) {
                throw PlatformRejectedException::field($field, "{$field} is at most {$max} characters", code: 'text_long', values: ['max' => $max]);
            }
        }

        return $text;
    }

    public static function key(mixed $raw, string $field = 'key'): string
    {
        if (!is_string($raw) || preg_match('/^[a-z][a-z0-9-]{1,59}$/', $raw) !== 1) {
            throw PlatformRejectedException::field($field, "{$field} is 2 to 60 small letters, digits and dashes, starting with a letter");
        }

        return $raw;
    }

    public static function sort(mixed $raw): int
    {
        if (!is_int($raw) || $raw < 0 || $raw > 100000) {
            throw PlatformRejectedException::field('sort', 'sort is a whole number from 0');
        }

        return $raw;
    }

    public static function reason(mixed $raw, bool $required): ?string
    {
        $reason = is_string($raw) ? trim($raw) : '';
        if ($reason === '') {
            if ($required) {
                throw PlatformRejectedException::field('reason', 'Say why in a few words. The vendor reads it.', code: 'reason_needed');
            }

            return null;
        }
        if (mb_strlen($reason) > 1000) {
            throw PlatformRejectedException::field('reason', 'The reason is at most 1,000 characters', code: 'text_long', values: ['max' => 1000]);
        }

        return $reason;
    }

    /** A percentage in basis points, 0 to 100%. */
    public static function commission(mixed $raw, string $field = 'commission_bp'): ?int
    {
        if ($raw === null) {
            return null;
        }
        if (!is_int($raw) || $raw < 0 || $raw > 10000) {
            throw PlatformRejectedException::field($field, 'The commission is between 0 and 100%', code: 'percent_wrong');
        }

        return $raw;
    }

    /** @return array<string, mixed> */
    public static function json(mixed $stored): array
    {
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * The moment it is, in UTC, as the database keeps it.
     *
     * @param (\Closure(): \DateTimeImmutable)|null $clock
     */
    public static function stamp(?\Closure $clock): string
    {
        return ($clock !== null ? $clock() : new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * What the API answers, where an object that has nothing in it is `{}`, not `[]`.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function answer(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($value === [] && (in_array($key, ['about', 'limits', 'answers', 'counts'], true) || ($key === 'fields' && array_key_exists('parent_id', $data)) || ($key === 'vendors' && isset($data['screens'])))) {
                $data[$key] = new \stdClass();
            } elseif (is_array($value) && $key !== 'form') {
                $data[$key] = self::answer($value);
            }
        }

        return $data;
    }

    /** A moment the database kept, for the API. */
    public static function iso(mixed $stored): ?string
    {
        return $stored === null ? null : (new \DateTimeImmutable((string) $stored, new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s\Z');
    }

    /** @param array<array-key, mixed> $value */
    public static function encode(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
