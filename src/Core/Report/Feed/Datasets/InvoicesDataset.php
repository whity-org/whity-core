<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Invoices`: one row per sales invoice or credit note (WHIT-1469, design
 * section 43 §4.2). Supplier bills are their own dataset later (F3, `bills:read`).
 *
 * Gated on `invoices:read`, the permission of the invoices screen. Money is in
 * the invoice's own currency with its decimals; `balance` is what is still
 * owed (total less paid and credited).
 */
final class InvoicesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Invoices';
    }

    public function entityType(): string
    {
        return 'Invoice';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::INVOICES_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Invoices', 'ar' => 'الفواتير'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Invoice', 'الفاتورة', 'i.id'),
            FeedColumn::string('invoice_number', 'Number', 'الرقم', 'i.number', true),
            FeedColumn::string('kind', 'Kind (invoice or credit_note)', 'النوع (فاتورة أو إشعار دائن)', "CASE WHEN i.kind = 'sale_credit' THEN 'credit_note' ELSE 'invoice' END", true),
            FeedColumn::string('status', 'Status', 'الحالة', 'i.status', true),
            FeedColumn::date('issue_date', 'Date', 'التاريخ', 'i.issue_date', true),
            FeedColumn::date('due_date', 'Due date', 'تاريخ الاستحقاق', 'i.due_date', true),
            FeedColumn::int('customer_id', 'Customer', 'العميل', 'i.contact_id', true),
            FeedColumn::string('customer_name', 'Customer name', 'اسم العميل'),
            FeedColumn::string('currency', 'Currency', 'العملة', 'i.currency', true),
            FeedColumn::decimal('net', 'Net', 'الصافي'),
            FeedColumn::decimal('discount', 'Discount', 'الخصم'),
            FeedColumn::decimal('tax', 'Tax', 'الضريبة'),
            FeedColumn::decimal('total', 'Total', 'الإجمالي'),
            FeedColumn::decimal('paid', 'Paid', 'المدفوع'),
            FeedColumn::decimal('credited', 'Credited', 'المُعاد بإشعار دائن'),
            FeedColumn::decimal('balance', 'Still owed', 'المتبقي'),
            FeedColumn::int('credits_invoice_id', 'Invoice this note credits', 'الفاتورة التي يعكسها الإشعار'),
            FeedColumn::dateTime('issued_at', 'Issued', 'وقت الإصدار', 'i.issued_at', true),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed('i.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return "SELECT i.id AS __key, i.updated_at AS __changed, i.id, i.number, i.kind, i.status, i.issue_date, i.due_date,
                       i.contact_id, c.name AS contact_name, i.currency, i.subtotal_minor, i.discount_minor, i.tax_minor,
                       i.total_minor, i.paid_minor, i.credited_minor, i.credits_invoice_id, i.issued_at, i.created_at
                  FROM acc_invoices i
                  LEFT JOIN contacts c ON c.id = i.contact_id AND c.tenant_id = i.tenant_id
                 WHERE i.tenant_id = :tenant_id AND i.kind IN ('sale', 'sale_credit')";
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        unset($hasPermission);

        return [$this->branchesOf($tenantId, $callerId)->recordSql('acc_invoice_lines', 'invoice_id', 'i'), []];
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];
        $total = (int) $row['total_minor'];
        $paid = (int) $row['paid_minor'];
        $credited = (int) $row['credited_minor'];

        return [
            'id' => (int) $row['id'],
            'invoice_number' => self::text($row['number']),
            'kind' => $row['kind'] === 'sale_credit' ? 'credit_note' : 'invoice',
            'status' => self::text($row['status']),
            'issue_date' => self::date($row['issue_date']),
            'due_date' => self::date($row['due_date']),
            'customer_id' => self::int($row['contact_id']),
            'customer_name' => self::text($row['contact_name']),
            'currency' => self::text($currency),
            'net' => self::money($row['subtotal_minor'], $currency),
            'discount' => self::money($row['discount_minor'], $currency),
            'tax' => self::money($row['tax_minor'], $currency),
            'total' => self::money($total, $currency),
            'paid' => self::money($paid, $currency),
            'credited' => self::money($credited, $currency),
            'balance' => self::money($row['kind'] === 'sale_credit' ? 0 : max(0, $total - $paid - $credited), $currency),
            'credits_invoice_id' => self::int($row['credits_invoice_id']),
            'issued_at' => self::timestamp($row['issued_at']),
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
