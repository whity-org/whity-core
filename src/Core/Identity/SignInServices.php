<?php

declare(strict_types=1);

namespace Whity\Core\Identity;

use Whity\Core\Navigation\HomeLinks;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * The sign-in services (identity providers) as people see them beside each
 * other (WHIT-2344): in the operator's order, with the operator's line under
 * them. Every page that offers them reads this, so the order is the same on
 * sign-in, sign-up, join, form and invitation pages and in My settings.
 *
 * The order names provider keys, so it also orders a workspace's own providers.
 */
final class SignInServices
{
    /**
     * @template T of array<string, mixed>
     *
     * @param list<T> $rows Each with a `provider_key`, in the order without a choice.
     *
     * @return list<T>
     */
    public static function inOrder(array $rows, SettingsService $settings): array
    {
        $order = array_flip(explode(',', $settings->getGlobal()[SettingsRegistry::SIGN_IN_ORDER] ?? ''));
        $place = static fn (array $row): int => $order[(string) ($row['provider_key'] ?? '')] ?? PHP_INT_MAX;
        // Stable: those the operator didn't name keep the order they came in.
        usort($rows, static fn (array $a, array $b): int => $place($a) <=> $place($b));

        return $rows;
    }

    /**
     * The operator's line per language, or null when there is none.
     *
     * @return array<string, string>|null
     */
    public static function note(SettingsService $settings): ?array
    {
        return self::words($settings->getGlobal(), SettingsRegistry::SIGN_IN_NOTE_EN, SettingsRegistry::SIGN_IN_NOTE_AR);
    }

    /**
     * The operator's link beside that line, or null without an address or words.
     *
     * @return array{url: string, text: array<string, string>}|null
     */
    public static function link(SettingsService $settings): ?array
    {
        $global = $settings->getGlobal();
        $url = $global[SettingsRegistry::SIGN_IN_LINK_URL] ?? '';
        $text = self::words($global, SettingsRegistry::SIGN_IN_LINK_EN, SettingsRegistry::SIGN_IN_LINK_AR);

        return $text !== null && self::isLinkAddress($url) ? ['url' => $url, 'text' => $text] : null;
    }

    /** A page on this site, or an https address: never another scheme or `//host`. */
    public static function isLinkAddress(string $url): bool
    {
        return preg_match('/[\s\p{Cc}]/u', $url) === 0 && (HomeLinks::isLocalPath($url) || HomeLinks::isHttpsUrl($url));
    }

    /**
     * @param array<string, string> $global
     *
     * @return array<string, string>|null
     */
    private static function words(array $global, string $english, string $arabic): ?array
    {
        $words = array_filter(
            ['en' => trim($global[$english] ?? ''), 'ar' => trim($global[$arabic] ?? '')],
            static fn (string $line): bool => $line !== '',
        );

        return $words === [] ? null : $words;
    }
}
