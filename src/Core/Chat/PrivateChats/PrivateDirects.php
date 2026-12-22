<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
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
 */
final class PrivateDirects
{
    /** What a member of staff is in one of these chats. The other one is {@see PrivateChatRule::PERSON}. */
    public const STAFF = 'staff';

    private readonly PrivateChatLines $lines;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $repo,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSettings $settings,
        private readonly PrivateChatStaff $staff,
        private readonly PrivateGroups $groups,
    ) {
        $this->lines = new PrivateChatLines($db, $repo);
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
            throw new ChatException('You can\'t write to this person.', 404);
        }
        if ($why !== null) {
            throw new ChatException(self::sentence($why), 403);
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
        $out = $this->summary($tenantId, $me, $row) + [
            'lists' => array_map(static fn (array $l): array => ['en' => $l['name_en'], 'ar' => $l['name_ar']], $this->rule->shared($tenantId, $me, $other)),
            'staff' => null,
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
     * @param int|null $quotes "Reply privately": an announcement by the other one, in a group `$me` can read
     * @return array<string, mixed> the message
     */
    public function post(int $tenantId, int $me, int $id, string $body, ?string $clientId = null, ?int $quotes = null): array
    {
        $row = $this->reach($tenantId, $me, $id);
        $other = (int) $row['other'];
        $why = $this->whyNot($tenantId, $me, $other);
        if ($why !== null) {
            throw new ChatException(self::sentence($why), 403);
        }
        if ($quotes !== null && !$this->groups->mayReplyPrivately($tenantId, $me, $quotes, $other)) {
            throw new ChatException('You can\'t reply privately to this message.', 409);
        }
        $line = $this->lines->write($tenantId, $id, $me, $this->roleOf($tenantId, $me, $other), $body, $clientId, $quotes);

        return $this->present($tenantId, $me, [$line])[0];
    }

    public function read(int $tenantId, int $me, int $id, int $messageId): void
    {
        $this->reach($tenantId, $me, $id);
        $this->lines->read($tenantId, $id, $me, $messageId);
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
     * @return 'ended'|'off_here'|'not_taking'|null
     */
    private function whyNot(int $tenantId, int $me, int $other): ?string
    {
        $shared = $this->rule->shared($tenantId, $me, $other);
        if ($shared === []) {
            return 'ended';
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
            "SELECT g.conversation_id, c.last_message_at, o.id AS other, o.display_name AS other_name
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
        $why = $this->whyNot($tenantId, $me, $other);

        return [
            'id' => $id,
            'type' => 'direct',
            'with' => ['profile_id' => $other, 'name' => (string) $row['other_name']],
            'my_role' => $this->roleOf($tenantId, $me, $other),
            'can_write' => $why === null,
            'why_not' => $why,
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
        $out = [];
        foreach ($lines as $line) {
            if ($line['deleted_at'] !== null || $line['source'] !== PrivateChatLines::WRITTEN) {
                continue;
            }
            $quote = $quoted[(int) ($line['reply_to_message_id'] ?? 0)] ?? null;
            $author = (int) ($line['author_profile_id'] ?? 0);
            $meta = is_array($line['chat_meta'] ?? null) ? $line['chat_meta'] : [];
            $out[] = [
                'id' => (int) $line['id'],
                'body' => (string) $line['body_text'],
                'author' => [
                    'profile_id' => $author > 0 ? $author : null,
                    'name' => (string) ($line['author_name'] ?? ''),
                    'role' => (string) ($meta['role'] ?? PrivateChatRule::PERSON),
                ],
                'mine' => $author === $me,
                // A deleted announcement is no longer quoted.
                'quote' => $quote === null || $quote['deleted_at'] !== null ? null : [
                    'id' => (int) $quote['id'],
                    'chat_id' => (int) $quote['conversation_id'],
                    'body' => (string) $quote['body_text'],
                ],
                'created_at' => PrivateChatLines::iso((string) $line['created_at']),
            ];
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
