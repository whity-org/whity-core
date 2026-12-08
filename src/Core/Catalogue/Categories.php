<?php

declare(strict_types=1);

namespace Whity\Core\Catalogue;

use Whity\Core\i18n\LocalizedText;
use Whity\Core\Inventory\InventoryDb;

/**
 * The sections of a menu, in the order customers read them (WHIT-1520, design
 * section 45 §6.1). Deleting one keeps its listings, without a section.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Categories
{
    public function __construct(private readonly InventoryDb $db)
    {
    }

    /** @return list<array{id: int, name: array<string, string>, position: int, listing_count: int}> */
    public function list(int $tenantId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => LocalizedText::decode($r['names']),
            'position' => (int) $r['position'],
            'listing_count' => (int) $r['listing_count'],
        ], $this->db->all(
            'SELECT c.id, c.names, c.position,
                    (SELECT COUNT(*) FROM cat_listings l WHERE l.tenant_id = c.tenant_id AND l.category_id = c.id AND l.archived_at IS NULL) AS listing_count
               FROM cat_categories c WHERE c.tenant_id = :tenant_id ORDER BY c.position, c.id',
            [':tenant_id' => $tenantId]
        ));
    }

    /**
     * @param array<string, mixed> $input `name`
     * @return array<string, mixed>
     */
    public function create(int $tenantId, array $input): array
    {
        $name = CatalogueRejectedException::text($input['name'] ?? null, 'name', 100);
        $id = $this->db->insert(
            'INSERT INTO cat_categories (tenant_id, name, names, position)
             VALUES (:tenant_id, :name, :names, (SELECT COALESCE(MAX(position), -1) + 1 FROM cat_categories WHERE tenant_id = :tenant_id))',
            [':tenant_id' => $tenantId, ':name' => LocalizedText::resolve($name, 'en'), ':names' => LocalizedText::encode($name)]
        );

        return $this->get($tenantId, $id);
    }

    /**
     * @param array<string, mixed> $input `name`, `position`
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, array $input): array
    {
        $this->get($tenantId, $id);
        $name = array_key_exists('name', $input) ? CatalogueRejectedException::text($input['name'], 'name', 100) : null;
        $position = array_key_exists('position', $input) ? Positions::of($input['position']) : null;
        $this->db->transaction(function () use ($tenantId, $id, $name, $position): void {
            if ($name !== null) {
                $this->db->run(
                    'UPDATE cat_categories SET name = :name, names = :names, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id',
                    [':tenant_id' => $tenantId, ':id' => $id, ':name' => LocalizedText::resolve($name, 'en'), ':names' => LocalizedText::encode($name)]
                );
            }
            if ($position !== null) {
                $ids = array_map(static fn (array $r): int => $r['id'], $this->list($tenantId));
                foreach (Positions::moved($ids, $id, $position) as $at => $one) {
                    $this->db->run('UPDATE cat_categories SET position = :at WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $one, ':at' => $at]);
                }
            }
        });

        return $this->get($tenantId, $id);
    }

    public function delete(int $tenantId, int $id): void
    {
        $this->get($tenantId, $id);
        // Said here and not left to the foreign key, which SQLite only keeps when told to.
        $this->db->transaction(function () use ($tenantId, $id): void {
            $this->db->run('UPDATE cat_listings SET category_id = NULL WHERE tenant_id = :tenant_id AND category_id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
            $this->db->run('DELETE FROM cat_categories WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
        });
    }

    public function exists(int $tenantId, int $id): bool
    {
        return $this->db->one('SELECT id FROM cat_categories WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $id]) !== null;
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        foreach ($this->list($tenantId) as $category) {
            if ($category['id'] === $id) {
                return $category;
            }
        }

        throw CatalogueRejectedException::notFound('Section');
    }
}
