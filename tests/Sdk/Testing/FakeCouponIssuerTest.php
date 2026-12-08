<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Tests\Support\CouponIssuerContract;
use Whity\Sdk\Promotions\CouponIssuer;
use Whity\Sdk\Promotions\NewCoupon;
use Whity\Sdk\Promotions\Promotions;
use Whity\Sdk\Testing\FakeCouponIssuer;
use Whity\Sdk\Testing\FakePromotions;

/** The fake keeps the host's promises (SDK 1.204, WHIT-1552), and a new coupon says what doesn't add up. */
final class FakeCouponIssuerTest extends TestCase
{
    use CouponIssuerContract;

    private FakePromotions $promotions;
    private FakeCouponIssuer $coupons;

    protected function setUp(): void
    {
        $now = new \DateTimeImmutable('2027-01-10T12:00:00Z');
        $this->promotions = new FakePromotions($now);
        $this->coupons = new FakeCouponIssuer($this->promotions, [7, 8], 'USD', $now);
    }

    private function coupons(): CouponIssuer
    {
        return $this->coupons;
    }

    private function promotions(): Promotions
    {
        return $this->promotions;
    }

    private function listing(): int
    {
        return 1;
    }

    public function testEverythingIssuedIsThereForAssertions(): void
    {
        $this->coupons->issue(self::newCoupon(1));
        $this->coupons->issue(self::newCoupon(2, profileId: 8));

        self::assertSame([7, 8], array_map(static fn ($c): int => $c->profileId, $this->coupons->all()));
    }

    /** @return iterable<string, array{0: \Closure(): NewCoupon}> */
    public static function wrongCoupons(): iterable
    {
        $name = ['en' => 'Thanks'];
        yield 'no person' => [static fn (): NewCoupon => new NewCoupon(0, 'referrals.attribution', 1, $name, percentBp: 1000)];
        yield 'a source that is no type' => [static fn (): NewCoupon => new NewCoupon(7, 'Referrals Attribution', 1, $name, percentBp: 1000)];
        yield 'nothing off' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, $name)];
        yield 'both a percentage and an amount' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, $name, percentBp: 1000, amountMinor: 500)];
        yield 'more than everything' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, $name, percentBp: 10_001)];
        yield 'an amount of nothing' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, $name, amountMinor: 0)];
        yield 'a currency that is none' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, $name, amountMinor: 500, currency: 'usd')];
        yield 'a prefix with a dash' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, $name, percentBp: 1000, codePrefix: 'MY-FRIEND')];
        yield 'no name' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, [], percentBp: 1000)];
        yield 'an empty name' => [static fn (): NewCoupon => new NewCoupon(7, 'referrals.attribution', 1, ['en' => ' '], percentBp: 1000)];
    }

    /**
     * @param \Closure(): NewCoupon $make
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('wrongCoupons')]
    public function testANewCouponSaysWhatDoesntAddUp(\Closure $make): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $make();
    }
}
