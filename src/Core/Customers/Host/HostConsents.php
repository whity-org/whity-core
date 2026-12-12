<?php

declare(strict_types=1);

namespace Whity\Core\Customers\Host;

use Whity\Core\Customers\CustomerConsents;
use Whity\Core\Customers\PlatformCustomers;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Customers\Consents;

/**
 * Customers' consents for plugins (SDK 1.220, WHIT-1593), in the workspace the
 * call runs in. A workspace learns only what a person said to IT, or, for the
 * platform it owns, to that platform.
 */
final class HostConsents implements Consents
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(
        private readonly CustomerConsents $consents,
        private readonly PlatformCustomers $platforms,
        ?\Closure $workspace = null,
    ) {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function allows(int $profileId, string $purpose): bool
    {
        $tenantId = ($this->workspace)() ?? 0;

        return $tenantId > 0 && $this->consents->allowsInWorkspace($tenantId, $profileId, $purpose);
    }

    public function allowsOnPlatform(int $profileId, string $purpose): bool
    {
        $tenantId = ($this->workspace)() ?? 0;
        $at = $this->platforms->platformOf($tenantId);
        if ($at === null || $at['owner_tenant_id'] !== $tenantId) {
            return false;
        }

        return $this->consents->allowsOnPlatform($at['platform_id'], $profileId, $purpose);
    }
}
