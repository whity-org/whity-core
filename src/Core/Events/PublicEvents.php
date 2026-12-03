<?php

declare(strict_types=1);

namespace Whity\Core\Events;

use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Hooks\Events;

/**
 * The events people may choose from (design sections 46 §4 and 47 §6,
 * WHIT-1504): a short declared list with names of its own, not every internal
 * hook. A channel's posts use it now; webhooks to other programs (X2) will.
 *
 * Each one says which hook it follows, always the `.async` twin of something
 * that already happened and never one a listener can refuse, which record it is
 * about, and the permission that record's own screen asks for. The names are
 * kept in the database and will be in other people's programs: never rename one.
 */
final class PublicEvents
{
    /**
     * `id`: the payload's key for the record. `only`: what else the payload must
     * say. `words`: what it is called where nothing translates it.
     *
     * @var array<string, array{group: string, hook: string, record: string, id: string, only?: array<string, string>, permission: string, words: string}>
     */
    public const ALL = [
        'lead.created' => ['group' => 'sales', 'hook' => Events::CRM_LEAD_CREATED_ASYNC, 'record' => 'lead', 'id' => 'lead_id', 'permission' => CorePermissions::LEADS_READ, 'words' => 'New lead'],
        'deal.created' => ['group' => 'sales', 'hook' => Events::CRM_DEAL_CREATED_ASYNC, 'record' => 'deal', 'id' => 'deal_id', 'permission' => CorePermissions::DEALS_READ, 'words' => 'New deal'],
        'deal.won' => ['group' => 'sales', 'hook' => Events::CRM_DEAL_WON_ASYNC, 'record' => 'deal', 'id' => 'deal_id', 'permission' => CorePermissions::DEALS_READ, 'words' => 'Deal won'],
        'deal.lost' => ['group' => 'sales', 'hook' => Events::CRM_DEAL_LOST_ASYNC, 'record' => 'deal', 'id' => 'deal_id', 'permission' => CorePermissions::DEALS_READ, 'words' => 'Deal lost'],
        'quote.sent' => ['group' => 'sales', 'hook' => Events::SALES_QUOTE_SENT_ASYNC, 'record' => 'quote', 'id' => 'quote_id', 'permission' => CorePermissions::QUOTES_READ, 'words' => 'Quote sent'],
        'quote.accepted' => ['group' => 'sales', 'hook' => Events::SALES_QUOTE_ACCEPTED_ASYNC, 'record' => 'quote', 'id' => 'quote_id', 'permission' => CorePermissions::QUOTES_READ, 'words' => 'Quote accepted'],
        'quote.declined' => ['group' => 'sales', 'hook' => Events::SALES_QUOTE_DECLINED_ASYNC, 'record' => 'quote', 'id' => 'quote_id', 'permission' => CorePermissions::QUOTES_READ, 'words' => 'Quote declined'],
        'proposal.sent' => ['group' => 'sales', 'hook' => Events::PROPOSALS_PROPOSAL_SENT_ASYNC, 'record' => 'proposal', 'id' => 'proposal_id', 'permission' => CorePermissions::PROPOSALS_READ, 'words' => 'Proposal sent'],
        'proposal.phase_accepted' => ['group' => 'sales', 'hook' => Events::PROPOSALS_PHASE_ACCEPTED_ASYNC, 'record' => 'proposal', 'id' => 'proposal_id', 'permission' => CorePermissions::PROPOSALS_READ, 'words' => 'Proposal phase accepted'],
        'proposal.phase_declined' => ['group' => 'sales', 'hook' => Events::PROPOSALS_PHASE_DECLINED_ASYNC, 'record' => 'proposal', 'id' => 'proposal_id', 'permission' => CorePermissions::PROPOSALS_READ, 'words' => 'Proposal phase declined'],
        'invoice.issued' => ['group' => 'money', 'hook' => Events::ACCOUNTING_INVOICE_ISSUED_ASYNC, 'record' => 'invoice', 'id' => 'invoice_id', 'only' => ['kind' => 'sale'], 'permission' => CorePermissions::INVOICES_READ, 'words' => 'Invoice issued'],
        'invoice.paid' => ['group' => 'money', 'hook' => Events::ACCOUNTING_INVOICE_PAID_ASYNC, 'record' => 'invoice', 'id' => 'invoice_id', 'only' => ['kind' => 'sale'], 'permission' => CorePermissions::INVOICES_READ, 'words' => 'Invoice paid'],
        'bill.recorded' => ['group' => 'money', 'hook' => Events::ACCOUNTING_BILL_POSTED_ASYNC, 'record' => 'bill', 'id' => 'invoice_id', 'only' => ['kind' => 'purchase'], 'permission' => CorePermissions::BILLS_READ, 'words' => 'Supplier bill recorded'],
        'bill.paid' => ['group' => 'money', 'hook' => Events::ACCOUNTING_BILL_PAID_ASYNC, 'record' => 'bill', 'id' => 'invoice_id', 'only' => ['kind' => 'purchase'], 'permission' => CorePermissions::BILLS_READ, 'words' => 'Supplier bill paid'],
        'item.low' => ['group' => 'stock', 'hook' => Events::STOCK_LEVEL_BELOW_REORDER_ASYNC, 'record' => 'item', 'id' => 'variant_id', 'permission' => CorePermissions::INVENTORY_READ, 'words' => 'Item running low'],
        'purchase_order.approved' => ['group' => 'stock', 'hook' => Events::INVENTORY_ORDER_APPROVED_ASYNC, 'record' => 'purchase_order', 'id' => 'order_id', 'only' => ['kind' => 'purchase'], 'permission' => CorePermissions::PURCHASES_READ, 'words' => 'Purchase order approved'],
        'purchase_order.received' => ['group' => 'stock', 'hook' => Events::INVENTORY_ORDER_DONE_ASYNC, 'record' => 'purchase_order', 'id' => 'order_id', 'only' => ['kind' => 'purchase'], 'permission' => CorePermissions::PURCHASES_READ, 'words' => 'Purchase order received'],
    ];

    /**
     * The id this happening carries, or null when it isn't one of these after
     * all (a credit note is not an invoice).
     *
     * @param array<string, mixed> $payload what the hook carried
     */
    public static function about(string $name, array $payload): ?int
    {
        $event = self::ALL[$name] ?? null;
        if ($event === null) {
            return null;
        }
        foreach ($event['only'] ?? [] as $key => $value) {
            if (($payload[$key] ?? null) !== $value) {
                return null;
            }
        }
        $id = (int) ($payload[$event['id']] ?? 0);

        return $id > 0 ? $id : null;
    }
}
