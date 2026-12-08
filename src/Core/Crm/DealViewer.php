<?php

declare(strict_types=1);

namespace Whity\Core\Crm;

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

    /** Whether this viewer may see (and so change) a deal with this owner. */
    public function sees(?int $ownerProfileId): bool
    {
        return $this->seesAll || ($ownerProfileId !== null && $ownerProfileId === $this->profileId);
    }
}
