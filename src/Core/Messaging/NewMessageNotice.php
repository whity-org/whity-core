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
 * NOT TOO OFTEN. Once for a conversation that has been quiet for
 * {@see self::QUIET_SECONDS}, so a chat going back and forth is one notice. At
 * most {@see self::PER_HOUR} an hour for a workspace, then one that says
 * several arrived, then none until the hour is over: a flood of junk must not
 * become a flood of email.
 *
 * Runs in {@see Jobs\NewMessageNoticeJob}, never while the customer waits.
 */
final class NewMessageNotice
{
    public const TYPE = 'messages.received';
    public const QUIET_SECONDS = 3600;
    public const PER_HOUR = 10;

    /** @param Closure(int): list<int> $readers a workspace's members who may read Messages */
    public function __construct(
        private readonly PDO $db,
        private readonly NotificationDispatcher $notifications,
        private readonly Closure $readers,
        private readonly SharedStoreInterface $store,
    ) {
    }

    /** @return int how many people were told */
    public function received(int $tenantId, int $messageId): int
    {
        $stmt = $this->db->prepare(
            "SELECT m.conversation_id, m.created_at, c.assigned_profile_id,
                    (SELECT MAX(o.created_at) FROM messages o
                      WHERE o.tenant_id = m.tenant_id AND o.conversation_id = m.conversation_id
                        AND o.id < m.id AND o.kind <> 'note') AS before_at
               FROM messages m
               JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id AND c.kind = 'customer'
              WHERE m.tenant_id = :tid AND m.id = :id AND m.kind = 'inbound'"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $messageId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || !self::afterQuiet((string) $row['created_at'], $row['before_at'])) {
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

        $count = $this->store->increment('messages:notice:' . $tenantId, 3600);
        if ($count > self::PER_HOUR + 1) {
            return 0;
        }
        $many = $count === self::PER_HOUR + 1;
        if ($many) {
            // Everybody who may read, whoever this one is assigned to.
            $people = ($this->readers)($tenantId);
        }
        $conversationId = (int) $row['conversation_id'];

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
