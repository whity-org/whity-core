<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Tests\Support\PromotionsContract;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\BasketLine;
use Whity\Sdk\Promotions\Promotion;
use Whity\Sdk\Promotions\PromotionCondition;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\PromotionRules;
use Whity\Sdk\Promotions\Promotions;
use Whity\Sdk\Testing\FakePromotions;

/** The fake keeps the host's promises, and the arithmetic both use (SDK 1.197, WHIT-1520). */
final class FakePromotionsTest extends TestCase
{
    use PromotionsContract;

    private FakePromotions $fake;
    private int $last = 0;

    protected function setUp(): void
    {
        $this->fake = new FakePromotions(new \DateTimeImmutable('2027-01-10T12:00:00Z'));
    }

    public function testAnAmountIsSharedToTheLastUnit(): void
    {
        self::assertSame([333, 334, 333], PromotionRules::share(1000, [5000, 5000, 5000]));
        self::assertSame([0, 1, 0], PromotionRules::share(1, [10, 10, 1]));
        self::assertSame([0, 10, 0], PromotionRules::share(10, [0, 10, 0]));
        self::assertSame([], PromotionRules::share(0, []));
        mt_srand(1520);
        for ($i = 0; $i < 500; $i++) {
            $bases = array_map(static fn (): int => mt_rand(0, 3) * mt_rand(0, 100_000), range(1, mt_rand(1, 8)));
            $amount = mt_rand(0, array_sum($bases));
            $parts = PromotionRules::share($amount, $bases);
            self::assertSame($amount, array_sum($parts));
            foreach ($parts as $at => $part) {
                self::assertGreaterThanOrEqual(0, $part);
                self::assertLessThanOrEqual($bases[$at], $part, 'never more than the line costs');
            }
        }
    }

    public function testPercentagesRoundHalfUpAndNeverTakeMoreThanItCosts(): void
    {
        self::assertSame([13, 12], [PromotionRules::off(1250, null, 100), PromotionRules::off(1249, null, 100)]);
        self::assertSame([30, 0, 100], [PromotionRules::off(null, 50, 30), PromotionRules::off(1, null, 0), PromotionRules::off(10_000, null, 100)]);
        self::assertSame(Basket::MAX_MINOR, PromotionRules::off(10_000, null, Basket::MAX_MINOR), 'the largest basket still multiplies');
    }

    public function testAPluginsConditionMustHold(): void
    {
        $members = new class implements PromotionCondition {
            public function key(): string
            {
                return 'loyalty.members';
            }

            public function label(): array
            {
                return ['en' => 'Only for members', 'ar' => 'للأعضاء فقط'];
            }

            public function holds(Promotion $promotion, Basket $basket): bool
            {
                return $basket->customer->profileId === 7 || throw new \RuntimeException('who?');
            }
        };
        $this->fake->put(new Promotion(1, Promotion::AUTOMATIC, ['en' => 'Members'], null, 1000, currency: 'USD', conditions: ['loyalty.members']));
        $for = fn (?int $profile): ?int => $this->fake->discounts(new Basket('USD', [new BasketLine(1, 1000)], customer: new \Whity\Sdk\Promotions\Customer($profile)))->goods?->amountMinor;

        self::assertNull($for(7), 'its plugin is off');
        $this->fake->condition($members);
        self::assertSame(100, $for(7));
        self::assertNull($for(8), 'one that breaks does not hold');
    }

    public function testASponsoredPlaceTakesNothingOff(): void
    {
        $this->fake->put(new Promotion(1, Promotion::SPONSORED, ['en' => 'First place']));
        self::assertSame(0, $this->fake->discounts(new Basket('USD', [new BasketLine(1, 1000)], 300))->totalMinor());
        self::assertSame(PromotionRejected::NOT_FOUND, $this->fake->discounts(new Basket('USD', [new BasketLine(1, 1000)], 300, 'X'))->code?->reason);
    }

    private function promotions(): Promotions
    {
        return $this->fake;
    }

    private function menu(): array
    {
        return [1, 2, 9];
    }

    private function offer(array $fields): int
    {
        $at = static fn (string $key): ?\DateTimeImmutable => isset($fields[$key]) ? new \DateTimeImmutable($fields[$key]) : null;
        $this->fake->put(new Promotion(
            ++$this->last,
            $fields['kind'],
            ['en' => 'Offer'],
            $fields['code'] ?? null,
            $fields['percent_bp'] ?? null,
            $fields['amount_minor'] ?? null,
            'USD',
            $fields['listing_ids'] ?? [],
            $fields['category_ids'] ?? [],
            $fields['first_order'] ?? false,
            [],
            $fields['min_subtotal_minor'] ?? null,
            $at('starts_at'),
            $at('ends_at'),
            $fields['max_uses'] ?? null,
            $fields['max_per_customer'] ?? null,
            $fields['paused'] ?? false,
        ));

        return $this->last;
    }
}
