<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * Give one customer a coupon of their own, from a plugin or a core feature
 * (SDK 1.204, WHIT-1552): a referral's thank-you, an apology, a birthday.
 *
 * A host service, resolved from the container:
 *
 *     $coupons = \Whity\app(\Whity\Sdk\Promotions\CouponIssuer::class);
 *     $coupon = $coupons?->issue(new NewCoupon($profileId, 'referrals.attribution', $attributionId, ['en' => 'Thanks for the friend'], percentBp: 1000));
 *
 * The customer sees it in their area with its code, and it takes money off
 * through {@see Promotions} like any coupon: only for them, never with another
 * coupon on the same goods. People see who was given which on Menu, Coupons.
 *
 * ONCE PER SOURCE: issuing again for the same `(sourceType, sourceId)` gives
 * back the coupon already made, even one revoked since, so a retried job or a
 * double click never gives two.
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Nothing here
 * is permission-checked: you decide when somebody has earned one.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeCouponIssuer}. Absent (null from
 * the container) on a host older than 1.204.
 */
interface CouponIssuer
{
    /**
     * Make the coupon, or give back the one this source already made.
     *
     * @throws PromotionRejected `no_workspace`, or `not_a_customer` when the person isn't the workspace's
     */
    public function issue(NewCoupon $coupon): IssuedCoupon;

    /**
     * Take it back, for a refund or a mistake: from now on it takes nothing
     * off. A use already made stays; free it with {@see Promotions::release()}.
     * Revoking again changes nothing.
     *
     * @return IssuedCoupon|null null when this source made none
     * @throws PromotionRejected only `no_workspace`
     */
    public function revoke(string $sourceType, int $sourceId): ?IssuedCoupon;

    /**
     * The coupon this source made, as it stands now.
     *
     * @throws PromotionRejected only `no_workspace`
     */
    public function find(string $sourceType, int $sourceId): ?IssuedCoupon;
}
