<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed\Datasets;

use Whity\Core\Accounting\BranchedPayments;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedColumn;
use Whity\Core\Report\Feed\SqlFeedDataset;

/**
 * `Payments`: one row per payment received (`in`) or made (`out`)
 * (WHIT-1469, design section 43 §4.2), gated on `payments:read` like the
 * payments screen. `allocated` is what the payment has settled so far.
 */
final class PaymentsDataset extends SqlFeedDataset
{
    public function entitySet(): string
    {
        return 'Payments';
    }

    public function entityType(): string
    {
        return 'Payment';
    }

    public function requiredPermission(): string
    {
        return CorePermissions::PAYMENTS_READ;
    }

    protected function titles(): array
    {
        return ['en' => 'Payments', 'ar' => 'الدفعات'];
    }

    public function feedColumns(): array
    {
        return [
            FeedColumn::key('id', 'Payment', 'الدفعة', 'p.id'),
            FeedColumn::string('payment_number', 'Number', 'الرقم', 'p.number', true),
            FeedColumn::string('direction', 'Direction (in or out)', 'الاتجاه (وارد أو صادر)', 'p.direction', true),
            FeedColumn::date('paid_on', 'Date', 'التاريخ', 'p.paid_on', true),
            FeedColumn::int('contact_id', 'Customer or supplier', 'العميل أو المورد', 'p.contact_id', true),
            FeedColumn::string('contact_name', 'Customer or supplier name', 'اسم العميل أو المورد'),
            FeedColumn::string('method', 'Method', 'طريقة الدفع', 'p.method', true),
            FeedColumn::string('currency', 'Currency', 'العملة', 'p.currency', true),
            FeedColumn::decimal('amount', 'Amount', 'المبلغ'),
            FeedColumn::decimal('fee', 'Fee', 'الرسوم'),
            FeedColumn::decimal('allocated', 'Allocated', 'المخصص للفواتير'),
            FeedColumn::string('status', 'Status', 'الحالة', 'p.status', true),
            FeedColumn::string('cheque_status', 'Cheque status', 'حالة الشيك', 'p.cheque_status', true),
            FeedColumn::date('cheque_due_on', 'Cheque due', 'استحقاق الشيك'),
            FeedColumn::string('account_code', 'Paid into or from', 'الحساب', 'a.code', true),
            FeedColumn::string('reference', 'Reference', 'المرجع'),
            FeedColumn::dateTime('created_at', 'Created', 'وقت الإنشاء'),
            FeedColumn::changed('p.updated_at'),
            FeedColumn::deleted(),
        ];
    }

    protected function baseQuery(): string
    {
        return 'SELECT p.id AS __key, p.updated_at AS __changed, p.id, p.number, p.direction, p.paid_on, p.contact_id,
                       c.name AS contact_name, p.method, p.currency, p.amount_minor, p.fee_minor, p.status, p.cheque_status,
                       p.cheque_due_on, a.code AS account_code, p.reference, p.created_at,
                       (SELECT COALESCE(SUM(al.amount_minor), 0) FROM acc_allocations al
                         WHERE al.tenant_id = p.tenant_id AND al.payment_id = p.id AND al.reversed_at IS NULL) AS allocated_minor
                  FROM acc_payments p
                  LEFT JOIN contacts c ON c.id = p.contact_id AND c.tenant_id = p.tenant_id
                  LEFT JOIN acc_accounts a ON a.id = p.account_id AND a.tenant_id = p.tenant_id
                 WHERE p.tenant_id = :tenant_id';
    }

    protected function visibility(int $tenantId, int $callerId, callable $hasPermission): array
    {
        unset($hasPermission);

        return [BranchedPayments::sql($this->branchesOf($tenantId, $callerId), 'p'), []];
    }

    protected function present(array $row): array
    {
        $currency = $row['currency'];

        return [
            'id' => (int) $row['id'],
            'payment_number' => self::text($row['number']),
            'direction' => self::text($row['direction']),
            'paid_on' => self::date($row['paid_on']),
            'contact_id' => self::int($row['contact_id']),
            'contact_name' => self::text($row['contact_name']),
            'method' => self::text($row['method']),
            'currency' => self::text($currency),
            'amount' => self::money($row['amount_minor'], $currency),
            'fee' => self::money($row['fee_minor'], $currency),
            'allocated' => self::money($row['allocated_minor'], $currency),
            'status' => self::text($row['status']),
            'cheque_status' => self::text($row['cheque_status']),
            'cheque_due_on' => self::date($row['cheque_due_on']),
            'account_code' => self::text($row['account_code']),
            'reference' => self::text($row['reference']),
            'created_at' => self::timestamp($row['created_at']),
        ];
    }
}
