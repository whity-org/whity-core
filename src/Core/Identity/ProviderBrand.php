<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

/**
 * A sign-in provider's own brand (WHIT-1595): its name per language and its
 * icon. Checking what an administrator sends, and reading what is stored.
 *
 * The public providers list (`GET /api/v1/auth/sso/providers`) returns these
 * as `display_names` and `icon_url`, the field names the phone apps already
 * read. `display_name` stays beside them for older clients.
 *
 * Holds no state.
 */
final class ProviderBrand
{
    /** At most this many languages per provider. */
    public const MAX_LANGUAGES = 20;

    /** The longest name, as `identity_providers.display_name`. */
    public const MAX_NAME = 255;

    /** The longest icon address, as `identity_providers.icon_url`. */
    public const MAX_ICON_URL = 2048;

    private function __construct()
    {
    }

    /**
     * The names an administrator sent, cleaned: language codes lower-cased
     * (`en`, `ar`, `pt-br`), names trimmed, empty names dropped. Null or an
     * empty map clears them.
     *
     * @return array<string, string>|string the names, or why they were refused
     */
    public static function names(mixed $value): array|string
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }
        if (!is_array($value) || array_is_list($value)) {
            return 'display_names must be an object of language code to name, such as {"en": "Nuqta", "ar": "نقطة"}';
        }
        $out = [];
        foreach ($value as $code => $name) {
            $code = strtolower(trim((string) $code));
            if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $code) !== 1) {
                return 'display_names has a language code that is not like "en", "ar" or "pt-br"';
            }
            if (!is_string($name)) {
                return "display_names.{$code} must be text";
            }
            $name = trim($name);
            if ($name === '') {
                continue;
            }
            if (mb_strlen($name) > self::MAX_NAME) {
                return "display_names.{$code} must be " . self::MAX_NAME . ' characters or fewer';
            }
            $out[$code] = $name;
        }
        if (count($out) > self::MAX_LANGUAGES) {
            return 'display_names may have at most ' . self::MAX_LANGUAGES . ' languages';
        }
        ksort($out);

        return $out;
    }

    /**
     * The icon address an administrator sent: an https address, or a path on
     * this site (`/brand/nuqta.svg`). Null or blank clears it.
     *
     * @return array{0: ?string}|string the address in a one-item list, or why it was refused
     */
    public static function iconUrl(mixed $value): array|string
    {
        if ($value === null) {
            return [null];
        }
        if (!is_string($value)) {
            return 'icon_url must be text';
        }
        $url = trim($value);
        if ($url === '') {
            return [null];
        }
        if (strlen($url) > self::MAX_ICON_URL) {
            return 'icon_url must be ' . self::MAX_ICON_URL . ' characters or fewer';
        }
        $sitePath = str_starts_with($url, '/') && !str_starts_with($url, '//') && !str_contains($url, '\\');
        $https = filter_var($url, FILTER_VALIDATE_URL) !== false && str_starts_with(strtolower($url), 'https://');
        if ((!$sitePath && !$https) || preg_match('/[\s"\'<>]/', $url) === 1) {
            return 'icon_url must be an https address or a path on this site';
        }

        return [$url];
    }

    /**
     * The names as stored: JSON, or null for none.
     *
     * @param array<string, string> $names
     */
    public static function encodeNames(array $names): ?string
    {
        return $names === [] ? null : json_encode($names, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /**
     * The stored names, read back. Anything that is not a map of text is
     * read as none, so a bad row never breaks the sign-in page.
     *
     * @return array<string, string>
     */
    public static function decodeNames(mixed $stored): array
    {
        if (!is_string($stored) || $stored === '') {
            return [];
        }
        $decoded = json_decode($stored, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            return [];
        }
        $out = [];
        foreach ($decoded as $code => $name) {
            if (is_string($name) && trim($name) !== '') {
                $out[(string) $code] = $name;
            }
        }

        return $out;
    }
}
