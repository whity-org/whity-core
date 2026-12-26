<?php

declare(strict_types=1);

namespace Whity\Core\i18n;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\I18n\ArabicMonths;
use Whity\Sdk\I18n\WorkspaceDates;

/**
 * The host side of {@see WorkspaceDates} (SDK 1.262, 1.273): the workspace in
 * the request's context (D2), or the installation when there is none.
 *
 * The workspace is read at every call, never kept, so one worker that runs jobs
 * for many workspaces answers each with its own zone and day.
 */
final class HostWorkspaceDates implements WorkspaceDates
{
    /**
     * @param (\Closure(): \DateTimeInterface)|null $clock the current moment; tests fix it
     */
    public function __construct(
        private readonly WorkspaceCountry $country,
        private readonly WorkspaceTimeZone $timeZone,
        private readonly ?\Closure $clock = null,
    ) {
    }

    public function country(): ?string
    {
        return $this->country->country(self::workspace());
    }

    public function arabicMonths(): ArabicMonths
    {
        return $this->country->arabicMonths(self::workspace());
    }

    public function timeZone(): string
    {
        return $this->timeZone->name(self::workspace());
    }

    public function today(): \DateTimeImmutable
    {
        $zone = new \DateTimeZone($this->timeZone());
        $now = $this->clock !== null
            ? \DateTimeImmutable::createFromInterface(($this->clock)())
            : new \DateTimeImmutable('now');

        return $now->setTimezone($zone)->setTime(0, 0);
    }

    private static function workspace(): int
    {
        $workspace = TenantContext::getTenantId();

        return $workspace !== null && $workspace > 0 ? $workspace : 0;
    }
}
