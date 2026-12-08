<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * One heading of the menu, such as Breakfast or Drinks (SDK 1.208, WHIT-1578,
 * design section 45 §6.8). Listings name it with {@see Listing::$categoryId}.
 */
final class Section
{
    /** @param array<string, string> $name by language */
    public function __construct(
        public readonly int $id,
        public readonly array $name,
        /** 0 is first. */
        public readonly int $position,
        /** Listings in it that are not archived. */
        public readonly int $listingCount = 0,
    ) {
    }

    /** @param array<string, mixed> $row the API's form of a section */
    public static function fromArray(array $row): self
    {
        return new self($row['id'], $row['name'], $row['position'] ?? 0, $row['listing_count'] ?? 0);
    }
}
