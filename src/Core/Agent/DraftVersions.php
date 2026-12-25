<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Closure;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Sales\SalesRejectedException;

/**
 * The version of the invoice, bill or quote a core operation issues or sends
 * (WHIT-2055), so an approval runs for the draft it was asked for, as a plugin
 * tool's `version` does for its own records.
 *
 * The version is what the draft says, not when it was saved or how far it got:
 * issuing an invoice doesn't change it, so issuing and then sending the same
 * invoice can wait for a person side by side. Only operations that hand the
 * draft over as it is have one; one that carries its own changes doesn't.
 */
final class DraftVersions
{
    private const ROUTES = [
        '/api/accounting/invoices/{id}/issue' => 'invoice',
        '/api/accounting/invoices/{id}/send'  => 'invoice',
        '/api/accounting/bills/{id}/post'     => 'invoice',
        '/api/sales/quotes/{id}/submit'       => 'quote',
        '/api/sales/quotes/{id}/send'         => 'quote',
    ];

    /**
     * What a draft says; the quote's email is where it goes. An invoice goes to
     * the `to` of the call itself, which the card shows and nothing changes.
     */
    private const HEAD = [
        'kind', 'supplier_number', 'contact_id', 'contact_email', 'supply_date', 'due_date', 'valid_until', 'currency',
        'prices_include_tax', 'subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor', 'notes', 'terms', 'receipt_stored_file_id',
    ];

    private const LINE = [
        'variant_id', 'unit_id', 'unit', 'description', 'quantity', 'quantity_decimals', 'unit_price_minor', 'price_minor', 'discount_bp',
        'tax_code_id', 'tax_category', 'tax_bp', 'tax_minor', 'total_minor', 'line_total_minor', 'account_id', 'ou_id',
    ];

    /**
     * @param Closure(int, int): array<string, mixed> $invoice an invoice or bill with its lines, by workspace and id
     * @param Closure(int, int): array<string, mixed> $quote   a quote with its lines, by workspace and id
     */
    public function __construct(
        private readonly Closure $invoice,
        private readonly Closure $quote,
    ) {
    }

    /**
     * Null when the route hands over no draft, or the workspace has no such record.
     *
     * @param array<string, mixed> $arguments
     */
    public function for(string $path, array $arguments, int $tenantId): ?string
    {
        $record = self::ROUTES[ProposalSubjects::plainPath($path)] ?? null;
        $id     = ProposalSubjects::idOf($arguments);
        if ($record === null || $id === null) {
            return null;
        }
        try {
            $draft = $record === 'invoice' ? ($this->invoice)($tenantId, $id) : ($this->quote)($tenantId, $id);
        } catch (AccountingRejectedException | SalesRejectedException) {
            return null;
        }
        // A quote's issue date is the day it goes out, so sending it sets it.
        $head  = array_intersect_key($draft, array_flip($record === 'invoice' ? [...self::HEAD, 'issue_date'] : self::HEAD));
        $lines = array_map(
            static fn (array $line): array => array_intersect_key($line, array_flip(self::LINE)),
            array_values(array_filter(is_array($draft['lines'] ?? null) ? $draft['lines'] : [], 'is_array')),
        );

        return RouteSubjectVersionRepository::hash($head + ['lines' => $lines]);
    }
}
