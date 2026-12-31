<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\Money\Currency;
use Whity\Core\RBAC\CorePermissions;

/**
 * Quotes (WHIT-2300): the number, the customer and the amount, and whether it
 * was answered. The list shows one row for a quote however often it was
 * revised, and so does this.
 */
final class QuotesSearchSource extends RecordSource
{
    public function type(): string
    {
        return 'quote';
    }

    public function label(): array
    {
        return ['en' => 'Quotes', 'ar' => 'عروض الأسعار'];
    }

    public function permission(): string
    {
        return CorePermissions::QUOTES_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        return new SearchableRecords(
            'quote',
            'sales_quotes q LEFT JOIN contacts c ON c.tenant_id = q.tenant_id AND c.id = q.contact_id',
            'q.id',
            [
                'number' => ['q.number', SearchableRecords::TITLE],
                'who'    => ['c.name', SearchableRecords::TITLE],
                'total'  => [$this->amount('q.total_minor', 'q.currency'), SearchableRecords::SUBTITLE],
            ],
            "q.tenant_id = :tenant_id AND q.status <> 'replaced'
                AND NOT (q.status IN ('draft', 'waiting_approval', 'ready') AND q.replaces_id IS NOT NULL)",
            [':tenant_id' => $context->tenantId],
            static fn (array $row): SearchHit => new SearchHit(
                'quote',
                (string) $row['id'],
                implode(' · ', array_filter([(string) $row['number'], (string) $row['who']])),
                Currency::display((int) $row['total_minor'], (string) $row['currency']),
                '/sales/quotes/' . $row['id'],
            ),
            also: ['total_minor' => 'q.total_minor', 'currency' => 'q.currency'],
            at: 'COALESCE(' . $this->startOf('q.issue_date') . ', q.created_at)',
            states: [
                'draft'     => "q.status = 'draft'",
                'waiting'   => "q.status IN ('sent', 'waiting_approval')",
                'accepted'  => "q.status IN ('accepted', 'converted')",
                'declined'  => "q.status = 'declined'",
                'cancelled' => "q.status = 'cancelled'",
            ],
            links: ['who' => new SearchLink('contacts', 'name', 'id', ['q.contact_id'])],
            amounts: ['total' => 'q.total_minor'],
        );
    }
}
