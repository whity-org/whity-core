<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

use Closure;
use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Tells the team that a customer wrote (WHIT-2072), whatever way they wrote:
 * email, web chat, the website form or a channel a plugin adds. Until this,
 * a new conversation sat in Messages until somebody happened to look.
 *
 * WHO. The person the conversation is assigned to, when they may still read
 * Messages; else every member who may (`messages:read`). Through the
 * dispatcher, so the workspace's switches and each person's own choices apply:
 * in the Inbox, by push where they have a device on, and by email.
 *
 * WHAT IT SAYS. Only that a message arrived, and where to read it. Never who
 * wrote or what: an email and a lock screen are read by others.
 *
 * NOT TOO OFTEN. A message is no news while an earlier one from the customer, less
 * than {@see self::QUIET_SECONDS} old, still waits for an answer. Once somebody
 * answered (a bot's own words are no answer), the next message is news again, but
 * one conversation gives at most one notice in {@see self::BETWEEN_SECONDS}: a
 * message held back by that is told of afterwards, unless it was answered by then.
 * Email from somebody a conversation was copied to gives none: it may not be the
 * customer. At most {@see self::PER_HOUR} an hour for a workspace, then one that says
 * several arrived, then none until the hour is over: a flood of junk must not
 * become a flood of email.
 *
 * Runs in {@see Jobs\NewMessageNoticeJob}, never while the customer waits.
 */
final class NewMessageNotice
{
    public const TYPE = 'messages.received';
    public const QUIET_SECONDS = 3600;
    public const BETWEEN_SECONDS = 600;
    public const PER_HOUR = 10;

    /**
     * @param Closure(int): list<int> $readers a workspace's members who may read Messages
     * @param Closure(string, array<string, mixed>, array<string, mixed>): ?int $enqueue
     */
    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly Closure $readers,
        private readonly SharedStoreInterface $store,
        private readonly Closure $enqueue,
    ) {
    }

    /**
     * @param bool $later the second look at a message that was held back
     * @return int how many people were told
     */
    public function received(int $tenantId, int $messageId, bool $later = false): int
    {
        $stmt = $this->db->prepare(
            "SELECT m.conversation_id, m.created_at, c.assigned_profile_id,
                    (SELECT MAX(o.created_at) FROM messages o
                      WHERE o.tenant_id = m.tenant_id AND o.conversation_id = m.conversation_id
                        AND o.id < m.id AND o.kind = 'inbound' AND COALESCE(o.source, '') <> :copied
                        AND NOT EXISTS (SELECT 1 FROM messages a
                              WHERE a.tenant_id = o.tenant_id AND a.conversation_id = o.conversation_id AND a.id > o.id AND a.id < m.id
                                AND a.kind = 'outbound' AND a.author_profile_id IS NOT NULL AND a.status NOT IN ('cancelled', 'failed'))) AS waiting_since,
                    (SELECT COUNT(*) FROM messages a
                      WHERE a.tenant_id = m.tenant_id AND a.conversation_id = m.conversation_id AND a.id > m.id
                        AND a.kind = 'outbound' AND a.author_profile_id IS NOT NULL AND a.status NOT IN ('cancelled', 'failed')) AS answers
               FROM messages m
               JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id AND c.kind = 'customer'
              WHERE m.tenant_id = :tid AND m.id = :id AND m.kind = 'inbound' AND COALESCE(m.source, '') <> :copied2"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $messageId, ':copied' => MessageRepository::SOURCE_COPIED, ':copied2' => MessageRepository::SOURCE_COPIED]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || (int) $row['answers'] > 0 || !self::afterQuiet((string) $row['created_at'], $row['waiting_since'])) {
            return 0;
        }

        $people = ($this->readers)($tenantId);
        $assigned = (int) ($row['assigned_profile_id'] ?? 0);
        if (in_array($assigned, $people, true)) {
            $people = [$assigned];
        }
        if ($people === []) {
            return 0;
        }

        $conversationId = (int) $row['conversation_id'];
        if ($this->store->increment('messages:notice:' . $tenantId . ':' . $conversationId, self::BETWEEN_SECONDS) > 1) {
            // Somebody was told of this conversation a moment ago. Look again once, when that is over.
            if (!$later) {
                ($this->enqueue)(
                    MessagingService::NOTICE_JOB,
                    ['tenant_id' => $tenantId, 'message_id' => $messageId, 'later' => true],
                    ['tenant_id' => $tenantId, 'delay' => self::BETWEEN_SECONDS, 'idempotency_key' => 'message-notice:' . $messageId . ':later'],
                );
            }

            return 0;
        }

        $count = $this->store->increment('messages:notice:' . $tenantId, 3600);
        if ($count > self::PER_HOUR + 1) {
            return 0;
        }
        $many = $count === self::PER_HOUR + 1;
        if ($many) {
            // Everybody who may read, whoever this one is assigned to.
            $people = ($this->readers)($tenantId);
        }

        $told = 0;
        foreach ($people as $profileId) {
            try {
                $this->notifications->dispatch($tenantId, $profileId, self::TYPE, [
                    'channels' => ['in_app', 'email'],
                    'subject' => $many ? 'Several customers wrote to you' : 'A customer wrote to you',
                    'body' => $many
                        ? 'Many messages arrived in the last hour. Open Chat to read them. You get no more notices about new messages for up to an hour.'
                        : 'A new message is waiting in Chat. Open it to read and answer.',
                    'data' => [
                        'subjectAr' => $many ? 'كتب إليك عدة عملاء' : 'كتب إليك عميل',
                        'bodyAr' => $many
                            ? 'وصلت رسائل كثيرة خلال الساعة الماضية. افتح المحادثات لقراءتها. لن تصلك إشعارات أخرى عن الرسائل الجديدة لمدة تصل إلى ساعة.'
                            : 'رسالة جديدة بانتظارك في المحادثات. افتحها لتقرأها وترد عليها.',
                        'url' => $many ? '/chat' : '/chat?c=' . $conversationId . '&k=customer',
                        'push_tag' => $many ? 'customers' : 'customer' . $conversationId,
                    ] + ($many ? [] : ['conversation_id' => $conversationId]),
                ]);
                $told++;
            } catch (\Throwable $e) {
                // One person's failure must not stop the rest.
                ScrubbedErrorLog::failure('[messages] telling somebody about a new message failed', $e);
            }
        }

        return $told;
    }

    private static function afterQuiet(string $at, mixed $before): bool
    {
        $now = strtotime($at . ' UTC');
        $last = is_string($before) ? strtotime($before . ' UTC') : false;

        return $now === false || $last === false || $now - $last >= self::QUIET_SECONDS;
    }
}
