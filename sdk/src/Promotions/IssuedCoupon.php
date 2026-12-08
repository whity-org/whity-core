<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/** A coupon given to one customer, as it stands (SDK 1.204, WHIT-1552). */
final class IssuedCoupon
{
    /** It can be used. */
    public const LIVE = 'live';
    /** A single-use coupon that was used. */
    public const USED = 'used';
    /** Its time is over. */
    public const EXPIRED = 'expired';
    /** Taken back, for a refund or a mistake. */
    public const REVOKED = 'revoked';

    /**
     * @param int $id the promotion's id: {@see Discount::$promotion} says it was this one
     * @param string $code what the customer types, also shown in their area
     * @param array<string, string> $name by language
     * @param int $uses how often it was used and still counts
     */
    public function __construct(
        public readonly int $id,
        public readonly string $code,
        public readonly int $profileId,
        public readonly string $sourceType,
        public readonly int $sourceId,
        public readonly array $name,
        public readonly ?int $percentBp,
        public readonly ?int $amountMinor,
        public readonly string $currency,
        public readonly ?\DateTimeImmutable $expiresAt,
        public readonly bool $singleUse,
        public readonly ?int $minSubtotalMinor,
        public readonly int $uses,
        public readonly ?\DateTimeImmutable $revokedAt,
        public readonly \DateTimeImmutable $issuedAt,
    ) {
    }

    /** One of the constants: revoked first, then used, then expired. */
    public function state(\DateTimeImmutable $now = new \DateTimeImmutable()): string
    {
        return match (true) {
            $this->revokedAt !== null => self::REVOKED,
            $this->singleUse && $this->uses > 0 => self::USED,
            $this->expiresAt !== null && $now >= $this->expiresAt => self::EXPIRED,
            default => self::LIVE,
        };
    }
}
