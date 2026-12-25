<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

use Whity\Core\Inventory\InventoryDb;

/**
 * Who is looking at deals, and whether they see everyone's (design section 42
 * §10.1, CR.16). With `crm.own_deals_only` off everyone with `deals:read`
 * sees all deals; with it on, only `deals:manage` does, and others see the
 * deals they own or have an activity assigned on (from WHIT-1455).
 *
 * A plugin or a system job reads as {@see everyone()}.
 */
final class DealViewer
{
    private function __construct(
        public readonly ?int $profileId,
        public readonly bool $seesAll,
        public readonly bool $canManage,
    ) {
    }

    public static function person(int $profileId, bool $ownDealsOnly, bool $canManage): self
    {
        return new self($profileId, !$ownDealsOnly || $canManage, $canManage);
    }

    public static function everyone(?int $profileId = null): self
    {
        return new self($profileId, true, true);
    }

    /**
     * The SQL that limits `crm_deals d` to what this viewer sees, with its
     * parameters; empty when they see everything.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    public function where(string $alias = 'd'): array
    {
        if ($this->seesAll) {
            return ['', []];
        }

        // Their own deals, and the deals they have a next step on (CR.16).
        return [
            " AND ({$alias}.owner_profile_id = :viewer_profile_id OR EXISTS (SELECT 1 FROM crm_activities va WHERE va.tenant_id = {$alias}.tenant_id
                AND va.deal_id = {$alias}.id AND va.assignee_profile_id = :viewer_assignee_id AND va.deleted_at IS NULL))",
            [':viewer_profile_id' => $this->profileId ?? 0, ':viewer_assignee_id' => $this->profileId ?? 0],
        ];
    }

    /**
     * The SQL that limits `crm_activities a`, joined to its deal as `d`, to
     * what this viewer sees: on a deal they see, on no deal (and on a lead
     * only when it is theirs), written by them or assigned to them.
     *
     * @return array{0: string, 1: array<string, int>}
     */
    public function activityWhere(string $alias = 'a', string $deal = 'd'): array
    {
        if ($this->seesAll) {
            return ['', []];
        }
        [$visible, $params] = $this->where($deal);

        return [
            " AND ({$alias}.created_by_profile_id = :viewer_author_id OR {$alias}.assignee_profile_id = :viewer_task_id
                OR ({$deal}.id IS NOT NULL{$visible})
                OR ({$alias}.deal_id IS NULL AND ({$alias}.lead_id IS NULL OR EXISTS (SELECT 1 FROM crm_leads vl WHERE vl.tenant_id = {$alias}.tenant_id
                    AND vl.id = {$alias}.lead_id AND vl.owner_profile_id = :viewer_lead_id))))",
            $params + [':viewer_author_id' => $this->profileId ?? 0, ':viewer_task_id' => $this->profileId ?? 0, ':viewer_lead_id' => $this->profileId ?? 0],
        ];
    }

    /** The deal's title, for a record that points to it; null when there is no such deal here or this viewer doesn't see it. */
    public function dealTitle(InventoryDb $db, int $tenantId, ?int $dealId): ?string
    {
        if ($dealId === null) {
            return null;
        }
        [$visible, $params] = $this->where();
        $deal = $db->one('SELECT d.title FROM crm_deals d WHERE d.tenant_id = :tenant_id AND d.id = :id' . $visible, $params + [':tenant_id' => $tenantId, ':id' => $dealId]);

        return $deal === null ? null : (string) $deal['title'];
    }

    /** Whether this viewer may see (and so change) a deal with this owner. */
    public function sees(?int $ownerProfileId): bool
    {
        return $this->seesAll || ($ownerProfileId !== null && $ownerProfileId === $this->profileId);
    }
}
