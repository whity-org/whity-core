<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Db\DbBool;
use Whity\Core\Log\ScrubbedErrorLog;

/**
 * A list's group: its staff write to its private people, and the managers
 * decide whether everybody writes (WHIT-1742, design section 51 §6, §7).
 *
 * WHO IS IN IT is who is on the list, asked of {@see PrivateChatRule} on every
 * call and stored nowhere else. Somebody taken off the list has nothing at the
 * next request; somebody added reads the group from its start.
 *
 * WHAT A PRIVATE PERSON SEES of the others: the managers' names, how many
 * people there are, and the names of those who write. Never an email, a list of
 * names (unless the managers allow it and the workspace does), who joined or
 * left, or who has read.
 */
final class PrivateGroups
{
    public const PAGE = 50;

    /** The longest a pause can last, in days. */
    public const MAX_PAUSE_DAYS = 60;

    /** What the managers can change. */
    private const SETTINGS = ['everyone_writes', 'reply_privately', 'show_names', 'files'];

    /** `$source` of a line somebody wrote, and of one that says what changed. */
    private const WRITTEN = 'chat.private';
    private const SAID = 'chat.private_event';

    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $repo,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSettings $settings,
        private readonly ChatListRegistry $registry,
        private readonly ChatListCopy $copy,
        private readonly ?AuditLogger $audit = null,
    ) {
    }

    /**
     * Whether private chats are something this workspace could have: a plugin
     * supplies a list here, or it has groups from when one did. Where this is
     * false nothing about them shows, not even the switch.
     */
    public function possible(int $tenantId): bool
    {
        if ($this->registry->types($tenantId) !== []) {
            return true;
        }
        $stmt = $this->db->prepare('SELECT 1 FROM private_chats WHERE tenant_id = :tid LIMIT 1');
        $stmt->execute([':tid' => $tenantId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Possible here, and switched on by an administrator. */
    public function on(int $tenantId): bool
    {
        return $this->settings->get($tenantId)['enabled'] && $this->possible($tenantId);
    }

    /**
     * The groups this person is in, the latest first.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(int $tenantId, int $me): array
    {
        $out = [];
        foreach ($this->rows($tenantId, $this->rule->readable($tenantId, $me)) as $row) {
            $out[] = $this->summary($tenantId, $me, $row);
        }
        usort($out, static fn (array $a, array $b): int => [$b['last_message_at'], $b['id']] <=> [$a['last_message_at'], $a['id']]);

        return $out;
    }

    /**
     * The open lists this person could make a group from now.
     *
     * @return list<array{type: string, id: string, name: array{en: string, ar: string|null}}>
     */
    public function withoutGroup(int $tenantId, int $me, bool $isAdmin): array
    {
        $byAdmins = $this->settings->get($tenantId)['groups_by'] === 'admins';
        if (!$this->on($tenantId) || ($byAdmins && !$isAdmin)) {
            return [];
        }

        return $this->rule->listsWithoutGroup($tenantId, $byAdmins ? null : $me);
    }

    /**
     * Make a list's group, or answer the one it has.
     *
     * @return array{id: int, created: bool}
     */
    public function make(int $tenantId, int $me, bool $isAdmin, string $type, string $key): array
    {
        $this->mustBeOn($tenantId);
        try {
            // The list may be newer than the copy: somebody just added it.
            $this->copy->refresh($tenantId, $type, $key);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[private chats] the list could not be asked for again', $e);
        }
        $list = $this->list($tenantId, $type, $key);
        $role = $list === null ? null : $this->rule->roleOn($tenantId, (int) $list['id'], $me);
        $byAdmins = $this->settings->get($tenantId)['groups_by'] === 'admins';
        if ($list === null || !$this->rule->counts($tenantId, (int) $list['id']) || (!$isAdmin && $role === null)) {
            throw new ChatException('There is no such list, or it has ended.', 404);
        }
        if ($byAdmins ? !$isAdmin : $role !== PrivateChatRule::MANAGER) {
            throw new ChatException($byAdmins ? 'In this workspace, administrators make these groups.' : 'Only the people who manage this list can make its group.', 403);
        }
        $listId = (int) $list['id'];
        $had = $this->groupOf($tenantId, $listId);
        if ($had !== null) {
            return ['id' => $had, 'created' => false];
        }

        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $id = $this->insert($tenantId, $listId, $me, json_decode((string) $list['defaults'], true));
            if ($own) {
                $id === null ? $this->db->rollBack() : $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
        if ($id === null) {
            // Two people pressed the button at once: the other one's stands.
            return ['id' => (int) $this->groupOf($tenantId, $listId), 'created' => false];
        }
        $this->audit($tenantId, $me, 'private_chat.group_created', $id, ['list' => $type . ':' . $key]);

        return ['id' => $id, 'created' => true];
    }

    /** The conversation id of a list's group, or null. */
    public function find(int $tenantId, string $type, string $key): ?int
    {
        $list = $this->list($tenantId, $type, $key);

        return $list === null ? null : $this->groupOf($tenantId, (int) $list['id']);
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, int $me, int $id): array
    {
        [$row, $reads] = $this->reach($tenantId, $me, $id);
        $people = $this->rule->everybodyOn($tenantId, (int) $row['chat_list_id']);
        $manages = $reads === PrivateChatRule::MANAGER;
        $out = $this->summary($tenantId, $me, $row) + [
            'managers' => array_values(array_map(static fn (array $p): array => ['profile_id' => $p['profile_id'], 'name' => $p['name']], array_filter($people, static fn (array $p): bool => $p['role'] === PrivateChatRule::MANAGER))),
            'people_count' => count(array_filter($people, static fn (array $p): bool => $p['role'] === PrivateChatRule::PERSON)),
            'settings' => $this->effective($tenantId, $row),
            'paused_until' => $this->pausedUntil($row),
            'ends_on' => $row['ends_on'] === null ? null : substr((string) $row['ends_on'], 0, 10),
        ];
        if ($manages) {
            $limits = $this->settings->get($tenantId);
            $out['locked'] = array_keys(array_filter(PrivateChatSettings::LIMITS, static fn (string $limit): bool => $limits[$limit] === false));
            $out['without_account'] = (int) $row['without_account'];
            $out['changed_by'] = $row['changed_by_profile_id'] === null ? null : $this->repo->personName((int) $row['changed_by_profile_id']);
            $out['changed_at'] = $row['changed_at'] === null ? null : self::iso((string) $row['changed_at']);
        }

        return $out;
    }

    /**
     * Everybody in the group by name: for its staff, and for private people
     * only where the managers and the workspace allow it.
     *
     * @return list<array{profile_id: int|null, name: string, role: string}>
     */
    public function names(int $tenantId, int $me, int $id): array
    {
        [$row, $reads] = $this->reach($tenantId, $me, $id);
        $private = $reads === PrivateChatRule::PERSON;
        if ($private && !$this->effective($tenantId, $row)['show_names']) {
            throw new ChatException('Names are not shown in this group.', 403);
        }

        return array_map(static fn (array $p): array => [
            // To a private person another one is a name and nothing more.
            'profile_id' => $private && $p['role'] !== PrivateChatRule::MANAGER ? null : $p['profile_id'],
            'name' => $p['name'],
            'role' => $p['role'],
        ], $this->rule->everybodyOn($tenantId, (int) $row['chat_list_id']));
    }

    /** @return list<array<string, mixed>> */
    public function messages(int $tenantId, int $me, int $id, ?int $after, ?int $before, int $limit = self::PAGE): array
    {
        [$row, $reads] = $this->reach($tenantId, $me, $id);

        return $this->present($tenantId, $me, $row, $reads, $this->repo->messages($tenantId, $id, 0, $after, $before, max(1, min(self::PAGE, $limit))));
    }

    /**
     * Write in the group. The same `client_id` again answers the message that
     * is already there.
     *
     * @return array<string, mixed> the message
     */
    public function post(int $tenantId, int $me, int $id, string $body, ?string $clientId = null): array
    {
        [$row, $reads] = $this->reach($tenantId, $me, $id);
        $why = $this->whyNot($tenantId, $me, $row);
        if ($why !== null) {
            throw new ChatException(match ($why) {
                'managers_only' => 'Only the managers write in this group.',
                'paused' => 'Writing is paused for now.',
                default => 'This group is read-only now.',
            }, 403);
        }
        $body = trim($body);
        if ($body === '') {
            throw new ChatException('The message is empty.');
        }
        if (mb_strlen($body) > ChatService::MAX_BODY) {
            throw new ChatException('The message is too long (' . ChatService::MAX_BODY . ' characters at most).');
        }
        $clientId = $clientId !== null && preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $clientId) === 1 ? $clientId : null;
        $messageId = $clientId === null ? null : $this->repo->sentBefore($tenantId, $id, $me, $clientId);
        // The role is kept with the line: who wrote as what stays true after they leave.
        $messageId ??= $this->repo->insertMessage($tenantId, $id, $me, false, self::WRITTEN, $body, ['role' => $reads], clientId: $clientId)
            ?? $this->repo->sentBefore($tenantId, $id, $me, (string) $clientId);
        if ($messageId === null) {
            throw new ChatException('That did not work. Please try again.', 409);
        }
        $this->mark($tenantId, $me, $id, $messageId);

        return $this->present($tenantId, $me, $row, $reads, array_values($this->repo->messagesByIds($tenantId, [$messageId])))[0] ?? ['id' => $messageId];
    }

    public function read(int $tenantId, int $me, int $id, int $messageId): void
    {
        $this->reach($tenantId, $me, $id);
        // Never past the last line, so a wrong number can't hide what comes next.
        $this->mark($tenantId, $me, $id, min($messageId, $this->repo->maxMessageId($tenantId, $id)));
    }

    /**
     * The managers change the group. A setting the workspace doesn't allow is
     * refused when turned on; turning one off always works.
     *
     * @param array<mixed> $changes any of {@see self::SETTINGS}, and `paused_until` (a time, or null to end a pause)
     * @return array<string, mixed> {@see show()}
     */
    public function change(int $tenantId, int $me, int $id, array $changes): array
    {
        [$row] = $this->reach($tenantId, $me, $id);
        if ($this->rule->roleOn($tenantId, (int) $row['chat_list_id'], $me) !== PrivateChatRule::MANAGER) {
            throw new ChatException('Only the people who manage this group can change it.', 403);
        }
        $limits = $this->settings->get($tenantId);
        $set = [];
        foreach ($changes as $key => $value) {
            if ($key === 'paused_until') {
                $set[$key] = $value === null ? null : self::pauseEnd($value);
                continue;
            }
            if (!is_string($key) || !in_array($key, self::SETTINGS, true) || !is_bool($value)) {
                throw new ChatException('That is not a setting of this group.');
            }
            if ($value && $limits[PrivateChatSettings::LIMITS[$key]] === false) {
                throw new ChatException('The workspace does not allow this.', 409);
            }
            $set[$key] = $value;
        }
        if ($set === []) {
            return $this->show($tenantId, $me, $id);
        }

        $before = $this->effective($tenantId, $row);
        $wasPaused = $this->pausedUntil($row) !== null;
        // The names come from the two lists above, never from the request.
        $columns = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($set)));
        $stmt = $this->db->prepare("UPDATE private_chats SET {$columns}, changed_by_profile_id = :by, changed_at = NOW() WHERE tenant_id = :tid AND conversation_id = :id");
        foreach ($set as $key => $value) {
            $stmt->bindValue(':' . $key, $value, is_bool($value) ? PDO::PARAM_BOOL : ($value === null ? PDO::PARAM_NULL : PDO::PARAM_STR));
        }
        $stmt->bindValue(':by', $me, PDO::PARAM_INT);
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();

        [$row] = $this->reach($tenantId, $me, $id);
        $after = $this->effective($tenantId, $row);
        if ($before['everyone_writes'] !== $after['everyone_writes']) {
            $after['everyone_writes']
                ? $this->say($tenantId, $id, 'everyone_writes', 'Everyone can write now. Your name shows when you write.')
                : $this->say($tenantId, $id, 'managers_write', 'Only the managers write now.');
        }
        $paused = $this->pausedUntil($row) !== null;
        if ($after['everyone_writes'] && $paused !== $wasPaused) {
            $paused ? $this->say($tenantId, $id, 'paused', 'Writing is paused for now.') : $this->say($tenantId, $id, 'resumed', 'You can write again.');
        }
        $this->audit($tenantId, $me, 'private_chat.group_changed', $id, $set);

        return $this->show($tenantId, $me, $id);
    }

    // ── Inside ───────────────────────────────────────────────────────────────

    /**
     * The group and what the person is in it, or "not found": nobody learns
     * that a group they are not in exists.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function reach(int $tenantId, int $me, int $id): array
    {
        $this->mustBeOn($tenantId);
        $row = $this->rows($tenantId, null, $id)[0] ?? null;
        $role = $row === null ? null : ($this->rule->readable($tenantId, $me, (int) $row['chat_list_id'])[(int) $row['chat_list_id']] ?? null);
        if ($row === null || $role === null) {
            throw ChatException::notFound();
        }

        return [$row, $role];
    }

    private function mustBeOn(int $tenantId): void
    {
        if (!$this->on($tenantId)) {
            throw ChatException::notFound();
        }
    }

    /**
     * Groups with their list: of these lists, or the one with this id.
     *
     * @param array<int, string>|null $lists keyed by list id
     * @return list<array<string, mixed>>
     */
    private function rows(int $tenantId, ?array $lists, ?int $id = null): array
    {
        if ($lists === [] || ($lists !== null && !$this->on($tenantId))) {
            return [];
        }
        $sql = "SELECT g.*, l.name_en, l.name_ar, l.without_account, l.ends_on, c.last_message_at
                  FROM private_chats g
                  JOIN conversations c ON c.id = g.conversation_id AND c.tenant_id = g.tenant_id AND c.kind = 'private'
                  JOIN chat_lists l ON l.id = g.chat_list_id AND l.tenant_id = g.tenant_id
                 WHERE g.tenant_id = ? AND g.type = 'group' AND ";
        $values = [$tenantId];
        if ($lists === null) {
            $sql .= 'g.conversation_id = ?';
            $values[] = (int) $id;
        } else {
            $sql .= 'g.chat_list_id IN (' . implode(', ', array_fill(0, count($lists), '?')) . ')';
            array_push($values, ...array_keys($lists));
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function summary(int $tenantId, int $me, array $row): array
    {
        $id = (int) $row['conversation_id'];
        $why = $this->whyNot($tenantId, $me, $row);

        return [
            'id' => $id,
            'type' => 'group',
            'name' => ['en' => (string) $row['name_en'], 'ar' => $row['name_ar'] === null ? null : (string) $row['name_ar']],
            'my_role' => $this->rule->readable($tenantId, $me, (int) $row['chat_list_id'])[(int) $row['chat_list_id']] ?? null,
            'can_write' => $why === null,
            'why_not' => $why,
            'unread' => $this->unread($tenantId, $me, $id),
            'last_message_at' => self::iso((string) $row['last_message_at']),
        ];
    }

    /**
     * Why this person can't write now, or null when they can.
     *
     * @param array<string, mixed> $row
     * @return 'ended'|'managers_only'|'paused'|null
     */
    private function whyNot(int $tenantId, int $me, array $row): ?string
    {
        $role = $this->rule->roleOn($tenantId, (int) $row['chat_list_id'], $me);
        if ($role === null) {
            return 'ended';
        }
        if ($role !== PrivateChatRule::PERSON) {
            return null;
        }
        if (!$this->effective($tenantId, $row)['everyone_writes']) {
            return 'managers_only';
        }

        return $this->pausedUntil($row) !== null ? 'paused' : null;
    }

    /**
     * What holds in the group: its managers' choice, unless the workspace's
     * limit takes it away.
     *
     * @param array<string, mixed> $row
     * @return array{everyone_writes: bool, reply_privately: bool, show_names: bool, files: bool}
     */
    private function effective(int $tenantId, array $row): array
    {
        $limits = $this->settings->get($tenantId);

        return [
            'everyone_writes' => DbBool::of($row['everyone_writes']) && $limits['everyone_may_write'],
            'reply_privately' => DbBool::of($row['reply_privately']) && $limits['may_reply_privately'],
            'show_names' => DbBool::of($row['show_names']) && $limits['may_show_names'],
            'files' => DbBool::of($row['files']) && $limits['may_send_files'],
        ];
    }

    /** @param array<string, mixed> $row */
    private function pausedUntil(array $row): ?string
    {
        $until = $row['paused_until'] === null ? false : strtotime($row['paused_until'] . ' UTC');

        return $until === false || $until <= time() ? null : gmdate('Y-m-d\TH:i:s\Z', $until);
    }

    private static function pauseEnd(mixed $value): string
    {
        $at = is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $value) === 1 ? strtotime($value) : false;
        if ($at === false || $at <= time() || $at > time() + self::MAX_PAUSE_DAYS * 86400) {
            throw new ChatException('A pause ends at a time in the next ' . self::MAX_PAUSE_DAYS . ' days.');
        }

        return gmdate('Y-m-d H:i:s', $at);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, int $me, array $row, string $reads, array $lines): array
    {
        $staffReads = $reads !== PrivateChatRule::PERSON;
        $marks = $staffReads && $lines !== [] ? $this->readMarks($tenantId, (int) $row['conversation_id'], (int) $row['chat_list_id']) : [];
        $out = [];
        foreach ($lines as $line) {
            $meta = is_array($line['chat_meta'] ?? null) ? $line['chat_meta'] : [];
            $event = $line['source'] === self::SAID ? (string) ($meta['event'] ?? '') : null;
            if ($line['deleted_at'] !== null || ($event === null && $line['source'] !== self::WRITTEN)) {
                continue;
            }
            $role = (string) ($meta['role'] ?? PrivateChatRule::PERSON);
            $author = (int) ($line['author_profile_id'] ?? 0);
            $message = [
                'id' => (int) $line['id'],
                'kind' => $event === null ? 'message' : 'event',
                'event' => $event,
                'body' => (string) $line['body_text'],
                'author' => $event !== null ? null : [
                    // A private person's id is for the staff; to the others they are a name.
                    'profile_id' => $author > 0 && ($staffReads || $role === PrivateChatRule::MANAGER || $author === $me) ? $author : null,
                    'name' => (string) ($line['author_name'] ?? ''),
                    'role' => $role,
                ],
                'mine' => $event === null && $author === $me,
                'created_at' => self::iso((string) $line['created_at']),
            ];
            if ($staffReads && $event === null) {
                $message['seen_by'] = count(array_filter($marks, static fn (int $mark): bool => $mark >= $message['id']));
            }
            $out[] = $message;
        }

        return $out;
    }

    /** @return list<int> how far each private person on the list has read */
    private function readMarks(int $tenantId, int $id, int $listId): array
    {
        $stmt = $this->db->prepare(
            "SELECT s.last_read_message_id FROM private_chat_people s
               JOIN chat_list_people p ON p.tenant_id = s.tenant_id AND p.profile_id = s.profile_id AND p.side = 'person'
              WHERE s.tenant_id = :tid AND s.conversation_id = :id AND p.chat_list_id = :list"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':list' => $listId]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function unread(int $tenantId, int $me, int $id): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM messages m
              WHERE m.tenant_id = :tid AND m.conversation_id = :id AND m.source = :source AND m.deleted_at IS NULL
                AND (m.author_profile_id IS NULL OR m.author_profile_id <> :me)
                AND m.id > COALESCE((SELECT s.last_read_message_id FROM private_chat_people s
                                      WHERE s.tenant_id = :tid2 AND s.conversation_id = :id2 AND s.profile_id = :me2), 0)'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':source' => self::WRITTEN, ':me' => $me, ':tid2' => $tenantId, ':id2' => $id, ':me2' => $me]);

        return (int) $stmt->fetchColumn();
    }

    private function mark(int $tenantId, int $me, int $id, int $messageId): void
    {
        $this->db->prepare(
            'INSERT INTO private_chat_people (conversation_id, profile_id, tenant_id, last_read_message_id) VALUES (:id, :me, :tid, :mid)
             ON CONFLICT (conversation_id, profile_id) DO UPDATE SET last_read_message_id = excluded.last_read_message_id
              WHERE private_chat_people.last_read_message_id < excluded.last_read_message_id'
        )->execute([':id' => $id, ':me' => $me, ':tid' => $tenantId, ':mid' => max(0, $messageId)]);
    }

    private function say(int $tenantId, int $id, string $event, string $text): void
    {
        $this->repo->insertMessage($tenantId, $id, null, false, self::SAID, $text, ['event' => $event]);
    }

    /** @return array<string, mixed>|null */
    private function list(int $tenantId, string $type, string $key): ?array
    {
        $stmt = $this->db->prepare('SELECT id, defaults FROM chat_lists WHERE tenant_id = :tid AND list_type = :type AND list_key = :key');
        $stmt->execute([':tid' => $tenantId, ':type' => $type, ':key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    private function groupOf(int $tenantId, int $listId): ?int
    {
        $stmt = $this->db->prepare('SELECT conversation_id FROM private_chats WHERE tenant_id = :tid AND chat_list_id = :list');
        $stmt->execute([':tid' => $tenantId, ':list' => $listId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return int|null null when the list got a group in the meantime */
    private function insert(int $tenantId, int $listId, int $me, mixed $defaults): ?int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO conversations (tenant_id, channel, subject, status, contact_address, kind, last_message_at, created_at, updated_at)
             VALUES (:tid, 'private', NULL, 'open', '', 'private', NOW(), NOW(), NOW()) RETURNING id"
        );
        $stmt->execute([':tid' => $tenantId]);
        $id = (int) $stmt->fetchColumn();
        $defaults = is_array($defaults) ? $defaults : [];
        $stmt = $this->db->prepare(
            "INSERT INTO private_chats (conversation_id, tenant_id, type, chat_list_id, everyone_writes, reply_privately, show_names, files, created_by_profile_id)
             VALUES (:id, :tid, 'group', :list, :everyone_writes, :reply_privately, :show_names, :files, :me) ON CONFLICT DO NOTHING"
        );
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':list', $listId, PDO::PARAM_INT);
        $stmt->bindValue(':me', $me, PDO::PARAM_INT);
        foreach (['everyone_writes' => false, 'reply_privately' => true, 'show_names' => false, 'files' => true] as $key => $usual) {
            $stmt->bindValue(':' . $key, is_bool($defaults[$key] ?? null) ? $defaults[$key] : $usual, PDO::PARAM_BOOL);
        }
        $stmt->execute();

        return $stmt->rowCount() === 1 ? $id : null;
    }

    /** @param array<string, mixed> $what */
    private function audit(int $tenantId, int $me, string $action, int $id, array $what): void
    {
        $this->audit?->record($action, ['tenant_id' => $tenantId, 'actor_user_id' => $me, 'target_type' => 'private_chat', 'target_id' => $id, 'metadata' => $what]);
    }

    private static function iso(string $at): string
    {
        $ts = strtotime($at . ' UTC');

        return $ts === false ? $at : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }
}
