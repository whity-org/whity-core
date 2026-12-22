<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use Whity\Core\Billing\External\BillingSubject;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Sdk\Billing\RenewalControl;

/**
 * The renewal of a workspace's own subscription, for as long as it is closing
 * (WHIT-1368). Through the payment plugin, when that can stop it (SDK 1.245).
 */
final class WorkspaceRenewal
{
    public function __construct(private readonly ResolvingBillingPortal $portal)
    {
    }

    /** Whether it would be charged again. Asks the payment service. */
    public function renews(int $tenantId): bool
    {
        if (!$this->portal->isConfigured()) {
            return false;
        }
        $access = $this->portal->accessFor(BillingSubject::forTenant($tenantId));

        return $access->hasAccess && $access->subscriptionRef !== null && !$access->cancelAtPeriodEnd;
    }

    public function canStop(): bool
    {
        return $this->control() !== null;
    }

    public function stop(int $tenantId): void
    {
        $this->control()?->stopRenewal(BillingSubject::forTenant($tenantId));
    }

    /** False when it stays off, and the owner has to subscribe again. */
    public function resume(int $tenantId): bool
    {
        return $this->control()?->resumeRenewal(BillingSubject::forTenant($tenantId)) ?? false;
    }

    private function control(): ?RenewalControl
    {
        // Installed and not set up: nothing is charged through it, so there is nothing to stop.
        $portal = $this->portal->isConfigured() ? $this->portal->pluginPortal() : null;

        return $portal instanceof RenewalControl ? $portal : null;
    }
}
