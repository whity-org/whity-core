<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\TimeLog\TimeLog;

/**
 * One time code per accepted option (WHIT-1484, design section 44 §8, §11), so
 * the hours logged to it can be compared with what was estimated. Billable,
 * and for the proposal's customer. Safe to run again for the same phase.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class ProposalTimeCodes
{
    private readonly TimeLog $time;

    public function __construct(private readonly InventoryDb $db)
    {
        $this->time = new TimeLog($db);
    }

    public function open(int $tenantId, int $proposalId, int $phaseId): void
    {
        $items = $this->db->all(
            'SELECT i.id, o.key, v.name, v.names, p.number, p.title, p.contact_id
               FROM prop_proposal_items i
               JOIN prop_proposals p ON p.tenant_id = i.tenant_id AND p.id = i.proposal_id
               JOIN prop_options o ON o.tenant_id = i.tenant_id AND o.id = i.option_id
               JOIN prop_option_versions v ON v.tenant_id = i.tenant_id AND v.id = i.option_version_id
              WHERE i.tenant_id = :tenant_id AND i.proposal_id = :proposal_id AND i.phase_quote_id = :phase_id
                AND NOT EXISTS (SELECT 1 FROM time_codes c WHERE c.tenant_id = i.tenant_id AND c.proposal_item_id = i.id)
              ORDER BY i.position, i.id',
            [':tenant_id' => $tenantId, ':proposal_id' => $proposalId, ':phase_id' => $phaseId]
        );
        foreach ($items as $item) {
            $names = ProposalText::decode($item['names']);
            $names = $names === [] ? ['en' => (string) $item['name']] : $names;
            // "Android app, Ordering app": the option first, since that is what people log to.
            $names = array_map(static fn (string $name): string => mb_substr($name . ' · ' . $item['title'], 0, 200), $names);
            $this->time->createCode($tenantId, [
                'code' => $this->key($tenantId, (string) $item['number'], (string) $item['key'], (int) $item['id']),
                'name' => $names, 'billable' => true, 'contact_id' => (int) $item['contact_id'],
            ], null, ['kind' => 'proposal_item', 'proposal_item_id' => (int) $item['id']]);
        }
    }

    /** `prp-0042-android`, or with the item's id where that is taken. */
    private function key(int $tenantId, string $number, string $option, int $itemId): string
    {
        $key = trim(substr((string) preg_replace('/[^a-z0-9_.-]+/', '-', strtolower($number . '-' . $option)), 0, 40), '-_.');
        $taken = $this->db->one('SELECT id FROM time_codes WHERE tenant_id = :tenant_id AND code = :code', [':tenant_id' => $tenantId, ':code' => $key]) !== null;

        return $key === '' || $taken ? 'item-' . $itemId : $key;
    }
}
