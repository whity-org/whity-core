<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\Db\DbBool;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\ItemService;
use Whity\Sdk\Inventory\Quantity;

/**
 * Add-ons: groups of choices a customer makes about something they buy, such
 * as milk, size or extras (WHIT-1520, design section 45 §6.1, register MK.9).
 *
 * A group belongs to the workspace and any listing may use it, so "Milk" is
 * written once and changing it changes every drink. `min_choices` of 1 or more
 * makes it a question the customer must answer. A choice may take stock: a
 * variant and how much of it.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class AddOns
{
    public const MAX_CHOICES = 50;
    public const MAX_GROUPS = 20;

    public function __construct(
        private readonly InventoryDb $db,
        private readonly ItemService $items,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function list(int $tenantId): array
    {
        return $this->present($tenantId, $this->db->all(
            'SELECT g.*, (SELECT COUNT(*) FROM cat_listing_groups lg JOIN cat_listings l ON l.tenant_id = lg.tenant_id AND l.id = lg.listing_id
                           WHERE lg.tenant_id = g.tenant_id AND lg.group_id = g.id AND l.archived_at IS NULL) AS used_by
               FROM cat_addon_groups g WHERE g.tenant_id = :tenant_id ORDER BY g.name, g.id',
            [':tenant_id' => $tenantId]
        ));
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        foreach ($this->list($tenantId) as $group) {
            if ($group['id'] === $id) {
                return $group;
            }
        }

        throw CatalogueRejectedException::notFound('Add-ons');
    }

    /**
     * The groups each listing uses, in order.
     *
     * @param list<int> $listingIds
     * @return array<int, list<array<string, mixed>>>
     */
    public function ofListings(int $tenantId, array $listingIds): array
    {
        $out = array_fill_keys($listingIds, []);
        if ($listingIds === []) {
            return $out;
        }
        $groups = array_column($this->list($tenantId), null, 'id');
        foreach ($this->db->all(
            'SELECT listing_id, group_id FROM cat_listing_groups
              WHERE tenant_id = :tenant_id AND listing_id IN (' . implode(',', array_map(intval(...), $listingIds)) . ') ORDER BY listing_id, position, id',
            [':tenant_id' => $tenantId]
        ) as $row) {
            $out[(int) $row['listing_id']][] = $groups[(int) $row['group_id']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $input `name`, `min_choices`, `max_choices`, `choices` [{name, price_minor, variant_id, variant_quantity, is_default, available}]
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $input): array
    {
        $name = CatalogueRejectedException::text($input['name'] ?? null, 'name', 100);
        $choices = $this->choices($tenantId, $input['choices'] ?? null, []);
        [$min, $max] = self::limits($input, 0, null, count($choices));
        $currency = $this->items->currencyFor($tenantId);
        $id = $this->db->transaction(function () use ($tenantId, $name, $choices, $min, $max, $currency): int {
            $id = $this->db->insert(
                'INSERT INTO cat_addon_groups (tenant_id, name, names, currency, min_choices, max_choices)
                 VALUES (:tenant_id, :name, :names, :currency, :min, :max)',
                [':tenant_id' => $tenantId, ':name' => LocalizedText::resolve($name, 'en'), ':names' => LocalizedText::encode($name), ':currency' => $currency, ':min' => $min, ':max' => $max]
            );
            $this->writeChoices($tenantId, $id, $choices, []);

            return $id;
        });

        return $this->get($tenantId, $id);
    }

    /**
     * Fields left out keep their value. `choices`, when sent, is the whole
     * list: one with an `id` changes, one without is added, one left out goes.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $input): array
    {
        $group = $this->get($tenantId, $id);
        $name = array_key_exists('name', $input) ? CatalogueRejectedException::text($input['name'], 'name', 100) : $group['name'];
        $had = array_values(array_map(static fn (array $c): int => $c['id'], $group['choices']));
        $choices = array_key_exists('choices', $input) ? $this->choices($tenantId, $input['choices'], $had) : null;
        [$min, $max] = self::limits($input, $group['min_choices'], $group['max_choices'], count($choices ?? $had));
        $this->db->transaction(function () use ($tenantId, $id, $name, $choices, $had, $min, $max): void {
            $this->db->run(
                'UPDATE cat_addon_groups SET name = :name, names = :names, min_choices = :min, max_choices = :max, updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $id, ':name' => LocalizedText::resolve($name, 'en'), ':names' => LocalizedText::encode($name), ':min' => $min, ':max' => $max]
            );
            if ($choices !== null) {
                $this->writeChoices($tenantId, $id, $choices, $had);
            }
        });

        return $this->get($tenantId, $id);
    }

    /** Deletes the group; listings that used it no longer offer it. */
    public function delete(int $tenantId, int $id): void
    {
        $this->get($tenantId, $id);
        $this->db->transaction(function () use ($tenantId, $id): void {
            foreach (['cat_listing_groups WHERE tenant_id = :tenant_id AND group_id', 'cat_addons WHERE tenant_id = :tenant_id AND group_id', 'cat_addon_groups WHERE tenant_id = :tenant_id AND id'] as $what) {
                $this->db->run('DELETE FROM ' . $what . ' = :id', [':tenant_id' => $tenantId, ':id' => $id]);
            }
        });
    }

    /** Replaces the groups a listing uses, in this order. */
    public function setForListing(int $tenantId, int $listingId, string $currency, mixed $groupIds): void
    {
        if (!is_array($groupIds) || !array_is_list($groupIds) || count($groupIds) > self::MAX_GROUPS || count(array_unique($groupIds, SORT_REGULAR)) !== count($groupIds)) {
            throw CatalogueRejectedException::field('addon_group_ids', 'addon_group_ids is a list of at most ' . self::MAX_GROUPS . ' different add-on groups', code: 'addons_many', values: ['max' => self::MAX_GROUPS]);
        }
        $groups = array_column($this->list($tenantId), null, 'id');
        foreach ($groupIds as $id) {
            $group = is_int($id) ? $groups[$id] ?? null : null;
            if ($group === null) {
                throw CatalogueRejectedException::field('addon_group_ids', 'There are no such add-ons here', code: 'addons_gone');
            }
            if ($group['currency'] !== $currency) {
                throw CatalogueRejectedException::field('addon_group_ids', 'These add-ons are priced in ' . $group['currency'] . ' and this is sold in ' . $currency, code: 'addons_currency', values: ['theirs' => (string) $group['currency'], 'ours' => $currency]);
            }
        }
        $this->db->run('DELETE FROM cat_listing_groups WHERE tenant_id = :tenant_id AND listing_id = :listing', [':tenant_id' => $tenantId, ':listing' => $listingId]);
        foreach ($groupIds as $at => $id) {
            $this->db->run(
                'INSERT INTO cat_listing_groups (tenant_id, listing_id, group_id, position) VALUES (:tenant_id, :listing, :group, :at)',
                [':tenant_id' => $tenantId, ':listing' => $listingId, ':group' => $id, ':at' => $at]
            );
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $choices = [];
        foreach ($this->db->all(
            'SELECT a.*, u.decimals AS unit_decimals, u.code AS unit_code FROM cat_addons a
               LEFT JOIN inv_variants v ON v.tenant_id = a.tenant_id AND v.id = a.variant_id
               LEFT JOIN inv_items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
               LEFT JOIN inv_units u ON u.tenant_id = i.tenant_id AND u.id = i.base_unit_id
              WHERE a.tenant_id = :tenant_id ORDER BY a.group_id, a.position, a.id',
            [':tenant_id' => $tenantId]
        ) as $a) {
            $variant = InventoryDb::int($a['variant_id']);
            $choices[(int) $a['group_id']][] = [
                'id' => (int) $a['id'],
                'name' => LocalizedText::decode($a['names']),
                'price_minor' => (int) $a['price_minor'],
                'variant_id' => $variant,
                'variant_quantity' => $variant === null ? null : (new Quantity((int) $a['variant_steps'], (int) $a['unit_decimals']))->toDecimal(),
                'variant_unit' => $variant === null ? null : (string) $a['unit_code'],
                'is_default' => DbBool::of($a['is_default']),
                'available' => DbBool::of($a['available']),
            ];
        }

        return array_map(static fn (array $g): array => [
            'id' => (int) $g['id'],
            'name' => LocalizedText::decode($g['names']),
            'currency' => (string) $g['currency'],
            'min_choices' => (int) $g['min_choices'],
            'max_choices' => InventoryDb::int($g['max_choices']),
            'choices' => $choices[(int) $g['id']] ?? [],
            'used_by' => (int) $g['used_by'],
        ], $rows);
    }

    /**
     * @param list<int> $had the choices the group has now
     * @return list<array{id: ?int, name: array<string, string>, price_minor: int, variant_id: ?int, variant_steps: ?int, is_default: bool, available: bool}>
     */
    private function choices(int $tenantId, mixed $raw, array $had): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::MAX_CHOICES) {
            throw CatalogueRejectedException::field('choices', 'choices is a list of 1 to ' . self::MAX_CHOICES, code: 'choices_many', values: ['max' => self::MAX_CHOICES]);
        }
        $out = [];
        $seen = [];
        foreach ($raw as $c) {
            if (!is_array($c)) {
                throw CatalogueRejectedException::field('choices', 'Each choice is an object with a name');
            }
            $id = $c['id'] ?? null;
            if ($id !== null && (!in_array($id, $had, true) || isset($seen[$id]))) {
                throw CatalogueRejectedException::field('choices', 'A choice with an id is one this group has, once', code: 'choice_gone');
            }
            if ($id !== null) {
                $seen[$id] = true;
            }
            $price = $c['price_minor'] ?? 0;
            if (!is_int($price) || $price < 0 || $price > Listings::MAX_PRICE) {
                throw CatalogueRejectedException::field('choices', 'price_minor is a whole number from 0', code: 'price_wrong');
            }
            $default = $c['is_default'] ?? false;
            $available = $c['available'] ?? true;
            if (!is_bool($default) || !is_bool($available)) {
                throw CatalogueRejectedException::field('choices', 'is_default and available are true or false');
            }
            $out[] = [
                'id' => $id, 'name' => CatalogueRejectedException::text($c['name'] ?? null, 'choices', 100), 'price_minor' => $price,
            ] + $this->stock($tenantId, $c) + ['is_default' => $default, 'available' => $available];
        }

        return $out;
    }

    /**
     * @param array<mixed> $choice
     * @return array{variant_id: ?int, variant_steps: ?int}
     */
    private function stock(int $tenantId, array $choice): array
    {
        $variantId = $choice['variant_id'] ?? null;
        if ($variantId === null) {
            return ['variant_id' => null, 'variant_steps' => null];
        }
        $found = is_int($variantId) ? $this->items->variantForStock($tenantId, $variantId) : null;
        if ($found === null) {
            throw CatalogueRejectedException::field('choices', 'There is no such item here to take from stock', code: 'stock_item_gone');
        }
        $quantity = $choice['variant_quantity'] ?? '1';
        try {
            $steps = Quantity::parse(is_string($quantity) || is_int($quantity) ? (string) $quantity : '', (int) $found['unit']['decimals'])->steps;
        } catch (\InvalidArgumentException $e) {
            throw CatalogueRejectedException::field('choices', $e->getMessage(), code: 'quantity_decimals', values: ['limit' => (int) $found['unit']['decimals']]);
        }
        if ($steps <= 0) {
            throw CatalogueRejectedException::field('choices', 'variant_quantity is more than 0', code: 'quantity_zero');
        }

        return ['variant_id' => $variantId, 'variant_steps' => $steps];
    }

    /**
     * @param list<array{id: ?int, name: array<string, string>, price_minor: int, variant_id: ?int, variant_steps: ?int, is_default: bool, available: bool}> $choices
     * @param list<int> $had
     */
    private function writeChoices(int $tenantId, int $groupId, array $choices, array $had): void
    {
        foreach (array_diff($had, array_column($choices, 'id')) as $gone) {
            $this->db->run('DELETE FROM cat_addons WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $gone]);
        }
        foreach ($choices as $at => $c) {
            $values = [
                ':tenant_id' => $tenantId, ':group' => $groupId, ':name' => LocalizedText::resolve($c['name'], 'en'), ':names' => LocalizedText::encode($c['name']),
                ':price' => $c['price_minor'], ':variant' => $c['variant_id'], ':steps' => $c['variant_steps'],
                ':is_default' => $c['is_default'], ':available' => $c['available'], ':at' => $at,
            ];
            if ($c['id'] === null) {
                $this->db->run(
                    'INSERT INTO cat_addons (tenant_id, group_id, name, names, price_minor, variant_id, variant_steps, is_default, available, position)
                     VALUES (:tenant_id, :group, :name, :names, :price, :variant, :steps, :is_default, :available, :at)',
                    $values
                );
                continue;
            }
            $this->db->run(
                'UPDATE cat_addons SET name = :name, names = :names, price_minor = :price, variant_id = :variant, variant_steps = :steps,
                        is_default = :is_default, available = :available, position = :at
                  WHERE tenant_id = :tenant_id AND group_id = :group AND id = :id',
                $values + [':id' => $c['id']]
            );
        }
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: int, 1: ?int}
     */
    private static function limits(array $input, int $min, ?int $max, int $choices): array
    {
        $min = $input['min_choices'] ?? $min;
        $max = array_key_exists('max_choices', $input) ? $input['max_choices'] : $max;
        if (!is_int($min) || $min < 0 || $min > $choices) {
            throw CatalogueRejectedException::field('min_choices', 'min_choices is from 0 to how many choices there are', code: 'fewest_choices', values: ['max' => $choices]);
        }
        if ($max !== null && (!is_int($max) || $max < max(1, $min))) {
            throw CatalogueRejectedException::field('max_choices', 'max_choices is at least 1 and not less than min_choices; leave it out for no limit', code: 'most_choices');
        }

        return [$min, $max];
    }
}
