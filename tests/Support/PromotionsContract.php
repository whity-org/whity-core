<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\BasketLine;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\Promotion;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\Promotions;

/**
 * What {@see Promotions} promises a plugin (SDK 1.197, WHIT-1520), asked of the
 * host on a real database and of the fake a plugin tests with. The time is
 * 2027-01-10 12:00 UTC.
 */
trait PromotionsContract
{
    abstract private function promotions(): Promotions;

    /**
     * Make one; the fields are the API's.
     *
     * @param array<string, mixed> $fields
     */
    abstract private function offer(array $fields): int;

    /** @return array{0: int, 1: int, 2: int} two listings, and the section the second one is in */
    abstract private function menu(): array;

    public function testTheOneThatTakesMostOffCounts(): void
    {
        [$bread, $cake, $cakes] = $this->menu();
        $this->offer(['kind' => Promotion::AUTOMATIC, 'percent_bp' => 1000]);
        $cakeOffer = $this->offer(['kind' => Promotion::AUTOMATIC, 'percent_bp' => 5000, 'category_ids' => [$cakes]]);
        $welcome = $this->offer(['kind' => Promotion::CODE, 'code' => 'WELCOME', 'amount_minor' => 500]);
        $delivery = $this->offer(['kind' => Promotion::FREE_DELIVERY, 'min_subtotal_minor' => 2000]);
        $lines = [new BasketLine($bread, 1000), new BasketLine($cake, 1000, $cakes)];

        $off = $this->promotions()->discounts(new Basket('USD', $lines, 300));
        self::assertSame([$cakeOffer, 500, [0, 500]], [$off->goods?->promotion->id, $off->goods?->amountMinor, $off->goods?->perLine]);
        self::assertSame([$delivery, 300], [$off->delivery?->promotion->id, $off->delivery?->amountMinor]);
        self::assertSame(800, $off->totalMinor());

        $off = $this->promotions()->discounts(new Basket('USD', $lines, 0, ' welcome '));
        self::assertSame([$welcome, 500, [250, 250], null], [$off->goods?->promotion->id, $off->goods?->amountMinor, $off->goods?->perLine, $off->code], 'a code wins a tie');
        self::assertNull($off->delivery);

        $off = $this->promotions()->discounts(new Basket('USD', [new BasketLine($cake, 1800, $cakes)], 300, 'WELCOME'));
        self::assertSame([$cakeOffer, 900, PromotionRejected::BETTER_OFFER], [$off->goods?->promotion->id, $off->goods?->amountMinor, $off->code?->reason]);
        self::assertNull($off->delivery, 'below the least it asks for');
    }

    public function testACodeThatDoesntCountSaysWhy(): void
    {
        [$bread, $cake] = $this->menu();
        $this->offer(['kind' => Promotion::CODE, 'code' => 'LATER', 'percent_bp' => 1000, 'starts_at' => '2027-01-10T12:00:01Z']);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'ENDED', 'percent_bp' => 1000, 'ends_at' => '2027-01-10T12:00:00Z']);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'ONTIME', 'percent_bp' => 1000, 'starts_at' => '2027-01-10T12:00:00Z', 'ends_at' => '2027-01-10T12:00:01Z']);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'PAUSED', 'percent_bp' => 1000, 'paused' => true]);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'CAKE', 'percent_bp' => 1000, 'listing_ids' => [$cake]]);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'BIG', 'percent_bp' => 1000, 'min_subtotal_minor' => 1001]);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'FIRST', 'percent_bp' => 1000, 'first_order' => true]);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'ONCE', 'percent_bp' => 1000, 'max_per_customer' => 1]);
        $this->offer(['kind' => Promotion::CODE, 'code' => 'FIVE', 'amount_minor' => 500]);
        $this->offer(['kind' => Promotion::FREE_DELIVERY, 'code' => 'BRINGIT']);
        $why = fn (string $code, string $currency = 'USD', ?bool $first = null, Customer $who = new Customer()): ?string => $this->promotions()
            ->discounts(new Basket($currency, [new BasketLine($bread, 1000)], 0, $code, $who, $first))->code?->reason;

        self::assertSame(PromotionRejected::NOT_FOUND, $why('NOSUCH'));
        self::assertSame(PromotionRejected::NOT_FOUND, $why('PAUSED'), 'as if there were none');
        self::assertSame(PromotionRejected::NOT_STARTED, $why('LATER'));
        self::assertSame(PromotionRejected::EXPIRED, $why('ENDED'));
        self::assertNull($why('ONTIME'));
        self::assertSame(PromotionRejected::NOT_FOR_THESE, $why('CAKE'));
        self::assertSame(PromotionRejected::MINIMUM, $why('BIG'));
        self::assertSame([PromotionRejected::FIRST_ORDER, PromotionRejected::FIRST_ORDER, null], [$why('FIRST'), $why('FIRST', first: false), $why('FIRST', first: true)]);
        self::assertSame([PromotionRejected::NEEDS_CUSTOMER, null], [$why('ONCE'), $why('ONCE', who: new Customer(guestKey: '+962 7 9000 0000'))]);
        self::assertSame([PromotionRejected::CURRENCY, null], [$why('FIVE', 'JOD'), $why('FIVE')]);
        self::assertSame(PromotionRejected::NO_DELIVERY, $why('BRINGIT'));
    }

    public function testUsesAreCountedOnceAndFreedAgain(): void
    {
        [$bread] = $this->menu();
        $this->offer(['kind' => Promotion::CODE, 'code' => 'TWO', 'percent_bp' => 1000, 'max_uses' => 2, 'max_per_customer' => 1]);
        $basket = static fn (Customer $who): Basket => new Basket('USD', [new BasketLine($bread, 1000)], 0, 'two', $who);
        $promotions = $this->promotions();
        $first = new Customer(guestKey: 'First@example.com');
        $second = new Customer(guestKey: 'second@example.com');
        $third = new Customer(guestKey: 'third@example.com');

        $late = $promotions->discounts($basket($third));
        $promotions->redeem($promotions->discounts($basket($first)), 'rentals.booking', 1, $first);
        $promotions->redeem($promotions->discounts($basket($second)), 'rentals.booking', 2, $second);
        $promotions->redeem($promotions->discounts(new Basket('USD', [])), 'rentals.booking', 3);

        self::assertSame(PromotionRejected::USED_UP, $promotions->discounts($basket($third))->code?->reason);
        try {
            $promotions->redeem($late, 'rentals.booking', 4, $third);
            self::fail('It had been used up since.');
        } catch (PromotionRejected $e) {
            self::assertSame(PromotionRejected::USED_UP, $e->reason);
        }

        self::assertSame(1, $promotions->release('rentals.booking', 1));
        self::assertSame(0, $promotions->release('rentals.booking', 1));
        self::assertSame(PromotionRejected::ALREADY_USED, $promotions->discounts($basket(new Customer(guestKey: ' SECOND@example.com ')))->code?->reason);
        $promotions->redeem($late, 'rentals.booking', 4, $third);
        $promotions->redeem($late, 'rentals.booking', 4, $third);
        self::assertSame(1, $promotions->release('rentals.booking', 4), 'the same booking counted once');
    }
}
