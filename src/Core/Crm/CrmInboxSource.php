<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * The sales pipeline in Waiting for you (WHIT-1455, design section 42 §8,
 * §6.4, CR.13, CR.23):
 *
 * - each planned activity assigned to you that is due ("Call Awss about the
 *   tasting", from its due time), until it is done;
 * - each open deal you own whose customer accepted a quote or a proposal's
 *   phase, once: "Quote accepted: mark as won?", "Proposal accepted: …". It goes when the deal is won or lost, or the quote leaves
 *   the deal. Never moved on its own (owner, 1 Dec 2026, Q4).
 *
 * `meta.text` names each item's sentence and `meta` carries its parts, so a
 * screen can say it in the reader's language; `title` and `subtitle` are the
 * English for everything else.
 *
 * Items name `crm_deal` (or `contact` for an activity on a contact alone) so
 * the screens open the record.
 */
final class CrmInboxSource implements InboxSource
{
    public const KEY = 'crm';

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     */
    public function __construct(
        private readonly Activities $activities,
        private readonly DealLinks $links,
        private readonly \Closure $hasPermission,
    ) {
    }

    public function label(): string
    {
        return 'Sales pipeline';
    }

    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        return array_slice($this->items($tenantId, $profileId), $offset, $limit);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return count($this->items($tenantId, $profileId));
    }

    /** @return list<InboxItem> */
    private function items(int $tenantId, int $profileId): array
    {
        if (!($this->hasPermission)($profileId, CorePermissions::DEALS_READ, $tenantId)) {
            return [];
        }
        $items = [];
        foreach ($this->activities->dueFor($tenantId, $profileId) as $a) {
            $about = $a['deal_title'] ?? $a['contact_name'] ?? '';
            $items[] = new InboxItem(
                id: 'activity:' . $a['id'],
                title: $a['subject'] !== '' ? $a['subject'] : ucfirst((string) $a['kind']),
                subtitle: $about !== '' ? 'Next step on ' . $about : 'Next step',
                timestamp: (string) $a['due_at'],
                status: 'waiting',
                resourceType: $a['deal_id'] !== null ? 'crm_deal' : 'contact',
                resourceId: (string) ($a['deal_id'] ?? $a['contact_id']),
                meta: ['text' => 'next_step', 'subject' => $a['subject'], 'about' => $about, 'activity_id' => $a['id'], 'kind' => $a['kind'], 'url' => $a['deal_id'] !== null ? '/sales/deals/' . $a['deal_id'] : '/contacts/' . $a['contact_id']],
            );
        }
        foreach ($this->links->acceptedForOwner($tenantId, $profileId) as $d) {
            $items[] = new InboxItem(
                id: 'quote-accepted:' . $d['deal_id'] . ':' . $d['quote_id'],
                title: ($d['proposal_number'] !== null ? 'Proposal accepted: mark ' : 'Quote accepted: mark ') . $d['title'] . ' as won?',
                subtitle: $d['proposal_number'] !== null ? 'The customer accepted ' . $d['proposal_number'] : ($d['number'] !== null ? 'The customer accepted ' . $d['number'] : 'The customer accepted the quote'),
                timestamp: $d['decided_at'],
                status: 'waiting',
                resourceType: 'crm_deal',
                resourceId: (string) $d['deal_id'],
                meta: ['text' => $d['proposal_number'] !== null ? 'proposal_accepted' : 'quote_accepted', 'deal_title' => $d['title'], 'number' => $d['proposal_number'] ?? $d['number'], 'quote_id' => $d['quote_id'], 'url' => '/sales/deals/' . $d['deal_id']],
            );
        }
        usort($items, static fn (InboxItem $a, InboxItem $b): int => strcmp($a->timestamp, $b->timestamp));

        return $items;
    }
}
