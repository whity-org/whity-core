<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\BasketLine;
use Whity\Sdk\Promotions\CouponIssuer;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\IssuedCoupon;
use Whity\Sdk\Promotions\NewCoupon;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\Promotions;

/**
 * What {@see CouponIssuer} promises a plugin (SDK 1.203, WHIT-1552), asked of
 * the host on a real database and of the fake a plugin tests with. The time is
 * 2027-01-10 12:00 UTC, the workspace's currency USD; profiles 7 and 8 are its
 * customers, 99 is nobody's here.
 */
trait CouponIssuerContract
{
    abstract private function coupons(): CouponIssuer;

    abstract private function promotions(): Promotions;

    /** @return int something sold for 1000 */
    abstract private function listing(): int;

    private static function newCoupon(int $sourceId, int $percentBp = 1000, int $profileId = 7, bool $singleUse = true, ?string $expires = null): NewCoupon
    {
        return new NewCoupon(
            $profileId,
            'referrals.attribution',
            $sourceId,
            ['en' => 'Thanks for the friend', 'ar' => 'شكراً على الصديق'],
            percentBp: $percentBp,
            expiresAt: $expires === null ? null : new \DateTimeImmutable($expires),
            singleUse: $singleUse,
            codePrefix: 'FRIEND',
        );
    }

    private function basket(string $code, ?int $profileId): Basket
    {
        return new Basket('USD', [new BasketLine($this->listing(), 1000)], 0, $code, new Customer($profileId));
    }

    public function testOneSourceGivesOneCoupon(): void
    {
        $first = $this->coupons()->issue(self::newCoupon(41));
        $again = $this->coupons()->issue(self::newCoupon(41, 5000));

        self::assertMatchesRegularExpression('/^FRIEND-[A-Z0-9]{8}$/', $first->code);
        self::assertSame([$first->id, $first->code, 1000, 'USD', true, IssuedCoupon::LIVE], [$again->id, $again->code, $again->percentBp, $again->currency, $again->singleUse, $again->state(new \DateTimeImmutable('2027-01-10T12:00:00Z'))]);
        self::assertSame(['referrals.attribution', 41, 7], [$again->sourceType, $again->sourceId, $again->profileId]);
        self::assertSame($first->id, $this->coupons()->find('referrals.attribution', 41)?->id);
        self::assertNull($this->coupons()->find('referrals.attribution', 42));
        self::assertNotSame($first->code, $this->coupons()->issue(self::newCoupon(42))->code, 'another source, another coupon');
    }

    public function testOnlyItsCustomerCanUseIt(): void
    {
        $coupon = $this->coupons()->issue(self::newCoupon(51));

        $off = $this->promotions()->discounts($this->basket(strtolower($coupon->code), 7));
        self::assertSame([$coupon->id, 100, null], [$off->goods?->promotion->id, $off->goods?->amountMinor, $off->code]);
        foreach ([8, null] as $somebodyElse) {
            $off = $this->promotions()->discounts($this->basket($coupon->code, $somebodyElse));
            self::assertSame([null, PromotionRejected::NOT_FOUND], [$off->goods, $off->code?->reason], 'somebody else\'s coupon is no coupon');
        }

        $mine = $this->promotions()->discounts($this->basket($coupon->code, 7));
        try {
            $this->promotions()->redeem($mine, 'order', 1, new Customer(8));
            self::fail('redeemed for somebody else');
        } catch (PromotionRejected $e) {
            self::assertSame(PromotionRejected::NOT_FOUND, $e->reason);
        }
    }

    public function testASingleUseCouponIsUsedOnce(): void
    {
        $coupon = $this->coupons()->issue(self::newCoupon(61));
        $this->promotions()->redeem($this->promotions()->discounts($this->basket($coupon->code, 7)), 'order', 1, new Customer(7));

        self::assertSame(PromotionRejected::USED_UP, $this->promotions()->discounts($this->basket($coupon->code, 7))->code?->reason);
        $now = $this->coupons()->find('referrals.attribution', 61);
        self::assertSame([1, IssuedCoupon::USED], [$now?->uses, $now?->state(new \DateTimeImmutable('2027-01-10T12:00:00Z'))]);

        $often = $this->coupons()->issue(self::newCoupon(62, singleUse: false));
        foreach ([2, 3] as $order) {
            $this->promotions()->redeem($this->promotions()->discounts($this->basket($often->code, 7)), 'order', $order, new Customer(7));
        }
        self::assertSame(2, $this->coupons()->find('referrals.attribution', 62)?->uses);
    }

    public function testRevokingTakesItBackForGood(): void
    {
        $coupon = $this->coupons()->issue(self::newCoupon(71));
        $revoked = $this->coupons()->revoke('referrals.attribution', 71);

        self::assertSame([$coupon->id, IssuedCoupon::REVOKED], [$revoked?->id, $revoked?->state()]);
        self::assertNull($this->promotions()->discounts($this->basket($coupon->code, 7))->goods);
        self::assertSame(PromotionRejected::NOT_FOUND, $this->promotions()->discounts($this->basket($coupon->code, 7))->code?->reason);
        self::assertNotNull($revoked?->revokedAt);
        self::assertEquals($revoked->revokedAt, $this->coupons()->revoke('referrals.attribution', 71)?->revokedAt, 'revoking again changes nothing');
        self::assertSame([$coupon->id, IssuedCoupon::REVOKED], [$this->coupons()->issue(self::newCoupon(71))->id, $this->coupons()->find('referrals.attribution', 71)?->state()], 'the same source never gives a second');
        self::assertNull($this->coupons()->revoke('referrals.attribution', 72));
    }

    public function testOnlyTheWorkspacesPeopleAreGivenOne(): void
    {
        try {
            $this->coupons()->issue(self::newCoupon(81, profileId: 99));
            self::fail('a coupon for a stranger');
        } catch (PromotionRejected $e) {
            self::assertSame(PromotionRejected::NOT_A_CUSTOMER, $e->reason);
        }
        self::assertNull($this->coupons()->find('referrals.attribution', 81));
    }

    public function testItEndsWhenItSays(): void
    {
        $coupon = $this->coupons()->issue(self::newCoupon(91, expires: '2027-02-01T00:00:00Z'));

        self::assertSame(IssuedCoupon::EXPIRED, $coupon->state(new \DateTimeImmutable('2027-02-01T00:00:00Z')));
        self::assertSame(IssuedCoupon::LIVE, $coupon->state(new \DateTimeImmutable('2027-01-31T23:59:59Z')));
        self::assertEquals(new \DateTimeImmutable('2027-02-01T00:00:00Z'), $coupon->expiresAt);
    }
}
