<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Db\DbBool;

/**
 * Who is told of what in private chats (WHIT-1746, design section 51 §9). It
 * answers; {@see PrivateChatPushes} and {@see PrivateChatEmails} send.
 *
 * AS USUAL, a private person's device is told at once of every message by the
 * staff of a list and of every message one to one. What the other private
 * people write in a group waits for one summary at 18:00, and so does
 * everything in a group for its staff.
 *
 * EACH PERSON CHOOSES for each chat: as usual, every message, or nothing. With
 * nothing there is no summary and no email either; the chat still counts what
 * is new.
 *
 * Who is in a chat is asked of {@see PrivateChatRule} every time, so somebody
 * taken off a list is told nothing more. Nothing here answers with a word of a
 * message.
 *
 * @phpstan-import-type Two from PrivateChatWords
 * @phpstan-type Chat array{id: int, list: Two|null, announcements: bool, lines: list<array{id: int, author: int, by_staff: bool}>, people: array<int, array{role: string, name: string, read: int, emailed: int, notify: string}>}
 */
final class PrivateChatNotices
{
    /** What a person can choose for a chat. */
    public const USUAL = 'usual';
    public const ALL = 'all';
    public const NOTHING = 'nothing';
    public const LEVELS = [self::USUAL, self::ALL, self::NOTHING];

    /** The newest messages that are looked at: one more than a notification counts. */
    private const LINES = PrivateChatWords::MOST + 1;

    public function __construct(
        private readonly PDO $db,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSwitch $switch,
        private readonly PrivateChatSettings $settings,
        /** @var \Closure(int): ?string the workspace's handle */
        private readonly \Closure $handle,
    ) {
    }

    public function on(int $tenantId): bool
    {
        return $this->switch->on($tenantId);
    }

