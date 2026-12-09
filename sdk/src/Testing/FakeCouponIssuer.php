<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Promotions\CouponIssuer;
use Whity\Sdk\Promotions\IssuedCoupon;
use Whity\Sdk\Promotions\NewCoupon;
use Whity\Sdk\Promotions\Promotion;
use Whity\Sdk\Promotions\PromotionRejected;

/**
 * Coupons given to customers, in memory, for a plugin's tests (SDK 1.204).
 * Once per source, as the host does. Hand it your {@see FakePromotions} and
 * each coupon takes money off there too, for its customer only, until revoked:
 *
 *     $promotions = new FakePromotions($now);
 *     $coupons = new FakeCouponIssuer($promotions, customers: [7], now: $now);
 */
final class FakeCouponIssuer implements CouponIssuer
{
    /** @var array<string, IssuedCoupon> by source */
    private array $issued = [];
    private int $next = 9_000;

    /**
     * @param list<int>|null $customers the workspace's people; null takes anybody
     * @param string $currency the workspace's
     */
    public function __construct(
        private readonly ?FakePromotions $promotions = null,
        private readonly ?array $customers = null,
        private readonly string $currency = 'USD',
        private readonly \DateTimeImmutable $now = new \DateTimeImmutable(),
    ) {
    }

    public function issue(NewCoupon $coupon): IssuedCoupon
    {
        $key = $coupon->sourceType . '#' . $coupon->sourceId;
        if (isset($this->issued[$key])) {
            return $this->find($coupon->sourceType, $coupon->sourceId) ?? $this->issued[$key];
        }
        if ($this->customers !== null && !in_array($coupon->profileId, $this->customers, true)) {
            throw new PromotionRejected('This person isn\'t a customer here.', PromotionRejected::NOT_A_CUSTOMER);
        }
        $id = ++$this->next;
        $issued = new IssuedCoupon(
            $id,
            ($coupon->codePrefix ?? 'C') . '-' . strtoupper(substr(hash('sha256', $key), 0, 8)),
            $coupon->profileId,
            $coupon->sourceType,
            $coupon->sourceId,
            $coupon->name,
            $coupon->percentBp,
            $coupon->amountMinor,
            $coupon->amountMinor === null ? $this->currency : ($coupon->currency ?? $this->currency),
            $coupon->expiresAt,
            $coupon->singleUse,
            $coupon->minSubtotalMinor,
            0,
            null,
            $this->now,
        );
        $this->promotions?->put(self::promotion($issued));

        return $this->issued[$key] = $issued;
    }

    public function revoke(string $sourceType, int $sourceId): ?IssuedCoupon
    {
        $had = $this->find($sourceType, $sourceId);
        if ($had === null || $had->revokedAt !== null) {
            return $had;
        }
        $this->promotions?->remove($had->id);

        return $this->issued[$sourceType . '#' . $sourceId] = self::with($had, $had->uses, $this->now);
    }

    public function find(string $sourceType, int $sourceId): ?IssuedCoupon
    {
        $had = $this->issued[$sourceType . '#' . $sourceId] ?? null;
        if ($had === null || $this->promotions === null) {
            return $had;
        }
        $uses = count(array_filter($this->promotions->used, static fn (array $u): bool => $u['promotion'] === $had->id));

        return self::with($had, $uses, $had->revokedAt);
    }

    /** @return list<IssuedCoupon> everything issued, for your assertions */
    public function all(): array
    {
        return array_values(array_filter(array_map(fn (IssuedCoupon $c): ?IssuedCoupon => $this->find($c->sourceType, $c->sourceId), $this->issued)));
    }

    private static function promotion(IssuedCoupon $c): Promotion
    {
        return new Promotion(
            $c->id,
            Promotion::CODE,
            $c->name,
            $c->code,
            $c->percentBp,
            $c->amountMinor,
            $c->currency,
            minSubtotalMinor: $c->minSubtotalMinor,
            endsAt: $c->expiresAt,
            maxUses: $c->singleUse ? 1 : null,
            forProfileId: $c->profileId,
        );
    }

    private static function with(IssuedCoupon $c, int $uses, ?\DateTimeImmutable $revokedAt): IssuedCoupon
    {
        return new IssuedCoupon($c->id, $c->code, $c->profileId, $c->sourceType, $c->sourceId, $c->name, $c->percentBp, $c->amountMinor, $c->currency, $c->expiresAt, $c->singleUse, $c->minSubtotalMinor, $uses, $revokedAt, $c->issuedAt);
    }
}
