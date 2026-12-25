<?php

declare(strict_types=1);

namespace Whity\Core\Inventory;

use Whity\Core\Document\Routing\RouteContentSheet;
use Whity\Core\Document\Routing\RouteSubjectApprovedInterface;
use Whity\Core\Document\Routing\RouteSubjectContentInterface;
use Whity\Core\Document\Routing\RouteSubjectProviderInterface;
use Whity\Core\Document\Routing\RouteSubjectRejectedInterface;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\RBAC\CorePermissions;

/**
 * An adjustment, or a count's differences, travelling its route (WHIT-1233,
 * design 31 §4.2, register IV.14, IV.15, IV.19). Two subject types, one per
 * kind: `inventory.adjustment` and `inventory.count`. A transfer received with
 * more missing than the workspace's value travels as an adjustment.
 *
 * Approved, the operation posts inside the route's own transaction, so a
 * refusal (a `stock.moving` veto) rolls the approval back and says why.
 * Turned down, it goes back to draft. Sent back, the same: the author fixes
 * it by cancelling and writing it again, as stock lines are not edited in
 * place.
 */
final class OperationRouteSubject implements RouteSubjectProviderInterface, RouteSubjectContentInterface, RouteSubjectApprovedInterface, RouteSubjectRejectedInterface
{
    public const ADJUSTMENT = 'inventory.adjustment';
    public const COUNT = 'inventory.count';

    private const KIND = [self::ADJUSTMENT => ['adjustment', 'transfer'], self::COUNT => ['count']];

    public function __construct(
        private readonly string $type,
        private readonly InventoryDb $db,
        private readonly StockOperations $operations,
    ) {
        if (!isset(self::KIND[$type])) {
            throw new \InvalidArgumentException('Unknown inventory route subject ' . $type);
        }
    }

    public static function typeFor(string $kind): string
    {
        return $kind === 'count' ? self::COUNT : self::ADJUSTMENT;
    }

    /** What people call the operation, before its number. */
    public static function nameFor(string $kind): string
    {
        return match ($kind) {
            'count' => 'Stock count',
            'transfer' => 'Stock transfer',
            default => 'Stock adjustment',
        };
    }

    public function type(): string
    {
        return $this->type;
    }

    public function title(int $tenantId, int $subjectId): ?string
    {
        $op = $this->row($tenantId, $subjectId);

        return $op === null ? null : self::nameFor((string) $op['kind']) . ' ' . (string) $op['number'];
    }

    public function documentId(int $tenantId, int $subjectId): ?int
    {
        return null;
    }

    public function author(int $tenantId, int $subjectId): ?int
    {
        return null;
    }

    public function snapshot(int $tenantId, int $subjectId): ?array
    {
        if ($this->row($tenantId, $subjectId) === null) {
            return null;
        }
        $op = $this->operations->get($tenantId, $subjectId);

        return [
            'number' => $op['number'],
            'location_id' => $op['location_id'] ?? $op['to_location_id'],
            'reason_code' => $op['reason_code'],
            'value_minor' => $op['value_minor'],
            'currency' => $op['currency'],
            'note' => $op['note'],
            'lines' => array_map(static fn (array $l): array => array_intersect_key($l, array_flip([
                'variant_id', 'item_name', 'sku', 'unit', 'quantity', 'received', 'change', 'expected', 'counted', 'difference', 'reason_code', 'value_minor', 'currency',
            ])), $op['lines']),
        ];
    }

    public function valuePermission(): ?string
    {
        return CorePermissions::PURCHASES_READ;
    }

