<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;

/**
 * What groups and one to one do the same way with the lines of a private chat.
 * It asks nobody whether they may: {@see PrivateGroups} and
 * {@see PrivateDirects} do that first.
 */
final class PrivateChatLines
{
    /** `source` of a line somebody wrote, and of one that says what changed. */
    public const WRITTEN = 'chat.private';
    public const SAID = 'chat.private_event';

    public const PAGE = 50;

    public function __construct(private readonly PDO $db, private readonly ChatRepository $repo)
    {
    }

    /** @return list<array<string, mixed>> */
    public function page(int $tenantId, int $id, ?int $after, ?int $before, int $limit): array
    {
        return $this->repo->messages($tenantId, $id, 0, $after, $before, max(1, min(self::PAGE, $limit)));
    }

    /**
     * Write a line, and read up to it. The same `client_id` again answers the
     * line that is already there.
     *
     * @param string $role what they are in this chat now; kept with the line, so it stays true after they leave
     * @return array<string, mixed> the line
     */
    public function write(int $tenantId, int $id, int $me, string $role, string $body, ?string $clientId, ?int $quotes = null): array
    {
        $body = trim($body);
        if ($body === '') {
            throw new ChatException('The message is empty.');
        }
        if (mb_strlen($body) > ChatService::MAX_BODY) {
            throw new ChatException('The message is too long (' . ChatService::MAX_BODY . ' characters at most).');
        }
        $clientId = $clientId !== null && preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $clientId) === 1 ? $clientId : null;
        $messageId = $clientId === null ? null : $this->repo->sentBefore($tenantId, $id, $me, $clientId);
        $messageId ??= $this->repo->insertMessage($tenantId, $id, $me, false, self::WRITTEN, $body, ['role' => $role], replyTo: $quotes, clientId: $clientId)
            ?? $this->repo->sentBefore($tenantId, $id, $me, (string) $clientId);
        $line = $messageId === null ? null : ($this->repo->messagesByIds($tenantId, [$messageId])[$messageId] ?? null);
        if ($messageId === null || $line === null) {
            throw new ChatException('That did not work. Please try again.', 409);
        }
        $this->mark($tenantId, $id, $me, $messageId);

        return $line;
    }

    public function say(int $tenantId, int $id, string $event, string $text): void
    {
        $this->repo->insertMessage($tenantId, $id, null, false, self::SAID, $text, ['event' => $event]);
    }

    /** Never past the last line, so a wrong number can't hide what comes next. */
    public function read(int $tenantId, int $id, int $me, int $messageId): void
    {
        $this->mark($tenantId, $id, $me, min($messageId, $this->repo->maxMessageId($tenantId, $id)));
    }

    public function unread(int $tenantId, int $id, int $me): int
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

    public static function iso(string $at): string
    {
        $ts = strtotime($at . ' UTC');

        return $ts === false ? $at : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    private function mark(int $tenantId, int $id, int $me, int $messageId): void
    {
        $this->db->prepare(
            'INSERT INTO private_chat_people (conversation_id, profile_id, tenant_id, last_read_message_id) VALUES (:id, :me, :tid, :mid)
             ON CONFLICT (conversation_id, profile_id) DO UPDATE SET last_read_message_id = excluded.last_read_message_id
              WHERE private_chat_people.last_read_message_id < excluded.last_read_message_id'
        )->execute([':id' => $id, ':me' => $me, ':tid' => $tenantId, ':mid' => max(0, $messageId)]);
    }
}
