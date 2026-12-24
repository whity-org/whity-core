<?php

declare(strict_types=1);

namespace Whity\Core\i18n;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\I18n\ArabicMonths;
use Whity\Sdk\I18n\WorkspaceDates;

/**
 * The host side of {@see WorkspaceDates} (SDK 1.262): the workspace in the
 * request's context (D2), or the installation when there is none.
 */
final class HostWorkspaceDates implements WorkspaceDates
{
    public function __construct(private readonly WorkspaceCountry $country)
    {
    }

    public function country(): ?string
    {
        return $this->country->country(self::workspace());
    }

    public function arabicMonths(): ArabicMonths
    {
        return $this->country->arabicMonths(self::workspace());
    }

    private static function workspace(): int
    {
        $workspace = TenantContext::getTenantId();

        return $workspace !== null && $workspace > 0 ? $workspace : 0;
    }
}
