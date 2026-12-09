<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

use Whity\Sdk\SdkException;

/**
 * Why a promotion doesn't apply (SDK 1.197, WHIT-1520).
 *
 * Branch on `reason`, which is stable; the message is for the customer.
 */
final class PromotionRejected extends \RuntimeException implements SdkException
{
    /** The call runs in no workspace. */
    public const NO_WORKSPACE = 'no_workspace';
    /** No such code. A paused one answers the same, so nobody can find codes by guessing. */
    public const NOT_FOUND = 'not_found';
    public const NOT_STARTED = 'not_started';
    public const EXPIRED = 'expired';
    /** It was for a set number of uses, and they are gone. */
    public const USED_UP = 'used_up';
    /** This customer has used it as often as each may. */
    public const ALREADY_USED = 'already_used';
    /** It counts uses per customer, and nobody knows who this one is. */
    public const NEEDS_CUSTOMER = 'needs_customer';
    /** The basket comes to less than it asks for. */
    public const MINIMUM = 'minimum';
    /** Nothing in the basket is what it is for. */
    public const NOT_FOR_THESE = 'not_for_these';
    /** Only for a customer's first order. */
    public const FIRST_ORDER = 'first_order';
    /** It is an amount of another currency. */
    public const CURRENCY = 'currency';
    /** It is free delivery, and there is no delivery to pay for. */
    public const NO_DELIVERY = 'no_delivery';
    /** A plugin's condition doesn't hold, or the plugin is off. */
    public const CONDITION = 'condition';
    /** Another promotion takes more off, and only one counts. */
    public const BETTER_OFFER = 'better_offer';
    /** A coupon was to be given to somebody who isn't a customer or member of this workspace (SDK 1.204). */
    public const NOT_A_CUSTOMER = 'not_a_customer';

    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly ?int $promotionId = null,
    ) {
        parent::__construct($message);
    }
}
