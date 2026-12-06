<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * The workspace's coupons and offers, for a plugin that sells something (SDK
 * 1.197, WHIT-1520, design section 45 §6.2).
 *
 * A host service, resolved from the container:
 *
 *     $promotions = \Whity\app(\Whity\Sdk\Promotions\Promotions::class);
 *     $off = $promotions?->discounts(new Basket('USD', [new BasketLine($listingId, 1200)], code: $typed, customer: $customer));
 *
 * Then, in the transaction that places the booking or the order:
 *
 *     $promotions->redeem($off, 'rentals.booking', $bookingId, $customer);
 *
 * THE WORKSPACE is the one the call runs in, never an argument. Nothing here
 * is permission-checked: customers use promotions. People make them on Menu,
 * Coupons.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakePromotions}. Absent (null from the
 * container) on a host older than 1.197.
 */
interface Promotions
{
    /**
     * What comes off this basket now. Keeps nothing, so ask as often as the
     * basket changes.
     *
     * @throws PromotionRejected only `no_workspace`; a code that doesn't count is {@see Discounts::$code}
     */
    public function discounts(Basket $basket): Discounts;

    /**
     * Count these discounts as used by what was bought. Joins your
     * transaction, and looks again at the limits with the promotion locked, so
     * of two people after the last one, one gets it. Doing it twice for the
     * same thing counts once.
     *
     * @param string $subjectType what was bought, in your namespace: `rentals.booking`. `order` is core's
     * @throws PromotionRejected when one can no longer be used: roll back and price the basket again
     */
    public function redeem(Discounts $discounts, string $subjectType, int $subjectId, Customer $customer = new Customer()): void;

    /**
     * What was bought was cancelled: its uses don't count any more.
     *
     * @return int how many
     * @throws PromotionRejected only `no_workspace`
     */
    public function release(string $subjectType, int $subjectId): int;
}
