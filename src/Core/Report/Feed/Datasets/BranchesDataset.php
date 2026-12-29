<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Branches`: the workspace's organizational units (WHIT-1469, design section
 * 43 §4.2), the dimension `InvoiceLines.branch_id` and `Accounts.branch_id`
 * join to. Gated on `accounting:read`, as a dimension of the money datasets.
 *
 * `updated_at` arrived with migration 383; a unit not changed since reads its
 * creation time instead.
 */
final class BranchesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Branches';
    }

    public function entityType(): string
    {
        return 'Branch';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::ACCOUNTING_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Branches', 'ar' => 'الفروع'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Branch', 'الفرع', 'o.id'),
            FeedColumn::string('name', 'Name', 'الاسم'),
            FeedColumn::int('parent_id', 'Part of', 'يتبع', 'o.parent_id', true),
            FeedColumn::string('parent_name', 'Part of (name)', 'يتبع (الاسم)'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed('COALESCE(o.updated_at, o.created_at)'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT o.id AS __key, COALESCE(o.updated_at, o.created_at) AS __changed, o.id, o.name, o.parent_id,
                       po.name AS parent_name, o.created_at
                  FROM organizational_units o
                  LEFT JOIN organizational_units po ON po.id = o.parent_id AND po.tenant_id = o.tenant_id
                 WHERE o.tenant_id = :tenant_id';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        unset($hasPermission);

        return [$this->branchesOf($tenantId, $callerId)->sql('o.id'), []];
    }

    protected function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => self::text($row['name']),
            'parent_id' => self::int($row['parent_id']),
            'parent_name' => self::text($row['parent_name']),
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
