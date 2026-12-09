<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Quotes`: one row per quote and revision (WHIT-1554, design section 43
 * §4.2). Gated on `quotes:read`, the permission of the quotes screen.
 * `decided_at` is when the customer accepted or declined it.
 */
final class QuotesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Quotes';
    }

    public function entityType(): string
    {
        return 'Quote';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::QUOTES_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Quotes', 'ar' => 'عروض الأسعار'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Quote', 'عرض السعر', 'q.id'),
            FeedColumn::string('quote_number', 'Number', 'الرقم', 'q.number', true),
            FeedColumn::int('revision', 'Revision', 'المراجعة'),
            FeedColumn::int('replaces_id', 'Replaces', 'يحل محل', 'q.replaces_id', true),
            FeedColumn::string('status', 'Status', 'الحالة', 'q.status', true),
            FeedColumn::date('issue_date', 'Date', 'التاريخ', 'q.issue_date', true),
            FeedColumn::date('valid_until', 'Valid until', 'صالح حتى', 'q.valid_until', true),
            FeedColumn::int('customer_id', 'Customer', 'العميل', 'q.contact_id', true),
            FeedColumn::string('customer_name', 'Customer name', 'اسم العميل'),
            FeedColumn::int('deal_id', 'Deal', 'الصفقة', 'q.deal_id', true),
            FeedColumn::string('currency', 'Currency', 'العملة', 'q.currency', true),
            FeedColumn::decimal('net', 'Net', 'الصافي'),
            FeedColumn::decimal('tax', 'Tax', 'الضريبة'),
            FeedColumn::decimal('total', 'Total', 'الإجمالي'),
            FeedColumn::dateTime('sent_at', 'Sent', 'وقت الإرسال', 'q.sent_at', true),
            FeedColumn::dateTime('decided_at', 'Accepted or declined', 'وقت القبول أو الرفض', 'q.decided_at', true),
            FeedColumn::dateTime('converted_at', 'Converted', 'وقت التحويل', 'q.converted_at', true),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء', 'q.created_at', true),
            FeedColumn::changed('q.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT q.id AS __key, q.updated_at AS __changed, q.id, q.number, q.revision, q.replaces_id, q.status,
                       q.issue_date, q.valid_until, q.contact_id, c.name AS contact_name, q.deal_id, q.currency,
                       q.subtotal_minor, q.tax_minor, q.total_minor, q.sent_at, q.decided_at, q.converted_at, q.created_at
                  FROM sales_quotes q
                  LEFT JOIN contacts c ON c.id = q.contact_id AND c.tenant_id = q.tenant_id
                 WHERE q.tenant_id = :tenant_id';
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'quote_number' => self::text($row['number']),
            'revision' => self::int($row['revision']),
            'replaces_id' => self::int($row['replaces_id']),
            'status' => self::text($row['status']),
            'issue_date' => self::date($row['issue_date']),
            'valid_until' => self::date($row['valid_until']),
            'customer_id' => self::int($row['contact_id']),
            'customer_name' => self::text($row['contact_name']),
            'deal_id' => self::int($row['deal_id']),
            'currency' => self::text($currency),
            'net' => self::money($row['subtotal_minor'], $currency),
            'tax' => self::money($row['tax_minor'], $currency),
            'total' => self::money($row['total_minor'], $currency),
            'sent_at' => self::timestamp($row['sent_at']),
            'decided_at' => self::timestamp($row['decided_at']),
            'converted_at' => self::timestamp($row['converted_at']),
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
