<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Notification\Push\Native\NativePush;
use Whity\Core\Notification\QuietHours;

/**
 * A line in a conversation on an order, pushed to the guests' phones (design
 * 45 §9.2, MK10, WHIT-1594).
 *
 * Guests (a customer, another workspace's vendor or courier) are not members
 * of the workspace that owns the conversation, so its notification settings
 * and the web push of its members do not reach them. Their phones do: a
 * phone's token is the person's. Every guest still in the conversation gets
 * the line except its author, unless their own quiet hours cover now. Nothing
 * goes once the conversation is closed. Each push for a conversation carries
 * the same tag, so a new one replaces the last on the phone.
 *
 * Nothing here ever stops a message being posted.
 */
final class ChatGuestPush
{
    private const PREVIEW = 140;

    public function __construct(
        private readonly PDO $db,
        private readonly NativePush $native,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Whether the person has a phone a push can reach now. */
    public function reaches(int $profileId): bool
    {
        return $this->native->reaches($profileId);
    }

    /** @return int how many guests' phones took it */
    public function posted(int $tenantId, int $chatId, ?int $authorProfileId, string $authorName, string $body): int
    {
        $stmt = $this->db->prepare('SELECT h.closed_at, h.link_label, c.subject FROM chats h
            JOIN conversations c ON c.id = h.conversation_id AND c.tenant_id = h.tenant_id
            WHERE h.tenant_id = :tid AND h.conversation_id = :cid');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);
        $chat = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($chat) || $chat['closed_at'] !== null) {
            return 0;
        }
        $stmt = $this->db->prepare('SELECT profile_id, from_tenant_id FROM chat_participants
            WHERE tenant_id = :tid AND conversation_id = :cid AND left_at IS NULL ORDER BY id');
        $stmt->execute([':tid' => $tenantId, ':cid' => $chatId]);
        $from = new ChatGuests($this->db, new ChatRepository($this->db));
        $guests = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $g) {
            if ($g['from_tenant_id'] === null || $from->standsFor((int) $g['profile_id'], (int) $g['from_tenant_id'])) {
                $guests[] = (int) $g['profile_id'];
            }
        }
        if ($guests === []) {
            return 0;
        }

        $title = trim((string) ($chat['link_label'] ?? ''));
        if ($title === '') {
            $title = trim((string) ($chat['subject'] ?? ''));
        }
        $preview = self::preview($body);
        $quiet = new QuietHours($this->db);
        $now = $this->clock !== null ? (int) ($this->clock)() : time();
        $sent = 0;
        foreach ($guests as $profileId) {
            if ($profileId === $authorProfileId) {
                continue;
            }
            try {
                // A guest's own quiet hours; a workspace's paused status is its members' alone.
                if (QuietHours::covers($quiet->of($profileId), $now)) {
                    continue;
                }
                $result = $this->native->toPerson($profileId, [
                    'title' => $title !== '' ? $title : 'Whity',
                    'body' => $authorName !== '' ? $authorName . ': ' . $preview : $preview,
                    'url' => '/conversations/' . $chatId,
                    'tag' => 'conversation' . $chatId,
                    'tenant_id' => $tenantId,
                    'urgent' => false,
                ]);
                $sent += $result['sent'] > 0 ? 1 : 0;
            } catch (\Throwable $e) {
                $this->logger?->warning('[chat] a guest phone push failed', ['tenant_id' => $tenantId, 'chat_id' => $chatId, 'error' => $e->getMessage()]);
            }
        }

        return $sent;
    }

    private static function preview(string $body): string
    {
        $flat = trim((string) preg_replace('/\s+/u', ' ', $body));

        return mb_strlen($flat) > self::PREVIEW ? mb_substr($flat, 0, self::PREVIEW - 1) . '…' : $flat;
    }
}
