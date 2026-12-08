<?php

declare(strict_types=1);

namespace Whity\Sdk\Catalogue;

/**
 * A group of choices shared by the workspace's listings, such as Milk or Size
 * (SDK 1.208, WHIT-1578, design section 45 §6.8). A `minChoices` of 1 or more
 * is a question the customer must answer.
 */
final class AddOnGroup
{
    /**
     * @param array<string, string> $name by language
     * @param list<AddOn> $choices in order
     */
    public function __construct(
        public readonly int $id,
        public readonly array $name,
        public readonly string $currency,
        public readonly int $minChoices,
        /** null: no limit. */
        public readonly ?int $maxChoices,
        public readonly array $choices,
        /** Listings that ask it and are not archived. */
        public readonly int $usedBy = 0,
    ) {
    }

    public function choice(int $id): ?AddOn
    {
        foreach ($this->choices as $choice) {
            if ($choice->id === $id) {
                return $choice;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $row the API's form of an add-on group */
    public static function fromArray(array $row): self
    {
        return new self(
            $row['id'],
            $row['name'],
            $row['currency'],
            $row['min_choices'] ?? 0,
            $row['max_choices'] ?? null,
            array_values(array_map(AddOn::fromArray(...), $row['choices'] ?? [])),
            $row['used_by'] ?? 0,
        );
    }

    /**
     * The form {@see Listing::$addOns} holds.
     *
     * @return array{id: int, name: array<string, string>, min_choices: int, max_choices: ?int, choices: list<array{id: int, name: array<string, string>, price_minor: int, variant_id: ?int, variant_quantity: ?string, is_default: bool, available: bool}>}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id, 'name' => $this->name, 'min_choices' => $this->minChoices, 'max_choices' => $this->maxChoices,
            'choices' => array_map(static fn (AddOn $c): array => [
                'id' => $c->id, 'name' => $c->name, 'price_minor' => $c->priceMinor, 'variant_id' => $c->variantId,
                'variant_quantity' => $c->variantQuantity, 'is_default' => $c->isDefault, 'available' => $c->available,
            ], $this->choices),
        ];
    }
}
