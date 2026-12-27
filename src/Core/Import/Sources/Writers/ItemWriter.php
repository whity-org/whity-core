<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources\Writers;

use PDO;
use Whity\Core\Import\ImportUndo;
use Whity\Core\Import\Sources\SourceFile;
use Whity\Core\Import\Sources\SourceValues;
use Whity\Core\Import\Sources\SourceWriter;
use Whity\Core\Inventory\ItemService;

/**
 * Products and services from Odoo and QuickBooks (WHIT-1585), as items with
 * one variant. A row whose SKU (or, without one, whose name) is already an
 * item is linked to it and changes nothing. Bundles and combos stay out:
 * bring in what they hold. Undo archives the items it made, as the items
 * import does.
 */
final class ItemWriter implements SourceWriter
{
    private const SKU = '/^[\p{L}\p{N}][\p{L}\p{N}._\-\/]{0,63}$/u';

    public function __construct(
        private readonly PDO $db,
        private readonly ItemService $items,
    ) {
    }

    public function entityType(): string
    {
        return 'inventory.item';
    }

    public function plan(int $tenantId, SourceFile $file, array $cells, array $options, array &$memory): array
    {
        $name = mb_substr($cells['name'] ?? '', 0, 200);
        if ($name === '') {
            return ['action' => 'skip', 'name' => '', 'reason' => 'No name'];
        }
        $type = mb_strtolower($cells['type'] ?? '');
        $kind = match (true) {
            $type === '' => 'stocked',
            str_contains($type, 'bundle'), str_contains($type, 'combo'), str_contains($type, 'group') => null,
            str_contains($type, 'service') => 'service',
            str_contains($type, 'non') || str_contains($type, 'consumable') => 'consumable',
            default => 'stocked',
        };
        if ($kind === null) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'Bundles don’t come in; bring in what they hold'];
        }
        $sku = $cells['sku'] ?? '';
        if ($sku !== '' && preg_match(self::SKU, $sku) !== 1) {
            return ['action' => 'skip', 'name' => $name, 'reason' => 'The SKU ' . $sku . ' has characters an SKU can’t have'];
        }
        $memory['currency'] ??= $this->items->currencyFor($tenantId);
        $data = ['name' => $name, 'kind' => $kind, 'unit' => $this->unit($tenantId, $cells['unit'] ?? '', $memory)];
        if ($sku !== '') {
            $data['sku'] = $sku;
        }
        if (($cells['barcode'] ?? '') !== '') {
            $data['barcode'] = $cells['barcode'];
        }
        if (($cells['description'] ?? '') !== '') {
            $data['description'] = mb_substr($cells['description'], 0, 2000);
        }
        try {
            foreach (['sale_price' => 'sale_price_minor', 'cost' => 'purchase_price_minor'] as $target => $field) {
                $minor = SourceValues::amount($cells[$target] ?? '', (string) $memory['currency']);
                if ($minor !== null && $minor < 0) {
                    return ['action' => 'skip', 'name' => $name, 'reason' => 'A price is below zero'];
                }
                if ($minor !== null) {
                    $data[$field] = $minor;
                }
            }
        } catch (\InvalidArgumentException $e) {
            return ['action' => 'skip', 'name' => $name, 'reason' => $e->getMessage()];
        }

        $existing = $sku !== '' ? $this->items->itemIdBySku($tenantId, $sku) : $this->named($tenantId, $name);
        $key = $sku !== '' ? 'sku:' . mb_strtolower($sku) : 'name:' . mb_strtolower($name);
        if ($existing !== null) {
            return ['action' => 'update', 'name' => $name, 'entity_id' => $existing, 'data' => $data, 'changes' => [], 'key' => $key];
        }

        return ['action' => 'create', 'name' => $name, 'data' => $data, 'key' => $key];
    }

    public function exists(int $tenantId, int $id): bool
    {
        $row = $this->items->row($tenantId, $id);

        return $row !== null && ($row['archived_at'] ?? null) === null;
    }

    public function apply(int $tenantId, ?int $actor, SourceFile $file, array $row): array
    {
        if ($row['action'] !== 'create') {
            return ['entity_id' => (int) $row['entity_id'], 'before' => []];
        }
        $item = $this->items->create($tenantId, $row['data'], $actor);

        return ['entity_id' => (int) $item['id'], 'before' => null];
    }

    public function undo(int $tenantId, string $action, int $entityId, ?array $before, ?array $written, ImportUndo $undo): void
    {
        if ($action === 'created' && $this->items->row($tenantId, $entityId) !== null) {
            $this->items->archive($tenantId, $entityId, true, null);
        }
    }

    /** @param array<string, mixed> $memory */
    private function unit(int $tenantId, string $raw, array &$memory): string
    {
        $w = mb_strtolower(trim($raw));
        if ($w === '' || in_array($w, ['units', 'unit', 'unit(s)', 'each', 'ea', 'pcs', 'pc', 'piece', 'pieces'], true)) {
            return 'pc';
        }
        if (!array_key_exists('unit:' . $w, $memory)) {
            $stmt = $this->db->prepare(
                'SELECT code FROM inv_units WHERE tenant_id = :tenant_id AND archived_at IS NULL AND (LOWER(code) = :w OR LOWER(name) = :w2) ORDER BY id LIMIT 1'
            );
            $stmt->execute([':tenant_id' => $tenantId, ':w' => $w, ':w2' => $w]);
            $code = $stmt->fetchColumn();
            $memory['unit:' . $w] = is_string($code) ? $code : 'pc';
        }

        return (string) $memory['unit:' . $w];
    }

    private function named(int $tenantId, string $name): ?int
    {
        $stmt = $this->db->prepare('SELECT id FROM inv_items WHERE tenant_id = :tenant_id AND archived_at IS NULL AND LOWER(name) = LOWER(:name) ORDER BY id LIMIT 1');
        $stmt->execute([':tenant_id' => $tenantId, ':name' => $name]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }
}
