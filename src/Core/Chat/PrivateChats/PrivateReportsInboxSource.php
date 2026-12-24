<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Inbox\ShownToSome;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Inbox\InboxCursor;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\KeysetInboxSource;

/**
 * Reported messages waiting for the person who decides them (WHIT-1744, design
 * section 51 §8). A row carries no word and no name of the chat: the Inbox is
 * read in more places than the chat is, and a connected app gets no row at all.
 * A report nobody can handle is a row for the owners, who are told that alone.
 * Fewer than two people who handle reports is a row for them and the owners.
 */
final class PrivateReportsInboxSource implements KeysetInboxSource, ShownToSome
{
    public const KEY = 'private_chat_reports';

    /** @param \Closure(): PrivateChatReports $reports made later than the Inbox is */
    public function __construct(private readonly \Closure $reports)
    {
    }

    public function label(): string
    {
        return 'Reported messages';
    }

    /** Only where there is something for them, so a workspace without private chats never sees it. */
    public function isShownTo(int $tenantId, int $profileId): bool
    {
        return $this->items($tenantId, $profileId, false) !== [];
    }

    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        return array_slice($this->items($tenantId, $profileId, $openOnly), $offset, $limit);
    }

    public function listAfter(int $tenantId, int $profileId, bool $openOnly, ?InboxCursor $after, int $limit): array
    {
        $items = $this->items($tenantId, $profileId, $openOnly);
        if ($after !== null && $after->source === self::KEY) {
            $items = array_values(array_filter(
                $items,
                static fn (InboxItem $item): bool => [$item->timestamp, (int) $item->id] < [$after->timestamp, (int) $after->id],
            ));
        }

        return array_slice($items, 0, $limit);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return count($this->items($tenantId, $profileId, $openOnly));
    }

    /** @return list<InboxItem> newest first */
    private function items(int $tenantId, int $profileId, bool $openOnly): array
    {
        if (McpCallerScope::active() !== null || ActiveApiKey::current() !== null) {
            return [];
        }

        $reports = ($this->reports)();
        $mine = array_map(static fn (array $report): InboxItem => new InboxItem(
            id: (string) $report['id'],
            title: 'A message was reported',
            subtitle: $report['type'] === 'group' ? 'In a group' : 'One to one',
            timestamp: (string) $report['created_at'],
            status: $report['decided_at'] === null ? 'waiting' : 'decided',
            resourceType: 'private_chat_report',
            resourceId: (string) $report['id'],
            // Names the sentence, so the app says it in the reader's language.
            meta: ['text' => 'private_chat_report', 'type' => (string) $report['type'], 'decided' => $report['decided_at'] !== null],
        ), $reports->toDecide($tenantId, $profileId, $openOnly));
        $nobodys = array_map(static fn (array $report): InboxItem => new InboxItem(
            id: (string) $report['id'],
            title: 'A report needs someone else to handle it',
            subtitle: 'Let one more person handle reported messages',
            timestamp: $report['created_at'],
            status: 'waiting',
            resourceType: 'private_chat_report_for_nobody',
            resourceId: null,
            meta: ['text' => 'private_chat_report_for_nobody'],
        ), $reports->needsSomebodyElse($tenantId, $profileId));
        $all = [...$mine, ...$nobodys];
        $handlers = $reports->tooFew($tenantId, $profileId);
        if ($handlers !== null) {
            $owner = $reports->isOwner($tenantId, $profileId);
            $all[] = new InboxItem(
                id: '0',
                title: $handlers === 0 ? 'Nobody handles reported messages' : 'Only one person handles reported messages',
                subtitle: $owner ? 'Private chats need two. Choose one more in Roles.' : 'Private chats need two. Ask an owner to choose one more.',
                // Every day again while it is so. It says nothing about any report.
                timestamp: gmdate('Y-m-d\T00:00:00\Z'),
                status: 'waiting',
                resourceType: 'private_chat_few_handlers',
                resourceId: $owner ? 'roles' : null,
                meta: ['text' => 'private_chat_few_handlers', 'handlers' => $handlers, 'owner' => $owner],
            );
        }
        usort($all, static fn (InboxItem $a, InboxItem $b): int => [$b->timestamp, (int) $b->id] <=> [$a->timestamp, (int) $a->id]);

        return $all;
    }
}
