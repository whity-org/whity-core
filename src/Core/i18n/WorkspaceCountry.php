<?php

declare(strict_types=1);

namespace Whity\Core\i18n;

use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\I18n\ArabicMonths;

/**
 * Which country a workspace is in, and so which Arabic month names it reads
 * (WHIT-1837).
 *
 * There is no country setting. The country is the one in the main language when
 * that is Arabic with a country (`ar-JO`), else the time zone's. The region of
 * another language doesn't count: `en-GB` says which English, not where the
 * workspace is. On UTC, or a zone no country owns, the country isn't known, and
 * the months are يناير … ديسمبر.
 *
 * Everything that prints an Arabic month asks here; the names themselves are in
 * {@see ArabicMonths}.
 */
final class WorkspaceCountry
{
    public function __construct(private readonly ?SettingsService $settings)
    {
    }

    /** The workspace's country as an ISO 3166 code, or null. The installation's own for 0. */
    public function country(int $tenantId): ?string
    {
        if ($this->settings === null) {
            return null;
        }
        try {
            return self::of($this->settings->effective($tenantId));
        } catch (\Throwable $e) {
            // A month's name is never a reason not to send an email or print a paper.
            error_log('[WorkspaceCountry] the settings could not be read: ' . $e->getMessage());

            return null;
        }
    }

    public function arabicMonths(int $tenantId): ArabicMonths
    {
        return ArabicMonths::forCountry($this->country($tenantId));
    }

    /**
     * The month names from effective settings that were already read.
     *
     * @param array<string, mixed> $effective
     */
    public static function monthsOf(array $effective): ArabicMonths
    {
        return ArabicMonths::forCountry(self::of($effective));
    }

    /**
     * The country in a workspace's effective settings.
     *
     * @param array<string, mixed> $effective
     */
    public static function of(array $effective): ?string
    {
        $locale = $effective[SettingsRegistry::LOCALE] ?? null;
        if (is_string($locale) && preg_match('/^ar[-_]([A-Za-z]{2})$/', trim($locale), $m) === 1) {
            return strtoupper($m[1]);
        }
        $zone = $effective[SettingsRegistry::TIMEZONE] ?? null;
        if (!is_string($zone) || trim($zone) === '') {
            return null;
        }
        try {
            $place = (new \DateTimeZone(trim($zone)))->getLocation();
        } catch (\Throwable) {
            return null;
        }
        $country = is_array($place) ? $place['country_code'] : '';

        // UTC and the like answer "??".
        return preg_match('/^[A-Z]{2}$/', $country) === 1 ? $country : null;
    }

    /**
     * The time zones that bring the كانون names, for the line beside the Time
     * zone setting. The screen asks rather than keeping a rule of its own.
     *
     * @return list<string>
     */
    public static function levantZones(): array
    {
        $zones = [];
        foreach (ArabicMonths::LEVANT_COUNTRIES as $country) {
            array_push($zones, ...\DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $country));
        }
        sort($zones);

        return array_values(array_unique($zones));
    }
}
