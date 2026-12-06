<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Hours\OpeningHours;
use Whity\Sdk\Hours\OpeningHours as Subjects;

/**
 * The menu as a customer reads it (WHIT-1520, design section 45 §6.5): the
 * workspace's hours, then its sections with what is on sale or sold out.
 * Drafts, hidden listings and anything inventory or a plugin took away are
 * not here, nor is anything about stock or cost.
 */
final class Menu
{
    private const MAX_LISTINGS = 1000;

    public function __construct(
        private readonly Listings $listings,
        private readonly Categories $categories,
        private readonly OpeningHours $hours,
    ) {
    }

    /** @return array{hours: array<string, mixed>, sections: list<array<string, mixed>>} */
    public function read(int $tenantId, \DateTimeImmutable $now): array
    {
        $rows = [];
        do {
            $page = $this->listings->list($tenantId, ['on_menu' => true], Listings::MAX_PER_PAGE, count($rows));
            $rows = array_merge($rows, $page['data']);
        } while ($page['data'] !== [] && count($rows) < min($page['total'], self::MAX_LISTINGS));
        $rows = array_filter($rows, static fn (array $l): bool => $l['sellable']);
        $hours = $this->hours->ofListings($tenantId, array_column($rows, 'id'));

        $bySection = [];
        foreach ($rows as $row) {
            $own = $hours[$row['id']];
            $bySection[$row['category_id'] ?? 0][] = [
                'id' => $row['id'],
                'name' => $row['name'],
                'description' => $row['description'],
                'price_minor' => $row['price_minor'],
                'currency' => $row['currency'],
                'sell_by' => $row['sell_by'],
                'unit' => $row['unit'],
                'min_quantity' => $row['min_quantity'],
                'max_quantity' => $row['max_quantity'],
                // A plugin's rule makes the price from what is asked, so this one is where it starts.
                'priced_by_rule' => $row['pricing_key'] !== null,
                'variants' => $row['variants'],
                'addon_groups' => array_map(static fn (array $g): array => [
                    'id' => $g['id'], 'name' => $g['name'], 'min_choices' => $g['min_choices'], 'max_choices' => $g['max_choices'],
                    'choices' => array_map(static fn (array $c): array => array_diff_key($c, ['variant_id' => 0, 'variant_quantity' => 0, 'variant_unit' => 0]), $g['choices']),
                ], $row['addon_groups']),
                'media' => $row['media'],
                'sold_out' => $row['status'] === 'sold_out',
                // Only when it has hours of its own.
                'hours' => $own->isSet() ? OpeningHours::present($own, $now) : null,
            ];
        }
        $sections = [];
        foreach ([...$this->categories->list($tenantId), ['id' => 0, 'name' => null]] as $section) {
            if (isset($bySection[$section['id']])) {
                $sections[] = ['id' => $section['id'] === 0 ? null : $section['id'], 'name' => $section['name'], 'listings' => $bySection[$section['id']]];
            }
        }

        return ['hours' => OpeningHours::present($this->hours->of($tenantId, Subjects::WORKSPACE), $now), 'sections' => $sections];
    }
}
