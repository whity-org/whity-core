<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/** A promotion a workspace runs (SDK 1.197, WHIT-1520, design section 45 §6.2). */
final class Promotion
{
    /** Money off for whoever types its code. */
    public const CODE = 'code';
    /** Money off for everybody it fits, with nothing to type. */
    public const AUTOMATIC = 'automatic';
    /** The delivery costs nothing; with a code or without. */
    public const FREE_DELIVERY = 'free_delivery';
    /** A paid place in a marketplace's list: no money off (design section 45 §10.2). */
    public const SPONSORED = 'sponsored';

    /**
     * Exactly one of `percentBp` and `amountMinor` for money off; neither for
     * the other kinds.
     *
     * @param array<string, string> $name by language
     * @param int|null $percentBp hundredths of a percent: 1250 is 12.5%
     * @param int|null $amountMinor in `currency`
     * @param list<int> $listingIds with `categoryIds`, what it is for; both empty is everything
     * @param list<int> $categoryIds
     * @param list<string> $conditions keys of {@see PromotionCondition}s that must all hold
     * @param \DateTimeImmutable|null $endsAt the first moment it no longer counts
     * @param int|null $forProfileId only this person may use it: a coupon given
     *        to one customer (SDK 1.204, {@see CouponIssuer})
     */
    public function __construct(
        public readonly int $id,
        public readonly string $kind,
        public readonly array $name,
        public readonly ?string $code = null,
        public readonly ?int $percentBp = null,
        public readonly ?int $amountMinor = null,
        public readonly ?string $currency = null,
        public readonly array $listingIds = [],
        public readonly array $categoryIds = [],
        public readonly bool $firstOrderOnly = false,
        public readonly array $conditions = [],
        public readonly ?int $minSubtotalMinor = null,
        public readonly ?\DateTimeImmutable $startsAt = null,
        public readonly ?\DateTimeImmutable $endsAt = null,
        public readonly ?int $maxUses = null,
        public readonly ?int $maxPerCustomer = null,
        public readonly bool $paused = false,
        public readonly ?int $forProfileId = null,
    ) {
    }

    /** Whether this customer may use it: a coupon given to one person is theirs alone. */
    public function isFor(Customer $customer): bool
    {
        return $this->forProfileId === null || $customer->profileId === $this->forProfileId;
    }

    public function covers(BasketLine $line): bool
    {
        return ($this->listingIds === [] && $this->categoryIds === [])
            || in_array($line->listingId, $this->listingIds, true)
            || ($line->categoryId !== null && in_array($line->categoryId, $this->categoryIds, true));
    }
}
