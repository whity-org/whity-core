<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Inventory\InventoryDb;

/**
 * A deal's quotes and invoices (WHIT-1455, design section 42 §6.4, register
 * CR.13-CR.14).
 *
 * A quote names its deal (`sales_quotes.deal_id`); so may an invoice made
 * from the deal (`acc_invoices.deal_id`). An invoice made from one of the
 * deal's quotes is the deal's through the quote's conversion, so nothing is
 * copied. Linking checks the quote or invoice is the workspace's and to the
 * deal's customer (or its company's people).
 *
 * When a customer accepts a deal's quote and the deal is still open, the
 * deal carries `accepted_quote`: its owner is asked "Quote accepted: mark as
 * won?" (on the deal and in Waiting for you), never moved on its own (Q4).
 * A proposal's quotes are its phases (section 44 §11): the prompt names the
 * proposal, once for the deal however many phases were accepted.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class DealLinks
{
    public function __construct(private readonly InventoryDb $db, private readonly Deals $deals)
    {
    }

    /** @return list<array<string, mixed>> the deal's quotes, newest first (the latest revision of each) */
    public function quotes(int $tenantId, int $dealId): array
    {
        return array_map(static fn (array $q): array => [
            'id' => (int) $q['id'],
            'number' => is_string($q['number']) ? $q['number'] : null,
            'revision' => (int) $q['revision'],
            'status' => (string) $q['status'],
            'total_minor' => (int) $q['total_minor'],
            'currency' => (string) $q['currency'],
            'valid_until' => substr((string) $q['valid_until'], 0, 10),
            'sent_at' => is_string($q['sent_at']) ? $q['sent_at'] : null,
            'decided_at' => is_string($q['decided_at']) ? $q['decided_at'] : null,
        ], $this->db->all(
            "SELECT id, number, revision, status, total_minor, currency, valid_until, sent_at, decided_at
               FROM sales_quotes WHERE tenant_id = :tenant_id AND deal_id = :deal_id AND status <> 'replaced'
              ORDER BY id DESC LIMIT 100",
            [':tenant_id' => $tenantId, ':deal_id' => $dealId]
        ));
    }

    /** @return list<array<string, mixed>> the deal's invoices: its own and those made from its quotes */
    public function invoices(int $tenantId, int $dealId, string $theirs = ''): array
    {
        return array_map(static fn (array $i): array => [
            'id' => (int) $i['id'],
            'kind' => (string) $i['kind'],
            'number' => is_string($i['number']) ? $i['number'] : null,
            'status' => (string) $i['status'],
            'total_minor' => (int) $i['total_minor'],
            'paid_minor' => (int) $i['paid_minor'],
            'currency' => (string) $i['currency'],
            'issue_date' => is_string($i['issue_date']) ? substr($i['issue_date'], 0, 10) : null,
            'due_date' => is_string($i['due_date']) ? substr($i['due_date'], 0, 10) : null,
        ], $this->db->all(
            "SELECT i.id, i.kind, i.number, i.status, i.total_minor, i.paid_minor, i.currency, i.issue_date, i.due_date
               FROM acc_invoices i
              WHERE i.tenant_id = :tenant_id AND i.kind IN ('sale', 'sale_credit')
                AND (i.deal_id = :deal_id OR i.id IN (
                    SELECT c.target_id FROM sales_quote_conversions c JOIN sales_quotes q ON q.tenant_id = c.tenant_id AND q.id = c.quote_id
                     WHERE c.tenant_id = :tenant_id2 AND c.target = 'invoice' AND q.deal_id = :deal_id2)
                    OR i.quote_id IN (SELECT q.id FROM sales_quotes q WHERE q.tenant_id = :tenant_id3 AND q.deal_id = :deal_id3)){$theirs}
              ORDER BY i.id DESC LIMIT 100",
            [':tenant_id' => $tenantId, ':deal_id' => $dealId, ':tenant_id2' => $tenantId, ':deal_id2' => $dealId, ':tenant_id3' => $tenantId, ':deal_id3' => $dealId]
        ));
    }

    /**
     * The deal's latest accepted quote while the deal is open, for "Quote
     * accepted: mark as won?"; null otherwise.
     *
     * @return array{id: int, number: ?string, total_minor: int, currency: string, decided_at: ?string, proposal_id: ?int, proposal_number: ?string}|null
     */
    public function acceptedQuote(int $tenantId, int $dealId): ?array
    {
        $row = $this->db->one(
            "SELECT q.id, q.number, q.total_minor, q.currency, q.decided_at, p.id AS proposal_id, p.number AS proposal_number
               FROM sales_quotes q JOIN crm_deals d ON d.tenant_id = q.tenant_id AND d.id = q.deal_id
               LEFT JOIN prop_proposals p ON p.tenant_id = q.tenant_id AND p.id = q.proposal_id
              WHERE q.tenant_id = :tenant_id AND q.deal_id = :deal_id AND q.status IN ('accepted', 'converted') AND d.status = 'open'
              ORDER BY q.decided_at DESC, q.id DESC LIMIT 1",
            [':tenant_id' => $tenantId, ':deal_id' => $dealId]
        );

        return $row === null ? null : [
            'id' => (int) $row['id'], 'number' => is_string($row['number']) ? $row['number'] : null,
            'total_minor' => (int) $row['total_minor'], 'currency' => (string) $row['currency'],
            'decided_at' => is_string($row['decided_at']) ? $row['decided_at'] : null,
            'proposal_id' => InventoryDb::int($row['proposal_id']), 'proposal_number' => is_string($row['proposal_number']) ? $row['proposal_number'] : null,
        ];
    }

    /**
     * Open deals of an owner with an accepted quote, for Waiting for you:
     * each deal once, with its latest.
     *
     * @return list<array{deal_id: int, title: string, quote_id: int, number: ?string, decided_at: string, proposal_number: ?string}>
     */
    public function acceptedForOwner(int $tenantId, int $profileId, int $limit = 100): array
    {
        return array_map(static fn (array $r): array => [
            'deal_id' => (int) $r['deal_id'], 'title' => (string) $r['title'], 'quote_id' => (int) $r['quote_id'],
            'number' => is_string($r['number']) ? $r['number'] : null, 'decided_at' => (string) $r['decided_at'],
            'proposal_number' => is_string($r['proposal_number']) ? $r['proposal_number'] : null,
        ], $this->db->all(
            "SELECT d.id AS deal_id, d.title, q.id AS quote_id, q.number, q.decided_at, p.number AS proposal_number
               FROM crm_deals d JOIN sales_quotes q ON q.tenant_id = d.tenant_id AND q.deal_id = d.id
               LEFT JOIN prop_proposals p ON p.tenant_id = q.tenant_id AND p.id = q.proposal_id
              WHERE d.tenant_id = :tenant_id AND d.owner_profile_id = :profile_id AND d.status = 'open' AND d.archived_at IS NULL
                AND q.status IN ('accepted', 'converted') AND q.decided_at IS NOT NULL
                AND NOT EXISTS (SELECT 1 FROM sales_quotes n WHERE n.tenant_id = q.tenant_id AND n.deal_id = q.deal_id AND n.status IN ('accepted', 'converted')
                                   AND (n.decided_at > q.decided_at OR (n.decided_at = q.decided_at AND n.id > q.id)))
              ORDER BY q.decided_at DESC LIMIT :limit",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId, ':limit' => max(1, min(500, $limit))]
        ));
    }

    /** Links a quote to a deal, or unlinks it (`$dealId` null). */
    public function setQuoteDeal(int $tenantId, DealViewer $viewer, int $quoteId, ?int $dealId): void
    {
        $quote = $this->db->one('SELECT id, contact_id, deal_id, number FROM sales_quotes WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $quoteId])
            ?? throw CrmRejectedException::field('quote_id', 'Choose a quote of this workspace', code: 'choose_quote');
        if ($quote['deal_id'] !== null) {
            $this->deals->get($tenantId, $viewer, (int) $quote['deal_id']);
        }
        if ($dealId !== null) {
            $this->customerMatches($tenantId, $viewer, $dealId, (int) $quote['contact_id'], 'quote_id');
        }
        // Every revision of a numbered quote follows it.
        if (is_string($quote['number']) && $quote['number'] !== '') {
            $this->db->run(
                'UPDATE sales_quotes SET deal_id = :deal_id, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND number = :number',
                [':deal_id' => $dealId, ':tenant_id' => $tenantId, ':number' => $quote['number']]
            );

            return;
        }
        $this->db->run('UPDATE sales_quotes SET deal_id = :deal_id, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id', [':deal_id' => $dealId, ':tenant_id' => $tenantId, ':id' => $quoteId]);
    }

    /**
     * Links a sales invoice or credit note to a deal, or unlinks it.
     *
     * @param string $theirs the invoices (`i`) this person reads, as {@see \Whity\Core\Accounting\BranchedInvoices::readable()} says
     */
    public function setInvoiceDeal(int $tenantId, DealViewer $viewer, int $invoiceId, ?int $dealId, string $theirs = ''): void
    {
        $invoice = $this->db->one(
            "SELECT i.id, i.contact_id, i.deal_id FROM acc_invoices i WHERE i.tenant_id = :tenant_id AND i.id = :id AND i.kind IN ('sale', 'sale_credit'){$theirs}",
            [':tenant_id' => $tenantId, ':id' => $invoiceId]
        ) ?? throw CrmRejectedException::field('invoice_id', 'Choose a sales invoice of this workspace', code: 'choose_invoice');
        if ($invoice['deal_id'] !== null) {
            $this->deals->get($tenantId, $viewer, (int) $invoice['deal_id']);
        }
        if ($dealId !== null) {
            $this->customerMatches($tenantId, $viewer, $dealId, (int) $invoice['contact_id'], 'invoice_id');
        }
        $this->db->run('UPDATE acc_invoices SET deal_id = :deal_id WHERE tenant_id = :tenant_id AND id = :id', [':deal_id' => $dealId, ':tenant_id' => $tenantId, ':id' => $invoiceId]);
    }

    /**
     * A quote or invoice goes on a deal of the same customer: the deal's
     * person, its company, or someone who works there. A deal with no
     * customer yet takes any.
     */
    private function customerMatches(int $tenantId, DealViewer $viewer, int $dealId, int $contactId, string $field): void
    {
        $deal = $this->deals->get($tenantId, $viewer, $dealId);
        $allowed = array_filter([$deal['contact_id'], $deal['company_id']], static fn (mixed $v): bool => $v !== null);
        if ($allowed === []) {
            return;
        }
        $companyOf = InventoryDb::int($this->db->one('SELECT company_id FROM contacts WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $contactId])['company_id'] ?? null);
        if (!in_array($contactId, $allowed, true) && ($companyOf === null || !in_array($companyOf, $allowed, true))) {
            throw CrmRejectedException::field($field, 'It is to another customer than the deal\'s', code: 'other_customer');
        }
    }
}
