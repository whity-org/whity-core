<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Db\DbBool;
use Whity\Core\Mention\Mentions;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Team chat (CH.1, CH.2): groups and direct chats between staff, with agents as
 * clearly marked members.
 *
 * The rules this class keeps, whoever calls it (the web app or an agent's MCP
 * tool):
 *
 * - Only members see a chat. A chat the caller is not in answers "not found".
 *   A public channel is the exception (WHIT-1496): any staff member reads it,
 *   and writes once they joined. {@see ChatChannels} has the rest of channels.
 * - An agent is a member for one person ("works for") and sees only the chats
 *   it is a member of for that person, and in each only the messages after its
 *   read-from mark: from when it joined unless the person who added it chose
 *   the last 7 days or everything.
 * - Adding an agent writes a system line saying who added it, who it works for,
 *   from when it reads and what it may do. Everyone in the chat sees it.
 * - An agent posts only when its "post" action is not off. On Ask first its
 *   line is held, shown dashed, until the person it works for approves it.
 * - An agent's proposal (an Ask-first tool call, `agent_proposals`) can be put
 *   in the chat; only the person it waits for can approve it, through
 *   `/api/me/agent-proposals/{id}/approve` as everywhere else.
 * - Agents never add people or agents, start chats, or change a chat.
 *
 * Chat lines are `note` / `noted` rows on the Messages tables, so no Messages
 * delivery, hold or cancel ever touches them.
 */
final class ChatService
{
    public const MAX_BODY = 4000;
    public const MAX_TITLE = 120;
    public const PAGE = 50;

    public const MODES = ['off', 'ask', 'allowed'];
    public const READS = ['now', 'week', 'all'];
    public const LINK_TYPES = ['board', 'meeting', 'record'];

    /** What an agent may do when the person adding it says nothing: post and reply. */
    public const DEFAULT_ACTIONS = ['post' => 'allowed'];

    /** What the viewer needs the chat for: {@see open()}. */
    private const TO_READ = 0;
    private const AS_MEMBER = 1;
    private const TO_WRITE = 2;

    /** From this many people on, who is typing is seen by asking, not told to each of them. */
    private const TYPING_TOLD_TO = 25;

    /** The sections of the chat list a person can order and fold (WHIT-1496). */
    public const SECTIONS = ['starred', 'channels', 'direct', 'customers', 'agents'];

    /**
     * @param (\Closure(int, int): bool)|null $isAdmin whether a person is an admin of the workspace. Null: nobody is
     */
    public function __construct(
        private readonly ChatRepository $repo,
        // WHIT-1077: chat lines as web push. Null: no pushes (tests, MCP-only).
        private readonly ?ChatPushNotifier $push = null,
        // UC.11: who is typing, a few seconds at a time. Null: nobody shows as typing.
        private readonly ?SharedStoreInterface $store = null,
        // UC.10: files, photos and voice. Null: messages carry words only.
        private readonly ?ChatAttachments $attachments = null,
        // UC.5: polls and Whity records inside messages. Null: no blocks.
        private readonly ?ChatBlocks $blocks = null,
        // WHIT-1266 (#2231): who may see the record a chat is linked to. Null:
        // no record kind is known, so "Discuss in chat" may start a record's
        // chat but never joins anyone to one that already exists.
        private readonly ?ChatRecordAccess $records = null,
        // WC.1 (WHIT-1495): tells the members' open browsers. Null: they poll.
        private readonly ?RealtimeHub $live = null,
        private readonly ?\Closure $isAdmin = null,
        // WHIT-1502: what the links in messages are about. Null: links stay plain.
        private readonly ?ChatLinks $links = null,
    ) {
    }

    /**
     * The person is looking at this chat in a focused window, or stopped
     * (WHIT-1077): no pushes for it while they are. Members only.
     */
    public function focus(int $tenantId, ChatViewer $viewer, int $chatId, bool $focused): void
    {
        $this->personOnly($viewer);
        $this->open($tenantId, $viewer, $chatId);
        $this->push?->focus($tenantId, $viewer->profileId, $chatId, $focused);
    }

    public function repository(): ChatRepository
    {
        return $this->repo;
    }

    /**
     * The caller for an MCP call: the agent behind `agent:<assignmentId>`, or
     * null when the principal is not a workspace agent (it then sees no chats).
     */
    public function agentViewer(int $tenantId, string $agentPrincipalId): ?ChatViewer
    {
        $assignmentId = AgentAssignmentRepository::idFromPrincipal($agentPrincipalId);
        if ($assignmentId === null) {
            return null;
        }
        $assignment = $this->repo->assignment($tenantId, $assignmentId);

        return $assignment === null ? null : ChatViewer::agent($assignment['agent_id'], $assignment['profile_id'], $assignment['name']);
    }

    // ── Reading ──────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> the viewer's chats, newest activity first */
    public function list(int $tenantId, ChatViewer $viewer): array
    {
        $rows = $viewer->isAgent()
            ? $this->repo->chatsForAgent($tenantId, (int) $viewer->agentId, $viewer->profileId)
            : $this->repo->chatsForPerson($tenantId, $viewer->profileId);
        if ($rows === []) {
            return [];
        }
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $members = $this->repo->membersOf($tenantId, $ids);
        $floors = [];
        foreach ($rows as $r) {
            $floors[(int) $r['id']] = (int) $r['reads_after_message_id'];
        }
        $last = $this->repo->lastMessages($tenantId, $floors);
        $admin = null;

        $out = [];
        foreach ($rows as $r) {
            $id = (int) $r['id'];
            $mark = ChatRepository::readMark($r);
            if ((string) $r['type'] === 'channel') {
                $admin ??= $this->isAdmin($tenantId, $viewer);
            }
            $chat = $this->presentChat($r, $members[$id] ?? [], $viewer, $admin ?? false);
            $chat['unread'] = $this->repo->unreadCount($tenantId, $id, $mark, $viewer->profileId, $viewer->isAgent());
            $chat['last_message'] = isset($last[$id]) ? $this->presentMessages($tenantId, [$last[$id]], $viewer, (int) $r['reads_after_message_id'])[0] : null;
            if ($viewer->isAgent()) {
                $chat['mentions_me'] = $this->mentionsSince($tenantId, $id, $mark, (int) $viewer->agentId);
            }
            $out[] = $chat;
        }

        return $out;
    }

    /**
     * One chat with its members and its latest page of messages.
     *
     * @return array<string, mixed>
     */
    public function show(int $tenantId, ChatViewer $viewer, int $chatId): array
    {
        [$chat, $members, $me] = $this->open($tenantId, $viewer, $chatId, self::TO_READ);
        $floor = (int) $me['reads_after_message_id'];
        $messages = $this->repo->messages($tenantId, $chatId, $floor, null, null, self::PAGE);

        return $this->presentChat($chat, $members, $viewer, (string) $chat['type'] === 'channel' && $this->isAdmin($tenantId, $viewer)) + [
            // Nobody added the one who started it, but nobody added those who joined by themselves either.
            'members' => array_map(fn (array $m): array => $this->presentMember($m) + (
                $m['profile_id'] === null ? [] : ['started' => (int) $m['profile_id'] === (int) ($chat['created_by_profile_id'] ?? 0)]
            ), $members),
            'messages' => $this->presentMessages($tenantId, $messages, $viewer, $floor),
            'has_earlier' => $messages !== [] && count($messages) === self::PAGE,
            // Null while reading a public channel without having joined it.
            'my_member_id' => $me['id'] === null ? null : (int) $me['id'],
            'last_read_message_id' => (int) $me['last_read_message_id'],
        ];
    }

    /**
     * Messages after `$after`, or the page before `$before`.
     *
     * @return list<array<string, mixed>>
     */
    public function messages(int $tenantId, ChatViewer $viewer, int $chatId, ?int $after, ?int $before, int $limit): array
    {
        [, , $me] = $this->open($tenantId, $viewer, $chatId, self::TO_READ);
        $floor = (int) $me['reads_after_message_id'];
        $rows = $this->repo->messages($tenantId, $chatId, $floor, $after, $before, max(1, min($limit, 100)));

        return $this->presentMessages($tenantId, $rows, $viewer, $floor);
    }

    /**
     * Throws "not found" unless the viewer is in this team chat (for pinning it, UC.1).
     *
     * @throws ChatException
     */
    public function assertMember(int $tenantId, ChatViewer $viewer, int $chatId): void
    {
        $this->open($tenantId, $viewer, $chatId);
    }

    public function markRead(int $tenantId, ChatViewer $viewer, int $chatId, int $messageId): void
    {
        [$chat, $members, $me] = $this->open($tenantId, $viewer, $chatId);
        $upTo = min($messageId, $this->repo->maxMessageId($tenantId, $chatId));
        $this->repo->markRead($tenantId, (int) $me['id'], $upTo);
        if ($upTo > (int) $me['last_read_message_id'] || ($me['unread_from_id'] ?? null) !== null) {
            // Your other tabs, and in a direct chat the other person's Seen. In a
            // group that would tell everyone about everyone, so marks there
            // arrive with the next message or poll.
            $this->nudge($tenantId, $chatId, (string) $chat['type'] === 'direct' ? $members : [$me], 'read');
        }
    }

    /**
     * Back to unread from this message on, for the person alone: the others
     * still see it as seen. Reading the chat again clears it (WHIT-1498).
     */
    public function markUnread(int $tenantId, ChatViewer $viewer, int $messageId): void
    {
        $this->personOnly($viewer);
        $message = $this->messageInChat($tenantId, $viewer, $messageId, self::AS_MEMBER);
        if ($message['thread_root_id'] !== null && !DbBool::of($message['in_chat'])) {
            throw new ChatException('A reply in a thread can\'t be marked unread.', reason: 'thread_unread');
        }
        [, , $me] = $this->open($tenantId, $viewer, (int) $message['conversation_id']);
        $this->repo->markUnread($tenantId, (int) $me['id'], (int) $message['id']);
        $this->nudge($tenantId, (int) $message['conversation_id'], [$me], 'read');
    }

    /**
     * People and agents of the workspace, for adding to a chat and for ＠.
     *
     * @return array{people: list<array<string, mixed>>, agents: list<array<string, mixed>>}
     */
    public function directory(int $tenantId, string $q): array
    {
        $q = trim(mb_substr($q, 0, 60));

        return [
            'people' => array_map(static fn (array $p): array => ['type' => 'person', 'id' => $p['id'], 'name' => $p['name']], $this->repo->staff($tenantId, $q, 20)),
            'agents' => array_map(static fn (array $a): array => [
                'type' => 'agent',
                'id' => (int) $a['id'],
                'name' => (string) $a['name'],
                'name_ar' => (string) $a['name_ar'],
                'role' => (string) $a['role'],
                'role_ar' => (string) $a['role_ar'],
            ], $this->repo->agents($tenantId, $q, 20)),
        ];
    }

    // ── Starting and changing chats ──────────────────────────────────────────

    /**
     * A new group chat with the creator and the people named.
     *
     * @param list<int> $people
     * @param array<string, mixed>|null $link
     */
    public function createGroup(int $tenantId, ChatViewer $viewer, string $title, array $people, ?array $link): int
    {
        $this->personOnly($viewer);
        $title = self::title($title);
        $link = $this->visibleLink($tenantId, $viewer, self::link($link));
        $people = array_values(array_unique(array_filter(array_map('intval', $people), static fn (int $id): bool => $id > 0 && $id !== $viewer->profileId)));
        foreach ($people as $pid) {
            $this->staffOrFail($tenantId, $pid);
        }

        $id = $this->repo->createChat($tenantId, 'group', $title, null, $link, $viewer->profileId);
        $this->repo->addPerson($tenantId, $id, $viewer->profileId, null);
        foreach ($people as $pid) {
            $this->repo->addPerson($tenantId, $id, $pid, $viewer->profileId);
        }
        $by = $this->who($viewer->profileId);
        $this->system($tenantId, $id, $viewer->profileId, ['event' => 'created', 'by' => $by, 'title' => $title], "{$by['name']} started {$title}.");

        return $id;
    }

