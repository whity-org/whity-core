<?php

declare(strict_types=1);

namespace Whity\Core\Settings;

/**
 * The fixed code for why a setting's value was refused, and the numbers its
 * words need, so a screen can say it in the reader's language (#3480).
 *
 * The validators of {@see SettingsRegistry} and {@see SettingDefinition} answer
 * with a sentence, and their sentences follow a few shapes. The code is read off
 * the shape, so neither those validators nor what they answer changes. A sentence
 * with no code here is shown as it is.
 */
final class SettingWhy
{
    /** The first that fits wins: a range also says "whole number". */
    private const SHAPES = [
        '/ hours between \d+ and \d+, comma separated/' => 'hours_list',
        '/ must not repeat an hour/' => 'hour_twice',
        '/ (?:between|from) (?<min>\d+) (?:and|to) (?<max>\d+)\.$/' => 'out_of_range',
        '/at most (?<max>\d+) characters/' => 'too_long',
        '/ (?<max>\d+) characters or fewer/' => 'too_long',
        '/ fit the (?<max>\d+)-character /' => 'too_long',
        '/at most \d+ basis points \((?<max>\d+)%\)/' => 'percent_high',
        '/ basis points /' => 'percent_wrong',
        '/^".*" is not a whole number of days$|^day \d+ |^a retry on day 0 /s' => 'retry_days',
        '/at least (?<min>\d+)/' => 'too_low',
        '/at most (?<max>\d+)/' => 'too_high',
        '/ (?<max>\d+)(?: \([^)]*\))? or fewer/' => 'too_high',
        '/a whole number/' => 'whole_number',
        '/must be one of: |must be \'\w+\'(?:,| or) \'|a day of the week/' => 'choose_one',
        '/ email address/' => 'email_wrong',
        '/ hex colour/' => 'colour_wrong',
        '/must not be empty/' => 'value_missing',
        '/ time zone identifier/' => 'timezone_wrong',
        '/^locale must match/' => 'language_wrong',
        '/ ISO 8601 date/' => 'date_time_wrong',
        '/ ISO 4217 currency/' => 'currency_wrong',
        '/must contain \{SEQ\}/' => 'sequence_missing',
        '/ a path on this site .* or an https:/' => 'path_or_address',
        '/ a path on this site /' => 'path_wrong',
        '/ absolute URL |https:\/\/ address| starting with https:/' => 'address_wrong',
        '/must list handles/' => 'handles_list',
        '/ Sentry DSN /' => 'dsn_wrong',
        '/must match the pattern/' => 'format_wrong',
        '/^Turn on an identity provider /' => 'provider_first',
        '/^Sign in once with the identity provider /' => 'sign_in_once',
    ];

    /** @return array{code: string, min?: int, max?: int}|null */
    public static function of(string $sentence): ?array
    {
        foreach (self::SHAPES as $shape => $code) {
            if (preg_match($shape, $sentence, $found) === 1) {
                return ['code' => $code]
                    + (isset($found['min']) ? ['min' => (int) $found['min']] : [])
                    + (isset($found['max']) ? ['max' => (int) $found['max']] : []);
            }
        }

        return null;
    }

    /**
     * The `details` of a refused write: each key's sentence as before, and under
     * `reasons` the code of those that have one.
     *
     * @param array<string, string> $sentences
     *
     * @return array<string, mixed>
     */
    public static function details(array $sentences): array
    {
        $reasons = array_filter(array_map(self::of(...), $sentences));

        return $reasons === [] ? $sentences : $sentences + ['reasons' => $reasons];
    }
}
