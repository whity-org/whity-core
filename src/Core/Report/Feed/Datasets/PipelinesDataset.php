<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Pipelines`: the sales pipelines, a dimension of `Deals` (WHIT-1554, design
 * section 43 §4.2). Gated on `deals:read`. Archived ones stay, marked.
 */
final class PipelinesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Pipelines';
    }

    public function entityType(): string
    {
        return 'Pipeline';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::DEALS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Pipelines', 'ar' => 'مسارات المبيعات'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Pipeline', 'المسار', 'p.id'),
            FeedColumn::string('name', 'Name', 'الاسم'),
            FeedColumn::int('position', 'Order', 'الترتيب'),
            FeedColumn::boolean('is_default', 'Default', 'الافتراضي'),
            FeedColumn::string('currency', 'Currency', 'العملة', 'p.currency', true),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشف'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed('p.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT p.id AS __key, p.updated_at AS __changed, p.id, p.name, p.position, p.is_default, p.currency,
                       p.archived_at, p.created_at
                  FROM crm_pipelines p
                 WHERE p.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'name' => self::text($row['name']),
            'position' => self::int($row['position']),
            'is_default' => self::bool($row['is_default']),
            'currency' => self::text($row['currency']),
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