    /**
     * "Discuss in chat" from a board, a meeting or a record (merge map C2,
     * WHIT-1135): the one group chat linked to it, started if new and named
     * after it. The viewer joins it if they aren't in it yet, so everyone who
     * opens the record's chat talks in the same place.
     *
     * Only people who may see the record (WHIT-1266, #2231,
     * {@see ChatRecordAccess}): anyone else is told the chat does not exist,
     * the 404 of a chat you are not in. Someone the chat's starter removed is
     * not let back in this way; a member can add them again. A record of a
     * kind core cannot check (a plugin's) may have its chat started, but only
     * its members are in it: nobody joins it through here.
     *
     * @param array<string, mixed> $link
     * @return array{id: int, created: bool}
     */
    public function discuss(int $tenantId, ChatViewer $viewer, array $link): array
    {
        $this->personOnly($viewer);
        $link = self::link($link);
        if ($link === null) {
            throw new ChatException('A chat can be linked to a board, a meeting or a record, with its id and name.', reason: 'record_gone');
        }
        $maySee = $this->records?->canSeeLink($tenantId, $viewer->profileId, $link['type'], $link['id']);
        if ($maySee === false) {
            throw ChatException::notFound();
        }
        $existing = $this->repo->findLinked($tenantId, $link['type'], $link['id']);
        if ($existing !== null) {
            if ($this->isPersonIn($tenantId, $existing, $viewer->profileId)) {
                return ['id' => $existing, 'created' => false];
            }
            if ($maySee !== true || $this->repo->wasRemovedByOther($tenantId, $existing, $viewer->profileId)) {
                throw ChatException::notFound();
            }
            $this->repo->addPerson($tenantId, $existing, $viewer->profileId, null);
            $by = $this->who($viewer->profileId);
            $this->system($tenantId, $existing, $viewer->profileId, ['event' => 'joined', 'by' => $by], "{$by['name']} joined.");

            return ['id' => $existing, 'created' => false];
        }
        $title = mb_substr($link['label'], 0, self::MAX_TITLE);

        return ['id' => $this->createGroup($tenantId, $viewer, $title, [], $link), 'created' => true];
    }

    /** The direct chat between the viewer and another person, started if new. */
    public function directWithPerson(int $tenantId, ChatViewer $viewer, int $profileId): int
    {
        $this->personOnly($viewer);
        if ($profileId === $viewer->profileId) {
            throw new ChatException('Choose someone other than yourself.', reason: 'someone_else');
        }
        $this->staffOrFail($tenantId, $profileId);
        $pair = [$viewer->profileId, $profileId];
        sort($pair);
        $key = 'p:' . $pair[0] . '|p:' . $pair[1];

        $existing = $this->repo->findDirect($tenantId, $key);
        if ($existing !== null) {
            $this->rejoin($tenantId, $existing, $viewer->profileId);

            return $existing;
        }
        $id = $this->repo->createChat($tenantId, 'direct', '', $key, null, $viewer->profileId);
        $this->repo->addPerson($tenantId, $id, $viewer->profileId, null);
        $this->repo->addPerson($tenantId, $id, $profileId, $viewer->profileId);

        return $id;
    }

    /** The viewer's direct chat with one of their agents, started if new. */
    public function directWithAgent(int $tenantId, ChatViewer $viewer, int $agentId): int
    {
        $this->personOnly($viewer);
        $agent = $this->agentOrFail($tenantId, $agentId);
        if (!$this->repo->worksFor($tenantId, $agentId, $viewer->profileId)) {
            throw new ChatException("{$agent['name']} doesn't work for you yet. Set it up in Agents first.", reason: 'agent_not_yours', values: ['agent' => (string) $agent['name']]);
        }
        $key = 'a:' . $agentId . '|p:' . $viewer->profileId;
        $existing = $this->repo->findDirect($tenantId, $key);
        if ($existing !== null) {
            return $existing;
        }
        $id = $this->repo->createChat($tenantId, 'direct', '', $key, null, $viewer->profileId);
        $this->repo->addPerson($tenantId, $id, $viewer->profileId, null);
        $this->repo->addAgent($tenantId, $id, $agentId, $viewer->profileId, 'all', 0, self::DEFAULT_ACTIONS, $viewer->profileId);

        return $id;
    }

    /**
     * Rename a group or change what the chat is linked to.
     *
     * @param array<string, mixed>|null $link
     */
    public function update(int $tenantId, ChatViewer $viewer, int $chatId, ?string $title, bool $setLink, ?array $link): void
    {
        $this->personOnly($viewer);
        [$chat] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        $by = $this->who($viewer->profileId);
        if ($title !== null) {
            if ((string) $chat['type'] !== 'group') {
                throw new ChatException('Only a group chat has a name.', reason: 'group_name_only');
            }
            $title = self::title($title);
            $this->repo->rename($tenantId, $chatId, $title);
            $this->system($tenantId, $chatId, $viewer->profileId, ['event' => 'renamed', 'by' => $by, 'title' => $title], "{$by['name']} named the chat {$title}.");
        }
        if ($setLink) {
            $link = $this->visibleLink($tenantId, $viewer, self::link($link));
            $this->repo->setLink($tenantId, $chatId, $link);
            $this->system(
                $tenantId,
                $chatId,
                $viewer->profileId,
                ['event' => $link === null ? 'unlinked' : 'linked', 'by' => $by, 'link' => $link],
                $link === null ? "{$by['name']} removed the link." : "{$by['name']} linked the chat to the {$link['type']} {$link['label']}.",
            );
        }
    }

    // ── Members ──────────────────────────────────────────────────────────────

    public function addPerson(int $tenantId, ChatViewer $viewer, int $chatId, int $profileId): int
    {
        $this->personOnly($viewer);
        [$chat, $members] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        $this->staffOrFail($tenantId, $profileId);
        foreach ($members as $m) {
            if ($m['profile_id'] !== null && (int) $m['profile_id'] === $profileId) {
                throw new ChatException('They are already in this chat.', reason: 'already_here');
            }
        }
        // A 1:1 chat's history belongs to its two people: whoever turns it into
        // a group by adding someone can't hand that person — or any 4th+/re-added
        // member later (#2531) — the private 1:1 history (READINESS TM-18). A chat
        // that started as a group has floor 0 and keeps sharing its history.
        $readsAfter = null;
        if ((string) $chat['type'] === 'direct') {
            $readsAfter = $this->repo->maxMessageId($tenantId, $chatId);
            $this->repo->makeGroup($tenantId, $chatId);
        }
        $memberId = $this->repo->addPerson($tenantId, $chatId, $profileId, $viewer->profileId, $readsAfter);
        if ((string) $chat['type'] === 'channel') {
            // A channel's history is there to read, not to catch up on.
            $this->repo->markRead($tenantId, $memberId, $this->repo->maxMessageId($tenantId, $chatId));
        }
        $by = $this->who($viewer->profileId);
        $person = $this->who($profileId);
        $this->system($tenantId, $chatId, $viewer->profileId, ['event' => 'person_added', 'by' => $by, 'person' => $person], "{$by['name']} added {$person['name']}.");

        return $memberId;
    }

    /**
     * Add an agent: who it works for here, what it can read, what it may do (CH.2).
     *
     * @param array<string, mixed> $actions action => off | ask | allowed
     */
    public function addAgent(int $tenantId, ChatViewer $viewer, int $chatId, int $agentId, int $worksFor, string $reads, array $actions): int
    {
        $this->personOnly($viewer);
        [, $members, $me] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        // #2252: an agent is its person's delegate, so only that person decides
        // where it goes, what it reads and whether its posts wait for them.
        if ($worksFor !== $viewer->profileId) {
            throw new ChatException('Only the person an agent works for can add it to a chat.', 403, reason: 'agent_adder');
        }
        $agent = $this->agentOrFail($tenantId, $agentId);
        if (!in_array($reads, self::READS, true)) {
            throw new ChatException('Choose what it can read: from now on, the last 7 days or everything.', reason: 'agent_reads');
        }
        $actions = self::actions($actions);

        $forIsMember = false;
        foreach ($members as $m) {
            if ($m['agent_id'] !== null && (int) $m['agent_id'] === $agentId) {
                throw new ChatException("{$agent['name']} is already in this chat.", reason: 'agent_already_here', values: ['agent' => (string) $agent['name']]);
            }
            if ($m['profile_id'] !== null && (int) $m['profile_id'] === $worksFor) {
                $forIsMember = true;
            }
        }
        if (!$forIsMember) {
            throw new ChatException('An agent works for someone in the chat. Add them first.', reason: 'agent_person_first');
        }
        if (!$this->repo->worksFor($tenantId, $agentId, $worksFor)) {
            $name = $this->who($worksFor)['name'];
            throw new ChatException("{$agent['name']} doesn't work for {$name} yet. {$name} can set it up in Agents.", reason: 'agent_not_theirs', values: ['agent' => (string) $agent['name'], 'name' => $name]);
        }

        $floor = match ($reads) {
            'now' => $this->repo->maxMessageId($tenantId, $chatId),
            'week' => $this->repo->floorSince($tenantId, $chatId, gmdate('Y-m-d H:i:s', time() - 7 * 86400)),
            default => 0,
        };
        // An agent never reads further back than the person it works for.
        $floor = max($floor, (int) $me['reads_after_message_id']);
        $memberId = $this->repo->addAgent($tenantId, $chatId, $agentId, $worksFor, $reads, $floor, $actions, $viewer->profileId);

        $by = $this->who($viewer->profileId);
        $for = $this->who($worksFor);
        $readsText = ['now' => 'from now on', 'week' => 'from the last 7 days', 'all' => 'everything in it'][$reads];
        $mayPost = ($actions['post'] ?? 'allowed') !== 'off';
        $this->system($tenantId, $chatId, $viewer->profileId, [
            'event' => 'agent_added',
            'by' => $by,
            'agent' => ['id' => $agentId, 'name' => (string) $agent['name'], 'name_ar' => (string) $agent['name_ar']],
            'works_for' => $for,
            'reads' => $reads,
            'actions' => $actions,
        ], "{$by['name']} added {$agent['name']}. It works for {$for['name']} here, reads this chat {$readsText}"
            . ($mayPost ? ' and can post.' : ' and cannot post.'));

        return $memberId;
    }

    /** Remove an agent (any person in the chat), leave (yourself), or remove a person (who started the chat). */
    public function removeMember(int $tenantId, ChatViewer $viewer, int $chatId, int $memberId): void
    {
        $this->personOnly($viewer);
        [$chat, $members] = $this->open($tenantId, $viewer, $chatId);
        $target = null;
        foreach ($members as $m) {
            if ((int) $m['id'] === $memberId) {
                $target = $m;
            }
        }
        if ($target === null) {
            throw new ChatException('They are not in this chat.', 404, reason: 'not_in_chat');
        }
        $by = $this->who($viewer->profileId);
        $channel = (string) $chat['type'] === 'channel';
        if ($channel && $target['agent_id'] === null && DbBool::of($chat['is_general'])) {
            throw new ChatException('Everyone who works here is in this channel. You can mute it instead.', reason: 'mute_instead');
        }
        if ($target['agent_id'] !== null) {
            $this->repo->removeMember($tenantId, $memberId);
            $this->system($tenantId, $chatId, $viewer->profileId, [
                'event' => 'agent_removed', 'by' => $by,
                'agent' => ['id' => (int) $target['agent_id'], 'name' => (string) $target['agent_name']],
            ], "{$by['name']} removed {$target['agent_name']}.");

            return;
        }
        $pid = (int) $target['profile_id'];
        if ($pid === $viewer->profileId) {
            $this->repo->removeMember($tenantId, $memberId, $viewer->profileId);
            if ($channel && (string) $chat['visibility'] === 'public') {
                // People come and go in a public channel: no line about each.
                $this->nudge($tenantId, $chatId, [$target], 'message');

                return;
            }
            $this->system($tenantId, $chatId, $viewer->profileId, ['event' => 'left', 'by' => $by], "{$by['name']} left.");

            return;
        }
        if ($channel && !$this->managesChannel($tenantId, $viewer, $chat)) {
            throw new ChatException('Only the person who made this channel and the admins can remove people.', 403, reason: 'maker_or_admins');
        }
        if (!$channel && ((string) $chat['type'] !== 'group' || (int) ($chat['created_by_profile_id'] ?? 0) !== $viewer->profileId)) {
            throw new ChatException('Only the person who started this chat can remove people.', 403, reason: 'starter_only');
        }
        $this->repo->removeMember($tenantId, $memberId, $viewer->profileId);
        // The last they hear of it: the chat leaves their list.
        $this->nudge($tenantId, $chatId, [$target], 'message');
        $person = $this->who($pid);
        $this->system($tenantId, $chatId, $viewer->profileId, ['event' => 'person_removed', 'by' => $by, 'person' => $person], "{$by['name']} removed {$person['name']}.");
    }

