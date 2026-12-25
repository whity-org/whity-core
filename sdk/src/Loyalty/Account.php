<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/** What one customer has in one programme, as it stands (SDK 1.212, WHIT-1576). */
final class Account
{
    public const STAMPS = 'stamps';
    public const POINTS = 'points';

    /**
     * @param string $kind {@see self::STAMPS} or {@see self::POINTS}
     * @param string $programStatus `live`, `paused` or `ended`: only a live one earns
     * @param string $code what the customer says or shows
     * @param int $balance what they can use now
     * @param int $lifetime what they collected over time; the tier follows it
     * @param list<Reward> $rewards the programme's, cheapest first
     * @param string $contactName whose card it is, for the person at the counter only (SDK 1.278)
     * @param string $mobileEnd the last 3 digits of their mobile, or empty (SDK 1.278)
     * @param bool $needsCheck whether a reward needs `checked` ({@see Accounts::redeem()}, SDK 1.278)
     */
    public function __construct(
        public readonly int $id,
        public readonly int $programId,
        public readonly string $kind,
        public readonly string $programStatus,
        public readonly int $contactId,
        public readonly string $code,
        public readonly int $balance,
        public readonly int $lifetime,
        public readonly ?Tier $tier,
        public readonly array $rewards,
        public readonly string $contactName = '',
        public readonly string $mobileEnd = '',
        public readonly bool $needsCheck = true,
    ) {
    }
}
