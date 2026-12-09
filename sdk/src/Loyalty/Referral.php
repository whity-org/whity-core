<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/**
 * Who invited whom, as it stands (SDK 1.211, WHIT-1551). Read it through
 * {@see Referrals}; `referral.qualified` tells you when a friend bought.
 *
 * The people are contacts of the workspace, as in loyalty. `status` goes
 * `joined`, `qualified`, `rewarded`, or `rejected` (`rejectReason` says why) or
 * `reversed` (the purchase was refunded). A qualified one with
 * `awaitingApproval` waits for a person.
 */
final class Referral
{
    public const JOINED = 'joined';
    public const QUALIFIED = 'qualified';
    public const REWARDED = 'rewarded';
    public const REJECTED = 'rejected';
    public const REVERSED = 'reversed';

    /**
     * @param string $source `link`, `counter` or `signup`
     * @param string|null $subjectType what the friend bought: `invoice` (an order after MK4)
     */
    public function __construct(
        public readonly int $id,
        public readonly int $referrerContactId,
        public readonly int $friendContactId,
        public readonly string $source,
        public readonly string $status,
        public readonly bool $awaitingApproval,
        public readonly ?string $rejectReason,
        public readonly ?string $subjectType,
        public readonly ?int $subjectId,
        public readonly ?int $amountMinor,
        public readonly ?string $currency,
        public readonly \DateTimeImmutable $joinedAt,
        public readonly ?\DateTimeImmutable $qualifiedAt = null,
        public readonly ?\DateTimeImmutable $rewardedAt = null,
    ) {
    }
}