    // ── Writing ──────────────────────────────────────────────────────────────

    /**
     * Post a line. `$mentions` are the people and agents ＠-mentioned (members
     * only; anything else is dropped). `$style` `line` is a status or hand-off
     * line ("handed the announcement to …"), shown small, agents only.
     *
     * @param list<mixed> $mentions
     * @param list<mixed> $attachmentIds files the person uploaded to this chat and has not sent yet
     * @param string|null $clientId the sender's own id for this message: sending it again returns the message already there
     * @return array<string, mixed> the posted message
     */
    public function post(
        int $tenantId,
        ChatViewer $viewer,
        int $chatId,
        string $body,
        array $mentions = [],
        string $style = 'message',
        ?int $replyTo = null,
        ?int $threadRoot = null,
        bool $alsoToChat = false,
        array $attachmentIds = [],
        mixed $block = null,
        ?string $clientId = null,
        // False for a message that goes out by itself: its author has not read the chat.
        bool $reads = true,
    ): array {
        [$chat, $members, $me] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        $clientId = $viewer->isAgent() ? null : self::clientId($clientId);
        $before = $clientId !== null ? $this->repo->sentBefore($tenantId, $chatId, $viewer->profileId, $clientId) : null;
        if ($before !== null) {
            return $this->presented($tenantId, $before, $viewer);
        }
        if ($threadRoot === null || $alsoToChat) {
            $this->assertMayPost($tenantId, $viewer, $chat);
        }
        $attachmentIds = array_values(array_unique(array_filter(array_map('intval', $attachmentIds), static fn (int $id): bool => $id > 0)));
        if ($attachmentIds !== []) {
            if ($viewer->isAgent() || $this->attachments === null) {
                throw new ChatException('Only people send files in a chat.', 403, reason: 'people_only');
            }
            $this->attachments->assertSendable($tenantId, $chatId, $viewer->profileId, $attachmentIds);
        }
        // UC.6: a reply quotes the message it answers; a thread reply sits under its root.
        $root = $threadRoot !== null ? $this->target($tenantId, $viewer, $chatId, $threadRoot, 'reply in a thread to') : null;
        if ($root !== null && $root['thread_root_id'] !== null) {
            $root = $this->target($tenantId, $viewer, $chatId, (int) $root['thread_root_id'], 'reply in a thread to');
        }
        if ($root !== null && $root['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }
        $quoted = $replyTo !== null ? $this->target($tenantId, $viewer, $chatId, $replyTo, 'reply to') : null;
        $body = trim($body);
        $stored = null;
        if ($block !== null) {
            if ($viewer->isAgent() || $this->blocks === null) {
                throw new ChatException('Only people add polls and records to a chat.', 403, reason: 'people_only');
            }
            $stored = $this->blocks->normalise($tenantId, $block, $viewer->profileId);
        }
        if ($body === '' && $attachmentIds === [] && $stored === null) {
            throw new ChatException('The message is empty.', reason: 'message_empty');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            throw new ChatException('The message is too long (' . self::MAX_BODY . ' characters at most).', reason: 'message_too_long', values: ['max' => self::MAX_BODY]);
        }

        $meta = $stored !== null ? ['block' => $stored] : [];
        $kept = [...self::mentions($mentions, $members, (string) $chat['type'] !== 'direct'), ...$this->channelLinks($tenantId, $viewer, $mentions)];
        if ($kept !== []) {
            $meta['mentions'] = $kept;
        }
        $status = 'noted';
        if ($viewer->isAgent()) {
            $meta['agent'] = ['id' => (int) $viewer->agentId, 'name' => $viewer->agentName];
            if ($style === 'line') {
                $meta['style'] = 'line';
            }
            $mode = self::mode($me, 'post');
            if ($mode === 'off') {
                throw new ChatException("{$viewer->agentName} may not post in this chat.", 403);
            }
            if ($mode === 'ask') {
                $meta['held'] = ['by' => $this->who($viewer->profileId)];
            }
        }

        $id = $this->repo->insertMessage(
            $tenantId,
            $chatId,
            $viewer->profileId,
            $viewer->isAgent(),
            $viewer->isAgent() ? 'chat.agent' : 'chat.person',
            $body,
            $meta,
            $status,
            $quoted !== null ? (int) $quoted['id'] : null,
            $root !== null ? (int) $root['id'] : null,
            $alsoToChat,
            $clientId,
        );
        if ($id === null) {
            // The same message sent twice at once: the other request saved it.
            return $this->presented($tenantId, (int) $this->repo->sentBefore($tenantId, $chatId, $viewer->profileId, (string) $clientId), $viewer);
        }
        if ($root !== null) {
            // The root's "n replies" changed: open chats fetch it again.
            $this->repo->touch($tenantId, (int) $root['id']);
            $this->repo->threadReplied($tenantId, (int) $root['id'], $id, $viewer->isAgent() ? null : $viewer->profileId, self::concerned($root, $kept));
        }
        if ($attachmentIds !== []) {
            $this->files()->attach($tenantId, $id, $attachmentIds);
        }
        if (!$viewer->isAgent() && $reads) {
            $this->repo->markRead($tenantId, (int) $me['id'], $id);
            try {
                $this->store?->delete(self::typingKey($tenantId, $chatId, $viewer->profileId));
            } catch (\Throwable) {
                // It ends by itself a few seconds later.
            }
        }
        if (!isset($meta['held'])) {
            $this->links?->noticed($tenantId, $id, $body);
        }
        $this->nudge($tenantId, $chatId, $members, 'message');
        // A held line reaches people only once it is approved (decideHeld).
        if (!isset($meta['held'])) {
            $this->pushLine($tenantId, $chatId, $id, $viewer->isAgent() ? null : $viewer->profileId, $viewer->isAgent() ? $viewer->agentName : $this->who($viewer->profileId)['name'], $body !== '' ? $body : ($stored !== null ? self::blockLine($stored) : $this->filesLine($tenantId, $id)), $kept);
        }

        return $this->presented($tenantId, $id, $viewer);
    }

    /**
     * What a program posted to a channel's webhook ({@see ChatWebhooks}), or
     * Whity itself ({@see ChatEventPosts}). It has no person behind it: nobody
     * reads for it and it names nobody.
     *
     * @param array{id: int, name: string} $webhook
     * @param array{event: string, record: string, id: int, key: string}|null $posted the Whity event, and the record it is about
     */
    public function postFromWebhook(int $tenantId, int $chatId, array $webhook, string $body, ?array $posted = null): int
    {
        $chat = $this->repo->findChat($tenantId, $chatId);
        if ($chat === null) {
            throw ChatException::notFound();
        }
        if ($chat['archived_at'] !== null) {
            throw new ChatException('This channel is archived.', 410, reason: 'channel_archived');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            $body = mb_substr($body, 0, self::MAX_BODY - 1) . '…';
        }
        $id = (int) $this->repo->insertMessage($tenantId, $chatId, null, false, 'chat.webhook', $body, ['webhook' => $webhook] + ($posted !== null ? ['posted' => $posted] : []));
        $this->links?->noticed($tenantId, $id, $body);
        $this->nudge($tenantId, $chatId, null, 'message');
        $this->pushLine($tenantId, $chatId, $id, null, $webhook['name'], $body, []);

        return $id;
    }

    /**
     * An agent puts one of its waiting proposals in the chat: a dashed card
     * that only the person it waits for can approve.
     *
     * @return array<string, mixed>
     */
    public function shareProposal(int $tenantId, ChatViewer $viewer, int $chatId, int $proposalId, string $agentPrincipalId, string $body): array
    {
        if (!$viewer->isAgent()) {
            throw new ChatException('Only an agent shares its proposals in a chat.', 403);
        }
        [$chat, $members, $me] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        $this->assertMayPost($tenantId, $viewer, $chat);
        if (self::mode($me, 'post') === 'off') {
            throw new ChatException("{$viewer->agentName} may not post in this chat.", 403);
        }
        $proposal = $this->repo->proposals($tenantId, [$proposalId])[$proposalId] ?? null;
        if ($proposal === null
            || (string) $proposal['agent_principal_id'] !== $agentPrincipalId
            || (int) $proposal['on_behalf_of_profile_id'] !== $viewer->profileId) {
            throw new ChatException('Proposal not found', 404, reason: 'proposal_gone');
        }
        $body = trim($body) !== '' ? trim($body) : (string) $proposal['summary'];
        $id = (int) $this->repo->insertMessage($tenantId, $chatId, $viewer->profileId, true, 'chat.proposal', mb_substr($body, 0, self::MAX_BODY), [
            'agent' => ['id' => (int) $viewer->agentId, 'name' => $viewer->agentName],
            'proposal_id' => $proposalId,
        ]);
        $this->nudge($tenantId, $chatId, $members, 'message');

        return $this->presented($tenantId, $id, $viewer);
    }

    /**
     * Approve or decline an agent's held line. Only the person the agent works
     * for decides.
     *
     * @return array<string, mixed>
     */
    public function decideHeld(int $tenantId, ChatViewer $viewer, int $messageId, bool $approve): array
    {
        $this->personOnly($viewer);
        $message = $this->repo->message($tenantId, $messageId);
        if ($message === null) {
            throw new ChatException('Message not found', 404, reason: 'message_gone');
        }
        $this->open($tenantId, $viewer, (int) $message['conversation_id'], self::TO_WRITE);
        $meta = $message['chat_meta'];
        $held = $meta['held'] ?? null;
        if (!is_array($held) || (string) $message['status'] !== 'noted') {
            throw new ChatException('This message is not waiting for anyone.', 409, reason: 'not_waiting');
        }
        if ((int) ($held['by']['id'] ?? 0) !== $viewer->profileId) {
            throw new ChatException('Only ' . (string) ($held['by']['name'] ?? 'the person it works for') . ' can decide this.', 403, reason: 'agent_owner_decides');
        }
        $decider = $this->who($viewer->profileId);
        $updatedMeta = $this->repo->decideHeldMessage(
            $tenantId,
            $messageId,
            static function (array $currentMeta) use ($decider, $approve): array {
                unset($currentMeta['held']);
                $currentMeta['decided'] = ['by' => $decider, 'approved' => $approve];

                return [$currentMeta, $approve ? 'noted' : 'cancelled'];
            }
        );
        if ($updatedMeta === null) {
            throw new ChatException('This message is not waiting for anyone.', 409, reason: 'not_waiting');
        }
        if ($approve) {
            $this->links?->noticed($tenantId, $messageId, (string) $message['body_text']);
        }
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');
        if ($approve) {
            $agentName = is_array($updatedMeta['agent'] ?? null) ? (string) ($updatedMeta['agent']['name'] ?? '') : '';
            $mentioned = is_array($updatedMeta['mentions'] ?? null) ? array_values(array_filter($updatedMeta['mentions'], 'is_array')) : [];
            $this->pushLine($tenantId, (int) $message['conversation_id'], $messageId, null, $agentName, (string) $message['body_text'], $mentioned);
        }

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /**
     * Hand a line to the push notifier. Never stops the post.
     *
     * @param list<array<string, mixed>> $mentions
     */
    private function pushLine(int $tenantId, int $chatId, int $messageId, ?int $authorProfileId, string $authorName, string $body, array $mentions): void
    {
        if ($this->push === null) {
            return;
        }
        try {
            $chat = $this->repo->findChat($tenantId, $chatId);
            if ($chat === null) {
                return;
            }
            $members = $this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [];
            $kept = [];
            foreach ($mentions as $m) {
                $kept[] = ['type' => (string) ($m['type'] ?? ''), 'id' => (int) ($m['id'] ?? 0), 'name' => (string) ($m['name'] ?? '')];
            }
            $this->push->posted($tenantId, $chat, $members, $messageId, $authorProfileId, $authorName, $body, $kept);
        } catch (\Throwable) {
            // A push problem must never cost anyone their message.
        }
    }

    // ── Presenting ───────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed>       $chat
     * @param list<array<string, mixed>> $members
     * @param bool                       $admin   whether the viewer is an admin (asked for channels only)
     * @return array<string, mixed>
     */
    private function presentChat(array $chat, array $members, ChatViewer $viewer, bool $admin = false): array
    {
        $people = 0;
        $agents = 0;
        $joined = false;
        $others = [];
        foreach ($members as $m) {
            if ($m['agent_id'] !== null) {
                $agents++;
            } else {
                $people++;
            }
            $self = $viewer->isAgent()
                ? $m['agent_id'] !== null && (int) $m['agent_id'] === $viewer->agentId
                : $m['profile_id'] !== null && (int) $m['profile_id'] === $viewer->profileId;
            if (!$self) {
                $others[] = $m;
            }
            $joined = $joined || $self;
        }
        $type = (string) $chat['type'];
        $title = (string) ($chat['subject'] ?? '');
        $with = null;
        if ($type === 'direct' && $others !== []) {
            $with = $this->presentMember($others[0]);
            $title = (string) $with['name'];
        } elseif ($type === 'direct' && !PrivatePeople::areLeftOut() && ($partner = self::partner($chat, $viewer)) > 0) {
            // They may not be in the chat any more; what was written keeps their name.
            $title = $this->repo->personName($partner);
        }

        return [
            'id' => (int) $chat['id'],
            'type' => $type,
            'title' => $title,
            'with' => $with,
            'people_count' => $people,
            'agents_count' => $agents,
            'link' => $chat['link_type'] !== null
                ? ['type' => (string) $chat['link_type'], 'id' => (string) $chat['link_id'], 'label' => (string) $chat['link_label']]
                : null,
            'channel_info' => $type === 'channel' ? $this->presentChannel($chat, $viewer, $admin, $joined) : null,
            'last_message_at' => self::iso($chat['last_message_at']),
            'created_at' => self::iso($chat['created_at']),
        ];
    }

    /**
     * What a channel has beyond a chat, and what the viewer may do with it.
     *
     * @param array<string, mixed> $chat
     * @return array<string, mixed>
     */
    private function presentChannel(array $chat, ChatViewer $viewer, bool $admin, bool $joined): array
    {
        $manages = !$viewer->isAgent() && ($admin || (int) ($chat['created_by_profile_id'] ?? 0) === $viewer->profileId);
        $archived = $chat['archived_at'] !== null;

        return [
            'topic' => (string) ($chat['topic'] ?? ''),
            'visibility' => (string) $chat['visibility'],
            'posting' => (string) $chat['posting'],
            'general' => DbBool::of($chat['is_general']),
            'default' => DbBool::of($chat['is_default']),
            'archived' => $archived,
            'joined' => $joined,
            'can_post' => $joined && !$archived && ((string) $chat['posting'] !== 'managers' || $this->managesAs($chat, $viewer, $admin)),
            'can_manage' => $manages,
            'can_administer' => !$viewer->isAgent() && $admin,
        ];
    }

    /**
     * @param array<string, mixed> $m
     * @return array<string, mixed>
     */
    private function presentMember(array $m): array
    {
        if ($m['agent_id'] !== null) {
            return [
                'member_id' => (int) $m['id'],
                'type' => 'agent',
                'agent_id' => (int) $m['agent_id'],
                'name' => (string) ($m['agent_name'] ?? ''),
                'name_ar' => (string) ($m['agent_name_ar'] ?? ''),
                'role' => (string) ($m['agent_role'] ?? ''),
                'role_ar' => (string) ($m['agent_role_ar'] ?? ''),
                'works_for' => ['id' => (int) $m['works_for_profile_id'], 'name' => (string) ($m['works_for_name'] ?? '')],
                'reads' => (string) $m['reads'],
                // When its reading starts: when it joined, a week before that, or the start (null).
                'reads_from' => match ((string) $m['reads']) {
                    'now' => self::iso($m['joined_at']),
                    'week' => self::iso(gmdate('Y-m-d H:i:s', (int) strtotime((string) $m['joined_at'] . ' UTC') - 7 * 86400)),
                    default => null,
                },
                'actions' => self::actions($m['actions'] === [] ? self::DEFAULT_ACTIONS : $m['actions']),
                'added_by' => $m['added_by_profile_id'] !== null ? ['id' => (int) $m['added_by_profile_id'], 'name' => (string) ($m['added_by_name'] ?? '')] : null,
                'joined_at' => self::iso($m['joined_at']),
            ];
        }

        return [
            'member_id' => (int) $m['id'],
            'type' => 'person',
            'profile_id' => (int) $m['profile_id'],
            'name' => (string) ($m['person_name'] ?? ''),
            'added_by' => $m['added_by_profile_id'] !== null ? ['id' => (int) $m['added_by_profile_id'], 'name' => (string) ($m['added_by_name'] ?? '')] : null,
            'joined_at' => self::iso($m['joined_at']),
        ];
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function presentMessages(int $tenantId, array $rows, ChatViewer $viewer, int $floorId = 0): array
    {
        $proposalIds = [];
        foreach ($rows as $r) {
            if (isset($r['chat_meta']['proposal_id'])) {
                $proposalIds[] = (int) $r['chat_meta']['proposal_id'];
            }
        }
        $proposals = $this->repo->proposals($tenantId, $proposalIds);

        // UC.6–UC.12: what each message carries beyond its words.
        $ids = array_map(static fn (array $r): int => (int) $r['id'], $rows);
        $quotedIds = array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) ($r['reply_to_message_id'] ?? 0), $rows))));
        $quoted = $this->repo->messagesByIds($tenantId, $quotedIds);
        $threads = $this->repo->threadSummaries($tenantId, $ids, 0);
        $reactions = $this->repo->reactions($tenantId, $ids);
        $files = $this->attachments?->forMessages($tenantId, $ids) ?? [];
        $stored = [];
        foreach ($rows as $r) {
            if (is_array($r['chat_meta']['block'] ?? null) && ($r['deleted_at'] ?? null) === null) {
                $stored[(int) $r['id']] = $r['chat_meta']['block'];
            }
        }
        $blocks = $this->blocks?->present($tenantId, $stored, $viewer->isAgent() ? 0 : $viewer->profileId, $viewer->profileId) ?? [];

