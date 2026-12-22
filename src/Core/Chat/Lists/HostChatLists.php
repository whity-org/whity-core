<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use Whity\Core\Queue\QueueService;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Chat\ChatLists;
use Whity\Sdk\Chat\ConversationRefused;

/** The host's {@see ChatLists} (SDK 1.243, WHIT-1741): a job asks the plugin again. */
final class HostChatLists implements ChatLists
{
    /** Changes this close together, in seconds, ask the plugin once. */
    private const TOGETHER = 10;

    public function __construct(private readonly ChatListRegistry $registry, private readonly QueueService $queue)
    {
    }

    public function changed(string $type, string $id): void
    {
        $tenantId = $this->tenant($type, $id);
        if ($this->registry->source($type, $tenantId) === null) {
            return;
        }
        // One job for each stretch of 10 seconds, and it starts after the
        // stretch is over, so it can't miss a change that asked for no job.
        $stretch = intdiv(time(), self::TOGETHER);
        $this->queue->dispatch(ChatListRefreshJob::NAME, ['type' => $type, 'id' => $id], [
            'tenant_id' => $tenantId,
            'delay' => self::TOGETHER,
            'idempotency_key' => 'chat-list-' . hash('sha256', $type . '|' . $id) . '-' . $stretch,
        ]);
    }

    public function group(string $type, string $id): ?int
    {
        $this->tenant($type, $id);

        // Groups come with WHIT-1742; until then no list has one.
        return null;
    }

    private function tenant(string $type, string $id): int
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            throw new ConversationRefused('A list belongs to a workspace, and this call has none.', ConversationRefused::NO_WORKSPACE);
        }
        if (!$this->registry->knows($type) || preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ConversationRefused('No plugin supplies this kind of list, or that is not a list id.', ConversationRefused::INVALID);
        }

        return $tenantId;
    }
}
