<?php

declare(strict_types=1);

namespace Whity\Sdk\Billing;

/**
 * A billing portal that can stop a subscription from renewing, and let it
 * renew again (SDK 1.245, WHIT-1368).
 *
 * Optional, beside {@see BillingPortal}. The host uses it when an owner deletes
 * their workspace: renewal stops at once, what is paid runs on, and if they
 * keep the workspace within its 14 days renewal starts again. A portal without
 * it still works; the host then asks the owner to cancel the subscription
 * before it lets them delete the workspace.
 *
 * Neither method refunds or charges anything. To end a subscription for good
 * when the workspace is gone, listen to `tenant.deleting`, and refuse there
 * with a HookVetoException if it can't be ended.
 */
interface RenewalControl
{
    /**
     * Stop everything this subject pays for from renewing at the end of its
     * paid period, add-ons included. All or nothing. Called again, or for a
     * subject without a subscription, it does nothing.
     *
     * @throws BillingPortalException when something could still renew
     */
    public function stopRenewal(string $subjectRef): void;

    /**
     * Renew again what {@see self::stopRenewal()} stopped, and nothing the
     * customer had cancelled themselves.
     *
     * @return bool false when something it stopped has ended since; the customer subscribes again
     * @throws BillingPortalException when the billing service doesn't answer
     */
    public function resumeRenewal(string $subjectRef): bool;
}
