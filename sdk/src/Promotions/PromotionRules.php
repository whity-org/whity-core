<?php

declare(strict_types=1);

namespace Whity\Sdk\Promotions;

/**
 * The arithmetic of promotions, pure: windows, limits, and what comes off
 * (SDK 1.197, WHIT-1520, design section 45 §6.2). Core uses the same for what
 * a workspace sells and for an installation's own plans, so the two never
 * disagree on when a promotion ends or is used up.
 *
 * ONE PROMOTION FOR THE GOODS AND ONE FOR THE DELIVERY, never more: two
 * promotions on the same thing have no order everybody expects. The customer
 * gets the one that takes most off; a typed code wins a tie.
 */
final class PromotionRules
{
    /** Codes are compared in capitals without spaces around; nothing left is no code. */
    public static function normalizeCode(?string $code): ?string
    {
        $code = strtoupper(trim($code ?? ''));

        return $code === '' ? null : $code;
    }

    /** From its first moment, and until just before its last: one that ends at midnight doesn't count at midnight. */
    public static function outsideWindow(?int $startsAt, ?int $endsAt, int $now): ?string
    {
        return match (true) {
            $startsAt !== null && $now < $startsAt => PromotionRejected::NOT_STARTED,
            $endsAt !== null && $now >= $endsAt => PromotionRejected::EXPIRED,
            default => null,
        };
    }

    /** `null` is no limit. */
    public static function overLimit(?int $maxUses, int $uses, ?int $maxEach, int $usesOfThem): ?string
    {
        return match (true) {
            $maxUses !== null && $uses >= $maxUses => PromotionRejected::USED_UP,
            $maxEach !== null && $usesOfThem >= $maxEach => PromotionRejected::ALREADY_USED,
            default => null,
        };
    }

    /**
     * Whether it can still be used at all, whatever is bought: what is looked
     * at again when an order is placed.
     *
     * @param array{0: int, 1: int} $uses how often it was used, and by this customer
     */
    public static function refusal(Promotion $promotion, array $uses, Customer $customer, \DateTimeImmutable $at): ?string
    {
        // Somebody else's coupon answers as one that doesn't exist.
        if ($promotion->paused || !$promotion->isFor($customer)) {
            return PromotionRejected::NOT_FOUND;
        }

        return self::outsideWindow($promotion->startsAt?->getTimestamp(), $promotion->endsAt?->getTimestamp(), $at->getTimestamp())
            ?? ($promotion->maxPerCustomer !== null && !$customer->isKnown() ? PromotionRejected::NEEDS_CUSTOMER : null)
            ?? self::overLimit($promotion->maxUses, $uses[0], $promotion->maxPerCustomer, $uses[1]);
    }

    /** Half a minor unit rounds up, and never more comes off than it costs. */
    public static function off(?int $percentBp, ?int $amountMinor, int $baseMinor): int
    {
        $off = $percentBp === null ? (int) $amountMinor : intdiv($baseMinor, 10_000) * $percentBp + intdiv(($baseMinor % 10_000) * $percentBp + 5_000, 10_000);

        return max(0, min($off, $baseMinor));
    }

    /**
     * An amount shared over these by their size, adding up to it exactly.
     *
     * @param list<int> $bases
     * @return list<int>
     */
    public static function share(int $amount, array $bases): array
    {
        $left = array_sum($bases);
        $out = [];
        foreach ($bases as $base) {
            // Of what is left each time, so the last one takes the rest.
            $part = $left === 0 ? 0 : (int) round($amount * ($base / $left));
            $part = min($base, max($amount - ($left - $base), min($part, $amount)));
            $out[] = $part;
            $amount -= $part;
            $left -= $base;
        }

        return $out;
    }

    /**
     * @param iterable<Promotion> $promotions the ones without a code, and the one the customer typed
     * @param \Closure(Promotion): array{0: int, 1: int} $uses how often it was used, and by this customer
     * @param iterable<PromotionCondition> $conditions
     */
    public static function choose(iterable $promotions, Basket $basket, \Closure $uses, iterable $conditions, \DateTimeImmutable $at): Discounts
    {
        $typed = self::normalizeCode($basket->code);
        $refused = $typed === null ? null : self::rejected(PromotionRejected::NOT_FOUND);
        $known = [];
        foreach ($conditions as $condition) {
            $known[$condition->key()] = $condition;
        }
        $best = ['goods' => null, 'delivery' => null];
        $code = null;
        foreach ($promotions as $promotion) {
            if ($promotion->kind === Promotion::SPONSORED || ($promotion->code !== null && $promotion->code !== $typed)) {
                continue;
            }
            $answer = self::judge($promotion, $basket, $uses, $known, $at);
            if ($promotion->code !== null) {
                $code = $answer;
                $refused = $answer instanceof PromotionRejected ? $answer : null;
            }
            if ($answer instanceof Discount) {
                $for = $promotion->kind === Promotion::FREE_DELIVERY ? 'delivery' : 'goods';
                $now = $best[$for];
                if ($now === null || self::rank($answer) > self::rank($now)) {
                    $best[$for] = $answer;
                }
            }
        }
        if ($code instanceof Discount && !in_array($code, $best, true)) {
            $refused = self::rejected(PromotionRejected::BETTER_OFFER, $code->promotion);
        }

        return new Discounts($best['goods'], $best['delivery'], $refused);
    }

