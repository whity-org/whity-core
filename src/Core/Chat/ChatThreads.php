<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;

/**
 * The threads a person follows, across their chats (design section 47 §6,
 * WHIT-1498): those they wrote in, those under their own message, those they
 * were mentioned in, and those they chose to follow.
 *
 * A thread is here only while its chat is one they can read, and not archived.
 */
final class ChatThreads
{
    public const PAGE = 20;

    /** How many of the latest replies a thread shows in the list. */
    private const LATEST = 2;

    /** A reply somebody else wrote that the person has not read. */
    private const UNREAD = "SELECT 1 FROM messages u
         WHERE u.tenant_id = t.tenant_id AND u.thread_root_id = t.root_message_id AND u.id > t.last_read_message_id
           AND u.deleted_at IS NULL AND u.status = 'noted'
           AND (u.by_agent = TRUE OR u.author_profile_id IS NULL OR u.author_profile_id <> t.profile_id)";

    public function __construct(private readonly PDO $db, private readonly ChatService $chat, private readonly ChatRepository $repo)
    {
    }

    /** How many followed threads have something new. */
    public function unread(int $tenantId, ChatViewer $viewer): int
    {
        if ($viewer->isAgent()) {
            return 0;
        }
        $stmt = $this->db->prepare('SELECT COUNT(*) ' . self::from() . ' AND EXISTS (' . self::UNREAD . ')');
        $stmt->execute([':tid' => $tenantId, ':me' => $viewer->profileId, ':pid' => $viewer->profileId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The followed threads, latest reply first.
     *
     * @return array{data: list<array<string, mixed>>, more: bool}
     */
    public function list(int $tenantId, ChatViewer $viewer, bool $unreadOnly, ?int $before): array
    {
        if ($viewer->isAgent()) {
            throw new ChatException('Agents have no threads of their own.', 403);
        }
        $latest = 'COALESCE((SELECT MAX(y.id) FROM messages y WHERE y.tenant_id = t.tenant_id AND y.thread_root_id = t.root_message_id), r.id)';
        $stmt = $this->db->prepare(
            "SELECT * FROM (
                SELECT t.root_message_id, t.last_read_message_id, r.conversation_id, me.reads_after_message_id AS floor, {$latest} AS latest_id,
                       (SELECT COUNT(*) FROM (" . self::UNREAD . ') n) AS unread ' . self::from() . '
             ) q WHERE q.latest_id < :before' . ($unreadOnly ? ' AND q.unread > 0' : '') . '
             ORDER BY q.latest_id DESC LIMIT ' . (self::PAGE + 1)
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':me', $viewer->profileId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $viewer->profileId, PDO::PARAM_INT);
        $stmt->bindValue(':before', $before ?? PHP_INT_MAX, PDO::PARAM_INT);
        $stmt->execute();
        $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        $page = array_slice($rows, 0, self::PAGE);

        return ['data' => $this->present($tenantId, $viewer, $page), 'more' => count($rows) > self::PAGE];
    }

    private static function from(): string
    {
        return 'FROM chat_thread_follows t
                JOIN messages r ON r.id = t.root_message_id AND r.tenant_id = t.tenant_id
                ' . ChatSearch::joins('r') . "
               WHERE t.tenant_id = :tid AND t.profile_id = :pid AND t.following = TRUE
                 AND c.kind = 'team' AND h.archived_at IS NULL AND " . ChatSearch::readable('r');
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function present(int $tenantId, ChatViewer $viewer, array $rows): array
    {
        $rootIds = array_map(static fn (array $r): int => (int) $r['root_message_id'], $rows);
        $roots = $this->repo->messagesByIds($tenantId, $rootIds);
        $latest = $this->repo->latestReplies($tenantId, $rootIds, self::LATEST);

        // One chat's messages are presented together: what may be quoted depends on where the person may read from.
        $byChat = [];
        $floors = [];
        foreach ($rows as $r) {
            $chatId = (int) $r['conversation_id'];
            $floors[$chatId] = (int) ($r['floor'] ?? 0);
            $byChat[$chatId] = [...($byChat[$chatId] ?? []), $roots[(int) $r['root_message_id']], ...($latest[(int) $r['root_message_id']] ?? [])];
        }
        $shown = [];
        foreach ($byChat as $chatId => $messages) {
            foreach ($this->chat->presentRows($tenantId, $viewer, $messages, $floors[$chatId]) as $m) {
                $shown[(int) $m['id']] = $m;
            }
        }
        $titles = $this->chat->titles($tenantId, $viewer, array_keys($byChat));

        return array_map(static fn (array $r): array => [
            'root' => $shown[(int) $r['root_message_id']],
            'latest' => array_map(static fn (array $m): array => $shown[(int) $m['id']], $latest[(int) $r['root_message_id']] ?? []),
            'unread' => (int) $r['unread'],
            'cursor' => (int) $r['latest_id'],
            'chat' => $titles[(int) $r['conversation_id']],
        ], $rows);
    }
}
