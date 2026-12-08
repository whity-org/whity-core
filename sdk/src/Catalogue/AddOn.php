<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * One choice in an {@see AddOnGroup}, such as oat milk (SDK 1.208, WHIT-1578).
 */
final class AddOn
{
    /** @param array<string, string> $name by language */
    public function __construct(
        public readonly int $id,
        public readonly array $name,
        /** What it adds to the price, in the group's currency. */
        public readonly int $priceMinor = 0,
        /** The inventory variant it takes from stock, if any. */
        public readonly ?int $variantId = null,
        /** How much of that variant, in its unit: "1", "0.250". */
        public readonly ?string $variantQuantity = null,
        public readonly bool $isDefault = false,
        public readonly bool $available = true,
    ) {
    }

    /** @param array<string, mixed> $row the API's form of a choice */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['id'],
            $row['name'],
            $row['price_minor'] ?? 0,
            $row['variant_id'] ?? null,
            $row['variant_quantity'] ?? null,
            $row['is_default'] ?? false,
            $row['available'] ?? true,
        );
    }
}
