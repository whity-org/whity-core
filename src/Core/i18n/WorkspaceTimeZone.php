<?php

declare(strict_types=1);

namespace Whity\Core\i18n;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Which time zone a workspace lives in (SDK 1.273, WHIT-1951).
 *
 * There is no new setting. It is the effective `timezone` setting: the
 * workspace's own, else the installation's, else UTC. A value that is empty or
 * not a zone PHP knows also means UTC. That is the same source and the same
 * fallback the SDK's template engine uses when it dates a template's examples,
 * so a plugin and a template never disagree about the day.
 */
final class WorkspaceTimeZone
{
    public const FALLBACK = 'UTC';

    public function __construct(private readonly ?SettingsService $settings)
    {
    }

    /** The workspace's IANA zone name, such as `Asia/Amman`. The installation's own for 0. */
    public function name(int $tenantId): string
    {
        if ($this->settings === null) {
            return self::FALLBACK;
        }
        try {
            return self::of($this->settings->effective($tenantId));
        } catch (\Throwable $e) {
            // Not knowing the zone is never a reason to fail a request or a job.
            ScrubbedErrorLog::failure('[WorkspaceTimeZone] the settings could not be read', $e);

            return self::FALLBACK;
        }
    }

    /** The time now on the workspace's own clock, so its date is the day people there are in (#3466). */
    public function now(int $tenantId): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone($this->name($tenantId)));
    }

    /**
     * The zone in a workspace's effective settings.
     *
     * @param array<string, mixed> $effective
     */
    public static function of(array $effective): string
    {
        $zone = $effective[SettingsRegistry::TIMEZONE] ?? null;
        if (!is_string($zone) || $zone === '') {
            return self::FALLBACK;
        }
        try {
            return (new \DateTimeZone($zone))->getName();
        } catch (\Throwable) {
            return self::FALLBACK;
        }
    }
}
