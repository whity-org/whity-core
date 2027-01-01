<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Inventory\ItemService;

/**
 * Archiving a sales tax code and what becomes of the items under it (WHIT-2334).
 *
 * An item keeps its tax when the code is archived, and a new line for it then
 * asks for one. Here the person archiving sees how many items that is, and may
 * give them another rate in the same transaction. Nothing moves unless asked.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class TaxArchiving
{
    public const AUDIT = 'accounting.tax_code.archived';

    /** @param \Closure(int): \DateTimeImmutable $clock the time where the workspace is */
    public function __construct(
        private readonly AccountingDb $db,
        private readonly Taxes $taxes,
        private readonly ItemService $items,
        private readonly \Closure $clock,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /**
     * How many items are under a code, and the code that would serve them next,
     * when another one has the same category. None for a code for purchases.
     *
     * @return array{items: int, next: array<string, mixed>|null}
     */
    public function use(int $tenantId, int $id): array
    {
        $code = $this->taxes->get($tenantId, $id);
        if ($code['direction'] !== 'output') {
            return ['items' => 0, 'next' => null];
        }

        return [
            'items' => count($this->items->idsUnderTax($tenantId, self::categories($code))),
            'next' => $this->next($tenantId, $code),
        ];
    }

    /**
     * @param ?int $moveTo the sales code whose tax the items get; null leaves them as they are
     * @return array<string, mixed> the code, with `items_moved`
     */
    public function archive(int $tenantId, int $id, ?int $actor, ?int $moveTo = null): array
    {
        $before = $this->taxes->get($tenantId, $id);
        $moved = $this->db->transaction(function () use ($tenantId, $id, $before, $moveTo): array {
            $this->db->holdBooks($tenantId);
            $target = null;
            if ($moveTo !== null) {
                $target = $this->taxes->usable($tenantId, $moveTo, 'output', $this->today($tenantId), 'move_items_to');
                if ($before['direction'] !== 'output' || $moveTo === $id) {
                    throw AccountingRejectedException::field('move_items_to', 'move_items_to is another sales tax code')->because('tax_code_unusable');
                }
            }
            $this->taxes->archive($tenantId, $id);

            return $target === null ? [] : $this->items->moveTax($tenantId, self::categories($before), $this->categoryOfExactly($tenantId, $target));
        });
        $this->items->announceTaxMoved($tenantId, $moved, $actor);
        if ($before['archived'] !== true || $moved !== []) {
            $this->audit?->record(self::AUDIT, [
                'tenant_id' => $tenantId,
                'actor_user_id' => $actor,
                'target_type' => 'accounting.tax_code',
                'target_id' => $id,
                'metadata' => ['code' => $before['code'], 'items_moved' => count($moved), 'moved_to_id' => $moveTo],
            ]);
        }

        return $this->taxes->get($tenantId, $id) + ['items_moved' => count($moved)];
    }

    /**
     * What an item holds to get exactly this code. Several codes may share a
     * category, and only the first of them serves it; the code's own name for
     * itself is then the one that finds it.
     *
     * @param array<string, mixed> $code
     */
    private function categoryOfExactly(int $tenantId, array $code): string
    {
        foreach (self::categories($code) as $category) {
            if (($this->taxes->codeFor($tenantId, $category, 'output', $this->today($tenantId))['id'] ?? null) === $code['id']) {
                return $category;
            }
        }

        throw AccountingRejectedException::field('move_items_to', 'No item can be given this tax code, because another one answers to its category')->because('tax_code_unusable');
    }

    /**
     * @param array<string, mixed> $code
     * @return array<string, mixed>|null
     */
    private function next(int $tenantId, array $code): ?array
    {
        $today = $this->today($tenantId);
        foreach ($this->taxes->list($tenantId, ['direction' => 'output']) as $other) {
            if ($other['id'] !== $code['id'] && $other['category'] === $code['category']
                && ($other['valid_from'] === null || $other['valid_from'] <= $today) && ($other['valid_to'] === null || $other['valid_to'] >= $today)) {
                return $other;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $code
     * @return list<string>
     */
    private static function categories(array $code): array
    {
        return array_values(array_unique([(string) $code['category'], 'code:' . strtolower((string) $code['code'])]));
    }

    private function today(int $tenantId): string
    {
        return ($this->clock)($tenantId)->format('Y-m-d');
    }
}
