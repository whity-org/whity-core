<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use Whity\Core\RBAC\CorePermissions;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Webhooks Whity had to pause, in the Inbox's Waiting for me of everyone who
 * can fix them (WHIT-1505, design section 46 §9). Each waits once, until someone
 * resumes or deletes it. One a person paused waits for nobody.
 */
final class WebhooksInboxSource implements InboxSource
{
    public const KEY = 'webhooks';

    private const WHY = [
        WebhookStore::FAILING => 'Nothing sent to %s got through for 3 days, so Whity stopped sending.',
        WebhookStore::GONE => '%s said to stop sending, so Whity did.',
        WebhookStore::OWNER => 'Its owner can no longer see what it sends to %s, so Whity stopped sending.',
    ];

    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(private readonly WebhookStore $store, private readonly \Closure $hasPermission)
    {
    }

    public function label(): string
    {
        return 'Paused webhooks';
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
        if (!($this->hasPermission)($profileId, CorePermissions::WEBHOOKS_MANAGE, $tenantId)) {
            return [];
        }
        $items = [];
        foreach ($this->store->list($tenantId) as $webhook) {
            $why = self::WHY[$webhook['pause_reason'] ?? ''] ?? null;
            if ($webhook['status'] !== 'paused' || $why === null) {
                continue;
            }
            $host = WebhookSender::host($webhook['url']);
            $items[] = new InboxItem(
                id: (string) $webhook['id'],
                title: 'Webhook paused: ' . $webhook['name'],
                subtitle: sprintf($why, $host),
                timestamp: (string) $webhook['paused_at'],
                status: 'waiting',
                resourceType: 'webhook',
                resourceId: (string) $webhook['id'],
                meta: ['text' => 'webhook_paused', 'name' => $webhook['name'], 'host' => $host, 'reason' => $webhook['pause_reason'], 'url' => '/admin/settings/connections/webhooks/' . $webhook['id']],
            );
        }

        return $items;
    }
}
