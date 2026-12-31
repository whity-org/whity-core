<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * Conversations on anything, across workspaces (design 45 §9.1, MK10,
 * WHIT-1594): a customer, a vendor and a courier talk about an order.
 *
 * A conversation on a thing is a team chat of the workspace that owns the
 * thing, linked to it as a record (`record`, `<resource type>:<id>`). The
 * owner's staff are its members, as in any team chat. People from outside are
 * **guests** (`chat_participants`): a customer, or the staff of another
 * workspace (a vendor on the same platform, a courier company). A guest sees
 * that one conversation and nothing else of the workspace:
 *
 * - from the message before they joined onwards, never what staff wrote earlier;
 * - lines people and agents wrote, and guests joining and leaving: never held
 *   agent lines, deleted lines, thread-only replies or the chat's own events;
 * - names, workspaces and roles of the others, never an email or a phone
 *   number (§9.1: a call goes through a masked-calling adapter, later).
 *
 * When the thing closes ({@see self::close()}) guests can read the
 * conversation for {@see self::READ_DAYS} days and then lose it; they can no
 * longer write in it. Staff are not affected.
 *
 * The owner's side is a plugin acting for the workspace through the SDK
 * ({@see HostObjectConversations}). The guest's side is the person, through
 * `/api/me/conversations`, whatever workspace their session is in: every read
 * starts from their own participant row, and every statement after it binds
 * the tenant that row names.
 */
final class ChatGuests
{
    public const ROLES = ['customer', 'vendor', 'mover', 'platform'];
    public const READ_DAYS = 30;
    public const PAGE = 50;

    /** A resource type: core's (`booking`) or a plugin's (`acme_orders:order`). */
    private const TYPE_PATTERN = '/^[a-z][a-z0-9_]{0,39}(:[a-z][a-z0-9_]{0,39})?$/';
    private const ID_PATTERN = '/^[A-Za-z0-9_.-]{1,40}$/';

    /** Chat events a guest sees; staff-only events (who added whom, renames) are left out. */
    private const GUEST_EVENTS = ['guest_joined', 'guest_left', 'closed'];