        $linked = [];
        $about = [];
        foreach ($viewer->isAgent() ? [] : $rows as $r) {
            if (($r['deleted_at'] ?? null) === null && !isset($r['chat_meta']['no_preview']) && !isset($r['chat_meta']['held']) && (string) $r['source'] !== 'chat.system') {
                if (is_array($r['chat_meta']['posted'] ?? null)) {
                    $about[(int) $r['id']] = $r['chat_meta']['posted'];
                } else {
                    $linked[(int) $r['id']] = (string) $r['body_text'];
                }
            }
        }
        $previews = $this->links?->present($tenantId, $linked, $viewer->profileId) ?? [];
        foreach ($about as $id => $posted) {
            $card = $this->links?->record($tenantId, $viewer->profileId, (string) ($posted['record'] ?? ''), (int) ($posted['id'] ?? 0));
            // The words say what happened; a card that only says "not for you" adds nothing.
            if ($card !== null && $card['seen'] === true) {
                $previews[$id] = $card;
            }
        }

        // What programs posted is tidied by whoever looks after the channel.
        $tidies = [];
        foreach ($rows as $r) {
            if ((string) $r['source'] === 'chat.webhook') {
                $tidies[(int) $r['conversation_id']] ??= $this->tidies($tenantId, $viewer, (int) $r['conversation_id']);
            }
        }

