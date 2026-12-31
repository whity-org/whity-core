<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Money\Currency;
use Whity\Core\RBAC\CorePermissions;

/**
 * Invoices, or bills (WHIT-2300): the number, the customer or supplier and the
 * amount, and whether it is paid. Someone who reads some branches only finds
 * those branches' invoices, as in the list.
 */
final class InvoicesSearchSource extends RecordSource
{
    public function __construct(PDO $db, private readonly BranchedInvoices $branches, private readonly bool $bills = false)
    {
        parent::__construct($db);
    }

    public function type(): string
    {
        return $this->bills ? 'bill' : 'invoice';
    }

    public function label(): array
    {
        return $this->bills ? ['en' => 'Bills', 'ar' => 'فواتير الموردين'] : ['en' => 'Invoices', 'ar' => 'الفواتير'];
    }

    public function permission(): string
    {
        return $this->bills ? CorePermissions::BILLS_READ : CorePermissions::INVOICES_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $kinds = $this->bills ? "'purchase', 'purchase_credit'" : "'sale', 'sale_credit'";
        // A credit note is owed by us, so it is never unpaid.
        $owed = "i.status IN ('issued', 'partly_paid') AND i.kind IN ('sale', 'purchase')";
        $type = $this->type();
        $page = $this->bills ? '/money/bills/' : '/money/invoices/';

        return new SearchableRecords(
            $type,
            'acc_invoices i LEFT JOIN contacts c ON c.tenant_id = i.tenant_id AND c.id = i.contact_id',
            'i.id',
            [
                'number'          => ['i.number', SearchableRecords::TITLE],
                'supplier_number' => ['i.supplier_number', SearchableRecords::TITLE],
                'who'             => ['c.name', SearchableRecords::TITLE],
                'total'           => [$this->amount('i.total_minor', 'i.currency'), SearchableRecords::SUBTITLE],
                'notes'           => ['i.notes', SearchableRecords::INSIDE],
            ],
            "i.tenant_id = :tenant_id AND i.kind IN ({$kinds})" . $this->branches->readable($context->tenantId, $context->profileId, 'i', $this->bills),
            [':tenant_id' => $context->tenantId],
            static fn (array $row): SearchHit => new SearchHit(
                $type,
                (string) $row['id'],
                implode(' · ', array_filter([(string) ($row['number'] ?: $row['supplier_number']), (string) $row['who']])),
                Currency::display((int) $row['total_minor'], (string) $row['currency']),
                $page . $row['id'],
            ),
            also: ['total_minor' => 'i.total_minor', 'currency' => 'i.currency'],
            // A draft has no day yet.
            at: 'COALESCE(' . $this->startOf('i.issue_date') . ', i.created_at)',
            states: [
                'unpaid'    => $owed,
                'overdue'   => "{$owed} AND i.due_date < '" . gmdate('Y-m-d') . "'",
                'paid'      => "i.status = 'paid'",
                'draft'     => "i.status = 'draft'",
                'waiting'   => "i.status = 'waiting_approval'",
                'cancelled' => "i.status = 'cancelled'",
            ],
            links: ['who' => new SearchLink('contacts', 'name', 'id', ['i.contact_id'])],
            table: ['acc_invoices', 'i'],
            amounts: ['total' => 'i.total_minor'],
        );
    }
}