    /** @return list<int> the workspaces that turned private chats on */
    public static function workspaces(PDO $db): array
    {
        // @tenant-guard-ignore: lists the workspaces the daily job visits; every later query is scoped to one
        $stmt = $db->query('SELECT tenant_id FROM private_chat_settings WHERE enabled = TRUE ORDER BY tenant_id');

        return $stmt === false ? [] : array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Whether something was written that devices haven't been told of. */
    public function untold(int $tenantId, int $id): bool
    {
        [$to, $told] = $this->marks($tenantId, $id);

        return $to > $told;
    }

    /**
     * Take what nobody has been told of yet, once: a second run at the same
     * time gets nothing.
     *
     * @return array{chat: Chat, since: int}|null the chat, and the newest message told of before
     */
    public function take(int $tenantId, int $id): ?array
    {
        [$to, $told] = $this->marks($tenantId, $id);
        if ($to <= $told) {
            return null;
        }
        $stmt = $this->db->prepare('UPDATE private_chats SET told_message_id = :to WHERE tenant_id = :tid AND conversation_id = :id AND told_message_id = :told');
        $stmt->execute([':to' => $to, ':tid' => $tenantId, ':id' => $id, ':told' => $told]);
        $chat = $stmt->rowCount() === 1 && $this->on($tenantId) ? $this->chat($tenantId, $id, null) : null;

        return $chat === null ? null : ['chat' => $chat, 'since' => $told];
    }

    /** @return list<int> the groups of this workspace in which something was written since then */
    public function groupsWithNews(int $tenantId, int $since): array
    {
        $stmt = $this->db->prepare(
            "SELECT g.conversation_id FROM private_chats g
               JOIN conversations c ON c.id = g.conversation_id AND c.tenant_id = g.tenant_id AND c.kind = 'private'
              WHERE g.tenant_id = :tid AND g.type = 'group' AND c.last_message_at > :since ORDER BY g.conversation_id"
        );
        $stmt->execute([':tid' => $tenantId, ':since' => gmdate('Y-m-d H:i:s', $since)]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * A chat with everybody in it now and its newest messages, the latest
     * first.
     *
     * @param array{0: int, 1: int}|null $between only those written between these two times
     * @return Chat|null
     */
    public function chat(int $tenantId, int $id, ?array $between): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT g.chat_list_id, g.everyone_writes, g.low_profile_id, g.high_profile_id, l.name_en, l.name_ar
               FROM private_chats g
               JOIN conversations c ON c.id = g.conversation_id AND c.tenant_id = g.tenant_id AND c.kind = 'private'
               LEFT JOIN chat_lists l ON l.id = g.chat_list_id AND l.tenant_id = g.tenant_id
              WHERE g.tenant_id = :tid AND g.conversation_id = :id"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        $group = $row['chat_list_id'] !== null;

        return [
            'id' => $id,
            'list' => $group ? ['en' => (string) $row['name_en'], 'ar' => (string) ($row['name_ar'] ?? $row['name_en'])] : null,
            'announcements' => $group && !(DbBool::of($row['everyone_writes']) && $this->settings->get($tenantId)['everyone_may_write']),
            'lines' => $this->lines($tenantId, $id, $between),
            'people' => $this->withChoices($tenantId, $id, $group
                ? $this->rule->everybodyOn($tenantId, (int) $row['chat_list_id'])
                : $this->two($tenantId, [(int) $row['low_profile_id'], (int) $row['high_profile_id']])),
        ];
    }

    /**
     * The messages one person hasn't read that their device is told of at once.
     *
     * @param Chat $chat
     * @return list<int>
     */
    public static function atOnce(array $chat, int $profileId): array
    {
        return self::unread($chat, $profileId, static fn (string $notify, bool $isPerson, bool $byStaff): bool => match (true) {
            $notify === self::NOTHING => false,
            $notify === self::ALL || $chat['list'] === null => true,
            default => $isPerson && $byStaff,
        });
    }

    /**
     * The messages one person hasn't read that wait for the summary.
     *
     * @param Chat $chat
     * @return list<int>
     */
    public static function forSummary(array $chat, int $profileId): array
    {
        if ($chat['list'] === null || $chat['announcements']) {
            return [];
        }

        return self::unread($chat, $profileId, static fn (string $notify, bool $isPerson, bool $byStaff): bool => $notify === self::USUAL && !($isPerson && $byStaff));
    }

    /**
     * The messages by the staff that a private person hasn't read, and that no
     * email has told them of.
     *
     * @param Chat $chat
     * @return list<int>
     */
    public static function forEmail(array $chat, int $profileId): array
    {
        $emailed = $chat['people'][$profileId]['emailed'] ?? 0;

        return array_values(array_filter(
            self::unread($chat, $profileId, static fn (string $notify, bool $isPerson, bool $byStaff): bool => $notify !== self::NOTHING && $isPerson && $byStaff),
            static fn (int $id): bool => $id > $emailed
        ));
    }

    /**
     * Where this person reads private chats: the staff in Chat, a member whose
     * role is private on their own page, a customer in the customer area.
     */
    public function address(int $tenantId, int $profileId, ?int $id = null): string
    {
        if ($this->rule->isStaff($tenantId, $profileId)) {
            return '/chat' . ($id === null ? '' : '?p=' . $id);
        }
        $chat = $id === null ? '' : '?c=' . $id;
        $stmt = $this->db->prepare("SELECT 1 FROM memberships WHERE tenant_id = :tid AND profile_id = :pid AND status = 'active' AND kind = 'member'");
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);
        $handle = $stmt->fetchColumn() === false ? (string) ($this->handle)($tenantId) : '';

        return ($handle === '' ? '/private-chats' : '/@' . rawurlencode($handle) . '/messages') . $chat;
    }

    /**
     * @param Chat $chat
     * @param \Closure(string, bool, bool): bool $wanted given the person's choice, whether they are one of the private people, and whether the staff wrote it
     * @return list<int>
     */
    private static function unread(array $chat, int $profileId, \Closure $wanted): array
    {
        $one = $chat['people'][$profileId] ?? null;
        if ($one === null) {
            return [];
        }
        $out = [];
        foreach ($chat['lines'] as $line) {
            if ($line['id'] > $one['read'] && $line['author'] !== $profileId && $wanted($one['notify'], $one['role'] === PrivateChatRule::PERSON, $line['by_staff'])) {
                $out[] = $line['id'];
            }
        }

        return $out;
    }

    /** @return array{0: int, 1: int} the newest message, and the newest that devices were told of */
    private function marks(int $tenantId, int $id): array
    {
        $stmt = $this->db->prepare(
            "SELECT g.told_message_id, COALESCE((SELECT MAX(m.id) FROM messages m WHERE m.tenant_id = g.tenant_id AND m.conversation_id = g.conversation_id AND m.source = :source), 0) AS newest
               FROM private_chats g JOIN conversations c ON c.id = g.conversation_id AND c.tenant_id = g.tenant_id AND c.kind = 'private'
              WHERE g.tenant_id = :tid AND g.conversation_id = :id"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':source' => PrivateChatLines::WRITTEN]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? [0, 0] : [(int) $row['newest'], (int) $row['told_message_id']];
    }

    /**
     * @param array{0: int, 1: int}|null $between
     * @return list<array{id: int, author: int, by_staff: bool}>
     */
    private function lines(int $tenantId, int $id, ?array $between): array
    {
        $stmt = $this->db->prepare(
            "SELECT m.id, m.author_profile_id, m.chat_meta FROM messages m JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id AND c.kind = 'private'
              WHERE m.tenant_id = :tid AND m.conversation_id = :id AND m.source = :source AND m.deleted_at IS NULL"
            . ($between === null ? '' : ' AND m.created_at > :from AND m.created_at <= :to')
            . ' ORDER BY m.id DESC LIMIT ' . self::LINES
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':source' => PrivateChatLines::WRITTEN]
            + ($between === null ? [] : [':from' => gmdate('Y-m-d H:i:s', $between[0]), ':to' => gmdate('Y-m-d H:i:s', $between[1])]));

        return array_values(array_map(static function (array $row): array {
            $meta = json_decode((string) $row['chat_meta'], true);

            return [
                'id' => (int) $row['id'],
                'author' => (int) ($row['author_profile_id'] ?? 0),
                'by_staff' => (is_array($meta) ? $meta['role'] ?? PrivateChatRule::PERSON : PrivateChatRule::PERSON) !== PrivateChatRule::PERSON,
            ];
        }, $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * @param list<int> $ids
     * @return list<array{profile_id: int, name: string, role: string}> the two of a chat one to one who are still here
     */
    private function two(int $tenantId, array $ids): array
    {
        $stmt = $this->db->prepare('SELECT display_name FROM profiles WHERE id = :id');
        $out = [];
        foreach ($ids as $id) {
            if ($this->rule->isHere($tenantId, $id)) {
                $stmt->execute([':id' => $id]);
                $out[] = ['profile_id' => $id, 'name' => (string) $stmt->fetchColumn(), 'role' => $this->rule->isStaff($tenantId, $id) ? PrivateDirects::STAFF : PrivateChatRule::PERSON];
            }
        }

        return $out;
    }

    /**
     * @param list<array{profile_id: int, name: string, role: string}> $people
     * @return array<int, array{role: string, name: string, read: int, emailed: int, notify: string}>
     */
    private function withChoices(int $tenantId, int $id, array $people): array
    {
        $stmt = $this->db->prepare('SELECT profile_id, last_read_message_id, emailed_message_id, notify FROM private_chat_people WHERE tenant_id = :tid AND conversation_id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $rows = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), null, 'profile_id');
        $out = [];
        foreach ($people as $person) {
            $row = $rows[$person['profile_id']] ?? null;
            $out[$person['profile_id']] = [
                'role' => $person['role'],
                'name' => $person['name'],
                'read' => (int) ($row['last_read_message_id'] ?? 0),
                'emailed' => (int) ($row['emailed_message_id'] ?? 0),
                'notify' => (string) ($row['notify'] ?? self::USUAL),
            ];
        }

        return $out;
    }
}
