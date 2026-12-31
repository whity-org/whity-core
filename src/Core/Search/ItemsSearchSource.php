<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\RBAC\CorePermissions;

/**
 * Inventory items in search and ⌘K (WHIT-1232): names in every language,
 * folded the Arabic way, and SKUs. A barcode typed or scanned exactly finds
 * its item too.
 */
final class ItemsSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'item';
    }

    public function label(): array
    {
        return ['en' => 'Items', 'ar' => 'الأصناف'];
    }

    public function permission(): string
    {
        return CorePermissions::INVENTORY_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        // ', ' keeps the SKUs apart; both engines have one of the two.
        $together = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? "STRING_AGG(v.sku, ', ' ORDER BY v.sku)" : "GROUP_CONCAT(v.sku, ', ')";

        return new SearchableRecords(
            'item',
            'inv_items i',
            'i.id',
            [
                // The name in every language, as JSON.
                'names' => ['i.names', SearchableRecords::TITLE, true],
                'name'  => ['i.name', SearchableRecords::TITLE],
                'skus'  => ["(SELECT {$together} FROM inv_variants v WHERE v.tenant_id = i.tenant_id AND v.item_id = i.id)", SearchableRecords::SUBTITLE],
            ],
            'i.tenant_id = :tenant_id AND i.archived_at IS NULL',
            [':tenant_id' => $context->tenantId],
            static fn (array $row): SearchHit => new SearchHit(
                'item',
                (string) $row['id'],
                (string) $row['name'],
                isset($row['sku']) ? (string) $row['sku'] : null,
                '/inventory/items/' . $row['id'],
            ),
            also: ['sku' => '(SELECT MIN(v.sku) FROM inv_variants v WHERE v.tenant_id = i.tenant_id AND v.item_id = i.id)'],
            links: ['skus' => new SearchLink('inv_variants', 'sku', 'item_id', ['i.id'])],
            table: ['inv_items', 'i'],
        );
    }
}
