<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `JournalLines`: one row per line of the ledger (WHIT-1554, design section 43
 * §4.2), the facts behind every money report.
 *
 * Gated on `accounting:read`. `debit` and `credit` are in the books' base
 * currency (`currency`); `amount` is the line in the currency it was written
 * in (`original_currency`). The ledger is append-only: a line never changes
 * and is never deleted, and a correction is a reversing entry, so the change
 * column is when the entry was posted.
 */
final class JournalLinesDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'JournalLines';
    }

    public function entityType(): string
    {
        return 'JournalLine';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::ACCOUNTING_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Journal lines', 'ar' => 'بنود القيود'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Line', 'البند', 'l.id'),
            FeedColumn::int('entry_id', 'Entry', 'القيد', 'l.entry_id', true),
            FeedColumn::string('entry_number', 'Entry number', 'رقم القيد', 'e.number', true),
            FeedColumn::date('entry_date', 'Date', 'التاريخ', 'l.entry_date', true),
            FeedColumn::int('account_id', 'Account', 'الحساب', 'l.account_id', true),
            FeedColumn::string('account_code', 'Account code', 'رمز الحساب', 'a.code', true),
            FeedColumn::string('account_name', 'Account name', 'اسم الحساب'),
            FeedColumn::branch('branch_id', 'Branch', 'الفرع', 'l.ou_id'),
            FeedColumn::int('contact_id', 'Contact', 'جهة الاتصال', 'l.contact_id', true),
            FeedColumn::string('currency', 'Currency (the books\')', 'العملة (عملة الدفاتر)'),
            FeedColumn::decimal('debit', 'Debit', 'مدين'),
            FeedColumn::decimal('credit', 'Credit', 'دائن'),
            FeedColumn::string('original_currency', 'Written in', 'العملة الأصلية', 'l.currency', true),
            FeedColumn::decimal('amount', 'Amount as written', 'المبلغ بالعملة الأصلية'),
            FeedColumn::string('description', 'Description', 'الوصف'),
            FeedColumn::string('memo', 'Entry memo', 'بيان القيد'),
            FeedColumn::string('source', 'Source', 'المصدر', 'e.source_type', true),
            FeedColumn::int('source_id', 'Source record', 'السجل المصدر', 'e.source_id', true),
            FeedColumn::int('reverses_entry_id', 'Reverses entry', 'يعكس القيد', 'e.reverses_entry_id', true),
            FeedColumn::int('posted_by_id', 'Posted by', 'رحّله', 'e.posted_by_profile_id', true),
            FeedColumn::changed('e.posted_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT l.id AS __key, e.posted_at AS __changed, l.id, l.entry_id, e.number AS entry_number, l.entry_date,
                       l.account_id, a.code AS account_code, a.name AS account_name, l.ou_id, l.contact_id,
                       bk.base_currency, l.debit_minor, l.credit_minor, l.currency, l.amount_minor, l.description,
                       e.memo, e.source_type, e.source_id, e.reverses_entry_id, e.posted_by_profile_id
                  FROM acc_lines l
                  JOIN acc_entries e ON e.id = l.entry_id AND e.tenant_id = l.tenant_id
                  LEFT JOIN acc_accounts a ON a.id = l.account_id AND a.tenant_id = l.tenant_id
                  LEFT JOIN acc_books bk ON bk.tenant_id = l.tenant_id
                 WHERE l.tenant_id = :tenant_id';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        unset($hasPermission);

        return [$this->branchesOf($tenantId, $callerId)->sql('l.ou_id'), []];
    }

    protected function present(array $row): array
    {
        $base = $row['base_currency'];
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'entry_id' => self::int($row['entry_id']),
            'entry_number' => self::text($row['entry_number']),
            'entry_date' => self::date($row['entry_date']),
            'account_id' => self::int($row['account_id']),
            'account_code' => self::text($row['account_code']),
            'account_name' => self::text($row['account_name']),
            'branch_id' => self::int($row['ou_id']),
            'contact_id' => self::int($row['contact_id']),
            'currency' => self::text($base),
            'debit' => self::money($row['debit_minor'], $base),
            'credit' => self::money($row['credit_minor'], $base),
            'original_currency' => self::text($currency),
            'amount' => self::money($row['amount_minor'], $currency),
            'description' => self::text($row['description']),
            'memo' => self::text($row['memo']),
            'source' => self::text($row['source_type']),
            'source_id' => self::int($row['source_id']),
            'reverses_entry_id' => self::int($row['reverses_entry_id']),
            'posted_by_id' => self::int($row['posted_by_profile_id']),
        ];
    }
}
