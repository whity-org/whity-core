<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Deals`: one row per deal (WHIT-1554, design section 43 §4.2).
 *
 * Gated on `deals:read`, and narrowed like the pipeline board: with
 * `crm.own_deals_only` on, someone without `deals:manage` reads only the deals
 * they own or have a next step on ({@see CrmVisibility}). Archived deals stay,
 * with `archived = true`. `chance_percent` is the deal's own chance, or its
 * stage's when it has none; `weighted_value` is the value times that chance.
 */
final class DealsDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Deals';
    }

    public function entityType(): string
    {
        return 'Deal';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::DEALS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Deals', 'ar' => 'الصفقات'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Deal', 'الصفقة', 'd.id'),
            FeedColumn::string('deal_number', 'Number', 'الرقم', 'd.number', true),
            FeedColumn::string('title', 'Title', 'العنوان'),
            FeedColumn::int('pipeline_id', 'Pipeline', 'مسار المبيعات', 'd.pipeline_id', true),
            FeedColumn::string('pipeline_name', 'Pipeline name', 'اسم المسار'),
            FeedColumn::int('stage_id', 'Stage', 'المرحلة', 'd.stage_id', true),
            FeedColumn::string('stage_name', 'Stage name', 'اسم المرحلة'),
            FeedColumn::string('status', 'Status (open, won or lost)', 'الحالة (مفتوحة أو رابحة أو خاسرة)', 'd.status', true),
            FeedColumn::string('currency', 'Currency', 'العملة', 'd.currency', true),
            FeedColumn::decimal('value', 'Value', 'القيمة'),
            FeedColumn::decimal('chance_percent', 'Chance %', 'الاحتمال %'),
            FeedColumn::decimal('weighted_value', 'Weighted value', 'القيمة المرجّحة'),
            FeedColumn::date('expected_close', 'Expected close', 'الإغلاق المتوقع', 'd.expected_close_on', true),
            FeedColumn::int('owner_id', 'Owner', 'المسؤول', 'd.owner_profile_id', true),
            FeedColumn::string('owner_name', 'Owner name', 'اسم المسؤول'),
            FeedColumn::int('contact_id', 'Contact', 'جهة الاتصال', 'd.contact_id', true),
            FeedColumn::int('company_id', 'Company', 'الشركة', 'd.company_id', true),
            FeedColumn::int('lead_id', 'From lead', 'من العميل المحتمل', 'd.lead_id', true),
            FeedColumn::string('source', 'Source', 'المصدر', 'd.source', true),
            FeedColumn::string('lost_reason', 'Lost reason', 'سبب الخسارة'),
            FeedColumn::dateTime('closed_at', 'Closed', 'وقت الإغلاق', 'd.closed_at', true),
            FeedColumn::dateTime('stage_entered_at', 'In this stage since', 'في هذه المرحلة منذ'),
            FeedColumn::dateTime('last_activity_at', 'Last activity', 'آخر نشاط'),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشفة'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء', 'd.created_at', true),
            FeedColumn::changed('d.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT d.id AS __key, d.updated_at AS __changed, d.id, d.number, d.title, d.pipeline_id, p.name AS pipeline_name,
                       d.stage_id, s.name AS stage_name, d.status, d.currency, d.value_minor,
                       COALESCE(d.probability_bp, s.probability_bp) AS chance_bp, d.expected_close_on, d.owner_profile_id,
                       o.display_name AS owner_name, d.contact_id, d.company_id, d.lead_id, d.source, r.name AS lost_reason,
                       d.closed_at, d.stage_entered_at, d.last_activity_at, d.archived_at, d.created_at
                  FROM crm_deals d
                  LEFT JOIN crm_pipelines p ON p.id = d.pipeline_id AND p.tenant_id = d.tenant_id
                  LEFT JOIN crm_stages s ON s.id = d.stage_id AND s.tenant_id = d.tenant_id
                  LEFT JOIN crm_lost_reasons r ON r.id = d.lost_reason_id AND r.tenant_id = d.tenant_id
                  LEFT JOIN profiles o ON o.id = d.owner_profile_id
                 WHERE d.tenant_id = :tenant_id';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        return CrmVisibility::viewer($this->pdo, $tenantId, $callerId, $hasPermission)->where('d');
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];
        $value = (int) $row['value_minor'];
        $chance = (int) ($row['chance_bp'] ?? 0);

        return [
            'id' => (int) $row['id'],
            'deal_number' => self::text($row['number']),
            'title' => self::text($row['title']),
            'pipeline_id' => self::int($row['pipeline_id']),
            'pipeline_name' => self::text($row['pipeline_name']),
            'stage_id' => self::int($row['stage_id']),
            'stage_name' => self::text($row['stage_name']),
            'status' => self::text($row['status']),
            'currency' => self::text($currency),
            'value' => self::money($value, $currency),
            'chance_percent' => self::scaled($chance, 2),
            'weighted_value' => self::money(intdiv($value * $chance, 10000), $currency),
            'expected_close' => self::date($row['expected_close_on']),
            'owner_id' => self::int($row['owner_profile_id']),
            'owner_name' => self::text($row['owner_name']),
            'contact_id' => self::int($row['contact_id']),
            'company_id' => self::int($row['company_id']),
            'lead_id' => self::int($row['lead_id']),
            'source' => self::text($row['source']),
            'lost_reason' => self::text($row['lost_reason']),
            'closed_at' => self::timestamp($row['closed_at']),
            'stage_entered_at' => self::timestamp($row['stage_entered_at']),
            'last_activity_at' => self::timestamp($row['last_activity_at']),
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
