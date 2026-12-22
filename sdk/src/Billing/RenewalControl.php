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
     * Stop renewing at the end of the paid period. Called again for one that
     * has stopped already, it does nothing. No subscription: nothing to do.
     *
     * @throws BillingPortalException when it could not be stopped
     */
    public function stopRenewal(string $subjectRef): void;

    /**
     * Renew again as before.
     *
     * @return bool false when it can't, because the paid period has ended; the customer subscribes again
     * @throws BillingPortalException when the billing service doesn't answer
     */
    public function resumeRenewal(string $subjectRef): bool;
}
