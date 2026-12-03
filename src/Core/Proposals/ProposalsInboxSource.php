<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Money\Currency;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * What the monthly look at proposals suggests, in Waiting for you (WHIT-1484,
 * design section 44 §7.3, §8): a new hourly rate, and default hours that
 * finished projects keep missing. Only for people who may approve them; a rate
 * also needs access to the books, since its working shows salary totals.
 *
 * And a customer's answers to a template's questions (WHIT-1488, §12 P6), for
 * the person who sent them, until the draft they made goes out or is
 * withdrawn. It only reads.
 *
 * `meta.text` names each item's sentence and `meta` carries its parts, so a
 * screen can say it in the reader's language.
 */
final class ProposalsInboxSource implements InboxSource
{
    public const KEY = 'proposals';

    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly Calibration $calibration,
        private readonly \Closure $hasPermission,
    ) {
    }

    public function label(): string
    {
        return 'Proposals';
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
        return array_merge($this->answers($tenantId, $profileId), $this->suggestions($tenantId, $profileId));
    }

    /** @return list<InboxItem> */
    private function answers(int $tenantId, int $profileId): array
    {
        if (!($this->hasPermission)($profileId, CorePermissions::PROPOSALS_WRITE, $tenantId)) {
            return [];
        }

        return array_map(static fn (array $r): InboxItem => new InboxItem(
            id: 'answers:' . $r['id'],
            title: $r['contact_name'] . ' answered your questions',
            subtitle: 'Check the draft "' . $r['title'] . '" and send it',
            timestamp: (string) $r['answered_at'],
            status: 'waiting',
            resourceType: 'proposal',
            resourceId: (string) $r['proposal_id'],
            meta: ['text' => 'questions_answered', 'contact_name' => $r['contact_name'], 'draft_title' => $r['title'], 'url' => '/sales/proposals/' . $r['proposal_id']],
        ), $this->db->all(
            "SELECT s.id, s.answered_at, s.proposal_id, p.title, c.name AS contact_name
               FROM prop_setup_links s
               JOIN prop_proposals p ON p.tenant_id = s.tenant_id AND p.id = s.proposal_id
               JOIN contacts c ON c.tenant_id = p.tenant_id AND c.id = p.contact_id
              WHERE s.tenant_id = :tenant_id AND s.created_by_profile_id = :profile_id AND s.answered_at IS NOT NULL AND p.status = 'draft' ORDER BY s.answered_at, s.id",
            [':tenant_id' => $tenantId, ':profile_id' => $profileId]
        ));
    }

    /** @return list<InboxItem> */
    private function suggestions(int $tenantId, int $profileId): array
    {
        if (!($this->hasPermission)($profileId, CorePermissions::PROPOSALS_RATES, $tenantId)) {
            return [];
        }
        $items = [];
        foreach (($this->hasPermission)($profileId, CorePermissions::ACCOUNTING_READ, $tenantId) ? $this->db->all(
            "SELECT r.id, r.catalog_id, r.rate_minor, r.currency, r.created_at, c.name, a.rate_minor AS current_minor
               FROM prop_rates r
               JOIN prop_catalogs c ON c.tenant_id = r.tenant_id AND c.id = r.catalog_id
               LEFT JOIN prop_rates a ON a.tenant_id = r.tenant_id AND a.catalog_id = r.catalog_id AND a.status = 'approved'
              WHERE r.tenant_id = :tenant_id AND r.status = 'proposed' ORDER BY r.id",
            [':tenant_id' => $tenantId]
        ) : [] as $r) {
            $money = static fn (mixed $minor): string => Currency::display((int) $minor, (string) $r['currency']);
            $items[] = new InboxItem(
                id: 'rate:' . $r['id'],
                title: 'New hourly rate for ' . $r['name'] . '?',
                subtitle: 'Costs and hours moved: ' . $money($r['rate_minor']) . ' an hour' . ($r['current_minor'] === null ? '' : ' instead of ' . $money($r['current_minor'])),
                timestamp: (string) $r['created_at'],
                status: 'waiting',
                resourceType: 'proposal_rate',
                resourceId: (string) $r['id'],
                meta: ['text' => 'new_rate', 'catalog_name' => $r['name'], 'rate' => $money($r['rate_minor']), 'current_rate' => $r['current_minor'] === null ? null : $money($r['current_minor']), 'catalog_id' => (int) $r['catalog_id'], 'url' => '/sales/settings/rates/' . $r['catalog_id']],
            );
        }
        foreach ($this->calibration->waiting($tenantId) as $o) {
            $hours = static fn (int $minutes): string => rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.');
            $name = $o['names']['en'] ?? $o['names']['ar'] ?? $o['key'];
            $items[] = new InboxItem(
                id: 'hours:' . $o['option_id'],
                title: 'New usual hours for ' . $name . '?',
                subtitle: $o['finished_count'] . ' finished projects took about ' . $hours($o['median_minutes']) . ' hours, not ' . $hours($o['default_minutes']),
                timestamp: $o['suggested_at'],
                status: 'waiting',
                resourceType: 'proposal_option',
                resourceId: (string) $o['option_id'],
                meta: ['text' => 'new_hours', 'names' => $o['names'], 'name' => $name, 'finished_count' => $o['finished_count'], 'hours' => $hours($o['median_minutes']), 'usual_hours' => $hours($o['default_minutes']), 'catalog_id' => $o['catalog_id'], 'url' => '/sales/proposals/calibration'],
            );
        }

        return $items;
    }
}
