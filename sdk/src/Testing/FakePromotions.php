<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\Discounts;
use Whity\Sdk\Promotions\Promotion;
use Whity\Sdk\Promotions\PromotionCondition;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\PromotionRules;
use Whity\Sdk\Promotions\Promotions;

/**
 * A workspace's promotions, in memory, for a plugin's tests (SDK 1.197). What
 * comes off and the limits are worked out exactly as the host does.
 */
final class FakePromotions implements Promotions
{
    /** @var array<int, Promotion> */
    private array $promotions = [];
    /** @var list<PromotionCondition> */
    private array $conditions = [];
    /** @var list<array{promotion: int, subject: string, customer: Customer}> what was used, for your assertions */
    public array $used = [];

    public function __construct(private readonly \DateTimeImmutable $now = new \DateTimeImmutable())
    {
    }

    public function put(Promotion $promotion): self
    {
        $this->promotions[$promotion->id] = $promotion;

        return $this;
    }

    /** Gone, as a revoked coupon is (SDK 1.204). */
    public function remove(int $promotionId): self
    {
        unset($this->promotions[$promotionId]);

        return $this;
    }

    public function condition(PromotionCondition $condition): self
    {
        $this->conditions[] = $condition;

        return $this;
    }

    public function discounts(Basket $basket): Discounts
    {
        return PromotionRules::choose($this->promotions, $basket, fn (Promotion $p): array => $this->uses($p, $basket->customer), $this->conditions, $this->now);
    }

    public function redeem(Discounts $discounts, string $subjectType, int $subjectId, Customer $customer = new Customer()): void
    {
        $subject = $subjectType . '#' . $subjectId;
        $new = [];
        foreach ($discounts->all() as $discount) {
            $p = $this->promotions[$discount->promotion->id] ?? throw PromotionRules::rejected(PromotionRejected::NOT_FOUND);
            foreach ($this->used as $use) {
                if ($use['promotion'] === $p->id && $use['subject'] === $subject) {
                    continue 2;
                }
            }
            $why = PromotionRules::refusal($p, $this->uses($p, $customer), $customer, $this->now);
            if ($why !== null) {
                throw PromotionRules::rejected($why, $p);
            }
            $new[] = ['promotion' => $p->id, 'subject' => $subject, 'customer' => $customer];
        }
        $this->used = [...$this->used, ...$new];
    }

    public function release(string $subjectType, int $subjectId): int
    {
        $before = count($this->used);
        $this->used = array_values(array_filter($this->used, static fn (array $u): bool => $u['subject'] !== $subjectType . '#' . $subjectId));

        return $before - count($this->used);
    }

    /** @return array{0: int, 1: int} */
    private function uses(Promotion $promotion, Customer $customer): array
    {
        $all = array_filter($this->used, static fn (array $u): bool => $u['promotion'] === $promotion->id);
        $theirs = array_filter($all, static fn (array $u): bool => ($customer->profileId !== null && $u['customer']->profileId === $customer->profileId)
            || ($customer->contactId !== null && $u['customer']->contactId === $customer->contactId)
            || ($customer->guestHash() !== null && $u['customer']->guestHash() === $customer->guestHash()));

        return [count($all), count($theirs)];
    }
}
