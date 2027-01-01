<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\FeedPage;
use Whity\Core\Report\Feed\FeedQuery;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Items`: what the workspace sells and buys, one row per variant, so it joins
 * the `item_id` of `InvoiceLines` and `BillLines` (WHIT-1554, design section
 * 43 §4.2). An item with no options has one variant. `product_id` groups the
 * variants of one item.
 *
 * Gated on `inventory:read`; `purchase_price` is empty for a reader without
 * `purchases:read`. Prices are the variant's own, or its item's.
 * Archived ones stay, marked.
 */
final class ItemsDataset extends SqlFeedDataset
{
    private const CHANGED = 'CASE WHEN i.updated_at > v.updated_at THEN i.updated_at ELSE v.updated_at END';

    public function entitySet(): string
    {
        return 'Items';
    }

    public function entityType(): string
    {
        return 'Item';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::INVENTORY_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Items', 'ar' => 'الأصناف'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Item', 'الصنف', 'v.id'),
            FeedColumn::string('sku', 'SKU', 'رمز الصنف', 'v.sku', true),
            FeedColumn::int('product_id', 'Product', 'المنتج', 'v.item_id', true),
            FeedColumn::string('item_name', 'Name', 'الاسم'),
            FeedColumn::string('kind', 'Kind', 'النوع', 'i.kind', true),
            FeedColumn::int('category_id', 'Category', 'الفئة', 'i.category_id', true),
            FeedColumn::string('category_name', 'Category name', 'اسم الفئة'),
            FeedColumn::string('currency', 'Currency', 'العملة', 'i.currency', true),
            FeedColumn::decimal('sale_price', 'Sale price', 'سعر البيع'),
            FeedColumn::decimal('purchase_price', 'Purchase price', 'سعر الشراء'),
            FeedColumn::string('tax_category', 'Tax category', 'فئة الضريبة', 'i.tax_category', true),
            FeedColumn::string('tracking', 'Tracking', 'التتبع'),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشف'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed(self::CHANGED),
            FeedColumn::deleted(),
        ];
    }

    public function page(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, FeedQuery $query): FeedPage
    {
        $page = parent::page($tenantId, $callerId, $hasPermission, $reachesOu, $query);
        if ($hasPermission(CorePermissions::PURCHASES_READ)) {
            return $page;
        }

        return new FeedPage(array_map(
            static fn (array $row): array => array_key_exists('purchase_price', $row) ? array_replace($row, ['purchase_price' => null]) : $row,
            $page->rows
        ), $page->next);
    }

    protected function baseQuery(): string
    {
        return 'SELECT v.id AS __key, ' . self::CHANGED . ' AS __changed, v.id, v.sku, v.item_id, i.name, i.kind, i.category_id,
                       c.name AS category_name, i.currency, COALESCE(v.sale_price_minor, i.sale_price_minor) AS sale_price_minor,
                       COALESCE(v.purchase_price_minor, i.purchase_price_minor) AS purchase_price_minor, i.tax_category, i.tracking,
                       COALESCE(v.archived_at, i.archived_at) AS archived_at, v.created_at
                  FROM inv_variants v
                  JOIN inv_items i ON i.id = v.item_id AND i.tenant_id = v.tenant_id
                  LEFT JOIN inv_categories c ON c.id = i.category_id AND c.tenant_id = i.tenant_id
                 WHERE v.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'sku' => self::text($row['sku']),
            'product_id' => self::int($row['item_id']),
            'item_name' => self::text($row['name']),
            'kind' => self::text($row['kind']),
            'category_id' => self::int($row['category_id']),
            'category_name' => self::text($row['category_name']),
            'currency' => self::text($currency),
            'sale_price' => self::money($row['sale_price_minor'], $currency),
            'purchase_price' => self::money($row['purchase_price_minor'], $currency),
            'tax_category' => self::text($row['tax_category']),
            'tracking' => self::text($row['tracking']),
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