        return array_map(function (array $r) use ($proposals, $viewer, $quoted, $threads, $reactions, $files, $blocks, $floorId, $tidies, $previews): array {
            $meta = $r['chat_meta'];
            $source = (string) $r['source'];
            $kind = match (true) {
                $source === 'chat.system' => 'system',
                $source === 'chat.proposal' => 'proposal',
                ($meta['style'] ?? null) === 'line' => 'line',
                default => 'message',
            };
            $author = null;
            if ($source === 'chat.webhook') {
                $author = ['type' => 'bot', 'name' => (string) $r['author_name']];
            } elseif ($kind !== 'system' && $r['author_profile_id'] !== null) {
                $author = $r['by_agent']
                    ? [
                        'type' => 'agent',
                        'agent_id' => (int) ($meta['agent']['id'] ?? 0),
                        'name' => (string) ($meta['agent']['name'] ?? ''),
                        'works_for' => ['id' => (int) $r['author_profile_id'], 'name' => (string) ($r['author_name'] ?? '')],
                    ]
                    : ['type' => 'person', 'profile_id' => (int) $r['author_profile_id'], 'name' => (string) ($r['author_name'] ?? '')];
            }
            $held = is_array($meta['held'] ?? null) ? $meta['held'] : null;
            $proposal = null;
            if ($kind === 'proposal') {
                $p = $proposals[(int) ($meta['proposal_id'] ?? 0)] ?? null;
                $proposal = $p === null ? null : [
                    'id' => (int) $p['id'],
                    'tool' => (string) $p['tool'],
                    'summary' => (string) $p['summary'],
                    'status' => (string) $p['status'],
                    'not_run' => (string) $p['status'] === 'approved' && self::failed($p['result'] ?? null),
                    'waiting_for' => ['id' => (int) $p['on_behalf_of_profile_id'], 'name' => (string) ($p['decider_name'] ?? '')],
                    'can_decide' => !$viewer->isAgent() && (int) $p['on_behalf_of_profile_id'] === $viewer->profileId,
                    'expires_at' => self::iso($p['expires_at']),
                ];
            }

            $deleted = ($r['deleted_at'] ?? null) !== null;
            $id = (int) $r['id'];
            $q = $quoted[(int) ($r['reply_to_message_id'] ?? 0)] ?? null;
            // #2535: never leak pre-floor or cross-conversation quoted messages.
            if ($q !== null && ((int) $q['id'] <= $floorId || (int) $q['conversation_id'] !== (int) $r['conversation_id'])) {
                $q = null;
            }
            $mine = !$viewer->isAgent() && !$r['by_agent'] && $r['author_profile_id'] !== null
                && (int) $r['author_profile_id'] === $viewer->profileId && $source === 'chat.person';
            $tidy = $mine || ($source === 'chat.webhook' && $tidies[(int) $r['conversation_id']]);
            $sent = strtotime((string) $r['created_at'] . ' UTC');
            $grouped = [];
            foreach ($reactions[$id] ?? [] as $x) {
                $g = $grouped[$x['emoji']] ?? ['emoji' => $x['emoji'], 'count' => 0, 'mine' => false, 'people' => []];
                $g['count']++;
                $g['mine'] = $g['mine'] || (!$viewer->isAgent() && $x['profile_id'] === $viewer->profileId);
                $g['people'][] = $x['name'];
                $grouped[$x['emoji']] = $g;
            }
            $thread = $threads[$id] ?? null;

            $parts = [
                'reply_to' => $q === null ? null : [
                    'id' => (int) $q['id'],
                    'author_name' => $q['by_agent'] ? (string) ($q['chat_meta']['agent']['name'] ?? '') : (string) ($q['author_name'] ?? ''),
                    'body' => $q['deleted_at'] !== null ? '' : mb_substr((string) $q['body_text'], 0, 160),
                    'posted' => $q['deleted_at'] === null ? self::postedEvent($q['chat_meta']) : null,
                    'deleted' => $q['deleted_at'] !== null,
                ],
                'thread_root_id' => isset($r['thread_root_id']) ? (int) $r['thread_root_id'] : null,
                'in_chat' => isset($r['in_chat']) ? DbBool::of($r['in_chat']) : true,
                'thread' => $thread === null ? null : [
                    'count' => $thread['count'],
                    'last_at' => self::iso($thread['last_at']),
                    'people' => array_slice($thread['people'], 0, 3),
                ],
                'reactions' => array_values($grouped),
                'attachments' => $deleted ? [] : ($files[$id] ?? []),
                'block' => $blocks[$id] ?? null,
                // What its first link is about (WHIT-1502), and whether the viewer may take that away.
                'preview' => isset($previews[$id]) ? $previews[$id] + ['can_remove' => $tidy] : null,
                'posted' => $deleted ? null : self::postedEvent($meta),
                'forwarded_from' => is_array($meta['forwarded'] ?? null) ? (string) ($meta['forwarded']['from'] ?? '') : null,
                // The sender's browser swaps the line it drew itself for this one.
                'client_id' => $mine && ($r['client_id'] ?? null) !== null ? (string) $r['client_id'] : null,
                'pinned' => ($r['pinned_at'] ?? null) !== null,
                'edited' => ($r['edited_at'] ?? null) !== null,
                'deleted' => $deleted,
                // A poll, a record, a Whity event or files without words have nothing to edit.
                'can_edit' => $mine && !$deleted && (string) $r['body_text'] !== '' && !is_array($meta['block'] ?? null) && !isset($meta['posted']),
                'can_delete' => $tidy && !$deleted && $sent !== false && time() - $sent <= self::DELETE_WINDOW_SECONDS,
            ];

            return $parts + [
                'id' => $id,
                'chat_id' => (int) $r['conversation_id'],
                'kind' => $kind,
                'body' => $deleted ? '' : (string) $r['body_text'],
                'author' => $author,
                // Rebuilt in a fixed shape: jsonb does not keep key order.
                'mentions' => array_values(array_map(
                    static fn (mixed $m): array => [
                        'type' => (string) (is_array($m) ? ($m['type'] ?? '') : ''),
                        'id' => (int) (is_array($m) ? ($m['id'] ?? 0) : 0),
                        'name' => (string) (is_array($m) ? ($m['name'] ?? '') : ''),
                    ],
                    is_array($meta['mentions'] ?? null) ? $meta['mentions'] : [],
                )),
                'status' => $held !== null ? 'held' : ((string) $r['status'] === 'cancelled' ? 'declined' : 'posted'),
                'waiting_for' => $held !== null ? $held['by'] : null,
                'can_decide' => $held !== null && !$viewer->isAgent() && (int) ($held['by']['id'] ?? 0) === $viewer->profileId,
                'proposal' => $proposal,
                'event' => $kind === 'system' ? array_diff_key($meta, ['mentions' => true]) : null,
                'created_at' => self::iso($r['created_at']),
            ];
        }, $rows);
    }

    /** @return array<string, mixed> */
    private function presented(int $tenantId, int $messageId, ChatViewer $viewer): array
    {
        $row = $this->repo->message($tenantId, $messageId);
        if ($row === null) {
            throw new ChatException('Message not found', 404, reason: 'message_gone');
        }

        return $this->presentMessages($tenantId, [$row], $viewer, $this->readsAfter($tenantId, (int) $row['conversation_id'], $viewer))[0];
    }

    /** From where the viewer reads a chat; the chat's own limit for someone not in it. */
    private function readsAfter(int $tenantId, int $chatId, ChatViewer $viewer): int
    {
        foreach ($this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [] as $m) {
            $mine = $viewer->isAgent()
                ? $m['agent_id'] !== null && (int) $m['agent_id'] === $viewer->agentId
                : $m['profile_id'] !== null && (int) $m['profile_id'] === $viewer->profileId;
            if ($mine) {
                return (int) $m['reads_after_message_id'];
            }
        }

        return $this->repo->personHistoryFloor($tenantId, $chatId);
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * The chat, its members and the viewer's own member row, or "not found"
     * when the viewer is not in it.
     *
     * To read, a person who is not in a public channel gets a row without an id
     * that reads everything: the handler let only staff in. Agents read only
     * what they were added to. To write, the chat must not be archived.
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: array<string, mixed>}
     */
    private function open(int $tenantId, ChatViewer $viewer, int $chatId, int $for = self::AS_MEMBER): array
    {
        $chat = $this->repo->findChat($tenantId, $chatId);
        if ($chat === null) {
            throw ChatException::notFound();
        }
        $members = $this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [];
        foreach ($members as $m) {
            $mine = $viewer->isAgent()
                ? $m['agent_id'] !== null && (int) $m['agent_id'] === $viewer->agentId && (int) $m['works_for_profile_id'] === $viewer->profileId
                : $m['profile_id'] !== null && (int) $m['profile_id'] === $viewer->profileId;
            if ($mine) {
                if ($for === self::TO_WRITE && $chat['archived_at'] !== null) {
                    throw new ChatException('This channel is archived. Bring it back to write in it.', 409, reason: 'channel_archived');
                }

                return [$chat, $members, $m];
            }
        }
        if ((string) $chat['type'] === 'channel' && (string) $chat['visibility'] === 'public' && !$viewer->isAgent() && $this->repo->isStaff($tenantId, $viewer->profileId)) {
            if ($for === self::TO_READ) {
                return [$chat, $members, ['id' => null, 'reads_after_message_id' => 0, 'last_read_message_id' => $this->repo->maxMessageId($tenantId, $chatId)]];
            }

            throw new ChatException('Join this channel first.', 403, reason: 'join_first');
        }

        throw ChatException::notFound();
    }

    /**
     * A channel for someone who manages it or wants to join it: the chat and
     * whether they are in it.
     *
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public function channel(int $tenantId, ChatViewer $viewer, int $chatId): array
    {
        $this->personOnly($viewer);
        [$chat, , $me] = $this->open($tenantId, $viewer, $chatId, self::TO_READ);
        if ((string) $chat['type'] !== 'channel') {
            throw ChatException::notFound();
        }

        return [$chat, $me['id'] !== null];
    }

    public function isAdmin(int $tenantId, ChatViewer $viewer): bool
    {
        return $this->isAdmin !== null && ($this->isAdmin)($tenantId, $viewer->profileId);
    }

    /**
     * Whoever made a channel and the admins look after it. Never an agent.
     *
     * @param array<string, mixed> $chat
     */
    public function managesChannel(int $tenantId, ChatViewer $viewer, array $chat): bool
    {
        return !$viewer->isAgent() && $this->managesAs($chat, $viewer, $this->isAdmin($tenantId, $viewer));
    }

    /** @param array<string, mixed> $chat */
    private function managesAs(array $chat, ChatViewer $viewer, bool $admin): bool
    {
        return $admin || (int) ($chat['created_by_profile_id'] ?? 0) === $viewer->profileId;
    }

    /** @return array<string, mixed> the channel, when the viewer looks after it */
    public function lookedAfter(int $tenantId, ChatViewer $viewer, int $chatId): array
    {
        [$chat] = $this->channel($tenantId, $viewer, $chatId);
        if (!$this->managesChannel($tenantId, $viewer, $chat)) {
            throw new ChatException('Only the person who made this channel and the admins can do that.', 403, reason: 'maker_or_admins');
        }

        return $chat;
    }

    private function tidies(int $tenantId, ChatViewer $viewer, int $chatId): bool
    {
        $chat = $this->repo->findChat($tenantId, $chatId);

        return $chat !== null && $this->managesChannel($tenantId, $viewer, $chat);
    }

    /**
     * In a channel for announcements only those who look after it start a
     * message, an agent by its person's right. Anyone in it answers in threads.
     *
     * @param array<string, mixed> $chat
     */
    private function assertMayPost(int $tenantId, ChatViewer $viewer, array $chat): void
    {
        if ((string) $chat['type'] === 'channel' && (string) $chat['posting'] === 'managers'
            && !$this->managesAs($chat, $viewer, $this->isAdmin($tenantId, $viewer))) {
            throw new ChatException('Only the people who look after this channel write here. You can reply in a thread.', 403, reason: 'keepers_write');
        }
        $partner = (string) $chat['type'] === 'direct' ? self::partner($chat, $viewer) : 0;
        if ($partner > 0 && !$this->repo->mayBeIn($tenantId, $partner, (int) $chat['id'], $viewer->profileId)) {
            throw new ChatException('They are not in team chat, so they would not see this.', 403, reason: 'not_in_team_chat');
        }
    }

    /** @param array<string, mixed> $chat a direct chat; the other person's profile id, 0 when it is with an agent */
    private static function partner(array $chat, ChatViewer $viewer): int
    {
        if (preg_match('/^p:(\d+)\|p:(\d+)$/D', (string) ($chat['direct_key'] ?? ''), $pair) !== 1) {
            return 0;
        }

        return (int) $pair[1] === $viewer->profileId ? (int) $pair[2] : (int) $pair[1];
    }

    /**
     * The channels a message links with `#`: those its author can see.
     *
     * @param list<mixed> $mentions
     * @return list<array{type: string, id: int, name: string}>
     */
    private function channelLinks(int $tenantId, ChatViewer $viewer, array $mentions): array
    {
        $kept = [];
        foreach (array_slice($mentions, 0, 20) as $raw) {
            $id = is_array($raw) && ($raw['type'] ?? null) === 'channel' && is_int($raw['id'] ?? null) ? $raw['id'] : 0;
            if ($id <= 0) {
                continue;
            }
            try {
                [$chat] = $this->open($tenantId, $viewer, $id, self::TO_READ);
            } catch (ChatException) {
                continue;
            }
            if ((string) $chat['type'] === 'channel') {
                $kept[$id] = ['type' => 'channel', 'id' => $id, 'name' => (string) $chat['subject']];
            }
        }

        return array_values($kept);
    }

    private function rejoin(int $tenantId, int $chatId, int $profileId): void
    {
        if (!$this->isPersonIn($tenantId, $chatId, $profileId)) {
            $this->repo->addPerson($tenantId, $chatId, $profileId, null);
        }
    }

    private function isPersonIn(int $tenantId, int $chatId, int $profileId): bool
    {
        foreach ($this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [] as $m) {
            if ($m['profile_id'] !== null && (int) $m['profile_id'] === $profileId) {
                return true;
            }
        }

        return false;
    }

    /**
     * A link the viewer may put on a chat (WHIT-1266): not to a record they
     * cannot see, which would also claim that record's chat before the people
     * who can see it open it. Kinds core cannot check pass.
     *
     * @param array{type: string, id: string, label: string}|null $link
     * @return array{type: string, id: string, label: string}|null
     */
    private function visibleLink(int $tenantId, ChatViewer $viewer, ?array $link): ?array
    {
        if ($link !== null && $this->records?->canSeeLink($tenantId, $viewer->profileId, $link['type'], $link['id']) === false) {
            throw new ChatException('That record is not in this workspace.', 404, reason: 'record_gone');
        }

        return $link;
    }

    private function mentionsSince(int $tenantId, int $chatId, int $mark, int $agentId): int
    {
        $count = 0;
        foreach ($this->repo->messages($tenantId, $chatId, $mark, $mark, null, 100) as $r) {
            foreach ((array) ($r['chat_meta']['mentions'] ?? []) as $m) {
                if (is_array($m) && ($m['type'] ?? null) === 'agent' && (int) ($m['id'] ?? 0) === $agentId) {
                    $count++;
                    break;
                }
            }
        }

        return $count;
    }

    /**
     * A line about the chat itself, and everyone in it told.
     *
     * @param array<string, mixed> $meta
     */
    public function system(int $tenantId, int $chatId, int $actor, array $meta, string $text): void
    {
        $this->repo->insertMessage($tenantId, $chatId, $actor, false, 'chat.system', $text, $meta);
        $this->nudge($tenantId, $chatId, null, 'message');
    }

    /**
     * A guest from outside the workspace wrote in a conversation on a thing
     * ({@see ChatGuests}, MK10): the workspace's people in it are told as for
     * any line.
     */
    public function guestPosted(int $tenantId, int $chatId, int $messageId, int $profileId, string $body): void
    {
        $this->nudge($tenantId, $chatId, null, 'message');
        $this->pushLine($tenantId, $chatId, $messageId, $profileId, $this->who($profileId)['name'], $body, []);
    }

    /**
     * Tell the people in the chat that something in it changed, once it is
     * saved: which chat and what kind of change, never the words (WC.1). Null
     * reads who is in the chat now, so someone just removed is not told.
     *
     * @param list<array<string, mixed>>|null $members
     */
    public function nudge(int $tenantId, int $chatId, ?array $members, string $kind, ?int $except = null): void
    {
        if ($this->live === null) {
            return;
        }
        $members ??= $this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [];
        $people = [];
        foreach ($members as $m) {
            if ($m['profile_id'] !== null && (int) $m['profile_id'] !== $except) {
                $people[] = (int) $m['profile_id'];
            }
        }
        $this->live->toPeople($tenantId, $people, ['chat' => $chatId, 'kind' => $kind]);
    }

    /**
     * The Whity event a message says happened: its words are a name the reader's
     * own language has.
     *
     * @param array<string, mixed> $meta
     */
    public static function postedEvent(array $meta): ?string
    {
        $event = is_array($meta['posted'] ?? null) ? ($meta['posted']['event'] ?? null) : null;

        return is_string($event) ? $event : null;
    }

    private static function clientId(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $id) !== 1) {
            throw new ChatException('The message id is 8 to 64 letters, digits, dashes or underscores.');
        }

        return $id;
    }

    /** @return array{id: int, name: string} */
    public function who(int $profileId): array
    {
        return ['id' => $profileId, 'name' => $this->repo->personName($profileId)];
    }

    private function personOnly(ChatViewer $viewer): void
    {
        if ($viewer->isAgent()) {
            throw new ChatException('Agents join chats when a person adds them; they cannot start or change chats.', 403);
        }
    }

    public function staffOrFail(int $tenantId, int $profileId): void
    {
        if ($profileId <= 0 || !$this->repo->isStaff($tenantId, $profileId)) {
            throw new ChatException('That person is not in this workspace.', reason: 'person_gone');
        }
    }

    /** @return array<string, mixed> */
    private function agentOrFail(int $tenantId, int $agentId): array
    {
        $agent = $agentId > 0 ? $this->repo->agent($tenantId, $agentId) : null;
        if ($agent === null) {
            throw new ChatException('That agent is not available in this workspace.', reason: 'agent_gone');
        }

        return $agent;
    }

    /** @param array<string, mixed> $member */
    private static function mode(array $member, string $action): string
    {
        $actions = is_array($member['actions'] ?? null) && $member['actions'] !== [] ? $member['actions'] : self::DEFAULT_ACTIONS;
        $mode = $actions[$action] ?? 'off';

        return is_string($mode) && in_array($mode, self::MODES, true) ? $mode : 'off';
    }

    private static function title(string $title): string
    {
        $title = trim($title);
        if ($title === '') {
            throw new ChatException('Give the group a name.', reason: 'group_name');
        }
        if (mb_strlen($title) > self::MAX_TITLE) {
            throw new ChatException('The name is too long (' . self::MAX_TITLE . ' characters at most).', reason: 'name_too_long', values: ['max' => self::MAX_TITLE]);
        }

        return $title;
    }

    /**
     * @param array<string, mixed>|null $link
     * @return array{type: string, id: string, label: string}|null
     */
    private static function link(?array $link): ?array
    {
        if ($link === null) {
            return null;
        }
        $type = (string) ($link['type'] ?? '');
        $id = trim((string) ($link['id'] ?? ''));
        $label = trim((string) ($link['label'] ?? ''));
        if (!in_array($type, self::LINK_TYPES, true) || $id === '' || strlen($id) > 64 || $label === '' || mb_strlen($label) > 255) {
            throw new ChatException('A chat can be linked to a board, a meeting or a record, with its id and name.', reason: 'record_gone');
        }

        return ['type' => $type, 'id' => $id, 'label' => $label];
    }

    /**
     * @param array<mixed> $actions
     * @return array<string, string>
     */
    private static function actions(array $actions): array
    {
        if (count($actions) > 20) {
            throw new ChatException('Too many actions.', reason: 'choose_one');
        }
        $out = [];
        foreach ($actions as $action => $mode) {
            if (!is_string($action) || preg_match('/^[a-z][a-z0-9_.:-]{0,63}$/', $action) !== 1 || !is_string($mode) || !in_array($mode, self::MODES, true)) {
                throw new ChatException('Each action is off, ask or allowed.', reason: 'choose_one');
            }
            $out[$action] = $mode;
        }

        return $out + self::DEFAULT_ACTIONS;
    }

    /**
     * @param list<mixed>                $mentions
     * @param list<array<string, mixed>> $members
     * @return list<array{type: string, id: int, name: string}>
     */
    private static function mentions(array $mentions, array $members, bool $group = false): array
    {
        $kept = [];
        foreach (array_slice($mentions, 0, 20) as $raw) {
            // N4: the shared mention shape; one that isn't a mention is skipped.
            $m = Mentions::parse([$raw], 1)[0] ?? null;
            if ($m === null) {
                continue;
            }
            $type = $m['type'];
            // UC.10: @everyone tells every person in a group.
            if ($type === 'everyone' && $group) {
                $kept['everyone'] = ['type' => 'everyone', 'id' => 0, 'name' => 'everyone'];
                continue;
            }
            $id = $m['id'];
            foreach ($members as $member) {
                if ($type === 'person' && $member['profile_id'] !== null && (int) $member['profile_id'] === $id) {
                    $kept[$type . $id] = ['type' => 'person', 'id' => $id, 'name' => (string) $member['person_name']];
                } elseif ($type === 'agent' && $member['agent_id'] !== null && (int) $member['agent_id'] === $id) {
                    $kept[$type . $id] = ['type' => 'agent', 'id' => $id, 'name' => (string) $member['agent_name']];
                }
            }
        }

        return array_values($kept);
    }

    // ── The parts of a message (UC.6–UC.12) ──────────────────────────────────

    /** How long a person can delete their own message for everyone (UC.12). */
    public const DELETE_WINDOW_SECONDS = 2 * 86400;

    /** Seconds a "typing" beat lasts; the browser beats while the person types. */
    public const TYPING_SECONDS = 6;

    /**
     * Edit your own message: "edited" shows on it. Mentions still in the words stay.
     *
     * @return array<string, mixed>
     */
    public function edit(int $tenantId, ChatViewer $viewer, int $messageId, string $body): array
    {
        $this->personOnly($viewer);
        [$message] = $this->ownMessage($tenantId, $viewer, $messageId);
        if ((string) $message['body_text'] === '' || is_array($message['chat_meta']['block'] ?? null)) {
            throw new ChatException('A poll, a record or files without words have nothing to edit.', reason: 'nothing_to_edit');
        }
        $body = trim($body);
        if ($body === '') {
            throw new ChatException('The message is empty. To take it back, remove the message instead.', reason: 'message_emptied');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            throw new ChatException('The message is too long (' . self::MAX_BODY . ' characters at most).', reason: 'message_too_long', values: ['max' => self::MAX_BODY]);
        }
        $meta = $message['chat_meta'];
        if (is_array($meta['mentions'] ?? null)) {
            $meta['mentions'] = array_values(array_filter(
                $meta['mentions'],
                static fn (mixed $m): bool => is_array($m) && str_contains($body, (($m['type'] ?? null) === 'channel' ? '#' : '@') . (string) ($m['name'] ?? '')),
            ));
            if ($meta['mentions'] === []) {
                unset($meta['mentions']);
            }
        }
        // A preview somebody took away stays away for that link alone.
        if (ChatLinks::first($body) !== ChatLinks::first((string) $message['body_text'])) {
            unset($meta['no_preview']);
        }
        $this->repo->editMessage($tenantId, $messageId, $body, $meta);
        if (!isset($meta['no_preview'])) {
            $this->links?->noticed($tenantId, $messageId, $body);
        }
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /**
     * Delete your own message for everyone, within two days of sending it: it
     * stays in place as "This message was deleted".
     *
     * @return array<string, mixed>
     */
    public function delete(int $tenantId, ChatViewer $viewer, int $messageId): array
    {
        $message = $this->tidied($tenantId, $viewer, $messageId);
        $sent = strtotime((string) $message['created_at'] . ' UTC');
        if ($sent !== false && time() - $sent > self::DELETE_WINDOW_SECONDS) {
            throw new ChatException('A message can be deleted for everyone up to 2 days after it was sent.', 422, reason: 'delete_too_late');
        }
        $this->repo->deleteMessage($tenantId, $messageId);
        $this->attachments?->deleteForMessage($tenantId, $messageId);
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /**
     * Take away what shows under a message for its link; the link stays.
     *
     * @return array<string, mixed>
     */
    public function removePreview(int $tenantId, ChatViewer $viewer, int $messageId): array
    {
        $message = $this->tidied($tenantId, $viewer, $messageId);
        $this->repo->updateMessage($tenantId, $messageId, ['no_preview' => true] + $message['chat_meta'], (string) $message['status']);
        $this->repo->touch($tenantId, $messageId);
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /** @return array{bytes: string, type: string} the picture of a page somebody linked to */
    public function linkPicture(int $tenantId, ChatViewer $viewer, string $hash): array
    {
        $this->personOnly($viewer);

        return $this->links?->picture($tenantId, $hash) ?? throw new ChatException('Picture not found', 404, reason: 'file_gone');
    }

    /**
     * A message the viewer may change: their own, or one a program posted to a
     * channel they look after.
     *
     * @return array<string, mixed>
     */
    private function tidied(int $tenantId, ChatViewer $viewer, int $messageId): array
    {
        $this->personOnly($viewer);
        $message = $this->messageInChat($tenantId, $viewer, $messageId, self::TO_WRITE);
        if ((string) $message['source'] !== 'chat.webhook') {
            return $this->ownMessage($tenantId, $viewer, $messageId)[0];
        }
        if (!$this->tidies($tenantId, $viewer, (int) $message['conversation_id'])) {
            throw new ChatException('Only the people who look after this channel can do that.', 403, reason: 'keepers_only');
        }
        if ($message['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }

        return $message;
    }

    /**
     * Add a reaction, or take it back when you already gave it.
     *
     * @return array<string, mixed> the message with its reactions
     */
    public function react(int $tenantId, ChatViewer $viewer, int $messageId, string $emoji): array
    {
        $this->personOnly($viewer);
        $emoji = trim($emoji);
        if (!self::isEmoji($emoji)) {
            throw new ChatException('Pick an emoji to react with.', reason: 'pick_emoji');
        }
        $message = $this->messageInChat($tenantId, $viewer, $messageId, self::TO_WRITE);
        if ($message['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }
        $this->repo->toggleReaction($tenantId, $messageId, $viewer->profileId, $emoji);
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /** One emoji (a few code points with skin tones and joiners), never words or markup. */
    public static function isEmoji(string $emoji): bool
    {
        return $emoji !== '' && mb_strlen($emoji) <= 8 && strlen($emoji) <= 32 && preg_match('/[\p{L}\p{N}<>&"\x27\s]/u', $emoji) === 0;
    }

    /**
     * Pin a message to the top of its chat for everyone in it, or unpin it.
     *
     * @return array<string, mixed>
     */
    public function pinMessage(int $tenantId, ChatViewer $viewer, int $messageId, bool $pinned): array
    {
        $this->personOnly($viewer);
        $message = $this->messageInChat($tenantId, $viewer, $messageId, self::TO_WRITE);
        if ($pinned && $message['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }
        $this->repo->setPinned($tenantId, $messageId, $pinned ? $viewer->profileId : null);
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /**
     * A message and the replies in its thread (UC.6).
     *
     * @return array{root: array<string, mixed>, replies: list<array<string, mixed>>}
     */
    public function thread(int $tenantId, ChatViewer $viewer, int $messageId): array
    {
        $root = $this->messageInChat($tenantId, $viewer, $messageId);
        if ($root['thread_root_id'] !== null) {
            $root = $this->messageInChat($tenantId, $viewer, (int) $root['thread_root_id']);
        }
        [, , $me] = $this->open($tenantId, $viewer, (int) $root['conversation_id'], self::TO_READ);
        $floor = (int) $me['reads_after_message_id'];
        $replies = $this->repo->threadMessages($tenantId, (int) $root['conversation_id'], (int) $root['id'], $floor);

        $readTo = $viewer->isAgent() ? null : $this->repo->threadReadTo($tenantId, (int) $root['id'], $viewer->profileId);

        return [
            'following' => $readTo !== null,
            // Where the thread opens: at the first reply after it.
            'read_to' => $readTo,
            'root' => $this->presentMessages($tenantId, [$root], $viewer, $floor)[0],
            'replies' => $this->presentMessages($tenantId, $replies, $viewer, $floor),
        ];
    }

    /** Follow a thread, or stop: it is in Threads while followed (WHIT-1498). */
    public function followThread(int $tenantId, ChatViewer $viewer, int $messageId, bool $following): void
    {
        $this->personOnly($viewer);
        $root = $this->rootOf($tenantId, $viewer, $messageId);
        $this->repo->followThread($tenantId, $root, $viewer->profileId, $following, $this->repo->lastReply($tenantId, $root));
    }

    /** How far the person has read a thread they follow. */
    public function readThread(int $tenantId, ChatViewer $viewer, int $messageId, int $upTo): void
    {
        $this->personOnly($viewer);
        $root = $this->rootOf($tenantId, $viewer, $messageId);
        $this->repo->readThread($tenantId, $root, $viewer->profileId, min($upTo, $this->repo->lastReply($tenantId, $root)));
    }

    private function rootOf(int $tenantId, ChatViewer $viewer, int $messageId): int
    {
        $message = $this->messageInChat($tenantId, $viewer, $messageId);

        return (int) ($message['thread_root_id'] ?? $message['id']);
    }

    /**
     * The people a thread reply concerns: whose message it is under, and who is
     * mentioned there or in the reply.
     *
     * @param array<string, mixed>       $root
     * @param list<array<string, mixed>> $mentions the reply's own
     * @return list<int>
     */
    private static function concerned(array $root, array $mentions): array
    {
        $ids = $root['author_profile_id'] !== null && !$root['by_agent'] ? [(int) $root['author_profile_id']] : [];
        $inRoot = is_array($root['chat_meta']['mentions'] ?? null) ? $root['chat_meta']['mentions'] : [];
        foreach ([...$inRoot, ...$mentions] as $m) {
            if (is_array($m) && ($m['type'] ?? null) === 'person') {
                $ids[] = (int) ($m['id'] ?? 0);
            }
        }

        return $ids;
    }

    /**
     * What each chat is called for the viewer, for lists of things from several.
     *
     * @param list<int> $chatIds chats the viewer can read
     * @return array<int, array{id: int, type: string, title: string}>
     */
    public function titles(int $tenantId, ChatViewer $viewer, array $chatIds): array
    {
        $members = $this->repo->membersOf($tenantId, $chatIds);
        $out = [];
        foreach ($chatIds as $id) {
            $chat = $this->repo->findChat($tenantId, $id);
            if ($chat !== null) {
                $shown = $this->presentChat($chat, $members[$id] ?? [], $viewer);
                $out[$id] = ['id' => $id, 'type' => (string) $shown['type'], 'title' => (string) $shown['title']];
            }
        }

        return $out;
    }

    /**
     * Messages of one chat as the viewer sees them.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function presentRows(int $tenantId, ChatViewer $viewer, array $rows, int $floorId): array
    {
        return $this->presentMessages($tenantId, $rows, $viewer, $floorId);
    }

    /**
     * Search one chat's messages by words and, optionally, by who wrote them (UC.8).
     *
     * @return list<array<string, mixed>>
     */
    public function search(int $tenantId, ChatViewer $viewer, int $chatId, string $q, ?int $authorProfileId): array
    {
        [, , $me] = $this->open($tenantId, $viewer, $chatId, self::TO_READ);
        $floor = (int) $me['reads_after_message_id'];
        $q = trim(mb_substr($q, 0, 100));
        if ($q === '' && $authorProfileId === null) {
            return [];
        }
        $rows = $this->repo->search($tenantId, $chatId, $floor, $q, $authorProfileId);

        return $this->presentMessages($tenantId, $rows, $viewer, $floor);
    }

    /** The person is typing in this chat (a beat every few seconds while they type). */
    public function typing(int $tenantId, ChatViewer $viewer, int $chatId): void
    {
        $this->personOnly($viewer);
        [, $members] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        $this->store?->increment(self::typingKey($tenantId, $chatId, $viewer->profileId), self::TYPING_SECONDS);
        if (count($members) <= self::TYPING_TOLD_TO) {
            $this->nudge($tenantId, $chatId, $members, 'typing', $viewer->profileId);
        }
    }

    /**
     * What an open chat polls for: new lines after `$after`, lines changed
     * since `$since` (edits, deletes, reactions, pins, thread replies), who has
     * read how far, who is typing, and the pinned messages.
     *
     * @return array<string, mixed>
     */
    public function state(int $tenantId, ChatViewer $viewer, int $chatId, int $after, ?string $since): array
    {
        [$chat, $members, $me] = $this->open($tenantId, $viewer, $chatId, self::TO_READ);
        $floor = (int) $me['reads_after_message_id'];
        $now = gmdate('Y-m-d H:i:s');
        $new = $this->repo->messages($tenantId, $chatId, $floor, $after, null, 100);
        $changed = [];
        if ($since !== null && ($ts = strtotime($since)) !== false) {
            // A second of overlap: a change written in the same second as the last poll is not lost.
            $changed = $this->repo->changedSince($tenantId, $chatId, $floor, gmdate('Y-m-d H:i:s', $ts - 1));
        }

        return [
            'messages' => $this->presentMessages($tenantId, $new, $viewer, $floor),
            'changed' => $this->presentMessages($tenantId, $changed, $viewer, $floor),
            // "Seen" is for chats among named people: a channel has no such list.
            'read_marks' => (string) $chat['type'] === 'channel' ? [] : $this->repo->readMarks($tenantId, $chatId),
            'typing' => $this->typingNames($tenantId, $chatId, $members, $viewer),
            'pinned' => $this->presentMessages($tenantId, $this->repo->pinnedMessages($tenantId, $chatId, $floor), $viewer, $floor),
            'now' => self::iso($now),
        ];
    }

    // ── Forward (UC.9) ───────────────────────────────────────────────────────

    /**
     * Send a copy of a message to another chat the person is in: its words,
     * its poll or record, and copies of its files, marked "Forwarded".
     *
     * @return array<string, mixed> the new message, in the other chat
     */
    public function forward(int $tenantId, ChatViewer $viewer, int $messageId, int $toChatId): array
    {
        $this->personOnly($viewer);
        $message = $this->messageInChat($tenantId, $viewer, $messageId);
        if ($message['deleted_at'] !== null || !in_array((string) $message['source'], ['chat.person', 'chat.agent', 'chat.webhook'], true)) {
            throw new ChatException('This message can\'t be forwarded.', reason: 'no_forward');
        }
        [$to] = $this->open($tenantId, $viewer, $toChatId, self::TO_WRITE);
        $this->assertMayPost($tenantId, $viewer, $to);
        $from = $message['by_agent'] ? (string) ($message['chat_meta']['agent']['name'] ?? '') : (string) ($message['author_name'] ?? '');
        $meta = ['forwarded' => ['from' => $from]];
        if (is_array($message['chat_meta']['block'] ?? null)) {
            $meta['block'] = $message['chat_meta']['block'];
        }
        $copies = [];
        if ($this->attachments !== null) {
            foreach ($this->attachments->forMessages($tenantId, [$messageId])[$messageId] ?? [] as $file) {
                $copies[] = $this->attachments->copyForChat($tenantId, (int) $file['id'], $toChatId, $viewer->profileId);
            }
        }
        if (is_array($message['chat_meta']['posted'] ?? null)) {
            $meta['posted'] = array_diff_key($message['chat_meta']['posted'], ['key' => true]);
        }
        $id = (int) $this->repo->insertMessage($tenantId, $toChatId, $viewer->profileId, false, 'chat.person', (string) $message['body_text'], $meta);
        $this->links?->noticed($tenantId, $id, (string) $message['body_text']);
        if ($copies !== []) {
            $this->files()->attach($tenantId, $id, $copies);
        }
        $this->repo->markRead($tenantId, (int) $this->open($tenantId, $viewer, $toChatId)[2]['id'], $id);
        $this->nudge($tenantId, $toChatId, null, 'message');
        $body = (string) $message['body_text'];
        $this->pushLine($tenantId, $toChatId, $id, $viewer->profileId, $this->who($viewer->profileId)['name'], $body !== '' ? $body : 'Forwarded a message', []);

        return $this->presented($tenantId, $id, $viewer);
    }

    // ── Blocks inside messages (UC.5) ────────────────────────────────────────

    /**
     * Vote in a poll, or change your vote.
     *
     * @param list<int> $choices
     * @return array<string, mixed> the message with its poll
     */
    public function vote(int $tenantId, ChatViewer $viewer, int $messageId, array $choices): array
    {
        $this->personOnly($viewer);
        $message = $this->messageInChat($tenantId, $viewer, $messageId, self::TO_WRITE);
        if ($message['deleted_at'] !== null || $this->blocks === null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }
        $this->blocks->vote($tenantId, $messageId, $viewer->profileId, is_array($message['chat_meta']['block'] ?? null) ? $message['chat_meta']['block'] : [], $choices);
        $this->repo->touch($tenantId, $messageId);
        $this->nudge($tenantId, (int) $message['conversation_id'], null, 'message');

        return $this->presented($tenantId, $messageId, $viewer);
    }

    /**
     * Bookings and documents to put in a message.
     *
     * @return list<array<string, mixed>>
     */
    public function findRecords(int $tenantId, ChatViewer $viewer, string $kind, string $q): array
    {
        $this->personOnly($viewer);

        return $this->blocks?->find($tenantId, $kind, $q, $viewer->profileId) ?? [];
    }

    /**
     * What a push says for a message that is only a block.
     *
     * @param array<string, mixed> $block
     */
    private static function blockLine(array $block): string
    {
        return ($block['type'] ?? null) === 'poll' ? 'Poll: ' . (string) ($block['question'] ?? '') : 'Shared a record';
    }

    // ── Files, photos and voice (UC.10) ──────────────────────────────────────

    /**
     * Upload a file to a chat; it joins a message when the message is sent.
     *
     * @param array{duration_ms?: ?int, width?: ?int, height?: ?int} $about
     * @return array<string, mixed>
     */
    public function upload(int $tenantId, ChatViewer $viewer, int $chatId, string $bytes, ?string $type, ?string $filename, array $about): array
    {
        $this->personOnly($viewer);
        $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);

        return $this->files()->upload($tenantId, $chatId, $viewer->profileId, $bytes, $type, $filename, $about);
    }

    /**
     * The words of a voice message, from the sender's browser, before it is sent.
     *
     * @return array<string, mixed>
     */
    public function transcribe(int $tenantId, ChatViewer $viewer, int $attachmentId, string $text): array
    {
        $this->personOnly($viewer);
        $row = $this->files()->row($tenantId, $attachmentId);
        if ($row === null || (int) ($row['uploaded_by_profile_id'] ?? 0) !== $viewer->profileId || $row['message_id'] !== null || $row['kind'] !== 'voice') {
            throw new ChatException('File not found', 404, reason: 'file_gone');
        }
        $this->files()->setTranscript($tenantId, $attachmentId, $text);

        return ['id' => $attachmentId, 'transcript' => trim(mb_substr($text, 0, 4000))];
    }

    /**
     * A file's bytes, for someone who may read its chat (or its uploader, before it is sent).
     *
     * @return array{bytes: string, content_type: string, filename: string, inline: bool}
     */
    public function file(int $tenantId, ChatViewer $viewer, int $attachmentId): array
    {
        $row = $this->files()->row($tenantId, $attachmentId);
        if ($row === null) {
            throw new ChatException('File not found', 404, reason: 'file_gone');
        }
        if ($row['message_id'] === null) {
            if ($viewer->isAgent() || (int) ($row['uploaded_by_profile_id'] ?? 0) !== $viewer->profileId) {
                throw new ChatException('File not found', 404, reason: 'file_gone');
            }
            $this->open($tenantId, $viewer, (int) $row['conversation_id']);
        } else {
            $this->messageInChat($tenantId, $viewer, (int) $row['message_id']);
        }
        $type = (string) $row['content_type'];
        try {
            $bytes = $this->files()->bytes((string) $row['storage_key']);
        } catch (\Whity\Storage\StorageException) {
            // The row outlived its bytes (storage moved or emptied): say so, not "something went wrong".
            throw new ChatException('This file is no longer here.', 404, reason: 'file_gone');
        }

        return [
            'bytes' => $bytes,
            'content_type' => $type,
            'filename' => (string) ($row['filename'] ?? 'file'),
            'inline' => ChatAttachmentPolicy::showsInline($type),
        ];
    }

    /**
     * A chat's photos and files, newest first (UC.8 details).
     *
     * @return list<array<string, mixed>>
     */
    public function media(int $tenantId, ChatViewer $viewer, int $chatId, ?string $kind): array
    {
        [, , $me] = $this->open($tenantId, $viewer, $chatId, self::TO_READ);

        return $this->files()->media($tenantId, $chatId, (int) $me['reads_after_message_id'], $kind);
    }

    private function files(): ChatAttachments
    {
        if ($this->attachments === null) {
            throw new ChatException('Files are not available in this chat.', 404, reason: 'no_files_here');
        }

        return $this->attachments;
    }

    /** "Photo", "2 photos", "Voice message", "File": what a push says for a message of files only. */
    private function filesLine(int $tenantId, int $messageId): string
    {
        $files = $this->attachments?->forMessages($tenantId, [$messageId])[$messageId] ?? [];
        $kinds = array_count_values(array_map(static fn (array $f): string => (string) $f['kind'], $files));
        if (($kinds['voice'] ?? 0) > 0) {
            return 'Voice message';
        }
        $photos = ($kinds['image'] ?? 0) + ($kinds['video'] ?? 0);
        if ($photos > 0 && count($files) === $photos) {
            return $photos === 1 ? 'Photo' : "{$photos} photos";
        }

        return count($files) === 1 ? 'File: ' . (string) ($files[0]['filename'] ?? '') : count($files) . ' files';
    }

    /** Bubbles, compact rows, or `auto`: rows in channels and bubbles elsewhere (UC.7, WC.4). */
    public function layout(int $profileId): string
    {
        $layout = $this->repo->prefs($profileId)['layout'] ?? null;

        return in_array($layout, ['bubbles', 'rows'], true) ? $layout : 'auto';
    }

    public function setLayout(int $profileId, string $layout): string
    {
        if (!in_array($layout, ['auto', 'bubbles', 'rows'], true)) {
            throw new ChatException('Choose bubbles, rows or auto.', reason: 'choose_one');
        }
        $this->repo->setPrefs($profileId, ['layout' => $layout] + $this->repo->prefs($profileId));

        return $layout;
    }

    /**
     * The list's sections in the person's order, and those they folded.
     *
     * @return array{order: list<string>, folded: list<string>}
     */
    public function sections(int $profileId): array
    {
        $stored = $this->repo->prefs($profileId)['sections'] ?? null;

        return self::cleanSections(is_array($stored) ? $stored : []);
    }

    /** @param array<mixed> $sections `order` and `folded`, lists of section names */
    public function setSections(int $profileId, array $sections): void
    {
        $this->repo->setPrefs($profileId, ['sections' => self::cleanSections($sections)] + $this->repo->prefs($profileId));
    }

    /**
     * Known sections only, each once; one the list leaves out keeps its usual place at the end.
     *
     * @param array<mixed> $sections
     * @return array{order: list<string>, folded: list<string>}
     */
    private static function cleanSections(array $sections): array
    {
        $known = static fn (mixed $list): array => array_values(array_intersect(array_unique(array_filter(is_array($list) ? $list : [], 'is_string')), self::SECTIONS));
        $order = $known($sections['order'] ?? null);

        return ['order' => [...$order, ...array_values(array_diff(self::SECTIONS, $order))], 'folded' => $known($sections['folded'] ?? null)];
    }

    // ── Who is active (section 47 §4, WHIT-1495) ─────────────────────────────

    /** The open app beats every minute: two missed beats and the dot goes. */
    public const ACTIVE_SECONDS = 150;

    public function showsActive(int $profileId): bool
    {
        return $this->repo->showsActive($profileId);
    }

    public function setShowsActive(int $profileId, bool $shows): void
    {
        $this->repo->setShowsActive($profileId, $shows);
    }

    /**
     * The person has Whity open in front of them. Answers who is active.
     *
     * @return list<int> profile ids
     */
    public function here(int $tenantId, ChatViewer $viewer): array
    {
        $this->personOnly($viewer);
        $now = time();
        if ($this->repo->showsActive($viewer->profileId)) {
            $this->repo->markActive($tenantId, $viewer->profileId, gmdate('Y-m-d H:i:s', $now + self::ACTIVE_SECONDS));
        }

        return $this->repo->activePeople($tenantId, gmdate('Y-m-d H:i:s', $now));
    }

    /**
     * @param list<array<string, mixed>> $members
     * @return list<string>
     */
    private function typingNames(int $tenantId, int $chatId, array $members, ChatViewer $viewer): array
    {
        if ($this->store === null) {
            return [];
        }
        $names = [];
        foreach (array_slice($members, 0, 50) as $m) {
            if ($m['profile_id'] === null || (!$viewer->isAgent() && (int) $m['profile_id'] === $viewer->profileId)) {
                continue;
            }
            try {
                if ($this->store->count(self::typingKey($tenantId, $chatId, (int) $m['profile_id'])) > 0) {
                    $names[] = (string) $m['person_name'];
                }
            } catch (\Throwable) {
                // Typing is a nicety: a store problem shows nobody typing.
            }
        }

        return $names;
    }

    private static function typingKey(int $tenantId, int $chatId, int $profileId): string
    {
        return 'chat-typing:' . $tenantId . ':' . $chatId . ':' . $profileId;
    }

    /**
     * A message in a chat the viewer is in, above their read-from mark.
     *
     * @return array<string, mixed>
     */
    private function messageInChat(int $tenantId, ChatViewer $viewer, int $messageId, int $for = self::TO_READ): array
    {
        $message = $this->repo->message($tenantId, $messageId);
        if ($message === null) {
            throw new ChatException('Message not found', 404, reason: 'message_gone');
        }
        [, , $me] = $this->open($tenantId, $viewer, (int) $message['conversation_id'], $for);
        if ((int) $message['id'] <= (int) $me['reads_after_message_id']) {
            throw new ChatException('Message not found', 404, reason: 'message_gone');
        }

        return $message;
    }

    /**
     * A message the viewer can read (WHIT-1500), or "not found".
     *
     * @return array<string, mixed>
     */
    public function readable(int $tenantId, ChatViewer $viewer, int $messageId): array
    {
        return $this->messageInChat($tenantId, $viewer, $messageId);
    }

    /**
     * Refuses what {@see post()} would refuse, without posting (WHIT-1500).
     *
     * @param list<int> $attachmentIds
     */
    public function assertCanSend(int $tenantId, ChatViewer $viewer, int $chatId, string $body, ?int $threadRoot, bool $alsoToChat, array $attachmentIds): void
    {
        [$chat] = $this->open($tenantId, $viewer, $chatId, self::TO_WRITE);
        if ($threadRoot === null || $alsoToChat) {
            $this->assertMayPost($tenantId, $viewer, $chat);
        }
        if ($threadRoot !== null && $this->target($tenantId, $viewer, $chatId, $threadRoot, 'reply in a thread to')['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }
        if ($attachmentIds !== []) {
            $this->files()->assertSendable($tenantId, $chatId, $viewer->profileId, $attachmentIds);
        }
        if ($body === '' && $attachmentIds === []) {
            throw new ChatException('The message is empty.', reason: 'message_empty');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            throw new ChatException('The message is too long (' . self::MAX_BODY . ' characters at most).', reason: 'message_too_long', values: ['max' => self::MAX_BODY]);
        }
    }

    /**
     * The viewer's own message, written by them as a person, not deleted.
     *
     * @return array{0: array<string, mixed>}
     */
    private function ownMessage(int $tenantId, ChatViewer $viewer, int $messageId): array
    {
        $message = $this->messageInChat($tenantId, $viewer, $messageId, self::TO_WRITE);
        $mine = $message['author_profile_id'] !== null && (int) $message['author_profile_id'] === $viewer->profileId
            && !$message['by_agent'] && (string) $message['source'] === 'chat.person';
        if (!$mine) {
            throw new ChatException('You can only change your own messages.', 403, reason: 'not_your_message');
        }
        if ($message['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }

        return [$message];
    }

    /**
     * The message a new one replies to or threads under: in the same chat and
     * readable by the viewer. A thread never nests: a reply in a thread goes to
     * its root.
     *
     * @return array<string, mixed>
     */
    private function target(int $tenantId, ChatViewer $viewer, int $chatId, int $messageId, string $what): array
    {
        $message = $this->repo->message($tenantId, $messageId);
        [, , $me] = $this->open($tenantId, $viewer, $chatId);
        if ($message === null || (int) $message['conversation_id'] !== $chatId || (int) $message['id'] <= (int) $me['reads_after_message_id']) {
            throw new ChatException("The message to {$what} is not in this chat.", 422, reason: 'reply_gone');
        }

        return $message;
    }

    private static function iso(mixed $at): ?string
    {
        if (!is_string($at) || $at === '') {
            return null;
        }
        $ts = strtotime($at . (preg_match('/(Z|[+-]\d{2}(:?\d{2})?)$/', $at) === 1 ? '' : ' UTC'));

        return $ts === false ? $at : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /** Whether what a proposal answered says it could not be done. A list answers for each of its items instead. */
    private static function failed(mixed $result): bool
    {
        $answer = is_string($result) ? json_decode($result, true) : null;

        return is_array($answer) && ($answer['isError'] ?? false) === true;
    }
}
