<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Promotions\CouponIssuer;
use Whity\Sdk\Promotions\IssuedCoupon;
use Whity\Sdk\Promotions\NewCoupon;
use Whity\Sdk\Promotions\PromotionRejected;

/** Coupons given to one customer, for plugins and core features (SDK 1.204, WHIT-1552), in the workspace the call runs in. */
final class HostCouponIssuer implements CouponIssuer
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(private readonly IssuedCoupons $coupons, ?\Closure $workspace = null)
    {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function issue(NewCoupon $coupon): IssuedCoupon
    {
        return $this->coupons->issue($this->tenant(), $coupon);
    }

    public function revoke(string $sourceType, int $sourceId): ?IssuedCoupon
    {
        return $this->coupons->revoke($this->tenant(), $sourceType, $sourceId);
    }

    public function find(string $sourceType, int $sourceId): ?IssuedCoupon
    {
        return $this->coupons->find($this->tenant(), $sourceType, $sourceId);
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new PromotionRejected('Coupons need a workspace, and this call has none.', PromotionRejected::NO_WORKSPACE);
        }

        return $id;
    }
}
