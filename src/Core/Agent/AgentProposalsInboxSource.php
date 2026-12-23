<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * A person's agent proposals, in the shape of an inbox source, so the Inbox can
 * order and page them with everything else that waits (WHIT-1816).
 *
 * Never registered in the source registry: that one is readable over MCP, and an
 * agent must not read back or decide what it proposed. Only
 * {@see \Whity\Api\MeWaitingApiHandler}, which agents can't call, uses this.
 */
final class AgentProposalsInboxSource implements InboxSource
{
    public const KEY = 'agent_proposals';

    public function __construct(private readonly AgentProposalRepository $proposals)
    {
    }

    public function label(): string
    {
        return 'Agents asking you';
    }

    /** The whole proposal is in `meta`, for the handler to present; it never leaves as an item. */
    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        return array_map(static fn (array $row): InboxItem => new InboxItem(
            id: (string) $row['id'],
            title: (string) $row['summary'],
            subtitle: null,
            timestamp: (string) $row['created_at'],
            status: (string) $row['status'],
            resourceType: 'agent_proposal',
            resourceId: (string) $row['id'],
            meta: ['proposal' => $row],
        ), $this->proposals->newestFor($tenantId, $profileId, $openOnly, $limit, $offset));
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return $openOnly ? $this->proposals->countWaiting($tenantId, $profileId) : $this->proposals->countAll($tenantId, $profileId);
    }
}
