<?php

declare(strict_types=1);

namespace Whity\Sdk\Billing;

/**
 * A subscription sold by a workspace instead of the installation (SDK 1.200,
 * WHIT-1519, design section 45 §4.3): a platform's owner selling its plans to
 * its vendors.
 *
 * Optional, beside {@see BillingPortal}. `BillingPortal::startCheckout()` always
 * sells for the installation, so a portal without this interface is never asked
 * to sell for anyone else, and the host then shows no payment step: the money
 * must not reach the wrong seller.
 *
 * The subject is an opaque reference, as everywhere, and never `tenant-…`, so
 * what a vendor pays a platform can't change its own workspace's plan.
 * {@see BillingPortal::accessFor()} and {@see BillingPortal::verifyNotification()}
 * answer for it as for any other. A notification can be missed, so ask the host
 * to read a subject again now and then ({@see AccessRefresh}).
 */
interface SellerCheckout
{
    /**
     * Whether this workspace can be paid now: it has done what the provider asks
     * of a seller. The host asks while it shows a page, so answer from what you
     * keep, without a request to the provider.
     */
    public function sellerIsReady(int $sellerTenantId): bool;

    /**
     * The provider's price for these terms, under this seller. Idempotent, as
     * {@see BillingPortal::priceRefFor()} is. `priceId` is the platform's plan,
     * apart from the host's own prices: the same number may be in both.
     *
     * @throws BillingPortalException REASON_REFUSED when the seller can't sell on these terms
     */
    public function priceRefForSeller(int $sellerTenantId, PlanPriceTerms $terms): string;

    /**
     * Somewhere to send the payer, as {@see BillingPortal::startCheckout()}; the
     * money is the seller's. One subject is paid once: when a page is open for it
     * already, give that one back or close it before you open another.
     *
     * @param string                $actor Opaque id of who asked (`profile:12`), never an email.
     * @param array<string, string> $payer Optional `email`, `name`, `locale` to prefill.
     * @throws BillingPortalException REASON_REFUSED when the seller can't be paid yet
     */
    public function startCheckoutForSeller(
        int $sellerTenantId,
        string $actor,
        string $subjectRef,
        string $priceRef,
        string $returnUrl,
        ?string $cancelUrl = null,
        array $payer = [],
    ): CheckoutHandoff;

    /**
     * Stop every subscription of this subject from renewing, and close any page
     * that is open to pay for one. What was paid for stays paid until its end, and
     * nothing is charged after it. Does nothing when there is nothing to end, so
     * the host may ask again.
     *
     * @param string $actor as above, or `job:…`
     */
    public function endForSeller(int $sellerTenantId, string $actor, string $subjectRef): void;
}
