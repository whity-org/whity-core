<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Lists\PrivateChatRule;

/**
 * One to one between a private person and a member of staff (WHIT-1743, design
 * section 51 §5, §7, §9).
 *
 * They may write to each other while an open list has both of them
 * ({@see PrivateChatRule::shared()}), asked on every call. The same two have
 * one chat, however many lists join them. When the last one ends the chat is
 * read-only and says so.
 *
 * A member of staff who doesn't take private messages now can still write
 * first. The private person then reads and can't answer. The workspace's limit
 * stops both.
 *
 * A member of staff can close one chat with one person (WHIT-1744, §8) and open
 * it again. A chat closed after a report stays closed.
 */
final class PrivateDirects
{
    /** What a member of staff is in one of these chats. The other one is {@see PrivateChatRule::PERSON}. */
    public const STAFF = 'staff';

    /** Who closed a chat: its member of staff, or the workspace after a report. */
    public const BY_STAFF = 'staff';
    public const BY_MODERATORS = 'moderators';

    private readonly PrivateChatLines $lines;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $repo,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSettings $settings,
        private readonly PrivateChatStaff $staff,
        private readonly PrivateGroups $groups,
        private readonly ?AuditLogger $audit = null,
        ?ChatAttachments $attachments = null,
        /** @var (\Closure(int, int): void)|null {@see PrivateChatLines} */
        private readonly ?\Closure $changed = null,
    ) {
        $this->lines = new PrivateChatLines($db, $repo, $attachments, $changed);
    }

    /**
     * Whom this person can write to: the staff on their lists, each with
     * whether they take messages now, and the lists they are staff on
     * themselves. The people of such a list come from {@see peopleOf()}.
     *
     * @return array{staff: list<array<string, mixed>>, lists: list<array<string, mixed>>}
     */
    public function contacts(int $tenantId, int $me): array
    {
        if (!$this->allowed($tenantId)) {
            return ['staff' => [], 'lists' => []];
        }

        return [
            'staff' => array_map(fn (array $one): array => $one + $this->state($tenantId, $one['profile_id']), $this->rule->staffFor($tenantId, $me)),
            'lists' => $this->rule->listsToWriteTo($tenantId, $me),
        ];
    }

    /** @return list<array{profile_id: int, name: string}> */
    public function peopleOf(int $tenantId, int $me, int $listId): array
    {
        $people = $this->allowed($tenantId) ? $this->rule->peopleToWriteTo($tenantId, $me, $listId) : [];
        if ($people === []) {
            throw ChatException::notFound();
        }

        return $people;
    }

    /**
     * This person's chats that have something in them, the latest first.
     *
     * @return list<array<string, mixed>>
     */
    public function mine(int $tenantId, int $me): array
    {
        if (!$this->groups->on($tenantId) || !$this->rule->isHere($tenantId, $me)) {
            return [];
        }

        return array_map(fn (array $row): array => $this->summary($tenantId, $me, $row), $this->rows($tenantId, $me, null));
    }

    /**
     * Open the chat with somebody, or answer the one there is. Nobody else is
     * told, and it doesn't show for the other one until something is written.
     *
     * @return array{id: int, created: bool}
     */
    public function open(int $tenantId, int $me, int $other): array
    {
        if (!$this->groups->on($tenantId) || !$this->rule->isHere($tenantId, $me)) {
            throw ChatException::notFound();
        }
        $had = $this->between($tenantId, $me, $other);
        if ($had !== null) {
            return ['id' => $had, 'created' => false];
        }
        $why = $this->whyNot($tenantId, $me, $other);
        if ($why === 'ended') {
            // The same answer for somebody who isn't here and somebody they may not write to.
            throw new ChatException('You can\'t write to this person.', 404, 'cannot_write_to_them');
        }
        if ($why !== null) {
            throw new ChatException(self::sentence($why), 403, $why);
        }

        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $id = $this->insert($tenantId, $me, $other);
            if ($own) {
                $id === null ? $this->db->rollBack() : $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        // Null when both opened it at once: the other one's stands.
        return ['id' => $id ?? (int) $this->between($tenantId, $me, $other), 'created' => $id !== null];
    }

    /** @return array<string, mixed> */
    public function show(int $tenantId, int $me, int $id): array
    {
        $row = $this->reach($tenantId, $me, $id);
        $other = (int) $row['other'];
        $out = $this->summary($tenantId, $me, $row);
        $out += [
            'lists' => array_map(static fn (array $l): array => ['en' => $l['name_en'], 'ar' => $l['name_ar']], $this->rule->shared($tenantId, $me, $other)),
            'files' => $out['my_role'] === self::STAFF || $this->settings->get($tenantId)['may_send_files'],
            'staff' => null,
            'notify' => $this->lines->notify($tenantId, $id, $me),
            'readable_until' => PrivateChatKeeping::readableUntil($row, $this->settings->get($tenantId)['keep_months'], time()),
        ];
        if ($out['my_role'] === PrivateChatRule::PERSON && $this->rule->isStaff($tenantId, $other)) {
            $out['staff'] = $this->state($tenantId, $other);
        }

        return $out;
    }

    /** @return list<array<string, mixed>> */
    public function messages(int $tenantId, int $me, int $id, ?int $after, ?int $before, int $limit = PrivateChatLines::PAGE): array
    {
        $this->reach($tenantId, $me, $id);

        return $this->present($tenantId, $me, $this->lines->page($tenantId, $id, $after, $before, $limit));
    }

    /**
     * @param int|null  $quotes "Reply privately": an announcement by the other one, in a group `$me` can read
     * @param list<int> $files  {@see upload()}
     * @return array<string, mixed> the message
     */
    public function post(int $tenantId, int $me, int $id, string $body, ?string $clientId = null, ?int $quotes = null, array $files = []): array
    {
        [$other, $role] = $this->mustWrite($tenantId, $me, $id);
        if ($files !== []) {
            $this->mustSendFiles($tenantId, $role);
        }
        if ($quotes !== null && !$this->groups->mayReplyPrivately($tenantId, $me, $quotes, $other)) {
            throw new ChatException('You can\'t reply privately to this message.', 409, 'cannot_reply_privately');
        }
        $line = $this->lines->write($tenantId, $id, $me, $role, $body, $clientId, $quotes, $files);

        return $this->present($tenantId, $me, [$line])[0];
    }

    /**
     * Store a file for this chat, not yet on a message. `ask` as in {@see PrivateGroups::upload()}.
     *
     * @return array<string, mixed>
     */
    public function upload(int $tenantId, int $me, int $id, string $bytes, ?string $type, ?string $filename): array
    {
        [$other, $role] = $this->mustWrite($tenantId, $me, $id);
        $this->mustSendFiles($tenantId, $role);
        $file = $this->lines->upload($tenantId, $id, $me, $role === PrivateChatRule::PERSON ? $this->settings->get($tenantId)['file_max_mb'] : null, $bytes, $type, $filename);
        $lists = $role === PrivateChatRule::PERSON ? [] : array_column(array_filter($this->rule->shared($tenantId, $me, $other), static fn (array $l): bool => $l['staff'] === $me), 'id');

        return $file + ['ask' => $this->groups->askAbout($tenantId, $lists, $bytes)];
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
        $this->mustWrite($tenantId, $me, $id);

        return $this->present($tenantId, $me, [$this->lines->edit($tenantId, $id, $me, $messageId, $body)])[0];
    }

    /** Take back one's own message for everyone, within 2 days. Works in a chat that is read-only. */
    public function remove(int $tenantId, int $me, int $id, int $messageId): void
    {
        $this->reach($tenantId, $me, $id);
        $line = $this->lines->written($tenantId, $id, $messageId);
        if (!PrivateChatLines::canChange($me, $line)) {
            throw new ChatException((int) ($line['author_profile_id'] ?? 0) === $me
                ? 'A message can be deleted for everyone up to 2 days after it was sent.'
                : 'You can only delete your own messages. You can report this one.', 403, (int) ($line['author_profile_id'] ?? 0) === $me ? 'delete_too_late' : 'delete_own_only');
        }
        $this->lines->remove($tenantId, $line, PrivateChatLines::BY_AUTHOR);
    }

    /**
     * The member of staff closes the chat, or opens it again. Nobody writes in
     * a closed chat.
     *
     * @return array<string, mixed> {@see show()}
     */
    public function setClosed(int $tenantId, int $me, int $id, bool $closed): array
    {
        $row = $this->reach($tenantId, $me, $id);
        if ($this->roleOf($tenantId, $me, (int) $row['other']) !== self::STAFF) {
            throw new ChatException('Only the member of staff can close this chat or open it again.', 403, 'staff_close');
        }
        if ($closed) {
            $this->closeAs($tenantId, $me, $id, self::BY_STAFF);
        } elseif ($row['closed_as'] === self::BY_MODERATORS) {
            throw new ChatException('This chat was closed after a report. It can\'t be opened again here.', 403, 'closed_after_report');
        } else {
            $this->openAgain($tenantId, $me, $id, self::BY_STAFF);
        }

        return $this->show($tenantId, $me, $id);
    }

    /**
     * Close a chat: the caller has found that `$by` may. Closed after a report,
     * a chat its member of staff had closed is no longer theirs to open.
     *
     * @param self::BY_* $as
     */
    public function closeAs(int $tenantId, int $by, int $id, string $as): void
    {
        $stmt = $this->db->prepare(
            "UPDATE private_chats SET closed_at = NOW(), closed_as = :as, closed_by_profile_id = :by
              WHERE tenant_id = :tid AND conversation_id = :id AND type = 'direct' AND (closed_at IS NULL" . ($as === self::BY_MODERATORS ? " OR closed_as = 'staff'" : '') . ')'
        );
        $stmt->execute([':as' => $as, ':by' => $by, ':tid' => $tenantId, ':id' => $id]);
        if ($stmt->rowCount() > 0) {
            $this->audit($tenantId, $by, 'private_chat.closed', $id);
            $this->tell($tenantId, $id);
        }
    }

    /**
     * Open a chat that was closed as `$as`: the caller has found that `$by` may.
     *
     * @param self::BY_* $as
     */
    public function openAgain(int $tenantId, int $by, int $id, string $as): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE private_chats SET closed_at = NULL, closed_as = NULL, closed_by_profile_id = NULL
              WHERE tenant_id = :tid AND conversation_id = :id AND type = 'direct' AND closed_as = :as"
        );
        $stmt->execute([':as' => $as, ':tid' => $tenantId, ':id' => $id]);
        $opened = $stmt->rowCount() > 0;
        if ($opened) {
            $this->audit($tenantId, $by, 'private_chat.opened_again', $id);
            $this->tell($tenantId, $id);
        }

        return $opened;
    }

    /** Throws "not found" unless this is their one to one chat. */
    public function mustRead(int $tenantId, int $me, int $id): void
    {
        $this->reach($tenantId, $me, $id);
    }

    public function read(int $tenantId, int $me, int $id, int $messageId): void
    {
        $this->reach($tenantId, $me, $id);
        $this->lines->read($tenantId, $id, $me, $messageId);
    }

    /** {@see PrivateGroups::notify()} */
    public function notify(int $tenantId, int $me, int $id, mixed $level): void
    {
        $this->reach($tenantId, $me, $id);
        $this->lines->setNotify($tenantId, $id, $me, $level);
    }

    /** @return array<string, mixed> what this member of staff chose for themselves, and whether the workspace allows private messages */
    public function preferences(int $tenantId, int $me): array
    {
        $this->staffOnly($tenantId, $me);

        return $this->staff->of($tenantId, $me) + ['allowed' => $this->allowed($tenantId)];
    }

    /**
     * @param array<mixed> $changes {@see PrivateChatStaff::change()}
     * @return array<string, mixed>
     */
    public function changePreferences(int $tenantId, int $me, array $changes): array
    {
        $this->staffOnly($tenantId, $me);

        return $this->staff->change($tenantId, $me, $changes) + ['allowed' => $this->allowed($tenantId)];
    }

    // ── Inside ───────────────────────────────────────────────────────────────

    /** @return array{0: int, 1: string} the other one and what `$me` is, when they can write there now */
    private function mustWrite(int $tenantId, int $me, int $id): array
    {
        $row = $this->reach($tenantId, $me, $id);
        $other = (int) $row['other'];
        $why = $this->whyNot($tenantId, $me, $other, $row['closed_as'] !== null);
        if ($why !== null) {
            throw new ChatException(self::sentence($why), 403, $why);
        }

        return [$other, $this->roleOf($tenantId, $me, $other)];
    }

    private function mustSendFiles(int $tenantId, string $role): void
    {
        if ($role === PrivateChatRule::PERSON && !$this->settings->get($tenantId)['may_send_files']) {
            throw new ChatException('Files can\'t be sent here.', 403, 'no_files_here');
        }
    }

    private function tell(int $tenantId, int $id): void
    {
        if ($this->changed !== null) {
            ($this->changed)($tenantId, $id);
        }
    }

    private function audit(int $tenantId, int $by, string $action, int $id): void
    {
        $this->audit?->record($action, ['tenant_id' => $tenantId, 'actor_user_id' => $by, 'target_type' => 'private_chat', 'target_id' => $id]);
    }

    private function allowed(int $tenantId): bool
    {
        return $this->groups->on($tenantId) && $this->settings->get($tenantId)['private_messages'];
    }

    private function staffOnly(int $tenantId, int $me): void
    {
        if (!$this->groups->on($tenantId) || !$this->rule->isStaff($tenantId, $me)) {
            throw ChatException::notFound();
        }
    }

    /**
     * Why `$me` can't write to `$other` now, or null when they can.
     *
     * @return 'ended'|'closed'|'off_here'|'not_taking'|null
     */
    private function whyNot(int $tenantId, int $me, int $other, bool $closed = false): ?string
    {
        $shared = $this->rule->shared($tenantId, $me, $other);
        if ($shared === []) {
            return 'ended';
        }
        if ($closed) {
            return 'closed';
        }
        if (!$this->settings->get($tenantId)['private_messages']) {
            return 'off_here';
        }
        if (in_array($me, array_column($shared, 'staff'), true)) {
            return null;
        }

        return $this->staff->of($tenantId, $other)['takes_messages'] ? null : 'not_taking';
    }

    private static function sentence(string $why): string
    {
        return match ($why) {
            'closed' => 'This chat is closed.',
            'off_here' => 'Private messages are off in this workspace.',
            'not_taking' => 'This person doesn\'t take private messages now.',
            default => 'This chat is read-only now.',
        };
    }

    /** @return array{takes_messages: bool, note: string|null, usual: array<string, mixed>|null} what a private person is told about a member of staff */
    private function state(int $tenantId, int $staffId): array
    {
        $chose = $this->staff->of($tenantId, $staffId);

        return ['takes_messages' => $chose['takes_messages'], 'note' => $chose['note'], 'usual' => $this->staff->usual($tenantId, $chose)];
    }

    /** Staff of a list they share; once none is left, the workspace's own staff. */
    private function roleOf(int $tenantId, int $me, int $other): string
    {
        $shared = $this->rule->shared($tenantId, $me, $other);
        $staff = $shared === [] ? $this->rule->isStaff($tenantId, $me) : in_array($me, array_column($shared, 'staff'), true);

        return $staff ? self::STAFF : PrivateChatRule::PERSON;
    }

    /** @return array<string, mixed> the chat, when it is one of theirs and they are still here */
    private function reach(int $tenantId, int $me, int $id): array
    {
        $row = $this->groups->on($tenantId) && $this->rule->isHere($tenantId, $me) ? ($this->rows($tenantId, $me, $id)[0] ?? null) : null;

        return $row ?? throw ChatException::notFound();
    }

    /** @return list<array<string, mixed>> their chats with something in them, or the one with this id */
    private function rows(int $tenantId, int $me, ?int $id): array
    {
        $which = $id === null
            ? 'EXISTS (SELECT 1 FROM messages m WHERE m.tenant_id = g.tenant_id AND m.conversation_id = g.conversation_id)'
            : 'g.conversation_id = :id';
        $stmt = $this->db->prepare(
            "SELECT g.conversation_id, g.closed_as, g.ended_on, g.delete_on, c.last_message_at, o.id AS other, o.display_name AS other_name
               FROM private_chats g
               JOIN conversations c ON c.id = g.conversation_id AND c.tenant_id = g.tenant_id AND c.kind = 'private'
               JOIN profiles o ON o.id = CASE WHEN g.low_profile_id = :me THEN g.high_profile_id ELSE g.low_profile_id END
              WHERE g.tenant_id = :tid AND g.type = 'direct' AND (g.low_profile_id = :me2 OR g.high_profile_id = :me3) AND {$which}
              ORDER BY c.last_message_at DESC, g.conversation_id DESC"
        );
        $stmt->execute([':tid' => $tenantId, ':me' => $me, ':me2' => $me, ':me3' => $me] + ($id === null ? [] : [':id' => $id]));

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function summary(int $tenantId, int $me, array $row): array
    {
        $id = (int) $row['conversation_id'];
        $other = (int) $row['other'];
        $why = $this->whyNot($tenantId, $me, $other, $row['closed_as'] !== null);

        return [
            'id' => $id,
            'type' => 'direct',
            'with' => ['profile_id' => $other, 'name' => (string) $row['other_name']],
            'my_role' => $this->roleOf($tenantId, $me, $other),
            'can_write' => $why === null,
            'why_not' => $why,
            'closed_as' => $row['closed_as'] === null ? null : (string) $row['closed_as'],
            'unread' => $this->lines->unread($tenantId, $id, $me),
            'last_message_at' => PrivateChatLines::iso((string) $row['last_message_at']),
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, int $me, array $lines): array
    {
        $quoted = $this->repo->messagesByIds($tenantId, array_values(array_unique(array_filter(
            array_map(static fn (array $l): int => (int) ($l['reply_to_message_id'] ?? 0), $lines)
        ))));
        $details = $this->lines->details($tenantId, $lines);
        $out = [];
        foreach ($lines as $line) {
            if ($line['source'] !== PrivateChatLines::WRITTEN) {
                continue;
            }
            $quote = $quoted[(int) ($line['reply_to_message_id'] ?? 0)] ?? null;
            $author = (int) ($line['author_profile_id'] ?? 0);
            $meta = PrivateChatLines::meta($line);
            $out[] = [
                'id' => (int) $line['id'],
                'body' => (string) $line['body_text'],
                'author' => [
                    'profile_id' => $author > 0 ? $author : null,
                    'name' => (string) ($line['author_name'] ?? ''),
                    'role' => (string) ($meta['role'] ?? PrivateChatRule::PERSON),
                ],
                'mine' => $author === $me,
                'can_edit' => $line['deleted_at'] === null && PrivateChatLines::canChange($me, $line),
                'can_delete' => $line['deleted_at'] === null && PrivateChatLines::canChange($me, $line),
                'can_report' => PrivateChatLines::canReport($me, $line),
                // A deleted announcement is no longer quoted.
                'quote' => $line['deleted_at'] !== null || $quote === null || $quote['deleted_at'] !== null ? null : [
                    'id' => (int) $quote['id'],
                    'chat_id' => (int) $quote['conversation_id'],
                    'body' => (string) $quote['body_text'],
                ],
                'created_at' => PrivateChatLines::iso((string) $line['created_at']),
            ] + $details[(int) $line['id']];
        }

        return $out;
    }

    private function between(int $tenantId, int $me, int $other): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT conversation_id FROM private_chats WHERE tenant_id = :tid AND type = 'direct' AND low_profile_id = :low AND high_profile_id = :high"
        );
        $stmt->execute([':tid' => $tenantId, ':low' => min($me, $other), ':high' => max($me, $other)]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return int|null null when the two got their chat in the meantime */
    private function insert(int $tenantId, int $me, int $other): ?int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO conversations (tenant_id, channel, subject, status, contact_address, kind, last_message_at, created_at, updated_at)
             VALUES (:tid, 'private', NULL, 'open', '', 'private', NOW(), NOW(), NOW()) RETURNING id"
        );
        $stmt->execute([':tid' => $tenantId]);
        $id = (int) $stmt->fetchColumn();
        $stmt = $this->db->prepare(
            "INSERT INTO private_chats (conversation_id, tenant_id, type, low_profile_id, high_profile_id, created_by_profile_id)
             VALUES (:id, :tid, 'direct', :low, :high, :me) ON CONFLICT DO NOTHING"
        );
        $stmt->execute([':id' => $id, ':tid' => $tenantId, ':low' => min($me, $other), ':high' => max($me, $other), ':me' => $me]);

        return $stmt->rowCount() === 1 ? $id : null;
    }
}
