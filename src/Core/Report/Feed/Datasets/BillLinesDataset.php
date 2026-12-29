<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `BillLines`: one row per line of a supplier bill or supplier credit
 * (WHIT-1554, design section 43 §4.2), the supplier side of `InvoiceLines`.
 *
 * A line changes only with its bill, so `updated_at` is the bill's. A draft's
 * lines are replaced when it is edited; the old lines are answered as deleted
 * for 90 days ({@see \Whity\Core\Report\Feed\FeedDeletions}).
 */
final class BillLinesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'BillLines';
    }

    public function entityType(): string
    {
        return 'BillLine';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::BILLS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Bill lines', 'ar' => 'بنود فواتير الموردين'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Line', 'البند', 'l.id'),
            FeedColumn::int('bill_id', 'Bill', 'فاتورة المورد', 'l.invoice_id', true),
            FeedColumn::string('bill_number', 'Bill number', 'رقم فاتورة المورد'),
            FeedColumn::date('issue_date', 'Bill date', 'تاريخ فاتورة المورد', 'i.issue_date', true),
            FeedColumn::int('line_no', 'Line number', 'رقم البند'),
            FeedColumn::int('item_id', 'Item', 'الصنف', 'l.variant_id', true),
            FeedColumn::string('description', 'Description', 'الوصف'),
            FeedColumn::decimal('quantity', 'Quantity', 'الكمية'),
            FeedColumn::string('currency', 'Currency', 'العملة', 'i.currency', true),
            FeedColumn::decimal('unit_price', 'Unit price', 'سعر الوحدة'),
            FeedColumn::decimal('discount_percent', 'Discount %', 'نسبة الخصم'),
            FeedColumn::decimal('net', 'Net', 'الصافي'),
            FeedColumn::string('tax_code', 'Tax code', 'رمز الضريبة'),
            FeedColumn::decimal('tax_rate_percent', 'Tax rate %', 'نسبة الضريبة'),
            FeedColumn::decimal('tax', 'Tax', 'الضريبة'),
            FeedColumn::decimal('total', 'Total', 'الإجمالي'),
            FeedColumn::string('account_code', 'Expense account', 'حساب المصروف', 'a.code', true),
            FeedColumn::branch('branch_id', 'Branch', 'الفرع', 'l.ou_id'),
            FeedColumn::string('branch_name', 'Branch name', 'اسم الفرع'),
            FeedColumn::changed('i.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return "SELECT l.id AS __key, i.updated_at AS __changed, l.id, l.invoice_id, i.number, i.issue_date, i.currency,
                       l.line_no, l.variant_id, l.description, l.quantity, l.quantity_decimals, l.unit_price_minor,
                       l.discount_bp, l.net_minor, t.code AS tax_code, t.rate_bp, l.tax_minor, l.total_minor,
                       a.code AS account_code, l.ou_id, o.name AS branch_name
                  FROM acc_invoice_lines l
                  JOIN acc_invoices i ON i.id = l.invoice_id AND i.tenant_id = l.tenant_id
                  LEFT JOIN acc_tax_codes t ON t.id = l.tax_code_id AND t.tenant_id = l.tenant_id
                  LEFT JOIN acc_accounts a ON a.id = l.account_id AND a.tenant_id = l.tenant_id
                  LEFT JOIN organizational_units o ON o.id = l.ou_id AND o.tenant_id = l.tenant_id
                 WHERE l.tenant_id = :tenant_id AND i.kind IN ('purchase', 'purchase_credit')";
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        unset($hasPermission);

        return [$this->branchesOf($tenantId, $callerId)->recordSql('acc_invoice_lines', 'invoice_id', 'i'), []];
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'bill_id' => self::int($row['invoice_id']),
            'bill_number' => self::text($row['number']),
            'issue_date' => self::date($row['issue_date']),
            'line_no' => self::int($row['line_no']),
            'item_id' => self::int($row['variant_id']),
            'description' => self::text($row['description']),
            'quantity' => self::scaled($row['quantity'], (int) $row['quantity_decimals']),
            'currency' => self::text($currency),
            'unit_price' => self::money($row['unit_price_minor'], $currency),
            'discount_percent' => self::scaled($row['discount_bp'], 2),
            'net' => self::money($row['net_minor'], $currency),
            'tax_code' => self::text($row['tax_code']),
            'tax_rate_percent' => self::scaled($row['rate_bp'], 2),
            'tax' => self::money($row['tax_minor'], $currency),
            'total' => self::money($row['total_minor'], $currency),
            'account_code' => self::text($row['account_code']),
            'branch_id' => self::int($row['ou_id']),
            'branch_name' => self::text($row['branch_name']),
        ];
    }
}