    /** @var array<int, string> */
    private array $workspaceNames = [];

    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $repo,
        private readonly ?ChatService $chat = null,
    ) {
    }

    // ── The owner's side ─────────────────────────────────────────────────────

    /**
     * The conversation on a thing, started if new, with these of the
     * workspace's staff in it. Never a chat a staff member started about the
     * same thing: that one is between the people they chose.
     *
     * @param list<int> $staff profile ids of the workspace's own people
     * @return array{id: int, created: bool}
     */
    public function open(int $tenantId, string $type, string $id, string $label, array $staff = []): array
    {
        $linkId = self::linkId($type, $id);
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > ChatService::MAX_TITLE) {
            throw new ChatException('Give the conversation a name of at most ' . ChatService::MAX_TITLE . ' characters.');
        }
        $staff = array_values(array_unique(array_filter(array_map('intval', $staff), static fn (int $p): bool => $p > 0)));
        foreach ($staff as $pid) {
            if (!$this->repo->isStaff($tenantId, $pid)) {
                throw new ChatException('That person is not in this workspace.', 403);
            }
        }

        $existing = $this->repo->findOpenedOnRecord($tenantId, $linkId);
        $created = $existing === null;
        $chatId = $existing ?? $this->repo->createChat($tenantId, 'group', $label, null, ['type' => 'record', 'id' => $linkId, 'label' => $label], null);
        $in = [];
        foreach ($this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [] as $m) {
            if ($m['profile_id'] !== null) {
                $in[(int) $m['profile_id']] = true;
            }
        }
        foreach ($staff as $pid) {
            if (!isset($in[$pid])) {
                $this->repo->addPerson($tenantId, $chatId, $pid, null);
            }
        }

        return ['id' => $chatId, 'created' => $created];
    }

    /** The conversation on a thing, if it has one. */
    public function find(int $tenantId, string $type, string $id): ?int
    {
        return $this->repo->findOpenedOnRecord($tenantId, self::linkId($type, $id));
    }

    /**
     * Someone from outside the workspace joins the conversation.
     *
     * @param int|null $fromTenantId the workspace they work for; null for a customer
     */
    public function addGuest(int $tenantId, int $chatId, int $profileId, string $role, ?int $fromTenantId, string $addedBy): void
    {
        $chat = $this->objectChat($tenantId, $chatId);
        if (!in_array($role, self::ROLES, true)) {
            throw new ChatException('A guest is a customer, a vendor, a mover or the platform.');
        }
        if (($role === 'customer') !== ($fromTenantId === null)) {
            throw new ChatException($role === 'customer'
                ? 'A customer takes part for themselves, not for a workspace.'
                : 'Say which workspace the guest works for.');
        }
        if ($fromTenantId === $tenantId) {
            throw new ChatException("The workspace's own people are members, not guests.");
        }
        if ($chat['closed_at'] !== null) {
            throw new ChatException('This conversation is closed.', 409, reason: 'conversation_closed');
        }
        if ($profileId <= 0 || !$this->profileExists($profileId)) {
            throw new ChatException('That person does not exist.');
        }
        if ($fromTenantId !== null && !$this->repo->isStaff($fromTenantId, $profileId)) {
            throw new ChatException('That person does not work for that workspace.', 403);
        }
        if ($this->guestRow($tenantId, $chatId, $profileId) !== null) {
            return;
        }

        $stmt = $this->db->prepare(
            'INSERT INTO chat_participants (tenant_id, conversation_id, profile_id, from_tenant_id, role, added_by, reads_after_message_id, joined_at)
             VALUES (:tid, :cid, :pid, :from, :role, :by, :after, NOW())'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $chatId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':from', $fromTenantId, $fromTenantId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':role', $role);
        $stmt->bindValue(':by', mb_substr($addedBy, 0, 140));
        $stmt->bindValue(':after', $this->lastMessageId($tenantId, $chatId), PDO::PARAM_INT);
        $stmt->execute();

        $who = $this->presentPerson($profileId, $role, $fromTenantId);
        $this->line($tenantId, $chatId, $profileId, ['event' => 'guest_joined', 'by' => $who], self::joinedText($who));
    }

    /** A guest leaves the conversation. They keep nothing of it. */
    public function removeGuest(int $tenantId, int $chatId, int $profileId): void
    {
        $this->objectChat($tenantId, $chatId);
        $row = $this->guestRow($tenantId, $chatId, $profileId);
        if ($row === null) {
            return;
        }
        $this->db->prepare('UPDATE chat_participants SET left_at = NOW() WHERE tenant_id = :tid AND id = :id AND left_at IS NULL')
            ->execute([':tid' => $tenantId, ':id' => (int) $row['id']]);
        $who = $this->presentPerson($profileId, (string) $row['role'], $row['from_tenant_id'] !== null ? (int) $row['from_tenant_id'] : null);
        $this->line($tenantId, $chatId, $profileId, ['event' => 'guest_left', 'by' => $who], "{$who['name']} left.");
    }

    /** The thing closed: guests read for {@see self::READ_DAYS} days and write no more. */
    public function close(int $tenantId, int $chatId): void
    {
        $chat = $this->objectChat($tenantId, $chatId);
        if ($chat['closed_at'] !== null) {
            return;
        }
        $this->db->prepare('UPDATE chats SET closed_at = NOW() WHERE tenant_id = :tid AND conversation_id = :cid AND closed_at IS NULL')
            ->execute([':tid' => $tenantId, ':cid' => $chatId]);
        $this->line($tenantId, $chatId, null, ['event' => 'closed'], 'This conversation was closed.');
    }

    /**
     * The guests in a conversation now, for its staff.
     *
     * @return list<array{profile_id: int, name: string, role: string, workspace: string|null}>
     */
    public function guests(int $tenantId, int $chatId): array
    {
        $stmt = $this->db->prepare(
            'SELECT g.profile_id, g.role, g.from_tenant_id FROM chat_participants g
              WHERE g.tenant_id = :tid AND g.conversation_id = :cid AND g.left_at IS NULL ORDER BY g.id ASC'
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);
        $now = array_filter(
            $stmt->fetchAll(PDO::FETCH_ASSOC),
            fn (array $r): bool => $r['from_tenant_id'] === null || $this->standsFor((int) $r['profile_id'], (int) $r['from_tenant_id'])
        );

        return array_values(array_map(fn (array $r): array => $this->presentPerson(
            (int) $r['profile_id'],
            (string) $r['role'],
            $r['from_tenant_id'] !== null ? (int) $r['from_tenant_id'] : null,
        ), $now));
    }

    // ── The guest's side ─────────────────────────────────────────────────────

    /**
     * Every conversation the person is a guest in, in any workspace, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listFor(int $profileId): array
    {
        if ($profileId <= 0) {
            return [];
        }
        // @tenant-guard-ignore: the caller's own guest rows across workspaces, by their own profile id; every read after this binds the tenant the row names
        $stmt = $this->db->prepare(
            'SELECT g.tenant_id, g.conversation_id FROM chat_participants g
              WHERE g.profile_id = :pid AND g.left_at IS NULL ORDER BY g.id DESC LIMIT 200'
        );
        $stmt->execute([':pid' => $profileId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $access = $this->access($profileId, (int) $r['conversation_id']);
            if ($access !== null) {
                $out[] = $this->summary($access);
            }
        }
        usort($out, static fn (array $a, array $b): int => [$b['last_message_at'], $b['id']] <=> [$a['last_message_at'], $a['id']]);

        return $out;
    }

    /** @return array<string, mixed> */
    public function show(int $profileId, int $chatId): array
    {
        $access = $this->accessOrFail($profileId, $chatId);

        return $this->summary($access) + ['people' => $this->people($access)];
    }

    /** @return list<array<string, mixed>> */
    public function messages(int $profileId, int $chatId, ?int $after, ?int $before, int $limit = self::PAGE): array
    {
        $access = $this->accessOrFail($profileId, $chatId);
        $limit = max(1, min(self::PAGE, $limit));
        $rows = $this->repo->messages((int) $access['tenant_id'], $chatId, (int) $access['reads_after_message_id'], $after, $before, $limit);

        return $this->present($access, $rows);
    }

    /**
     * A guest writes in the conversation. Sending the same `client_id` again
     * returns the message already there.
     *
     * @return array<string, mixed> the message
     */
    public function post(int $profileId, int $chatId, string $body, ?string $clientId = null): array
    {
        $access = $this->accessOrFail($profileId, $chatId);
        if ($access['closed_at'] !== null) {
            throw new ChatException('This conversation is closed.', 403, reason: 'conversation_closed');
        }
        $tenantId = (int) $access['tenant_id'];
        $body = trim($body);
        if ($body === '') {
            throw new ChatException('The message is empty.', reason: 'message_empty');
        }
        if (mb_strlen($body) > ChatService::MAX_BODY) {
            throw new ChatException('The message is too long (' . ChatService::MAX_BODY . ' characters at most).', reason: 'message_too_long', values: ['max' => ChatService::MAX_BODY]);
        }
        $clientId = $clientId !== null && preg_match('/^[A-Za-z0-9_-]{8,64}$/', $clientId) === 1 ? $clientId : null;
        $before = $clientId !== null ? $this->repo->sentBefore($tenantId, $chatId, $profileId, $clientId) : null;
        $id = $before ?? $this->repo->insertMessage($tenantId, $chatId, $profileId, false, 'chat.guest', $body, ['guest' => ['role' => (string) $access['role']]], 'noted', null, null, true, $clientId);
        if ($id === null) {
            // The same message sent twice at once: the other request saved it.
            $id = (int) $this->repo->sentBefore($tenantId, $chatId, $profileId, (string) $clientId);
        } elseif ($before === null) {
            $this->markRead($profileId, $chatId, $id);
            $this->chat?->guestPosted($tenantId, $chatId, $id, $profileId, $body);
        }
        $rows = $this->repo->messagesByIds($tenantId, [$id]);

        return $this->present($access, isset($rows[$id]) ? [$rows[$id]] : [])[0] ?? ['id' => $id];
    }

    public function markRead(int $profileId, int $chatId, int $messageId): void
    {
        $access = $this->accessOrFail($profileId, $chatId);
        $this->db->prepare(
            'UPDATE chat_participants SET last_read_message_id = :mid
              WHERE tenant_id = :tid AND id = :id AND last_read_message_id < :mid2'
        )->execute([':mid' => $messageId, ':mid2' => $messageId, ':tid' => (int) $access['tenant_id'], ':id' => (int) $access['participant_id']]);
    }

    /**
     * The person's guest row and the conversation it opens, or null when they
     * are not (or no longer) a guest in it.
     *
     * @return array<string, mixed>|null
     */
    public function access(int $profileId, int $chatId): ?array
    {
        if ($profileId <= 0 || $chatId <= 0) {
            return null;
        }
        // @tenant-guard-ignore: the caller's own guest row, matched by their own profile id and the conversation id; the tenant it names scopes every statement after it
        $stmt = $this->db->prepare(
            'SELECT g.id AS participant_id, g.tenant_id, g.role, g.from_tenant_id, g.reads_after_message_id, g.last_read_message_id
               FROM chat_participants g
              WHERE g.profile_id = :pid AND g.conversation_id = :cid AND g.left_at IS NULL'
        );
        $stmt->execute([':pid' => $profileId, ':cid' => $chatId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $tenantId = (int) $row['tenant_id'];
        $chat = $this->repo->findChat($tenantId, $chatId);
        if ($chat === null) {
            return null;
        }
        if ($row['from_tenant_id'] !== null && !$this->standsFor($profileId, (int) $row['from_tenant_id'])) {
            return null;
        }
        $closed = $this->closedAt($tenantId, $chatId);
        if ($closed !== null && strtotime($closed . ' UTC') < time() - self::READ_DAYS * 86400) {
            return null;
        }

        return $row + [
            'id' => $chatId,
            'profile_id' => $profileId,
            'title' => (string) ($chat['subject'] ?? ''),
            'link_id' => (string) ($chat['link_id'] ?? ''),
            'last_message_at' => (string) $chat['last_message_at'],
            'closed_at' => $closed,
        ];
    }

    /**
     * Whether a guest who came for another workspace still works there. When
     * that workspace was deleted there is nobody left to ask, and they stay
     * ({@see \Whity\Core\Tenant\WorkspaceData}).
     */
    public function standsFor(int $profileId, int $fromTenantId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT CASE WHEN EXISTS (
                SELECT 1 FROM memberships m WHERE m.tenant_id = :tid AND m.profile_id = :pid AND m.kind = 'member' AND m.status = 'active'
             ) OR NOT EXISTS (
                SELECT 1 FROM tenants t WHERE t.id = :tid2 AND t.lifecycle <> 'deleted'
             ) THEN 1 ELSE 0 END"
        );
        $stmt->execute([':tid' => $fromTenantId, ':pid' => $profileId, ':tid2' => $fromTenantId]);

        return (int) $stmt->fetchColumn() === 1;
    }

    // ── Inside ───────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    private function accessOrFail(int $profileId, int $chatId): array
    {
        return $this->access($profileId, $chatId) ?? throw ChatException::notFound();
    }

    /**
     * @param array<string, mixed> $access
     * @return array<string, mixed>
     */
    private function summary(array $access): array
    {
        $tenantId = (int) $access['tenant_id'];
        $link = (string) $access['link_id'];
        $cut = strrpos($link, ':');

        return [
            'id' => (int) $access['id'],
            'title' => (string) $access['title'],
            'about' => $cut === false ? null : ['type' => substr($link, 0, $cut), 'id' => substr($link, $cut + 1)],
            'workspace' => ['id' => $tenantId, 'name' => $this->workspaceName($tenantId)],
            'role' => (string) $access['role'],
            'unread' => $this->unread($access),
            'closed' => $access['closed_at'] !== null,
            'can_post' => $access['closed_at'] === null,
            'last_message_at' => self::iso((string) $access['last_message_at']),
        ];
    }

    /**
     * Who is in the conversation, as a guest sees them: names, roles and
     * workspaces only.
     *
     * @param array<string, mixed> $access
     * @return list<array<string, mixed>>
     */
    private function people(array $access): array
    {
        $tenantId = (int) $access['tenant_id'];
        $chatId = (int) $access['id'];
        $workspace = $this->workspaceName($tenantId);
        $out = [];
        foreach ($this->repo->membersOf($tenantId, [$chatId])[$chatId] ?? [] as $m) {
            if ($m['profile_id'] !== null) {
                $out[] = ['profile_id' => (int) $m['profile_id'], 'name' => (string) ($m['person_name'] ?? ''), 'role' => 'staff', 'workspace' => $workspace, 'me' => false];
            }
        }
        foreach ($this->guests($tenantId, $chatId) as $g) {
            $out[] = $g + ['me' => $g['profile_id'] === (int) $access['profile_id']];
        }

        return $out;
    }

    /**
     * @param array<string, mixed>       $access
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(array $access, array $rows): array
    {
        $tenantId = (int) $access['tenant_id'];
        $me = (int) $access['profile_id'];
        $workspace = $this->workspaceName($tenantId);
        $guestRoles = $this->guestRoles($tenantId, (int) $access['id']);
        $out = [];
        foreach ($rows as $r) {
            $meta = is_array($r['chat_meta'] ?? null) ? $r['chat_meta'] : [];
            if ($r['deleted_at'] !== null || isset($meta['held']) || ($r['thread_root_id'] !== null && !DbBool::of($r['in_chat'] ?? false))) {
                continue;
            }
            $event = isset($meta['event']) ? (string) $meta['event'] : null;
            if ($event !== null && !in_array($event, self::GUEST_EVENTS, true)) {
                continue;
            }
            if ($event === null && !in_array((string) $r['source'], ['chat.person', 'chat.agent', 'chat.guest'], true)) {
                continue;
            }
            $author = null;
            if ($event === null) {
                $pid = $r['author_profile_id'] !== null ? (int) $r['author_profile_id'] : null;
                if (DbBool::of($r['by_agent'])) {
                    $author = ['type' => 'agent', 'name' => (string) ($meta['agent']['name'] ?? ''), 'role' => 'staff', 'workspace' => $workspace];
                } elseif ($pid !== null && isset($guestRoles[$pid])) {
                    $author = ['type' => 'person', 'profile_id' => $pid, 'name' => (string) ($r['author_name'] ?? '')] + $guestRoles[$pid];
                } else {
                    $author = ['type' => 'person', 'profile_id' => $pid, 'name' => (string) ($r['author_name'] ?? ''), 'role' => 'staff', 'workspace' => $workspace];
                }
            }
            $out[] = [
                'id' => (int) $r['id'],
                'kind' => $event === null ? 'message' : 'event',
                'event' => $event,
                'body' => (string) $r['body_text'],
                'author' => $author,
                'mine' => $event === null && !DbBool::of($r['by_agent']) && (int) ($r['author_profile_id'] ?? 0) === $me,
                'edited' => $r['edited_at'] !== null,
                'created_at' => self::iso((string) $r['created_at']),
            ];
        }

        return $out;
    }

    /**
     * Every guest the conversation has had, left or not, so a line keeps its
     * writer's role after they left.
     *
     * @return array<int, array{role: string, workspace: string|null}>
     */
    private function guestRoles(int $tenantId, int $chatId): array
    {
        $stmt = $this->db->prepare('SELECT g.profile_id, g.role, g.from_tenant_id FROM chat_participants g WHERE g.tenant_id = :tid AND g.conversation_id = :cid ORDER BY g.id ASC');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(int) $r['profile_id']] = [
                'role' => (string) $r['role'],
                'workspace' => $r['from_tenant_id'] !== null ? $this->workspaceName((int) $r['from_tenant_id']) : null,
            ];
        }

        return $out;
    }

    /** @param array<string, mixed> $access */
    private function unread(array $access): int
    {
        $mark = max((int) $access['last_read_message_id'], (int) $access['reads_after_message_id']);
        $rows = $this->repo->messages((int) $access['tenant_id'], (int) $access['id'], $mark, $mark, null, 100);

        return count(array_filter(
            $this->present($access, $rows),
            static fn (array $m): bool => $m['kind'] === 'message' && !$m['mine'],
        ));
    }

    /** @return array{profile_id: int, name: string, role: string, workspace: string|null} */
    private function presentPerson(int $profileId, string $role, ?int $fromTenantId): array
    {
        return [
            'profile_id' => $profileId,
            'name' => $this->repo->personName($profileId),
            'role' => $role,
            'workspace' => $fromTenantId !== null ? $this->workspaceName($fromTenantId) : null,
        ];
    }

    /** @param array{name: string, role: string, workspace: string|null} $who */
    private static function joinedText(array $who): string
    {
        return match ($who['role']) {
            'customer' => "{$who['name']} joined as the customer.",
            'mover' => "{$who['name']} joined" . ($who['workspace'] !== null ? " for {$who['workspace']}" : '') . ' to deliver.',
            default => "{$who['name']} joined" . ($who['workspace'] !== null ? " for {$who['workspace']}" : '') . '.',
        };
    }

    /** @param array<string, mixed> $meta */
    private function line(int $tenantId, int $chatId, ?int $actor, array $meta, string $text): void
    {
        $this->repo->insertMessage($tenantId, $chatId, $actor, false, 'chat.system', $text, $meta);
        $this->chat?->nudge($tenantId, $chatId, null, 'message');
    }

    /** @return array<string, mixed> */
    private function objectChat(int $tenantId, int $chatId): array
    {
        $chat = $this->repo->findChat($tenantId, $chatId);
        if ($chat === null || ($chat['link_type'] ?? null) !== 'record' || (string) $chat['type'] !== 'group') {
            throw ChatException::notFound();
        }

        return $chat + ['closed_at' => $this->closedAt($tenantId, $chatId)];
    }

    /** @return array<string, mixed>|null */
    private function guestRow(int $tenantId, int $chatId, int $profileId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT g.id, g.role, g.from_tenant_id FROM chat_participants g
              WHERE g.tenant_id = :tid AND g.conversation_id = :cid AND g.profile_id = :pid AND g.left_at IS NULL'
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId, ':pid' => $profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function closedAt(int $tenantId, int $chatId): ?string
    {
        $stmt = $this->db->prepare('SELECT closed_at FROM chats WHERE tenant_id = :tid AND conversation_id = :cid');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);
        $at = $stmt->fetchColumn();

        return is_string($at) && $at !== '' ? $at : null;
    }

    private function lastMessageId(int $tenantId, int $chatId): int
    {
        $stmt = $this->db->prepare('SELECT MAX(id) FROM messages WHERE tenant_id = :tid AND conversation_id = :cid');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);

        return (int) $stmt->fetchColumn();
    }

    private function profileExists(int $profileId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM profiles WHERE id = :id');
        $stmt->execute([':id' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    private function workspaceName(int $tenantId): string
    {
        if (!isset($this->workspaceNames[$tenantId])) {
            $stmt = $this->db->prepare('SELECT name FROM tenants WHERE id = :id');
            $stmt->execute([':id' => $tenantId]);
            $this->workspaceNames[$tenantId] = (string) $stmt->fetchColumn();
        }

        return $this->workspaceNames[$tenantId];
    }

    private static function linkId(string $type, string $id): string
    {
        $id = trim($id);
        if (preg_match(self::TYPE_PATTERN, $type) !== 1 || preg_match(self::ID_PATTERN, $id) !== 1) {
            throw new ChatException('A conversation is about a record: its type (such as acme_orders:order) and its id.');
        }
        $link = $type . ':' . $id;
        if (strlen($link) > 64) {
            throw new ChatException('That record id is too long.');
        }

        return $link;
    }

    private static function iso(string $at): string
    {
        $ts = strtotime($at . ' UTC');

        return $ts === false ? $at : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
