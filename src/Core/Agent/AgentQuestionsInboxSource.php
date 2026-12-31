<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * The questions assistants asked a person, in the shape of an inbox source, so
 * the Inbox orders and pages them with everything else that waits (WHIT-2274).
 *
 * Never registered in the source registry, for the reason
 * {@see AgentProposalsInboxSource} gives: that one is readable over MCP, and one
 * assistant must not read what another one asked.
 *
 * What was put off is in neither list until it comes back.
 */
final class AgentQuestionsInboxSource implements InboxSource
{
    public const KEY = 'agent_questions';
    public const RESOURCE = 'agent_question';

    public function __construct(private readonly AgentQuestionRepository $questions)
    {
    }

    public function label(): string
    {
        return 'Questions from assistants';
    }

    /** The whole question is in `meta`, for the handler to present; it never leaves as it is. */
    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        $waiting = $this->questions->waitingFor($tenantId, $profileId);
        $rows = array_slice($waiting, $offset, $limit);
        if (!$openOnly && count($rows) < $limit) {
            $rows = [...$rows, ...$this->questions->answeredBy($tenantId, $profileId, $limit - count($rows), max(0, $offset - count($waiting)))];
        }

        return array_map(static fn (array $row): InboxItem => new InboxItem(
            id: (string) $row['id'],
            title: (string) $row['question'],
            subtitle: null,
            timestamp: (string) $row['created_at'],
            status: (string) $row['status'],
            resourceType: self::RESOURCE,
            resourceId: (string) $row['id'],
            meta: ['question' => $row],
            urgent: $row['status'] === AgentQuestionRepository::OPEN && $row['urgent'],
        ), $rows);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return count($this->questions->waitingFor($tenantId, $profileId)) + ($openOnly ? 0 : $this->questions->countAnswered($tenantId, $profileId));
    }
}
