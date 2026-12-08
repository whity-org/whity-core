<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `DealMoves`: one row per stage or status change of a deal (WHIT-1554,
 * design section 43 §4.2), for funnel and time-in-stage reports.
 *
 * Gated on `deals:read`, narrowed to the moves of the deals the caller sees
 * ({@see CrmVisibility}). A move never changes once made, so its change column
 * is when it happened.
 */
final class DealMovesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'DealMoves';
    }

    public function entityType(): string
    {
        return 'DealMove';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::DEALS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Deal moves', 'ar' => 'تنقلات الصفقات'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Move', 'التنقل', 'm.id'),
            FeedColumn::int('deal_id', 'Deal', 'الصفقة', 'm.deal_id', true),
            FeedColumn::string('deal_number', 'Deal number', 'رقم الصفقة'),
            FeedColumn::int('from_pipeline_id', 'From pipeline', 'من المسار', 'm.from_pipeline_id', true),
            FeedColumn::int('to_pipeline_id', 'To pipeline', 'إلى المسار', 'm.to_pipeline_id', true),
            FeedColumn::int('from_stage_id', 'From stage', 'من المرحلة', 'm.from_stage_id', true),
            FeedColumn::string('from_stage_name', 'From stage (name)', 'من المرحلة (الاسم)'),
            FeedColumn::int('to_stage_id', 'To stage', 'إلى المرحلة', 'm.to_stage_id', true),
            FeedColumn::string('to_stage_name', 'To stage (name)', 'إلى المرحلة (الاسم)'),
            FeedColumn::string('from_status', 'From status', 'من الحالة', 'm.from_status', true),
            FeedColumn::string('to_status', 'To status', 'إلى الحالة', 'm.to_status', true),
            FeedColumn::string('currency', 'Currency', 'العملة', 'm.currency', true),
            FeedColumn::decimal('value', 'Value at the move', 'القيمة عند التنقل'),
            FeedColumn::string('lost_reason', 'Lost reason', 'سبب الخسارة'),
            FeedColumn::int('moved_by_id', 'Moved by', 'نقلها', 'm.moved_by_profile_id', true),
            FeedColumn::string('moved_by_name', 'Moved by (name)', 'نقلها (الاسم)'),
            FeedColumn::dateTime('moved_at', 'Moved', 'وقت التنقل', 'm.moved_at', true),
            FeedColumn::changed('m.moved_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT m.id AS __key, m.moved_at AS __changed, m.id, m.deal_id, d.number AS deal_number,
                       m.from_pipeline_id, m.to_pipeline_id, m.from_stage_id, fs.name AS from_stage_name,
                       m.to_stage_id, ts.name AS to_stage_name, m.from_status, m.to_status, m.currency, m.value_minor,
                       r.name AS lost_reason, m.moved_by_profile_id, p.display_name AS moved_by_name, m.moved_at
                  FROM crm_deal_moves m
                  JOIN crm_deals d ON d.id = m.deal_id AND d.tenant_id = m.tenant_id
                  LEFT JOIN crm_stages fs ON fs.id = m.from_stage_id AND fs.tenant_id = m.tenant_id
                  LEFT JOIN crm_stages ts ON ts.id = m.to_stage_id AND ts.tenant_id = m.tenant_id
                  LEFT JOIN crm_lost_reasons r ON r.id = m.lost_reason_id AND r.tenant_id = m.tenant_id
                  LEFT JOIN profiles p ON p.id = m.moved_by_profile_id
                 WHERE m.tenant_id = :tenant_id';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        return CrmVisibility::viewer($this->pdo, $tenantId, $callerId, $hasPermission)->where('d');
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'deal_id' => self::int($row['deal_id']),
            'deal_number' => self::text($row['deal_number']),
            'from_pipeline_id' => self::int($row['from_pipeline_id']),
            'to_pipeline_id' => self::int($row['to_pipeline_id']),
            'from_stage_id' => self::int($row['from_stage_id']),
            'from_stage_name' => self::text($row['from_stage_name']),
            'to_stage_id' => self::int($row['to_stage_id']),
            'to_stage_name' => self::text($row['to_stage_name']),
            'from_status' => self::text($row['from_status']),
            'to_status' => self::text($row['to_status']),
            'currency' => self::text($currency),
            'value' => self::money($row['value_minor'], $currency),
            'lost_reason' => self::text($row['lost_reason']),
            'moved_by_id' => self::int($row['moved_by_profile_id']),
            'moved_by_name' => self::text($row['moved_by_name']),
            'moved_at' => self::timestamp($row['moved_at']),
        ];
    }
}
