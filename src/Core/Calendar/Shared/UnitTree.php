<?php

declare(strict_types=1);

namespace Whity\Core\Calendar\Shared;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Ou\OuSubtree;

/**
 * One workspace's units as `(id, parent_id)`, read once, for the shared
 * calendars' two walks (WHIT-1565, design section 49 §3 and §5):
 *
 * - UP from a unit, for closures: a faculty's closure closes each department
 *   below it, so a department is closed when it or any unit above it is;
 * - UP from a reach, for seeing: a faculty's events show to its departments.
 *
 * The downward walk stays {@see OuSubtree}'s. Bounded by its depth, so a cycle
 * in bad data ends instead of looping. TENANT-OWNED: the read binds `tenant_id`.
 */
final class UnitTree
{
    /** @param array<int, ?int> $parents unit id => parent id */
    private function __construct(private readonly array $parents)
    {
    }

    public static function of(InventoryDb $db, int $tenantId): self
    {
        $parents = [];
        foreach ($db->all('SELECT id, parent_id FROM organizational_units WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]) as $row) {
            $parents[(int) $row['id']] = InventoryDb::int($row['parent_id']);
        }

        return new self($parents);
    }

    public function has(int $unitId): bool
    {
        return array_key_exists($unitId, $this->parents);
    }

    /**
     * The unit and every unit above it, nearest first. Empty for a unit that
     * is not this workspace's.
     *
     * @return list<int>
     */
    public function upFrom(int $unitId): array
    {
        $out = [];
        $at = $this->has($unitId) ? $unitId : null;
        for ($depth = 0; $at !== null && $depth < OuSubtree::MAX_DEPTH && !in_array($at, $out, true); $depth++) {
            $out[] = $at;
            $at = $this->parents[$at] ?? null;
        }

        return $out;
    }

    /**
     * Every unit of the given ones and every unit above any of them.
     *
     * @param list<int> $unitIds
     * @return list<int>
     */
    public function withAncestors(array $unitIds): array
    {
        $out = [];
        foreach ($unitIds as $id) {
            foreach ($this->upFrom($id) as $up) {
                $out[$up] = true;
            }
        }

        return array_keys($out);
    }

    /** @return list<int> */
    public function all(): array
    {
        return array_keys($this->parents);
    }
}
