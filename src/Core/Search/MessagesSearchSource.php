<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\Chat\ChatSearch;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\CorePermissions;

/**
 * What was written in Chat (WHIT-2300), as two sources with a gate each:
 *
 * - `message`: conversations with customers, for those who may read them. The
 *   notes colleagues leave there for each other aren't searched.
 * - `chat`: the channels and groups the person is in, from where they may read.
 *   Not a public channel they haven't joined, not a talk between two people,
 *   and not a line that still waits to be approved.
 *
 * The groups of {@see \Whity\Core\Chat\PrivateChats} are neither, so they are
 * never searched. Chat's own search ({@see ChatSearch}) keeps its wider rule.
 */
final class MessagesSearchSource extends RecordSource
{
    /**
     * The gate of `chat`. No role holds it: a chat is read by being in it. The
     * search route answers for it, and says no to every connected assistant.
     */
    public const IN_THE_CHAT = 'chat:in-it';

    private const SHOWN = 160;

    public function __construct(PDO $db, private readonly bool $team = false)
    {
        parent::__construct($db);
    }

    public function type(): string
    {
        return $this->team ? 'chat' : 'message';
    }

    public function label(): array
    {
        return $this->team ? ['en' => 'Chat', 'ar' => 'الدردشة'] : ['en' => 'Customer messages', 'ar' => 'رسائل الزبائن'];
    }

    public function permission(): string
    {
        return $this->team ? self::IN_THE_CHAT : CorePermissions::MESSAGES_READ;
    }

    protected function records(SearchContext $context): SearchableRecords
    {
        $team = $this->team;
        $where = 'x.tenant_id = :tenant_id AND x.deleted_at IS NULL AND ' . ($team
            ? "c.kind = 'team' AND h.type IN ('group', 'channel') AND x.source IN ('chat.person', 'chat.agent', 'chat.webhook') AND x.status = 'noted'
               AND (x.chat_meta->'held') IS NULL AND me.id IS NOT NULL AND " . ChatSearch::readable('x') . "
               AND EXISTS (SELECT 1 FROM memberships w WHERE w.tenant_id = x.tenant_id AND w.profile_id = me.profile_id AND w.kind = 'member' AND w.status = 'active')"
            : "c.kind = 'customer' AND x.kind <> 'note'" . PrivatePeople::leaveOut('c.customer_profile_id', 'c.tenant_id'));

        return new SearchableRecords(
            $this->type(),
            'messages x ' . ($team
                ? ChatSearch::joins('x')
                : 'JOIN conversations c ON c.id = x.conversation_id AND c.tenant_id = x.tenant_id') . '
                LEFT JOIN profiles p ON p.id = x.author_profile_id',
            'x.id',
            [
                'chat'    => [$team ? 'c.subject' : "COALESCE(NULLIF(c.contact_name, ''), c.contact_address)", SearchableRecords::DETAIL],
                'written' => ['x.body_text', SearchableRecords::INSIDE],
            ],
            $where,
            [':tenant_id' => $context->tenantId] + ($team ? [':me' => $context->profileId] : []),
            function (array $row) use ($team): SearchHit {
                $written = trim((string) preg_replace('/\s+/u', ' ', (string) $row['written']));

                return new SearchHit(
                    $this->type(),
                    (string) $row['id'],
                    (string) $row['chat'],
                    mb_strlen($written) > self::SHOWN ? mb_substr($written, 0, self::SHOWN) . '…' : $written,
                    '/chat?c=' . $row['conversation_id'] . ($team ? '' : '&k=customer') . '&m=' . $row['id'] . ($row['thread_root_id'] !== null ? '&t=' . $row['thread_root_id'] : ''),
                );
            },
            also: ['conversation_id' => 'x.conversation_id', 'thread_root_id' => 'x.thread_root_id'],
            at: 'x.created_at',
            links: ['chat' => new SearchLink('conversations', $team ? 'subject' : "COALESCE(contact_name, '') || ' ' || COALESCE(contact_address, '')", 'id', ['x.conversation_id'])],
            table: ['messages', 'x'],
            // Their numbers follow the time, and have an index: a word in very many messages needs no sorting.
            newest: 'x.id DESC',
        );
    }
}
