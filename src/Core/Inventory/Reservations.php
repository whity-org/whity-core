<?php

declare(strict_types=1);

namespace Whity\Core\Inventory;

/**
 * Stock promised and not yet gone (WHIT-1584, design 31 §3.6, register
 * IV.13).
 *
 * A reservation holds base-unit steps of a variant at a place for a source
 * (a sales order line, a plugin's booking). Every change also moves
 * `inv_levels.reserved` on the place's lot-0 row in the same transaction, so
 * "available" (on hand − reserved) is always one read. Holding more than is
 * on hand is allowed, as stock may go below zero; the shortfall is reported,
 * never refused.
 *
 * A delivery uses what is held ({@see use()}); cancelling releases the rest
 * ({@see release()}). `quantity` is what is still held: it falls as it is
 * used, and the reservation is `used` at zero.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class Reservations
{
    public const STATUSES = ['active', 'used', 'released', 'expired'];

    public function __construct(private readonly InventoryDb $db)
    {
    }

    /** Holds `$steps` of a variant at a place for a source line; answers the reservation's id. */
    public function reserve(int $tenantId, int $variantId, int $locationId, int $steps, string $sourceType, int $sourceId, ?int $sourceLineId, ?int $actor = null): int
    {
        if ($steps <= 0) {
            throw InventoryRejectedException::field('quantity', 'Reserve more than 0');
        }

        return $this->db->transaction(function () use ($tenantId, $variantId, $locationId, $steps, $sourceType, $sourceId, $sourceLineId, $actor): int {
            $id = $this->db->insert(
                "INSERT INTO inv_reservations (tenant_id, variant_id, location_id, lot_id, quantity, source_type, source_id, source_line_id, status, created_by_profile_id)
                 VALUES (:tenant_id, :variant_id, :location_id, 0, :quantity, :source_type, :source_id, :source_line_id, 'active', :actor)",
                [
                    ':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId, ':quantity' => $steps,
                    ':source_type' => $sourceType, ':source_id' => $sourceId, ':source_line_id' => $sourceLineId, ':actor' => $actor,
                ]
            );
            $this->level($tenantId, $variantId, $locationId, $steps);

            return $id;
        });
    }

    /**
     * Uses up to `$steps` of what a source line holds, as stock leaves for it.
     *
     * @return int how much was held and is now used
     */
    public function use(int $tenantId, string $sourceType, int $sourceId, int $sourceLineId, int $steps): int
    {
        if ($steps <= 0) {
            return 0;
        }

        return $this->db->transaction(function () use ($tenantId, $sourceType, $sourceId, $sourceLineId, $steps): int {
            $used = 0;
            foreach ($this->active($tenantId, $sourceType, $sourceId, $sourceLineId) as $r) {
                if ($used >= $steps) {
                    break;
                }
                $take = min((int) $r['quantity'], $steps - $used);
                $left = (int) $r['quantity'] - $take;
                $this->db->run(
                    'UPDATE inv_reservations SET quantity = :left, status = :status, updated_at = CURRENT_TIMESTAMP
                      WHERE tenant_id = :tenant_id AND id = :id',
                    [':left' => $left, ':status' => $left === 0 ? 'used' : 'active', ':tenant_id' => $tenantId, ':id' => (int) $r['id']]
                );
                $this->level($tenantId, (int) $r['variant_id'], (int) $r['location_id'], -$take);
                $used += $take;
            }

            return $used;
        });
    }

    /**
     * Lets go of what a source (or one of its lines) still holds.
     *
     * @return int how much was let go, in steps, all variants together
     */
    public function release(int $tenantId, string $sourceType, int $sourceId, ?int $sourceLineId = null): int
    {
        return $this->db->transaction(function () use ($tenantId, $sourceType, $sourceId, $sourceLineId): int {
            $released = 0;
            foreach ($this->active($tenantId, $sourceType, $sourceId, $sourceLineId) as $r) {
                $this->db->run(
                    "UPDATE inv_reservations SET status = 'released', updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id",
                    [':tenant_id' => $tenantId, ':id' => (int) $r['id']]
                );
                $this->level($tenantId, (int) $r['variant_id'], (int) $r['location_id'], -(int) $r['quantity']);
                $released += (int) $r['quantity'];
            }

            return $released;
        });
    }

    /**
     * What a source still holds, by line.
     *
     * @return array<int, int> source line id => steps held
     */
    public function heldByLine(int $tenantId, string $sourceType, int $sourceId): array
    {
        $out = [];
        foreach ($this->active($tenantId, $sourceType, $sourceId, null) as $r) {
            $line = (int) ($r['source_line_id'] ?? 0);
            $out[$line] = ($out[$line] ?? 0) + (int) $r['quantity'];
        }

        return $out;
    }

    /**
     * Every active reservation of a variant at a place, newest first.
     *
     * @return list<array{id: int, quantity: int, source_type: string, source_id: int, source_line_id: ?int, created_at: string}>
     */
    public function forLevel(int $tenantId, int $variantId, int $locationId): array
    {
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'quantity' => (int) $r['quantity'], 'source_type' => (string) $r['source_type'],
            'source_id' => (int) $r['source_id'], 'source_line_id' => InventoryDb::int($r['source_line_id']), 'created_at' => (string) $r['created_at'],
        ], $this->db->all(
            "SELECT id, quantity, source_type, source_id, source_line_id, created_at FROM inv_reservations
              WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id AND status = 'active'
              ORDER BY id DESC",
            [':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId]
        ));
    }

    /**
     * Sets every level's reserved back to what the active reservations hold,
     * and answers what differed. Pairs with {@see StockLedger::rebuild()},
     * which leaves reserved alone.
     *
     * @return list<array{variant_id: int, location_id: int, was: int, is: int}>
     */
    public function rebuild(int $tenantId, bool $fix = true): array
    {
        $truth = [];
        foreach ($this->db->all(
            "SELECT variant_id, location_id, SUM(quantity) AS held FROM inv_reservations
              WHERE tenant_id = :tenant_id AND status = 'active' GROUP BY variant_id, location_id",
            [':tenant_id' => $tenantId]
        ) as $r) {
            $truth[(int) $r['variant_id'] . ':' . (int) $r['location_id']] = (int) $r['held'];
        }
        $stored = [];
        foreach ($this->db->all(
            'SELECT variant_id, location_id, SUM(reserved) AS reserved FROM inv_levels WHERE tenant_id = :tenant_id GROUP BY variant_id, location_id',
            [':tenant_id' => $tenantId]
        ) as $r) {
            $stored[(int) $r['variant_id'] . ':' . (int) $r['location_id']] = (int) $r['reserved'];
        }
        $diffs = [];
        foreach (array_unique(array_merge(array_keys($truth), array_keys($stored))) as $k) {
            $is = $truth[$k] ?? 0;
            $was = $stored[$k] ?? 0;
            if ($is === $was) {
                continue;
            }
            [$variant, $place] = array_map('intval', explode(':', (string) $k));
            $diffs[] = ['variant_id' => $variant, 'location_id' => $place, 'was' => $was, 'is' => $is];
            if ($fix) {
                $this->db->transaction(function () use ($tenantId, $variant, $place, $is): void {
                    $this->db->run(
                        'UPDATE inv_levels SET reserved = 0, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND variant_id = :variant_id AND location_id = :location_id',
                        [':tenant_id' => $tenantId, ':variant_id' => $variant, ':location_id' => $place]
                    );
                    if ($is !== 0) {
                        $this->level($tenantId, $variant, $place, $is);
                    }
                });
            }
        }

        return $diffs;
    }

    /** @return list<array<string, mixed>> */
    private function active(int $tenantId, string $sourceType, int $sourceId, ?int $sourceLineId): array
    {
        $params = [':tenant_id' => $tenantId, ':source_type' => $sourceType, ':source_id' => $sourceId];
        $line = '';
        if ($sourceLineId !== null) {
            $line = ' AND source_line_id = :source_line_id';
            $params[':source_line_id'] = $sourceLineId;
        }
        $lock = $this->db->isPostgres() ? ' FOR UPDATE' : '';

        return $this->db->all(
            "SELECT id, variant_id, location_id, quantity, source_line_id FROM inv_reservations
              WHERE tenant_id = :tenant_id AND source_type = :source_type AND source_id = :source_id AND status = 'active'" . $line . '
              ORDER BY id' . $lock,
            $params
        );
    }

    /** Moves the reserved count on the place's lot-0 level row. */
    private function level(int $tenantId, int $variantId, int $locationId, int $delta): void
    {
        if ($delta === 0) {
            return;
        }
        $this->db->run(
            'INSERT INTO inv_levels (tenant_id, variant_id, location_id, lot_id, on_hand, reserved, updated_at)
             VALUES (:tenant_id, :variant_id, :location_id, 0, 0, :delta, CURRENT_TIMESTAMP)
             ON CONFLICT (tenant_id, variant_id, location_id, lot_id)
             DO UPDATE SET reserved = inv_levels.reserved + excluded.reserved, updated_at = CURRENT_TIMESTAMP',
            [':tenant_id' => $tenantId, ':variant_id' => $variantId, ':location_id' => $locationId, ':delta' => $delta]
        );
    }
}
