<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\CustomFields\CustomFieldService;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Hours\OpeningHours;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Text\SearchText;
use Whity\Sdk\Catalogue\CatalogueRejected;
use Whity\Sdk\Catalogue\Listing;
use Whity\Sdk\Catalogue\ListingPricing;
use Whity\Sdk\Catalogue\PriceCalculator;
use Whity\Sdk\Catalogue\PricedListing;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Inventory\Quantity;

/**
 * What a workspace sells (WHIT-1520, design section 45 §6.1, register MK.9).
 *
 * A LISTING makes one inventory item sellable: a price, a place on the menu,
 * photos, add-ons, its own words if it needs any, and a state. Stock, units,
 * SKUs and costs stay in inventory, and a listing with no name of its own
 * says the item's, so nothing is kept twice.
 *
 * - An item with several variants (sizes) is one listing with a choice, each
 *   at its own price when it has one in the listing's currency.
 * - The currency is chosen once, when the listing is made.
 * - The STATE changes only through {@see \Whity\Core\States\StateMachines}
 *   ({@see ListingSubject}): draft, live, sold out, hidden.
 * - A PLUGIN'S PRICING RULE can take the place of price times quantity. With
 *   its plugin off the listing is not on sale.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Listings
{
    public const RECORD_TYPE = 'listing';
    public const SELL_BY = ['unit', 'weight'];
    public const WHEN_OUT = ['ask', 'similar', 'refund'];
    public const MAX_PRICE = 100_000_000_000;
    public const MAX_PER_PAGE = 200;

    /** The keys a listing already uses, which the workspace's own fields may not take. */
    public const RESERVED_KEYS = ['id', 'item', 'item_id', 'variant', 'variant_id', 'name', 'description', 'price', 'price_minor', 'currency',
        'tax_code', 'status', 'sell_by', 'category', 'category_id', 'media', 'photos', 'addon_groups', 'fields', 'unit', 'hours'];

    private const FROM = 'FROM cat_listings l
        JOIN inv_items i ON i.tenant_id = l.tenant_id AND i.id = l.item_id
        LEFT JOIN cat_categories c ON c.tenant_id = l.tenant_id AND c.id = l.category_id';

    /**
     * @param \Closure(int): list<ListingPricing> $pricing what the plugins that are on in a workspace add
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly ItemService $items,
        private readonly Categories $categories,
        private readonly AddOns $addOns,
        private readonly ListingMedia $media,
        private readonly OpeningHours $hours,
        private readonly \Closure $pricing,
        private readonly ?CustomFieldService $customFields = null,
        private readonly ?HookManager $hooks = null,
    ) {
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * In the menu's order.
     *
     * @param array{q?: ?string, status?: ?string, category_id?: ?int, on_menu?: bool} $filter
     * @return array{data: list<array<string, mixed>>, total: int}
     */
    public function list(int $tenantId, array $filter, int $limit, int $offset): array
    {
        $where = 'l.archived_at IS NULL';
        $params = [':tenant_id' => $tenantId];
        if (($filter['status'] ?? null) !== null) {
            $where .= ' AND l.status = :status';
            $params[':status'] = $filter['status'];
        }
        if ($filter['on_menu'] ?? false) {
            $where .= " AND l.status IN ('live', 'sold_out') AND i.archived_at IS NULL";
        }
        if (($filter['category_id'] ?? null) !== null) {
            $where .= ' AND l.category_id = :category_id';
            $params[':category_id'] = $filter['category_id'];
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $where .= ' AND ' . SearchText::sqlFold('COALESCE(l.names, i.names)') . " LIKE :pattern ESCAPE '\\'";
            $params[':pattern'] = SearchText::containsPattern(SearchText::fold($q));
        }
        $total = (int) $this->db->run('SELECT COUNT(*) ' . self::FROM . ' WHERE l.tenant_id = :tenant_id AND ' . $where, $params)->fetchColumn();
        $rows = $this->db->all(
            'SELECT l.* ' . self::FROM . ' WHERE l.tenant_id = :tenant_id AND ' . $where . '
              ORDER BY CASE WHEN c.id IS NULL THEN 1 ELSE 0 END, c.position, c.id, l.position, l.id LIMIT :limit OFFSET :offset',
            $params + [':limit' => max(1, min(self::MAX_PER_PAGE, $limit)), ':offset' => max(0, $offset)]
        );

        return ['data' => $this->present($tenantId, $rows), 'total' => $total];
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, int $id): array
    {
        return $this->present($tenantId, [$this->row($tenantId, $id)])[0];
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->db->one('SELECT id FROM cat_listings WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL', [':tenant_id' => $tenantId, ':id' => $id]) !== null;
    }

    /**
     * The other ways to price people may choose here.
     *
     * @return list<array{key: string, label: array<string, string>}>
     */
    public function pricingRules(int $tenantId): array
    {
        return array_map(static fn (ListingPricing $r): array => ['key' => $r->key(), 'label' => $r->label()], ($this->pricing)($tenantId));
    }

    /**
     * What a choice costs now, with everything a customer must answer.
     *
     * @param list<int> $addOnIds
     * @param array<string, mixed> $options
     * @throws CatalogueRejected
     * @throws CatalogueRejectedException 404
     */
    public function price(int $tenantId, int $id, string $quantity, array $addOnIds = [], ?int $variantId = null, array $options = [], ?\DateTimeImmutable $at = null): PricedListing
    {
        $at ??= new \DateTimeImmutable();
        $row = $this->show($tenantId, $id);
        $listing = Listing::fromArray($row);
        $priced = PriceCalculator::price(
            $listing,
            $row['unit']['decimals'],
            $row['default_variant_id'],
            $quantity,
            $addOnIds,
            $variantId,
            $options,
            $this->rule($tenantId, $listing->pricingKey),
            $at,
        );
        if (!$row['sellable']) {
            throw new CatalogueRejected('This isn\'t on sale.', 409, null, CatalogueRejected::NOT_ON_SALE);
        }
        if (!$this->hours->ofListings($tenantId, [$id])[$id]->isOpen($at)) {
            throw new CatalogueRejected('This isn\'t sold at this time.', 409, null, CatalogueRejected::NOT_ON_SALE);
        }

        return $priced;
    }

    // ── writing ──────────────────────────────────────────────────────────

    /**
     * A new listing is a draft. Without an `item_id` the item is made too, as
     * something the business makes itself, for someone who may change items.
     *
     * @param array<string, mixed> $input `item_id` or `name`, `variant_id`, `description`, `price_minor`, `currency`, `tax_code`, `sell_by`,
     *                                    `min_quantity`, `max_quantity`, `when_out`, `pricing_key`, `category_id`, `addon_group_ids`, `fields`
     * @param callable(string): bool $hasPermission the person's
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $input, ?int $actor, callable $hasPermission, ?string $ownerPlugin = null): array
    {
        $id = $this->db->transaction(function () use ($tenantId, $input, $actor, $hasPermission, $ownerPlugin): int {
            if (($input['item_id'] ?? null) === null) {
                $item = $this->makeItem($tenantId, $input, $actor, $hasPermission);
                unset($input['name']);
            } else {
                $item = $this->item($tenantId, $input['item_id']);
            }
            $variantId = $this->variant($item, $input['variant_id'] ?? null);
            $itemCurrency = $item['currency'] ?? $this->items->currencyFor($tenantId);
            $currency = $input['currency'] ?? $itemCurrency;
            $input['price_minor'] ??= ($currency === $itemCurrency ? $this->priceOf($item, $variantId) : null) ?? throw CatalogueRejectedException::field('price_minor', 'What does it cost?', code: 'price_needed');
            if (!is_string($currency) || preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
                throw CatalogueRejectedException::field('currency', 'currency is a 3-letter code such as USD or JOD', code: 'currency_invalid');
            }
            $values = $this->values($tenantId, $input, $item, ['sell_by' => 'unit']) + [
                'names' => null, 'description' => null, 'tax_code' => (string) $item['tax_category'], 'sell_by' => 'unit', 'min_steps' => null,
                'max_steps' => null, 'when_out' => 'ask', 'pricing_key' => null, 'category_id' => null,
            ];
            $id = $this->db->insert(
                'INSERT INTO cat_listings (tenant_id, item_id, variant_id, names, description, price_minor, currency, tax_code, sell_by, min_steps, max_steps,
                        when_out, pricing_key, category_id, position, created_by_profile_id, owner_plugin)
                 VALUES (:tenant_id, :item_id, :variant_id, :names, :description, :price_minor, :currency, :tax_code, :sell_by, :min_steps, :max_steps,
                        :when_out, :pricing_key, :category_id, :position, :actor, :owner_plugin)',
                self::bound($values) + [
                    ':tenant_id' => $tenantId, ':item_id' => $item['id'], ':variant_id' => $variantId, ':currency' => $currency,
                    ':position' => count($this->inSection($tenantId, $values['category_id'])), ':actor' => $actor, ':owner_plugin' => $ownerPlugin,
                ]
            );
            if (array_key_exists('addon_group_ids', $input)) {
                $this->addOns->setForListing($tenantId, $id, $currency, $input['addon_group_ids']);
            }
            $this->customFields?->write($tenantId, self::RECORD_TYPE, $id, $input['fields'] ?? [], $hasPermission, true);

            return $id;
        });

        return $this->show($tenantId, $id);
    }

    /**
     * Fields left out keep their value; `name` and `description` of null go
     * back to the item's. `position` puts it at that place in its section.
     *
     * @param array<string, mixed> $input
     * @param callable(string): bool $hasPermission
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $input, callable $hasPermission): array
    {
        $row = $this->row($tenantId, $id);
        if (array_key_exists('currency', $input) && $input['currency'] !== $row['currency']) {
            throw CatalogueRejectedException::field('currency', 'A listing keeps its currency; make a new one to sell in another', code: 'currency_kept');
        }
        if (array_key_exists('status', $input) && $input['status'] !== $row['status']) {
            throw CatalogueRejectedException::field('status', 'Putting it on sale, hiding it and marking it sold out are steps of their own');
        }
        $values = $this->values($tenantId, $input, $this->item($tenantId, (int) $row['item_id'], true), $row);
        $position = array_key_exists('position', $input) ? Positions::of($input['position']) : null;
        $was = InventoryDb::int($row['category_id']);
        $category = array_key_exists('category_id', $values) ? InventoryDb::int($values['category_id']) : $was;
        if ($category !== $was) {
            $position ??= count($this->inSection($tenantId, $category));
        }
        $this->db->transaction(function () use ($tenantId, $id, $row, $input, $values, $position, $category, $hasPermission): void {
            $sets = implode('', array_map(static fn (string $column): string => $column . ' = :' . $column . ', ', array_keys($values)));
            $this->db->run(
                'UPDATE cat_listings SET ' . $sets . 'updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id',
                self::bound($values) + [':tenant_id' => $tenantId, ':id' => $id]
            );
            if ($position !== null) {
                foreach (Positions::moved($this->inSection($tenantId, $category), $id, $position) as $at => $one) {
                    $this->db->run('UPDATE cat_listings SET position = :at WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $one, ':at' => $at]);
                }
            }
            if (array_key_exists('addon_group_ids', $input)) {
                $this->addOns->setForListing($tenantId, $id, (string) $row['currency'], $input['addon_group_ids']);
            }
            if (array_key_exists('fields', $input)) {
                $this->customFields?->write($tenantId, self::RECORD_TYPE, $id, $input['fields'], $hasPermission, false);
            }
        });

        return $this->show($tenantId, $id);
    }

    /** Takes it off the menu for good. The item, and what was sold, stay. */
    public function delete(int $tenantId, int $id): void
    {
        $this->row($tenantId, $id);
        $this->db->run('UPDATE cat_listings SET archived_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    /**
     * Says that something new is on sale, whoever put it there. Listens to
     * {@see Events::CATALOGUE_LISTING_TRANSITIONED}.
     *
     * @param array<string, mixed> $data
     */
    public function onTransitioned(array $data): void
    {
        if (($data['to'] ?? null) !== Listing::LIVE || ($data['from'] ?? null) === Listing::SOLD_OUT || $this->hooks === null) {
            return;
        }
        $told = array_intersect_key($data, array_flip(['tenant_id', 'id', 'item_id', 'platform_id', 'acting_profile_id', 'agent_id']));
        try {
            $this->hooks->dispatch(Events::CATALOGUE_LISTING_PUBLISHED, $told);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[Catalogue] a listener to ' . Events::CATALOGUE_LISTING_PUBLISHED . ' failed', $e);
        }
        $this->hooks->dispatchAsync(Events::CATALOGUE_LISTING_PUBLISHED_ASYNC, $told);
    }

    // ── inside ───────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function row(int $tenantId, int $id): array
    {
        return $this->db->one('SELECT * FROM cat_listings WHERE tenant_id = :tenant_id AND id = :id AND archived_at IS NULL', [':tenant_id' => $tenantId, ':id' => $id])
            ?? throw CatalogueRejectedException::notFound('Listing');
    }

    private function rule(int $tenantId, ?string $key): ?ListingPricing
    {
        foreach ($key === null ? [] : ($this->pricing)($tenantId) as $rule) {
            if ($rule->key() === $key) {
                return $rule;
            }
        }

        return null;
    }

    /** @return list<int> the listings of one section, or of none, in order */
    private function inSection(int $tenantId, int|string|null $categoryId): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->db->all(
            'SELECT id FROM cat_listings WHERE tenant_id = :tenant_id AND archived_at IS NULL AND COALESCE(category_id, 0) = :category_id ORDER BY position, id',
            [':tenant_id' => $tenantId, ':category_id' => (int) $categoryId]
        ));
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(string): bool $hasPermission
     * @return array<string, mixed>
     */
    private function makeItem(int $tenantId, array $input, ?int $actor, callable $hasPermission): array
    {
        if (($input['name'] ?? null) === null) {
            throw CatalogueRejectedException::field('name', 'What is it called?', code: 'name_needed');
        }
        if (!$hasPermission(CorePermissions::INVENTORY_WRITE)) {
            throw new CatalogueRejectedException('You can sell items that are already there, but not add new ones. Ask someone who keeps the items.', 403, ['field' => 'item_id', 'code' => 'needs_items']);
        }

        return $this->items->create($tenantId, array_filter([
            'name' => $input['name'], 'kind' => 'made', 'unit' => $input['unit'] ?? null,
            'sale_price_minor' => $input['price_minor'] ?? null, 'currency' => $input['currency'] ?? null,
        ], static fn (mixed $v): bool => $v !== null), $actor, $hasPermission);
    }

    /** @return array<string, mixed> */
    private function item(int $tenantId, mixed $itemId, bool $withArchived = false): array
    {
        $item = is_int($itemId) ? $this->items->byIds($tenantId, [$itemId])[$itemId] ?? null : null;
        if ($item === null || ($item['archived'] && !$withArchived)) {
            throw CatalogueRejectedException::field('item_id', 'There is no such item here', code: 'item_gone');
        }

        return $item;
    }

    /** @param array<string, mixed> $item */
    private function variant(array $item, mixed $variantId): ?int
    {
        if ($variantId !== null && !in_array($variantId, array_column(self::liveVariants($item), 'id'), true)) {
            throw CatalogueRejectedException::field('variant_id', 'This item has no such variant', code: 'variant_gone');
        }

        return $variantId;
    }

    /** @param array<string, mixed> $item */
    private function priceOf(array $item, ?int $variantId): ?int
    {
        return array_column($item['variants'], 'sale_price_minor', 'id')[$variantId ?? 0] ?? $item['sale_price_minor'];
    }

    /**
     * The checked values of what was sent, by column.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $item
     * @param array<string, mixed> $row the listing as it is
     * @return array<string, int|string|null>
     */
    private function values(int $tenantId, array $input, array $item, array $row): array
    {
        $out = [];
        foreach (['name' => ['names', 200], 'description' => ['description', 4000]] as $field => [$column, $max]) {
            if (array_key_exists($field, $input)) {
                $text = CatalogueRejectedException::text($input[$field], $field, $max, false);
                $out[$column] = $text === [] ? null : LocalizedText::encode($text);
            }
        }
        if (array_key_exists('price_minor', $input)) {
            $price = $input['price_minor'];
            if (!is_int($price) || $price < 0 || $price > self::MAX_PRICE) {
                throw CatalogueRejectedException::field('price_minor', 'price_minor is a whole number from 0', code: 'price_wrong');
            }
            $out['price_minor'] = $price;
        }
        if (array_key_exists('tax_code', $input)) {
            $tax = $input['tax_code'] ?? '';
            if (!is_string($tax) || mb_strlen(trim($tax)) > 40) {
                throw CatalogueRejectedException::field('tax_code', 'tax_code is at most 40 characters', code: 'text_long', values: ['max' => 40]);
            }
            $out['tax_code'] = trim($tax);
        }
        foreach (['sell_by' => self::SELL_BY, 'when_out' => self::WHEN_OUT] as $field => $allowed) {
            if (array_key_exists($field, $input)) {
                if (!in_array($input[$field], $allowed, true)) {
                    throw CatalogueRejectedException::field($field, $field . ' is ' . implode(', ', $allowed));
                }
                $out[$field] = $input[$field];
            }
        }
        $out += $this->limits($input, (int) $item['base_unit']['decimals'], (string) $item['base_unit']['code'], (string) ($out['sell_by'] ?? $row['sell_by']), $row);
        if (array_key_exists('pricing_key', $input)) {
            $key = $input['pricing_key'];
            if ($key !== null && $key !== ($row['pricing_key'] ?? null) && (!is_string($key) || $this->rule($tenantId, $key) === null)) {
                throw CatalogueRejectedException::field('pricing_key', 'There is no such way to price here', code: 'pricing_gone');
            }
            $out['pricing_key'] = $key;
        }
        if (array_key_exists('category_id', $input)) {
            $category = $input['category_id'];
            if ($category !== null && (!is_int($category) || !$this->categories->exists($tenantId, $category))) {
                throw CatalogueRejectedException::field('category_id', 'There is no such section here', code: 'section_gone');
            }
            $out['category_id'] = $category;
        }

        return $out;
    }

    /**
     * The least and the most someone can buy at once.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $row
     * @return array<string, int|null>
     */
    private function limits(array $input, int $decimals, string $unit, string $sellBy, array $row): array
    {
        if ($sellBy === 'weight' && $decimals === 0) {
            throw CatalogueRejectedException::field('sell_by', 'The item is counted in ' . $unit . ', which can\'t be sold in parts', code: 'sold_whole_unit', values: ['unit' => $unit]);
        }
        $out = [];
        $limits = [];
        foreach (['min_quantity' => 'min_steps', 'max_quantity' => 'max_steps'] as $field => $column) {
            $limits[$field] = InventoryDb::int($row[$column] ?? null);
            if (array_key_exists($field, $input)) {
                $limits[$field] = $out[$column] = self::steps($input[$field], $field, $decimals);
            }
            if ($sellBy === 'unit' && $limits[$field] !== null && $limits[$field] % 10 ** $decimals !== 0) {
                throw CatalogueRejectedException::field($field, 'This is sold whole, so use a whole number', code: 'sold_whole');
            }
        }
        if ($limits['min_quantity'] !== null && $limits['max_quantity'] !== null && $limits['max_quantity'] < $limits['min_quantity']) {
            throw CatalogueRejectedException::field('max_quantity', 'The most can\'t be less than the least', code: 'most_under_least');
        }

        return $out;
    }

    private static function steps(mixed $value, string $field, int $decimals): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        try {
            $steps = Quantity::parse(is_string($value) || is_int($value) ? (string) $value : 'x', $decimals)->steps;
        } catch (\InvalidArgumentException $e) {
            throw CatalogueRejectedException::field($field, $e->getMessage(), code: 'quantity_decimals', values: ['limit' => $decimals]);
        }

        return $steps > 0 ? $steps : throw CatalogueRejectedException::field($field, $field . ' is more than 0', code: 'quantity_zero');
    }

    /**
     * @param array<string, int|string|null> $values
     * @return array<string, int|string|null>
     */
    private static function bound(array $values): array
    {
        $out = [];
        foreach ($values as $column => $value) {
            $out[':' . $column] = $value;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $item
     * @return list<array<string, mixed>>
     */
    private static function liveVariants(array $item): array
    {
        return array_values(array_filter($item['variants'], static fn (array $v): bool => !$v['archived']));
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
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $items = $this->items->byIds($tenantId, array_values(array_unique(array_map(static fn (array $r): int => (int) $r['item_id'], $rows))));
        $groups = $this->addOns->ofListings($tenantId, $ids);
        $media = $this->media->ofListings($tenantId, $ids);
        $fields = $this->customFields?->values($tenantId, self::RECORD_TYPE, $ids) ?? [];
        $rules = array_map(static fn (ListingPricing $r): string => $r->key(), ($this->pricing)($tenantId));
        $workspaceCurrency = $this->items->currencyFor($tenantId);

        return array_map(static function (array $row) use ($items, $groups, $media, $fields, $rules, $workspaceCurrency): array {
            $id = (int) $row['id'];
            $item = $items[(int) $row['item_id']];
            $currency = (string) $row['currency'];
            $price = (int) $row['price_minor'];
            $variantId = InventoryDb::int($row['variant_id']);
            $live = array_values(array_filter(self::liveVariants($item), static fn (array $v): bool => $variantId === null || $v['id'] === $variantId));
            $name = LocalizedText::decode($row['names']);
            $description = LocalizedText::decode($row['description']);
            $decimals = (int) $item['base_unit']['decimals'];
            $quantity = static fn (mixed $steps): ?string => $steps === null ? null : (new Quantity((int) $steps, $decimals))->toDecimal();

            return [
                'id' => $id,
                'item_id' => $item['id'],
                'item_name' => $item['names'],
                'variant_id' => $variantId,
                'name' => $name === [] ? $item['names'] : $name,
                'has_own_name' => $name !== [],
                'description' => $description !== [] || $item['description'] === ''
                    ? ($description === [] ? null : $description)
                    : [LocalizedText::guessLanguage($item['description']) => $item['description']],
                'has_own_description' => $description !== [],
                'price_minor' => $price,
                'currency' => $currency,
                'tax_code' => (string) $row['tax_code'],
                'status' => (string) $row['status'],
                'sell_by' => (string) $row['sell_by'],
                'unit' => ['code' => $item['base_unit']['code'], 'name' => $item['base_unit']['names'], 'decimals' => $decimals],
                'min_quantity' => $quantity($row['min_steps']),
                'max_quantity' => $quantity($row['max_steps']),
                'when_out' => (string) $row['when_out'],
                'pricing_key' => $row['pricing_key'] === null ? null : (string) $row['pricing_key'],
                'category_id' => InventoryDb::int($row['category_id']),
                'position' => (int) $row['position'],
                // What a customer picks from: more than one variant, each with its own price if it has one in this currency.
                'variants' => count($live) < 2 ? [] : array_map(static fn (array $v): array => [
                    'id' => $v['id'],
                    'options' => $v['options'],
                    'price_minor' => ($item['currency'] ?? $workspaceCurrency) === $currency ? $v['sale_price_minor'] ?? $price : $price,
                ], $live),
                'default_variant_id' => $live[0]['id'] ?? 0,
                'addon_groups' => $groups[$id],
                'media' => $media[$id],
                // False when inventory or a plugin took away what it needs: the menu then leaves it out.
                'sellable' => !$item['archived'] && $live !== [] && ($row['pricing_key'] === null || in_array($row['pricing_key'], $rules, true)),
                'on_hand' => $item['kind'] === 'stocked' ? $item['on_hand'] : null,
                'fields' => (object) ($fields[$id] ?? []),
                'published_at' => $row['published_at'],
                'created_at' => (string) $row['created_at'],
                'updated_at' => (string) $row['updated_at'],
            ];
        }, $rows);
    }
}
