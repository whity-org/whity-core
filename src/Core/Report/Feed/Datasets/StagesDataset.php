<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Stages`: the stages of each pipeline, a dimension of `Deals` and
 * `DealMoves` (WHIT-1554, design section 43 §4.2). Gated on `deals:read`.
 */
final class StagesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Stages';
    }

    public function entityType(): string
    {
        return 'Stage';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::DEALS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Stages', 'ar' => 'المراحل'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Stage', 'المرحلة', 's.id'),
            FeedColumn::int('pipeline_id', 'Pipeline', 'المسار', 's.pipeline_id', true),
            FeedColumn::string('name', 'Name', 'الاسم'),
            FeedColumn::int('position', 'Order', 'الترتيب'),
            FeedColumn::decimal('chance_percent', 'Chance %', 'الاحتمال %'),
            FeedColumn::int('stale_after_days', 'Quiet after (days)', 'هادئة بعد (أيام)'),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشفة'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed('s.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT s.id AS __key, s.updated_at AS __changed, s.id, s.pipeline_id, s.name, s.position, s.probability_bp,
                       s.stale_after_days, s.archived_at, s.created_at
                  FROM crm_stages s
                 WHERE s.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'pipeline_id' => self::int($row['pipeline_id']),
            'name' => self::text($row['name']),
            'position' => self::int($row['position']),
            'chance_percent' => self::scaled($row['probability_bp'], 2),
            'stale_after_days' => self::int($row['stale_after_days']),
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
