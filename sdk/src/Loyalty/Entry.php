<?php

declare(strict_types=1);

namespace Whity\Sdk\Loyalty;

/** One line of an account's append-only ledger (SDK 1.212, WHIT-1576). */
final class Entry
{
    public const EARN = 'earn';
    public const REDEEM = 'redeem';
    public const ADJUST = 'adjust';
    public const REVERSE = 'reverse';
    public const EXPIRE = 'expire';

    /**
     * @param string $kind one of the constants
     * @param int $points added, or below 0 taken away
     * @param int $balance the account's after it
     * @param string|null $externalRef the reference it was written with
     * @param int|null $reversesEntryId what it undoes
     * @param bool $repeated the reference was sent before: this is the entry it made then, and nothing was counted now
     */
    public function __construct(
        public readonly int $id,
        public readonly int $accountId,
        public readonly string $kind,
        public readonly int $points,
        public readonly int $balance,
        public readonly ?string $externalRef,
        public readonly ?int $reversesEntryId,
        public readonly \DateTimeImmutable $at,
        public readonly bool $repeated,
    ) {
    }
}
