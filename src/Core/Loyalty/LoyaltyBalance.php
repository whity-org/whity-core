<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty;

/**
 * What an account's entries add up to at one moment (WHIT-1522, MK.29).
 *
 * The entries are replayed in the order they were written. What someone was
 * given is a lot with its own last day; what they use comes out of the lot that
 * expires first. So expiry is right however the rules changed in between.
 *
 * - Undoing something given takes it back from its own lot, then from the rest.
 * - Undoing something used puts it back where it came from, with the last day it
 *   had.
 * - A lot past its last day can't be used. `due` is what has run out and has no
 *   `expire` entry yet; `balance` already leaves it out.
 *
 * @phpstan-type Entry array{id: int, kind: string, points: int, expires_at: ?string, reverses_entry_id: ?int}
 * @phpstan-type Lot array{left: int, expires_at: ?string}
 */
final class LoyaltyBalance
{
    /** @param array<int, int> $expired how much of what each entry gave has expired, by the entry's id */
    private function __construct(
        public readonly int $balance,
        /** Everything earned and not undone: what decides the tier. */
        public readonly int $lifetime,
        public readonly int $due,
        public readonly ?string $nextExpiresAt,
        public readonly int $nextExpires,
        private readonly array $expired,
    ) {
    }

    /**
     * @param list<Entry> $entries in the order they were written
     * @param string $now `Y-m-d H:i:s` in UTC, as the entries' times are
     */
    public static function of(array $entries, string $now): self
    {
        /** @var array<int, Lot> $lots by the entry that gave them */
        $lots = [];
        /** @var array<int, array<int, int>> $used by entry, what it took from each lot */
        $used = [];
        $expired = [];
        $earned = [];
        $lifetime = 0;

        foreach ($entries as $entry) {
            ['id' => $id, 'kind' => $kind, 'points' => $points, 'reverses_entry_id' => $undone] = $entry;
            if ($kind === 'earn') {
                $earned[$id] = true;
            }
            if ($kind === 'earn' || ($undone !== null && isset($earned[$undone]))) {
                $lifetime += $points;
            }
            if ($undone !== null && isset($used[$undone])) {
                foreach ($used[$undone] as $lot => $took) {
                    $lots[$lot] = ['left' => $lots[$lot]['left'] + $took, 'expires_at' => $lots[$lot]['expires_at']];
                }
            } elseif ($points > 0) {
                $lots[$id] = ['left' => $points, 'expires_at' => $entry['expires_at']];
            } else {
                [$lots, $took] = self::take($lots, -$points, $undone);
                if ($kind !== 'expire') {
                    $used[$id] = $took;
                    continue;
                }
                foreach ($took as $lot => $n) {
                    $expired[$lot] = ($expired[$lot] ?? 0) + $n;
                }
            }
        }

        $balance = $due = $nextExpires = 0;
        $next = null;
        foreach ($lots as ['left' => $left, 'expires_at' => $at]) {
            if ($at !== null && $at <= $now) {
                $due += $left;
                continue;
            }
            $balance += $left;
            if ($at === null || $left === 0 || ($next !== null && $at > $next)) {
                continue;
            }
            $nextExpires = $at === $next ? $nextExpires + $left : $left;
            $next = $at;
        }

        return new self($balance, $lifetime, $due, $next, $nextExpires, $expired);
    }

    /** Whether some of what this entry gave has already expired. */
    public function partlyExpired(int $entryId): bool
    {
        return isset($this->expired[$entryId]);
    }

    /**
     * @param array<int, Lot> $lots
     * @param int|null $first the lot to take from before any other
     * @return array{0: array<int, Lot>, 1: array<int, int>} the lots after, and what came out of each
     */
    private static function take(array $lots, int $wanted, ?int $first): array
    {
        $order = array_keys($lots);
        usort($order, static fn (int $a, int $b): int => [$a !== $first, $lots[$a]['expires_at'] ?? '9999', $a] <=> [$b !== $first, $lots[$b]['expires_at'] ?? '9999', $b]);
        $took = [];
        foreach ($order as $id) {
            $n = min($wanted, $lots[$id]['left']);
            if ($n > 0) {
                $lots[$id] = ['left' => $lots[$id]['left'] - $n, 'expires_at' => $lots[$id]['expires_at']];
                $took[$id] = $n;
                $wanted -= $n;
            }
        }

        return [$lots, $took];
    }
}
