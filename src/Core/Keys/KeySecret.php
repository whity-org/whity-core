<?php

declare(strict_types=1);

namespace Whity\Core\Keys;

/**
 * A key a person gives to another program: feed keys (`wfk_`, WHIT-1470) and
 * API keys (`wak_`, WHIT-1497).
 *
 * A key is a short prefix that names its kind and 40 random base32 characters.
 * Only its SHA-256 is ever stored, with its first 8 characters to recognise it
 * by; the key itself is shown once, when it is made.
 */
final class KeySecret
{
    public const EXPIRY_90_DAYS = '90d';
    public const EXPIRY_1_YEAR = '1y';
    public const EXPIRY_NEVER = 'never';
    public const EXPIRIES = [self::EXPIRY_90_DAYS, self::EXPIRY_1_YEAR, self::EXPIRY_NEVER];

    private const ALPHABET = 'abcdefghijklmnopqrstuvwxyz234567';
    private const LENGTH = 40;

    private function __construct()
    {
    }

    public static function make(string $prefix): string
    {
        $out = $prefix;
        for ($i = 0; $i < self::LENGTH; $i++) {
            $out .= self::ALPHABET[random_int(0, 31)];
        }

        return $out;
    }

    /** Whether a string has the shape of a key of this kind (not whether it is one). */
    public static function matches(string $prefix, string $value): bool
    {
        return preg_match('/^' . preg_quote($prefix, '/') . '[a-z2-7]{' . self::LENGTH . '}$/D', $value) === 1;
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /** The part of a key that is kept and shown, such as `wak_7k2m`. */
    public static function shown(string $secret): string
    {
        return substr($secret, 0, 8);
    }

    /** When a key made now stops working; null when it never does. */
    public static function expiresAt(string $expiry, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        return match ($expiry) {
            self::EXPIRY_90_DAYS => $now->modify('+90 days'),
            self::EXPIRY_1_YEAR => $now->modify('+1 year'),
            self::EXPIRY_NEVER => null,
            default => throw new \InvalidArgumentException('expiry is 90d, 1y or never'),
        };
    }
}
