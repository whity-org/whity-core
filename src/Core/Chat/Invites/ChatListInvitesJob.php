<?php

declare(strict_types=1);

namespace Whity\Core\Chat\Invites;

use Whity\Core\Queue\QueueService;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/**
 * Sends the invitations that wait (WHIT-1749). In a minute that has some the
 * scheduler queues it with no workspace; it then queues itself once for each
 * workspace, because a plugin is asked with the workspace set.
 */
final class ChatListInvitesJob implements JobInterface
{
    public const NAME = 'core.chat.invites';
    /** Behind every other job: a higher number runs later, and the others have 0. */
    public const PRIORITY = 50;

    /**
     * @param \Closure(): list<int>               $workspaces those with an email waiting
     * @param \Closure(): ChatListInviteSending   $sending
     */
    public function __construct(private readonly \Closure $workspaces, private readonly \Closure $sending, private readonly QueueService $queue)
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
            return ($this->sending)()->run($tenantId);
        }
        $workspaces = ($this->workspaces)();
        foreach ($workspaces as $id) {
            $this->queue->dispatch(self::NAME, [], ['tenant_id' => $id, 'priority' => self::PRIORITY, 'idempotency_key' => 'chat-invites-' . gmdate('YmdHi')]);
        }

        return ['workspaces' => count($workspaces)];
    }
}