    public function describe(int $tenantId, array $recorded, RouteContentSheet $sheet): void
    {
        $reasons = [];
        foreach ($this->db->all('SELECT code, name, names FROM inv_reasons WHERE tenant_id = :tenant_id', [':tenant_id' => $tenantId]) as $row) {
            $reasons[(string) $row['code']] = $sheet->localName($row['names'], $row['name']);
        }
        $reason = static function (mixed $code) use ($reasons): ?string {
            $code = RouteContentSheet::text($code);

            // A reason no longer in the list is read as it was recorded.
            return $code === null ? null : ($reasons[$code] ?? $code);
        };
        $sheet
            ->row('number', $recorded['number'] ?? null)
            ->row('place', self::placeName($this->db, $tenantId, $recorded['location_id'] ?? null, $sheet))
            ->row('reason', $reason($recorded['reason_code'] ?? null))
            ->row('note', $recorded['note'] ?? null)
            ->money('value', $recorded['value_minor'] ?? null, $recorded['currency'] ?? null)
            ->table([
                'item' => RouteContentSheet::TEXT,
                'sku' => RouteContentSheet::TEXT,
                'change' => RouteContentSheet::NUMBER,
                'quantity' => RouteContentSheet::NUMBER,
                'received' => RouteContentSheet::NUMBER,
                'expected' => RouteContentSheet::NUMBER,
                'counted' => RouteContentSheet::NUMBER,
                'difference' => RouteContentSheet::NUMBER,
                'reason' => RouteContentSheet::TEXT,
                'value' => RouteContentSheet::MONEY,
            ], $recorded['lines'] ?? null, static fn (array $l): array => [
                'item' => RouteContentSheet::text($l['item_name'] ?? null),
                'sku' => RouteContentSheet::text($l['sku'] ?? null),
                'reason' => $reason($l['reason_code'] ?? null),
                'value' => RouteContentSheet::amount($l['value_minor'] ?? null, $l['currency'] ?? null),
            ] + array_map(
                static fn (mixed $quantity): ?string => RouteContentSheet::quantity($quantity, $l['unit'] ?? null),
                array_intersect_key($l, array_flip(['change', 'quantity', 'received', 'expected', 'counted', 'difference'])),
            ));
    }

    /** What people call the place a version recorded by its id; a place that is gone can't be named. */
    public static function placeName(InventoryDb $db, int $tenantId, mixed $locationId, RouteContentSheet $sheet): ?string
    {
        if ($locationId === null) {
            return null;
        }
        $row = is_int($locationId) ? $db->one(
            'SELECT name, names FROM inv_locations WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $locationId]
        ) : null;

        return $row === null ? RouteContentSheet::UNSHOWN : $sheet->localName($row['names'], $row['name']);
    }

    public function editableWhenSentBack(): bool
    {
        return false;
    }

    public function isWithdrawn(int $tenantId, int $subjectId): bool
    {
        $op = $this->row($tenantId, $subjectId);

        return $op === null || $op['status'] === 'cancelled';
    }

    public function approved(int $tenantId, int $subjectId, int $routeId): void
    {
        if (!$this->isCurrent($tenantId, $subjectId, $routeId)) {
            throw RoutingRejectedException::because('This was sent for approval again since; decide it there.');
        }
        try {
            $this->operations->approved($tenantId, $subjectId, $this->decidedBy($tenantId, $routeId));
        } catch (InventoryRejectedException $e) {
            throw RoutingRejectedException::because($e->clientMessage);
        }
    }

    public function rejected(int $tenantId, int $subjectId, int $routeId): void
    {
        if ($this->isCurrent($tenantId, $subjectId, $routeId)) {
            $this->operations->rejected($tenantId, $subjectId);
        }
    }

    /** Sent again, it travels a new route; the one before no longer decides. A route being issued isn't on the row yet. */
    private function isCurrent(int $tenantId, int $subjectId, int $routeId): bool
    {
        $current = InventoryDb::int($this->row($tenantId, $subjectId)['route_id'] ?? null);

        return $current === null || $current === $routeId;
    }

    private function decidedBy(int $tenantId, int $routeId): ?int
    {
        return InventoryDb::int($this->db->one(
            'SELECT actor_profile_id FROM document_route_events
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND verdict IS NOT NULL
              ORDER BY id DESC LIMIT 1',
            [':tenant_id' => $tenantId, ':route_id' => $routeId]
        )['actor_profile_id'] ?? null);
    }

    /** @return array<string, mixed>|null */
    private function row(int $tenantId, int $id): ?array
    {
        $row = $this->operations->row($tenantId, $id);

        return $row !== null && in_array($row['kind'], self::KIND[$this->type], true) ? $row : null;
    }
}
