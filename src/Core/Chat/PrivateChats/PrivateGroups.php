<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListFileQuestions;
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
    public const PAGE = PrivateChatLines::PAGE;

    /** The longest a pause can last, in days. */
    public const MAX_PAUSE_DAYS = 60;

    /** What the managers can change. */
    private const SETTINGS = ['everyone_writes', 'reply_privately', 'show_names', 'files'];

    private readonly PrivateChatSwitch $switch;
    private readonly PrivateChatLines $lines;
    private readonly PrivateChatStops $stops;
    private readonly ChatListFileQuestions $questions;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $repo,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSettings $settings,
        ChatListRegistry $registry,
        private readonly ChatListCopy $copy,
        private readonly ?AuditLogger $audit = null,
        ?ChatAttachments $attachments = null,
        /** @var (\Closure(int, int): void)|null {@see PrivateChatLines} */
        private readonly ?\Closure $changed = null,
    ) {
        $this->switch = new PrivateChatSwitch($db, $registry, $settings);
        $this->lines = new PrivateChatLines($db, $repo, $attachments, $changed);
        $this->stops = new PrivateChatStops($db);
        $this->questions = new ChatListFileQuestions($db, $registry);
    }

    /** {@see PrivateChatSwitch::possible()} */
    public function possible(int $tenantId): bool
    {
        return $this->switch->possible($tenantId);
    }

    /** {@see PrivateChatSwitch::on()} */
    public function on(int $tenantId): bool
    {
        return $this->switch->on($tenantId);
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
        $this->switch->mustBeOn($tenantId);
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
            throw new ChatException('There is no such list, or it has ended.', 404, 'list_gone');
        }
        if ($byAdmins ? !$isAdmin : $role !== PrivateChatRule::MANAGER) {
            throw new ChatException($byAdmins ? 'In this workspace, administrators make these groups.' : 'Only the people who manage this list can make its group.', 403, $byAdmins ? 'admins_make_groups' : 'managers_make_group');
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
            'stopped_until' => $this->stops->of($tenantId, $id, $me)['until'] ?? null,
            'notify' => $this->lines->notify($tenantId, $id, $me),
            'readable_until' => PrivateChatKeeping::readableUntil($row, $this->settings->get($tenantId)['keep_months'], time()),
        ];
        if ($manages) {
            $limits = $this->settings->get($tenantId);
            $out['locked'] = array_keys(array_filter(PrivateChatSettings::LIMITS, static fn (string $limit): bool => $limits[$limit] === false));
            $out['without_account'] = (int) $row['without_account'];
            $out['stopped'] = $this->stops->all($tenantId, $id);
            $out['changed_by'] = $row['changed_by_profile_id'] === null ? null : $this->repo->personName((int) $row['changed_by_profile_id']);
            $out['changed_at'] = $row['changed_at'] === null ? null : PrivateChatLines::iso((string) $row['changed_at']);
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
            throw new ChatException('Names are not shown in this group.', 403, 'names_hidden');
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

        return $this->present($tenantId, $me, $row, $reads, $this->lines->page($tenantId, $id, $after, $before, $limit));
    }

    /**
     * Write in the group. The same `client_id` again answers the message that
     * is already there.
     *
     * @param list<int> $files {@see upload()}
     * @return array<string, mixed> the message
     */
    public function post(int $tenantId, int $me, int $id, string $body, ?string $clientId = null, array $files = []): array
    {
        [$row, $reads] = $this->mustWrite($tenantId, $me, $id);
        if ($files !== []) {
            $this->mustSendFiles($tenantId, $row, $reads);
        }

        return $this->present($tenantId, $me, $row, $reads, [$this->lines->write($tenantId, $id, $me, $reads, $body, $clientId, files: $files)])[0];
    }

    /**
     * Store a file for this group, not yet on a message. `ask` is what the
     * list's plugin wants its staff to be asked first, and null to everybody else.
     *
     * @return array<string, mixed>
     */
    public function upload(int $tenantId, int $me, int $id, string $bytes, ?string $type, ?string $filename): array
    {
        [$row, $reads] = $this->mustWrite($tenantId, $me, $id);
        $this->mustSendFiles($tenantId, $row, $reads);

        $file = $this->lines->upload($tenantId, $id, $me, $reads === PrivateChatRule::PERSON ? $this->settings->get($tenantId)['file_max_mb'] : null, $bytes, $type, $filename);

        return $file + ['ask' => $reads === PrivateChatRule::PERSON ? null : $this->askAbout($tenantId, [(int) $row['chat_list_id']], $bytes)];
    }

    /**
     * {@see ChatListFileQuestions::about()}
     *
     * @param list<int> $listIds
     * @return array{en: string, ar: string}|null
     */
    public function askAbout(int $tenantId, array $listIds, string $bytes): ?array
    {
        return $this->questions->about($tenantId, $listIds, $bytes);
    }

    /** @return array{bytes: string, content_type: string, filename: string, inline: bool} */
    public function file(int $tenantId, int $me, int $id, int $fileId): array
    {
        $this->reach($tenantId, $me, $id);

        return $this->lines->download($tenantId, $id, $me, $fileId);
    }

    /** @return array<string, mixed> the message, which says "edited" from now on */
    public function edit(int $tenantId, int $me, int $id, int $messageId, string $body): array
    {
        [$row, $reads] = $this->mustWrite($tenantId, $me, $id);

        return $this->present($tenantId, $me, $row, $reads, [$this->lines->edit($tenantId, $id, $me, $messageId, $body)])[0];
    }

    /**
     * Take a message away for everyone: one's own within 2 days, and for the
     * managers any message at any time. Works in a group that is read-only.
     */
    public function remove(int $tenantId, int $me, int $id, int $messageId): void
    {
        [, $reads] = $this->reach($tenantId, $me, $id);
        $line = $this->lines->written($tenantId, $id, $messageId);
        if (PrivateChatLines::canChange($me, $line)) {
            $this->lines->remove($tenantId, $line, PrivateChatLines::BY_AUTHOR);

            return;
        }
        if ($reads !== PrivateChatRule::MANAGER) {
            throw new ChatException((int) ($line['author_profile_id'] ?? 0) === $me
                ? 'A message can be deleted for everyone up to 2 days after it was sent.'
                : 'Only the managers can remove what others wrote.', 403, (int) ($line['author_profile_id'] ?? 0) === $me ? 'delete_too_late' : 'managers_remove');
        }
        $this->lines->remove($tenantId, $line, PrivateChatLines::BY_MANAGERS);
        $this->audit($tenantId, $me, 'private_chat.message_removed', $id, ['message' => $messageId, 'author' => $line['author_profile_id']]);
    }

    /**
     * The managers stop somebody writing in the group, who goes on reading.
     *
     * @return array<string, mixed> {@see show()}
     */
    public function stop(int $tenantId, int $me, int $id, int $profileId, mixed $for): array
    {
        $listId = $this->managersOnly($tenantId, $me, $id);
        $role = $this->rule->readable($tenantId, $profileId, $listId)[$listId] ?? null;
        if ($role === null) {
            throw new ChatException('They are not in this group.', 404, 'not_in_group');
        }
        if ($role === PrivateChatRule::MANAGER) {
            throw new ChatException('A manager can\'t be stopped. Take them off the list instead.', 409, 'manager_not_stopped');
        }
        $this->stopFor($tenantId, $me, $id, $profileId, PrivateChatStops::check($for));

        return $this->show($tenantId, $me, $id);
    }

    /** @return array<string, mixed> {@see show()} */
    public function letWrite(int $tenantId, int $me, int $id, int $profileId): array
    {
        $this->managersOnly($tenantId, $me, $id);
        if ($this->stops->undo($tenantId, $id, $profileId)) {
            $this->audit($tenantId, $me, 'private_chat.person_may_write', $id, ['person' => $profileId]);
        }

        return $this->show($tenantId, $me, $id);
    }

    /** For {@see stop()} and a decided report: the caller has found that `$by` may. */
    public function stopFor(int $tenantId, int $by, int $id, int $profileId, string $for): void
    {
        $this->stops->stop($tenantId, $id, $profileId, $by, $for);
        $this->audit($tenantId, $by, 'private_chat.person_stopped', $id, ['person' => $profileId, 'for' => $for]);
    }

    /** The list of this group, when it is a group and this person can read it. */
    public function listOf(int $tenantId, int $me, int $id): ?int
    {
        try {
            [$row] = $this->reach($tenantId, $me, $id);
        } catch (ChatException) {
            return null;
        }

        return (int) $row['chat_list_id'];
    }

    public function read(int $tenantId, int $me, int $id, int $messageId): void
    {
        $this->reach($tenantId, $me, $id);
        $this->lines->read($tenantId, $id, $me, $messageId);
    }

    /** What this person wants to be told of here (WHIT-1746). Nobody else sees it. */
    public function notify(int $tenantId, int $me, int $id, mixed $level): void
    {
        $this->reach($tenantId, $me, $id);
        $this->lines->setNotify($tenantId, $id, $me, $level);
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
            throw new ChatException('Only the people who manage this group can change it.', 403, 'managers_change');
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
                throw new ChatException('The workspace does not allow this.', 409, 'workspace_forbids');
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
                ? $this->lines->say($tenantId, $id, 'everyone_writes', 'Everyone can write now. Your name shows when you write.')
                : $this->lines->say($tenantId, $id, 'managers_write', 'Only the managers write now.');
        }
        $paused = $this->pausedUntil($row) !== null;
        if ($after['everyone_writes'] && $paused !== $wasPaused) {
            $paused ? $this->lines->say($tenantId, $id, 'paused', 'Writing is paused for now.') : $this->lines->say($tenantId, $id, 'resumed', 'You can write again.');
        }
        $this->audit($tenantId, $me, 'private_chat.group_changed', $id, $set);
        if ($this->changed !== null) {
            ($this->changed)($tenantId, $id);
        }

        return $this->show($tenantId, $me, $id);
    }

    /**
     * Whether `$me` may answer this message one to one with a quote of it: it
     * is `$author`'s, in a group `$me` can read now, whose managers and
     * workspace allow it.
     */
    public function mayReplyPrivately(int $tenantId, int $me, int $messageId, int $author): bool
    {
        $line = $this->repo->messagesByIds($tenantId, [$messageId])[$messageId] ?? null;
        if ($line === null || $line['deleted_at'] !== null || $line['source'] !== PrivateChatLines::WRITTEN || (int) ($line['author_profile_id'] ?? 0) !== $author) {
            return false;
        }
        try {
            [$row] = $this->reach($tenantId, $me, (int) $line['conversation_id']);
        } catch (ChatException) {
            return false;
        }

        return $this->effective($tenantId, $row)['reply_privately'];
    }

    // ── Inside ───────────────────────────────────────────────────────────────

    /** @return array{0: array<string, mixed>, 1: string} {@see reach()}, when they can write there now */
    private function mustWrite(int $tenantId, int $me, int $id): array
    {
        [$row, $reads] = $this->reach($tenantId, $me, $id);
        $why = $this->whyNot($tenantId, $me, $row);
        if ($why !== null) {
            throw new ChatException(match ($why) {
                'managers_only' => 'Only the managers write in this group.',
                'paused' => 'Writing is paused for now.',
                'stopped' => 'The managers have stopped you writing here for now.',
                default => 'This group is read-only now.',
            }, 403, $why);
        }

        return [$row, $reads];
    }

    /** @param array<string, mixed> $row */
    private function mustSendFiles(int $tenantId, array $row, string $role): void
    {
        if ($role === PrivateChatRule::PERSON && !$this->effective($tenantId, $row)['files']) {
            throw new ChatException('Only the managers send files in this group.', 403, 'managers_send_files');
        }
    }

    private function managersOnly(int $tenantId, int $me, int $id): int
    {
        [$row, $reads] = $this->reach($tenantId, $me, $id);
        if ($reads !== PrivateChatRule::MANAGER) {
            throw new ChatException('Only the people who manage this group can do this.', 403, 'managers_change');
        }

        return (int) $row['chat_list_id'];
    }

    /**
     * The group and what the person is in it, or "not found": nobody learns
     * that a group they are not in exists.
     *
     * @return array{0: array<string, mixed>, 1: string}
     */
    private function reach(int $tenantId, int $me, int $id): array
    {
        $this->switch->mustBeOn($tenantId);
        $row = $this->rows($tenantId, null, $id)[0] ?? null;
        $role = $row === null ? null : ($this->rule->readable($tenantId, $me, (int) $row['chat_list_id'])[(int) $row['chat_list_id']] ?? null);
        if ($row === null || $role === null) {
            throw ChatException::notFound();
        }

        return [$row, $role];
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
            'unread' => $this->lines->unread($tenantId, $id, $me),
            'last_message_at' => PrivateChatLines::iso((string) $row['last_message_at']),
        ];
    }

    /**
     * Why this person can't write now, or null when they can.
     *
     * @param array<string, mixed> $row
     * @return 'ended'|'managers_only'|'paused'|'stopped'|null
     */
    private function whyNot(int $tenantId, int $me, array $row): ?string
    {
        $role = $this->rule->roleOn($tenantId, (int) $row['chat_list_id'], $me);
        if ($role === null) {
            return 'ended';
        }
        if ($role !== PrivateChatRule::MANAGER && $this->stops->of($tenantId, (int) $row['conversation_id'], $me) !== null) {
            return 'stopped';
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
            throw new ChatException('A pause ends at a time in the next ' . self::MAX_PAUSE_DAYS . ' days.', reason: 'pause_end', values: ['max' => self::MAX_PAUSE_DAYS]);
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
        $details = $this->lines->details($tenantId, $lines);
        // Those who wrote while everyone could were told their name shows then, and not for longer.
        $hidesNames = !$staffReads && !$this->effective($tenantId, $row)['everyone_writes'];
        $out = [];
        foreach ($lines as $line) {
            $meta = PrivateChatLines::meta($line);
            $event = $line['source'] === PrivateChatLines::SAID ? (string) ($meta['event'] ?? '') : null;
            if ($event === null && $line['source'] !== PrivateChatLines::WRITTEN) {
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
                    'name' => $hidesNames && $role === PrivateChatRule::PERSON && $author !== $me ? null : (string) ($line['author_name'] ?? ''),
                    'role' => $role,
                ],
                'mine' => $event === null && $author === $me,
                'can_edit' => $event === null && $line['deleted_at'] === null && PrivateChatLines::canChange($me, $line),
                'can_delete' => $event === null && $line['deleted_at'] === null && ($reads === PrivateChatRule::MANAGER || PrivateChatLines::canChange($me, $line)),
                'can_report' => $event === null && PrivateChatLines::canReport($me, $line),
                'created_at' => PrivateChatLines::iso((string) $line['created_at']),
            ] + $details[(int) $line['id']];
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
}
