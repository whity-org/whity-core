<?php

declare(strict_types=1);

namespace Whity\Core\Hours;

use Whity\Core\Catalogue\CatalogueRejectedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Hours\OpeningHours as SdkOpeningHours;
use Whity\Sdk\Hours\Schedule;

/** Opening hours for plugins (SDK 1.196, WHIT-1520), in the workspace the call runs in. */
final class HostOpeningHours implements SdkOpeningHours
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(private readonly OpeningHours $hours, ?\Closure $workspace = null)
    {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function of(string $subjectType, int $subjectId = 0): Schedule
    {
        $tenantId = ($this->workspace)();
        if ($tenantId === null || $tenantId <= 0) {
            throw new \Whity\Core\Plugin\NoWorkspaceInScope('Opening hours need a workspace, and this call has none.');
        }
        try {
            return $this->hours->of($tenantId, $subjectType, $subjectId);
        } catch (CatalogueRejectedException $e) {
            throw new \RuntimeException($e->clientMessage, 0, $e);
        }
    }
}
