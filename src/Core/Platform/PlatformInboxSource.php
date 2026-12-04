<?php

declare(strict_types=1);

namespace Whity\Core\Platform;

use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * What a platform waits for a person to decide (WHIT-1519, design section 45
 * §4.2, MK.5), in Waiting for me: workspaces that applied, for who may approve
 * vendors in the owner's workspace; and a platform's invitation, for who speaks
 * for the workspace it invited.
 */
final class PlatformInboxSource implements InboxSource
{
    public const KEY = 'platforms';

    private const MOST = 200;

    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(
        private readonly Platforms $platforms,
        private readonly PlatformVendors $vendors,
        private readonly PlatformMembership $membership,
        private readonly \Closure $hasPermission,
    ) {
    }

    public function label(): string
    {
        return 'Platform vendors';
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
        $items = [];
        $platform = ($this->hasPermission)($profileId, CorePermissions::PLATFORM_VENDORS, $tenantId) ? $this->platforms->owned($tenantId) : null;
        foreach ($platform === null ? [] : $this->vendors->list($platform, ['status' => 'applied'], self::MOST)['data'] as $vendor) {
            $items[] = new InboxItem(
                id: 'vendor-' . $vendor['id'],
                title: $vendor['name'] . ' wants to sell on your platform',
                subtitle: '@' . $vendor['handle'],
                timestamp: (string) $vendor['applied_at'],
                status: 'waiting',
                resourceType: 'platform_vendor',
                resourceId: (string) $vendor['id'],
                meta: ['text' => 'platform_applied', 'name' => $vendor['name'], 'handle' => '@' . $vendor['handle'], 'url' => '/platform/vendors/' . $vendor['id']],
            );
        }
        $invitations = ($this->hasPermission)($profileId, CorePermissions::PLATFORM_MEMBERSHIP, $tenantId) ? $this->membership->of($tenantId)['invitations'] : [];
        foreach ($invitations as $invitation) {
            $name = $invitation['platform']['name']['en'] ?? $invitation['platform']['name']['ar'] ?? '';
            $items[] = new InboxItem(
                id: 'invitation-' . $invitation['id'],
                title: $name . ' invites your workspace to sell there',
                subtitle: '@' . $invitation['platform']['handle'],
                timestamp: (string) $invitation['invited_at'],
                status: 'waiting',
                resourceType: 'platform_invitation',
                resourceId: (string) $invitation['id'],
                meta: ['text' => 'platform_invited', 'name' => $name, 'names' => $invitation['platform']['name'], 'handle' => '@' . $invitation['platform']['handle'], 'url' => VendorNotifier::PAGE],
            );
        }

        return $items;
    }
}
