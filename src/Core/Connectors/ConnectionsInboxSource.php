<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Connections that need a new sign-in or keep failing, in the Inbox's Waiting
 * for me of everyone who can fix them (WHIT-1583, design section 46 §9). Each
 * waits once, until it works again or is disconnected.
 */
final class ConnectionsInboxSource implements InboxSource
{
    public const KEY = 'connections';

    private const WHY = [
        ConnectionStore::NEEDS_SIGN_IN => 'Sign in to %s again, so it can go on syncing.',
        ConnectionStore::FAILING => 'Syncing with %s has failed for about a day. The log says why.',
    ];

    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(private readonly ConnectionStore $store, private readonly \Closure $hasPermission)
    {
    }

    public function label(): string
    {
        return 'Connected products';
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
        if (!($this->hasPermission)($profileId, CorePermissions::CONNECTIONS_MANAGE, $tenantId)) {
            return [];
        }
        $items = [];
        foreach ($this->store->needingAttention($tenantId) as $connection) {
            $why = self::WHY[$connection['status']] ?? null;
            if ($why === null) {
                continue;
            }
            $items[] = new InboxItem(
                id: (string) $connection['id'],
                title: 'Connection needs you: ' . $connection['name'],
                subtitle: sprintf($why, $connection['name']),
                timestamp: (string) ($connection['attention_since'] ?? $connection['created_at']),
                status: 'waiting',
                resourceType: 'connection',
                resourceId: (string) $connection['id'],
                meta: ['text' => 'connection_' . $connection['status'], 'name' => $connection['name'], 'url' => '/admin/settings/connections/products/' . $connection['id']],
            );
        }

        return $items;
    }
}
