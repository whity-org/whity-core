<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Billing\External\BillingSubject;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Core\Subscription\SubscriptionService;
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

    /**
     * Whether the owner has to end a subscription first, because the payment
     * plugin can't stop renewals. It doesn't say whether an add-on renews, only
     * that it is paid, so an add-on has to be over: better late than charged
     * for a workspace that is gone.
     */
    public function isTheOwnersToEnd(int $tenantId): bool
    {
        if ($this->canStop() || !$this->portal->isConfigured()) {
            return false;
        }
        $plan = $this->portal->accessFor(BillingSubject::forTenant($tenantId));
        if ($plan->hasAccess && $plan->subscriptionRef !== null && !$plan->cancelAtPeriodEnd) {
            return true;
        }
        foreach ($this->portal->subscriptionsFor(BillingSubject::forTenant($tenantId)) as $line) {
            if ($line->grantsAccess && $line->id !== $plan->subscriptionRef) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether it has a subscription that nobody here can ask about or stop: the
     * payment plugin is off, as after an update, or it is blocked or gone. What
     * Whity wrote down last is then all there is to go by, until the plugin is
     * on again or the operator says that they ended it at the payment provider.
     */
    public function isOutOfReach(PDO $db, int $tenantId): bool
    {
        if ($this->portal->isConfigured()) {
            return false;
        }
        $stmt = $db->prepare('SELECT COUNT(*) FROM tenant_plan WHERE tenant_id = :tenant_id AND external_ref IS NOT NULL
            AND (status IS NULL OR status NOT IN (:canceled, :expired))');
        $stmt->execute([':tenant_id' => $tenantId, ':canceled' => SubscriptionService::STATUS_CANCELED, ':expired' => SubscriptionService::STATUS_EXPIRED]);

        return (int) $stmt->fetchColumn() > 0;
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