    /** @return array{0: int, 1: bool, 2: int} most off, then the code, then the oldest */
    private static function rank(Discount $discount): array
    {
        return [$discount->amountMinor, $discount->promotion->code !== null, -$discount->promotion->id];
    }

    /**
     * The most useful reason first: what never fits, then what the customer
     * could change, then what is gone.
     *
     * @param \Closure(Promotion): array{0: int, 1: int} $uses
     * @param array<string, PromotionCondition> $known
     */
    private static function judge(Promotion $p, Basket $basket, \Closure $uses, array $known, \DateTimeImmutable $at): Discount|PromotionRejected
    {
        $why = $p->paused || !$p->isFor($basket->customer) ? PromotionRejected::NOT_FOUND : self::outsideWindow($p->startsAt?->getTimestamp(), $p->endsAt?->getTimestamp(), $at->getTimestamp());
        $needsCurrency = $p->amountMinor !== null || $p->minSubtotalMinor !== null;
        if ($why === null && $needsCurrency && $p->currency !== $basket->currency) {
            $why = PromotionRejected::CURRENCY;
        }
        $covered = array_map(static fn (BasketLine $l): int => $p->covers($l) ? $l->amountMinor : 0, $basket->lines);
        $why ??= match (true) {
            array_sum($covered) === 0 => PromotionRejected::NOT_FOR_THESE,
            $p->kind === Promotion::FREE_DELIVERY && $basket->deliveryMinor === 0 => PromotionRejected::NO_DELIVERY,
            $p->firstOrderOnly && $basket->firstOrder !== true => PromotionRejected::FIRST_ORDER,
            $p->minSubtotalMinor !== null && $basket->goodsMinor() < $p->minSubtotalMinor => PromotionRejected::MINIMUM,
            $p->maxPerCustomer !== null && !$basket->customer->isKnown() => PromotionRejected::NEEDS_CUSTOMER,
            !self::conditionsHold($p, $basket, $known) => PromotionRejected::CONDITION,
            default => null,
        };
        if ($why === null && ($p->maxUses !== null || $p->maxPerCustomer !== null)) {
            [$all, $theirs] = $uses($p);
            $why = self::overLimit($p->maxUses, $all, $p->maxPerCustomer, $theirs);
        }
        if ($why !== null) {
            return self::rejected($why, $p);
        }
        if ($p->kind === Promotion::FREE_DELIVERY) {
            return new Discount($p, $basket->deliveryMinor, $basket->currency);
        }
        $off = self::off($p->percentBp, $p->amountMinor, array_sum($covered));

        return $off === 0 ? self::rejected(PromotionRejected::NOT_FOR_THESE, $p) : new Discount($p, $off, $basket->currency, self::share($off, $covered));
    }

    /** @param array<string, PromotionCondition> $known */
    private static function conditionsHold(Promotion $promotion, Basket $basket, array $known): bool
    {
        foreach ($promotion->conditions as $key) {
            try {
                if (!isset($known[$key]) || !$known[$key]->holds($promotion, $basket)) {
                    return false;
                }
            } catch (\Throwable) {
                return false;
            }
        }

        return true;
    }

    public static function rejected(string $reason, ?Promotion $promotion = null): PromotionRejected
    {
        return new PromotionRejected(match ($reason) {
            PromotionRejected::NOT_STARTED => 'This code can\'t be used yet.',
            PromotionRejected::EXPIRED => 'This code has ended.',
            PromotionRejected::USED_UP => 'This code has been used up.',
            PromotionRejected::ALREADY_USED => 'You have used this code already.',
            PromotionRejected::NEEDS_CUSTOMER => 'Say who you are first, then use this code.',
            PromotionRejected::MINIMUM => 'Your order is below the least this code needs.',
            PromotionRejected::NOT_FOR_THESE => 'This code isn\'t for what you chose.',
            PromotionRejected::FIRST_ORDER => 'This code is only for a first order.',
            PromotionRejected::CURRENCY => 'This code is for another currency.',
            PromotionRejected::NO_DELIVERY => 'This code is for delivery, and this order has none to pay for.',
            PromotionRejected::CONDITION => 'This code isn\'t for this order.',
            PromotionRejected::BETTER_OFFER => 'You already have an offer that takes more off.',
            default => 'We don\'t know this code.',
        }, $reason, $reason === PromotionRejected::NOT_FOUND ? null : $promotion?->id);
    }
}
