<?php

declare(strict_types=1);

namespace Whity\Core\Inventory;

use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchScope;
use Whity\Core\RBAC\CorePermissions;

/**
 * Which stock a person works with, in one place for every way in (WHIT-1897).
 * A record that is not theirs answers as one that is not here. For somebody
 * who works with the whole company nothing is looked up and nothing changes.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class BranchedPlaces
{
    public function __construct(private readonly InventoryDb $db, private readonly BranchAccess $branches)
    {
    }

    /** The places where this person holds the permission. */
    public function scope(int $tenantId, ?int $profileId, string $permission): PlaceScope
    {
        return $this->of($tenantId, $this->branches->scope($tenantId, $profileId, $permission));
    }

    public function of(int $tenantId, BranchScope $branches): PlaceScope
    {
        if (!$branches->isLimited()) {
            return PlaceScope::whole();
        }
        $theirs = array_fill_keys(array_column($branches->covers() ?? [], 'id'), true);
        $rows = [];
        foreach ($this->db->all(
            "SELECT id, parent_id, ou_id FROM inv_locations WHERE tenant_id = :tenant_id AND kind <> 'virtual'",
            [':tenant_id' => $tenantId]
        ) as $r) {
            $rows[(int) $r['id']] = [InventoryDb::int($r['parent_id']), InventoryDb::int($r['ou_id'])];
        }
        $ids = [];
        foreach (array_keys($rows) as $id) {
            $seen = [];
            for ($at = $id; $at !== null && isset($rows[$at]) && !isset($seen[$at]); $at = $rows[$at][0]) {
                $seen[$at] = true;
                if ($rows[$at][1] !== null) {
                    if (isset($theirs[$rows[$at][1]])) {
                        $ids[] = $id;
                    }
                    break;
                }
            }
        }

        return new PlaceScope($ids, $branches);
    }

    /**
     * The branches a place can be put in, for its form: all of them for
     * somebody who works with the whole company, else the person's own.
     *
     * @return array{data: list<array{id: int, name: string}>, limited?: true}
     */
    public function branches(int $tenantId, ?int $profileId): array
    {
        $branches = $this->branches->scope($tenantId, $profileId, CorePermissions::INVENTORY_WRITE);

        return ['data' => $branches->covers() ?? array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']], $this->db->all(
            'SELECT id, name FROM organizational_units WHERE tenant_id = :tenant_id ORDER BY name, id',
            [':tenant_id' => $tenantId]
        ))] + ($branches->isLimited() ? ['limited' => true] : []);
    }

    /** @return list<int> the virtual places: suppliers, customers, waste */
    public function virtual(int $tenantId): array
    {
        return array_map(static fn (array $r): int => (int) $r['id'], $this->db->all(
            "SELECT id FROM inv_locations WHERE tenant_id = :tenant_id AND kind = 'virtual'",
            [':tenant_id' => $tenantId]
        ));
    }

    /**
     * Places a request names. One that is no id at all is left for the
     * service to refuse in its own words.
     *
     * @throws InventoryRejectedException one is not theirs
     */
    public static function places(PlaceScope $places, mixed ...$ids): void
    {
        foreach ($ids as $id) {
            if (is_int($id) && !$places->has($id)) {
                throw InventoryRejectedException::notFound('Place');
            }
        }
    }

    /**
     * A new transfer: between two places, one of them theirs. It is sent
     * from a place of theirs; from another branch's it waits there as a
     * draft. The other branch receives it itself, so it is in two steps.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws InventoryRejectedException
     */
    public static function transfer(PlaceScope $places, array $data): array
    {
        if ($places->isWhole()) {
            return $data;
        }
        $from = is_int($data['from_location_id'] ?? null) && $places->has($data['from_location_id']);
        $to = is_int($data['to_location_id'] ?? null) && $places->has($data['to_location_id']);
        if (!$from && !$to) {
            throw InventoryRejectedException::notFound('Place');
        }
        if (!$from) {
            if (($data['send'] ?? null) === true) {
                throw new InventoryRejectedException('This is for the people of the other place to do', 403, ['code' => 'other_place']);
            }

            return ['send' => false] + $data;
        }
        if (!$to) {
            if (($data['one_step'] ?? null) === true) {
                throw new InventoryRejectedException('This is for the people of the other place to do', 403, ['code' => 'other_place']);
            }

            return ['one_step' => false] + $data;
        }

        return $data;
    }

    /**
     * Where an order ships from, as a person of some branches may write it.
     * Left out, it is their one place, not the workspace's.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     * @throws InventoryRejectedException
     */
    public static function shipping(PlaceScope $places, array $data, bool $new): array
    {
        self::places($places, $data['location_id'] ?? null);
        $theirs = $places->ids();

        return $theirs === null || !$new || array_key_exists('location_id', $data)
            ? $data
            : ['location_id' => count($theirs) === 1 ? $theirs[0] : null] + $data;
    }

    /**
     * A stock operation, before it is read or acted on.
     *
     * @param string $side `either`; `from` to send a transfer; `to` to receive one
     * @throws InventoryRejectedException
     */
    public function operation(int $tenantId, PlaceScope $places, int $id, string $side = 'either'): void
    {
        if ($places->isWhole()) {
            return;
        }
        $row = $this->db->one(
            'SELECT from_location_id, to_location_id FROM inv_operations WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        );
        $from = $row !== null && $places->has(InventoryDb::int($row['from_location_id']));
        $to = $row !== null && $places->has(InventoryDb::int($row['to_location_id']));
        if (!$from && !$to) {
            throw InventoryRejectedException::notFound('Stock operation');
        }
        if (($side === 'from' && !$from) || ($side === 'to' && !$to)) {
            throw new InventoryRejectedException('This is for the people of the other place to do', 403, ['code' => 'other_place']);
        }
    }

    /** @throws InventoryRejectedException the purchase order is for another branch */
    public function order(int $tenantId, PlaceScope $places, int $id): void
    {
        if (!$places->isWhole() && !$this->exists('inv_orders', $tenantId, $id, $places->sql('r.location_id'))) {
            throw InventoryRejectedException::notFound('Purchase order');
        }
    }

    /** @throws InventoryRejectedException the sales order is another branch's */
    public function salesOrder(int $tenantId, PlaceScope $places, int $id, ?int $profileId): void
    {
        if (!$places->isWhole() && !$this->exists('sales_orders', $tenantId, $id, $places->orderSql('r.location_id', 'r.created_by_profile_id', $profileId))) {
            throw InventoryRejectedException::notFound('Sales order');
        }
    }

    /** @throws InventoryRejectedException the reorder level is another branch's */
    public function rule(int $tenantId, PlaceScope $places, int $id): void
    {
        if (!$places->isWhole() && !$this->exists('inv_reorder_rules', $tenantId, $id, $places->sql('r.location_id'))) {
            throw InventoryRejectedException::notFound('Reorder level');
        }
    }

    /**
     * A batch of moves, before it is undone: every place in it is theirs.
     *
     * @throws InventoryRejectedException
     */
    public function batch(int $tenantId, PlaceScope $places, string $batchKey): void
    {
        if ($places->isWhole()) {
            return;
        }
        foreach ($this->db->all(
            "SELECT DISTINCT l.id FROM inv_moves m
               JOIN inv_locations l ON l.tenant_id = m.tenant_id AND l.id IN (m.from_location_id, m.to_location_id) AND l.kind <> 'virtual'
              WHERE m.tenant_id = :tenant_id AND m.batch_key = :batch_key",
            [':tenant_id' => $tenantId, ':batch_key' => $batchKey]
        ) as $r) {
            if (!$places->has((int) $r['id'])) {
                throw InventoryRejectedException::notFound('Stock batch');
            }
        }
    }

    /**
     * A new or changed place as a person of some branches may write it: in a
     * branch of theirs, their only one when they name none.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     * @throws InventoryRejectedException
     */
    public static function placing(PlaceScope $places, array $input, bool $new): array
    {
        if ($places->isWhole()) {
            return $input;
        }
        self::places($places, $input['parent_id'] ?? null);
        $named = array_key_exists('ou_id', $input);
        $ou = $input['ou_id'] ?? null;
        if ($ou === null && ($named || ($new && ($input['parent_id'] ?? null) === null))) {
            $input['ou_id'] = $places->branches()->home() ?? throw InventoryRejectedException::field('ou_id', 'Choose the branch this place belongs to', 422, 'branch_needed');
        } elseif (is_int($ou) && !in_array($ou, array_column($places->branches()->covers() ?? [], 'id'), true)) {
            throw InventoryRejectedException::field('ou_id', 'ou_id is not a branch you work with', 403, 'branch_gone');
        }
        if (!$new && array_key_exists('parent_id', $input) && $input['parent_id'] === null && !$named) {
            // Taken out of the place that gave it its branch.
            $input['ou_id'] = $places->branches()->home() ?? throw InventoryRejectedException::field('ou_id', 'Choose the branch this place belongs to', 422, 'branch_needed');
        }

        return $input;
    }

    private function exists(string $table, int $tenantId, int $id, string $theirs): bool
    {
        return $this->db->one("SELECT 1 AS hit FROM {$table} r WHERE r.tenant_id = :tenant_id AND r.id = :id{$theirs}", [':tenant_id' => $tenantId, ':id' => $id]) !== null;
    }
}
