<?php

declare(strict_types=1);

namespace Whity\Sdk\Sales;

/**
 * One line of a {@see SalesOrder} (SDK (working)). An item line has `variantId`
 * and `unit`; a free line only its description. `needsDelivery` is true for
 * goods: free and service lines are never delivered.
 */
final class SalesOrderLine
{
    public function __construct(
        public readonly int $id,
        public readonly ?int $variantId,
        public readonly ?string $unit,
        public readonly string $description,
        public readonly string $quantity,
        public readonly string $delivered,
        public readonly string $invoiced,
        public readonly bool $needsDelivery,
        public readonly int $priceMinor,
        public readonly int $discountBp,
        public readonly int $taxBp,
        public readonly int $lineTotalMinor,
    ) {
    }
}
