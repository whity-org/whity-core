<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Leads`: one row per lead (WHIT-1554, design section 43 §4.2).
 *
 * Gated on `leads:read`. With `crm.own_deals_only` on, someone without
 * `deals:manage` reads only the leads they own, as on the Leads screen. A
 * lead's email and phone are not in the feed: a person's contact details
 * appear only in `Contacts` (§5.5). Archived leads stay, with `archived = true`.
 */
final class LeadsDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Leads';
    }

    public function entityType(): string
    {
        return 'Lead';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::LEADS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Leads', 'ar' => 'العملاء المحتملون'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Lead', 'العميل المحتمل', 'l.id'),
            FeedColumn::string('lead_name', 'Name', 'الاسم'),
            FeedColumn::string('company_name', 'Company', 'الشركة'),
            FeedColumn::string('source', 'Source', 'المصدر', 'l.source', true),
            FeedColumn::string('status', 'Status', 'الحالة', 'l.status', true),
            FeedColumn::string('currency', 'Currency', 'العملة', 'l.currency', true),
            FeedColumn::decimal('estimated_value', 'Estimated value', 'القيمة التقديرية'),
            FeedColumn::int('owner_id', 'Owner', 'المسؤول', 'l.owner_profile_id', true),
            FeedColumn::string('owner_name', 'Owner name', 'اسم المسؤول'),
            FeedColumn::int('contact_id', 'Became contact', 'أصبح جهة الاتصال', 'l.contact_id', true),
            FeedColumn::int('deal_id', 'Became deal', 'أصبح الصفقة', 'l.deal_id', true),
            FeedColumn::dateTime('converted_at', 'Converted', 'وقت التحويل', 'l.converted_at', true),
            FeedColumn::boolean('archived', 'Archived', 'مؤرشف'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء', 'l.created_at', true),
            FeedColumn::changed('l.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT l.id AS __key, l.updated_at AS __changed, l.id, l.name, l.company_name, l.source, l.status, l.currency,
                       l.estimated_value_minor, l.owner_profile_id, o.display_name AS owner_name, l.contact_id, l.deal_id,
                       l.converted_at, l.archived_at, l.created_at
                  FROM crm_leads l
                  LEFT JOIN profiles o ON o.id = l.owner_profile_id
                 WHERE l.tenant_id = :tenant_id';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        if (CrmVisibility::viewer($this->pdo, $tenantId, $callerId, $hasPermission)->seesAll) {
            return ['', []];
        }

        return [' AND l.owner_profile_id = :viewer_profile_id', [':viewer_profile_id' => $callerId]];
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'lead_name' => self::text($row['name']),
            'company_name' => self::text($row['company_name']),
            'source' => self::text($row['source']),
            'status' => self::text($row['status']),
            'currency' => self::text($currency),
            'estimated_value' => self::money($row['estimated_value_minor'], $currency),
            'owner_id' => self::int($row['owner_profile_id']),
            'owner_name' => self::text($row['owner_name']),
            'contact_id' => self::int($row['contact_id']),
            'deal_id' => self::int($row['deal_id']),
            'converted_at' => self::timestamp($row['converted_at']),
            'archived' => $row['archived_at'] !== null,
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
