<?php

declare(strict_types=1);

namespace Whity\Core\Loyalty\Referrals;

use Closure;
use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Referral perks that wait for a person, in Waiting for you (WHIT-1551): the
 * workspace asks first, and a friend bought. For whoever may give them:
 * `loyalty:referrals:manage`. The same Off / Ask first / Allowed choice as an
 * agent's proposal.
 */
final class ReferralsInboxSource implements InboxSource
{
    public const KEY = 'referrals';
    private const MOST = 200;

    /**
     * @param Closure(int, string, int): bool $hasPermission profile, permission, workspace
     */
    public function __construct(private readonly Referrals $referrals, private readonly Closure $hasPermission)
    {
    }

    public function label(): string
    {
        return 'Referrals';
    }

    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        if (!$this->may($tenantId, $profileId)) {
            return [];
        }

        return array_map(static fn (array $r): InboxItem => new InboxItem(
            id: (string) $r['id'],
            title: $r['referrer']['name'] . ' invited ' . $r['friend']['name'],
            subtitle: 'Their friend bought. Give both their perks?',
            timestamp: (string) ($r['qualified_at'] ?? $r['joined_at']),
            status: 'waiting',
            resourceType: 'referral',
            resourceId: (string) $r['id'],
            meta: [
                'text' => 'referral_waiting',
                'referrer' => $r['referrer']['name'],
                'friend' => $r['friend']['name'],
                'url' => '/sales/loyalty/referrals?status=waiting',
            ],
        ), $this->referrals->list($tenantId, 'waiting', null, min($limit, self::MOST), $offset)['data']);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return $this->may($tenantId, $profileId) ? $this->referrals->list($tenantId, 'waiting', null, 1, 0)['total'] : 0;
    }

    private function may(int $tenantId, int $profileId): bool
    {
        return ($this->hasPermission)($profileId, CorePermissions::LOYALTY_REFERRALS_MANAGE, $tenantId);
    }
}
