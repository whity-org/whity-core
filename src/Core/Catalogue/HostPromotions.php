<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Promotions\Basket;
use Whity\Sdk\Promotions\Customer;
use Whity\Sdk\Promotions\Discounts;
use Whity\Sdk\Promotions\PromotionRejected;
use Whity\Sdk\Promotions\Promotions as SdkPromotions;

/** A workspace's promotions, for plugins (SDK 1.197, WHIT-1520), in the workspace the call runs in. */
final class HostPromotions implements SdkPromotions
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(private readonly Promotions $promotions, ?\Closure $workspace = null)
    {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function discounts(Basket $basket): Discounts
    {
        return $this->promotions->discounts($this->tenant(), $basket);
    }

    public function redeem(Discounts $discounts, string $subjectType, int $subjectId, Customer $customer = new Customer()): void
    {
        $this->promotions->redeem($this->tenant(), $discounts, $subjectType, $subjectId, $customer);
    }

    public function release(string $subjectType, int $subjectId): int
    {
        return $this->promotions->release($this->tenant(), $subjectType, $subjectId);
    }

    private function tenant(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new PromotionRejected('Promotions need a workspace, and this call has none.', PromotionRejected::NO_WORKSPACE);
        }

        return $id;
    }
}
