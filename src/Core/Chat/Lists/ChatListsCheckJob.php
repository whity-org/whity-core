<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Lists;

use Whity\Core\Queue\QueueService;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/**
 * Once a night, every list of every workspace again, for a change nobody
 * reported (WHIT-1741). The scheduler queues it with no workspace; it then
 * queues itself once for each workspace where a plugin supplies a list, because
 * a plugin is asked with the workspace set.
 */
final class ChatListsCheckJob implements JobInterface
{
    public const NAME = 'core.chat.lists_check';

    /** @param \Closure(): ChatListCopy $copy */
    public function __construct(private readonly \Closure $copy, private readonly QueueService $queue)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        $tenantId = TenantContext::getTenantId() ?? 0;
        if ($tenantId > 0) {
            return ($this->copy)()->check($tenantId);
        }
        $workspaces = ($this->copy)()->workspaces();
        foreach ($workspaces as $id) {
            $this->queue->dispatch(self::NAME, [], ['tenant_id' => $id, 'idempotency_key' => 'chat-lists-check-' . gmdate('Ymd')]);
        }

        return ['workspaces' => count($workspaces)];
    }
}
