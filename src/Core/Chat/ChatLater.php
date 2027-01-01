<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Db\DbBool;
use Whity\Core\Notification\NotificationDispatcher;

/**
 * What a person puts off in team chat (design section 47 §6, WHIT-1500):
 * messages saved for later, with a reminder when they want one, reminders in
 * their own words (`/remind`, WHIT-1503), messages that go out at a time they
 * chose, and drafts, the same on every device.
 *
 * All of it is theirs alone: nobody else in the chat can tell.
 *
 * `schedule:run` asks every minute whether anything is due and then queues
 * {@see ChatLaterJob}. A reminder is a notice in the Inbox, which a push
 * follows. A message goes out as if its author pressed Send, with the chat's
 * rules as they are then; if it can't, it stays in the list with the reason
 * and its author is told.
 */
final class ChatLater
{
    public const TYPE_REMINDER = 'chat.reminder';
    public const TYPE_NOT_SENT = 'chat.not_sent';

    public const MAX_SAVED = 300;
    public const MAX_SCHEDULED = 100;
    public const MAX_REMINDERS = 100;
    /** Characters in a reminder. */
    public const MAX_REMINDER = 500;
    public const MAX_DRAFTS = 100;

    private const PREVIEW = 140;

    /** At most this many of each a run; the next minute takes the rest. */
    private const BATCH = 200;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatService $chat,
        private readonly ?NotificationDispatcher $notices = null,
        private readonly ?LoggerInterface $logger = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * What the chat list needs on every screen: the reminders that came, which
     * messages are saved, and the drafts.
     *
     * @return array{due: int, not_sent: int, saved: list<array{message_id: int, remind_at: string|null}>, drafts: list<array<string, mixed>>}
     */
    public function summary(int $tenantId, ChatViewer $viewer): array
    {
        if ($viewer->isAgent()) {
            return ['due' => 0, 'not_sent' => 0, 'saved' => [], 'drafts' => []];
        }
        $saved = [];
        $due = 0;
        foreach ($this->savedRows($tenantId, $viewer) as $row) {
            $saved[] = ['message_id' => (int) $row['message_id'], 'remind_at' => $row['reminded_at'] === null ? self::iso($row['remind_at']) : null];
            $due += $row['reminded_at'] !== null ? 1 : 0;
        }
        $came = $this->db->prepare('SELECT COUNT(*) FROM chat_reminders WHERE tenant_id = :tid AND profile_id = :pid AND reminded_at IS NOT NULL');
        $came->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);
        $due += (int) $came->fetchColumn();
        $failed = $this->db->prepare('SELECT COUNT(*) FROM chat_scheduled WHERE tenant_id = :tid AND profile_id = :pid AND failed_reason IS NOT NULL');
        $failed->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);

        return ['due' => $due, 'not_sent' => (int) $failed->fetchColumn(), 'saved' => $saved, 'drafts' => $this->drafts($tenantId, $viewer)];
    }

    /**
     * Everything put off: reminders that came first, then the newest saved;
     * scheduled messages by when they go.
     *
     * @return array{reminders: list<array<string, mixed>>, saved: list<array<string, mixed>>, scheduled: list<array<string, mixed>>, drafts: list<array<string, mixed>>}
     */
    public function all(int $tenantId, ChatViewer $viewer): array
    {
        self::personOnly($viewer);

        return ['reminders' => $this->reminders($tenantId, $viewer), 'saved' => $this->saved($tenantId, $viewer), 'scheduled' => $this->scheduled($tenantId, $viewer), 'drafts' => $this->titled($tenantId, $viewer, $this->drafts($tenantId, $viewer))];
    }

    // ── Saved messages and reminders ─────────────────────────────────────────

    /** Keep a message for later; with a time, be reminded of it then. */
    public function save(int $tenantId, ChatViewer $viewer, int $messageId, ?string $remindAt): void
    {
        self::personOnly($viewer);
        $message = $this->chat->readable($tenantId, $viewer, $messageId);
        if ($message['deleted_at'] !== null) {
            throw new ChatException('This message was deleted.', reason: 'message_deleted');
        }
        $at = $remindAt !== null ? $this->later($remindAt) : null;
        $count = $this->db->prepare('SELECT COUNT(*) FROM chat_saved WHERE tenant_id = :tid AND profile_id = :pid AND message_id <> :mid');
        $count->execute([':tid' => $tenantId, ':pid' => $viewer->profileId, ':mid' => $messageId]);
        if ((int) $count->fetchColumn() >= self::MAX_SAVED) {
            throw new ChatException('You can keep up to ' . self::MAX_SAVED . ' messages for later. Mark some as done first.', reason: 'later_full', values: ['max' => self::MAX_SAVED]);
        }
        $this->db->prepare(
            'INSERT INTO chat_saved (tenant_id, profile_id, message_id, remind_at, created_at) VALUES (:tid, :pid, :mid, :at, :now)
             ON CONFLICT (tenant_id, profile_id, message_id) DO UPDATE SET remind_at = excluded.remind_at, reminded_at = NULL'
        )->execute([':tid' => $tenantId, ':pid' => $viewer->profileId, ':mid' => $messageId, ':at' => $at, ':now' => $this->stamp()]);
    }

    /** Done with it: it leaves the list, and a reminder not sent yet never comes. */
    public function done(int $tenantId, ChatViewer $viewer, int $messageId): void
    {
        self::personOnly($viewer);
        $this->db->prepare('DELETE FROM chat_saved WHERE tenant_id = :tid AND profile_id = :pid AND message_id = :mid')
            ->execute([':tid' => $tenantId, ':pid' => $viewer->profileId, ':mid' => $messageId]);
    }

    /** @return list<array<string, mixed>> */
    private function saved(int $tenantId, ChatViewer $viewer): array
    {
        $rows = $this->savedRows($tenantId, $viewer);
        $messages = $this->chat->repository()->messagesByIds($tenantId, array_map(static fn (array $r): int => (int) $r['message_id'], $rows));
        $byChat = [];
        $floors = [];
        foreach ($rows as $r) {
            $byChat[(int) $r['conversation_id']][] = $messages[(int) $r['message_id']];
            $floors[(int) $r['conversation_id']] = (int) ($r['floor'] ?? 0);
        }
        $shown = [];
        foreach ($byChat as $chatId => $its) {
            foreach ($this->chat->presentRows($tenantId, $viewer, $its, $floors[$chatId]) as $m) {
                $shown[(int) $m['id']] = $m;
            }
        }
        $titles = $this->chat->titles($tenantId, $viewer, array_keys($byChat));

        return array_map(static fn (array $r): array => [
            'message' => $shown[(int) $r['message_id']],
            'chat' => $titles[(int) $r['conversation_id']],
            'remind_at' => $r['reminded_at'] === null ? self::iso($r['remind_at']) : null,
            'reminded_at' => self::iso($r['reminded_at']),
            'saved_at' => self::iso($r['created_at']),
        ], $rows);
    }

    /**
     * Only those in chats the person can still read.
     *
     * @return list<array<string, mixed>>
     */
    private function savedRows(int $tenantId, ChatViewer $viewer): array
    {
        $stmt = $this->db->prepare(
            'SELECT s.message_id, s.remind_at, s.reminded_at, s.created_at, r.conversation_id, me.reads_after_message_id AS floor
               FROM chat_saved s
               JOIN messages r ON r.id = s.message_id AND r.tenant_id = s.tenant_id
               ' . ChatSearch::joins('r') . "
              WHERE s.tenant_id = :tid AND s.profile_id = :pid AND c.kind = 'team' AND r.deleted_at IS NULL AND " . ChatSearch::readable('r') . '
              ORDER BY CASE WHEN s.reminded_at IS NULL THEN 1 ELSE 0 END, s.reminded_at DESC, s.created_at DESC, s.id DESC
              LIMIT ' . self::MAX_SAVED
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $viewer->profileId, ':me' => $viewer->profileId]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    // ── Reminders in one's own words ─────────────────────────────────────────

    /** @return int the reminder's id */
    public function addReminder(int $tenantId, ChatViewer $viewer, int $chatId, string $body, string $at): int
    {
        self::personOnly($viewer);
        $this->chat->assertMember($tenantId, $viewer, $chatId);
        $body = trim($body);
        if ($body === '') {
            throw new ChatException('Write what to be reminded of.', reason: 'reminder_empty');
        }
        if (mb_strlen($body) > self::MAX_REMINDER) {
            throw new ChatException('The reminder is too long (' . self::MAX_REMINDER . ' characters at most).', reason: 'reminder_long', values: ['max' => self::MAX_REMINDER]);
        }
        $when = $this->later($at);
        $count = $this->db->prepare('SELECT COUNT(*) FROM chat_reminders WHERE tenant_id = :tid AND profile_id = :pid');
        $count->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);
        if ((int) $count->fetchColumn() >= self::MAX_REMINDERS) {
            throw new ChatException('You can have up to ' . self::MAX_REMINDERS . ' reminders. Mark some as done first.', reason: 'reminders_full', values: ['max' => self::MAX_REMINDERS]);
        }
        $stmt = $this->db->prepare('INSERT INTO chat_reminders (tenant_id, profile_id, conversation_id, body, remind_at, created_at) VALUES (:tid, :pid, :cid, :body, :at, :now) RETURNING id');
        $stmt->execute([':tid' => $tenantId, ':pid' => $viewer->profileId, ':cid' => $chatId, ':body' => $body, ':at' => $when, ':now' => $this->stamp()]);

        return (int) $stmt->fetchColumn();
    }

    /** Another time; one that came already comes again then. */
    public function moveReminder(int $tenantId, ChatViewer $viewer, int $id, string $at): void
    {
        self::personOnly($viewer);
        $stmt = $this->db->prepare('UPDATE chat_reminders SET remind_at = :at, reminded_at = NULL WHERE tenant_id = :tid AND profile_id = :pid AND id = :id');
        $stmt->execute([':at' => $this->later($at), ':tid' => $tenantId, ':pid' => $viewer->profileId, ':id' => $id]);
        if ($stmt->rowCount() === 0) {
            throw new ChatException('This reminder is not there any more.', 404, reason: 'reminder_gone');
        }
    }

    public function reminderDone(int $tenantId, ChatViewer $viewer, int $id): void
    {
        self::personOnly($viewer);
        $this->db->prepare('DELETE FROM chat_reminders WHERE tenant_id = :tid AND profile_id = :pid AND id = :id')
            ->execute([':tid' => $tenantId, ':pid' => $viewer->profileId, ':id' => $id]);
    }

    /**
     * Those that came first, then the soonest. `chat` is where it was written,
     * while the person is still in it.
     *
     * @return list<array<string, mixed>>
     */
    private function reminders(int $tenantId, ChatViewer $viewer): array
    {
        $stmt = $this->db->prepare(
            'SELECT r.id, r.body, r.remind_at, r.reminded_at,
                    (SELECT MAX(m.conversation_id) FROM chat_members m WHERE m.tenant_id = r.tenant_id AND m.conversation_id = r.conversation_id
                        AND m.profile_id = r.profile_id AND m.removed_at IS NULL' . ChatAudience::memberStays('m') . ') AS chat_id
               FROM chat_reminders r
              WHERE r.tenant_id = :tid AND r.profile_id = :pid
              ORDER BY CASE WHEN r.reminded_at IS NULL THEN 1 ELSE 0 END, r.remind_at, r.id'
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);
        $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        $titles = $this->chat->titles($tenantId, $viewer, array_values(array_unique(array_filter(array_map(static fn (array $r): int => (int) $r['chat_id'], $rows)))));

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'body' => (string) $r['body'],
            'chat' => $titles[(int) $r['chat_id']] ?? null,
            'remind_at' => $r['reminded_at'] === null ? self::iso($r['remind_at']) : null,
            'reminded_at' => self::iso($r['reminded_at']),
        ], $rows);
    }

    // ── Send later ───────────────────────────────────────────────────────────

    /**
     * @param list<mixed> $mentions
     * @param list<int>   $attachmentIds files uploaded to the chat and not sent yet
     * @return int the scheduled message's id
     */
    public function schedule(int $tenantId, ChatViewer $viewer, int $chatId, string $body, array $mentions, ?int $threadRoot, bool $alsoToChat, array $attachmentIds, string $at): int
    {
        self::personOnly($viewer);
        $body = trim($body);
        $this->chat->assertCanSend($tenantId, $viewer, $chatId, $body, $threadRoot, $alsoToChat, $attachmentIds);
        $when = $this->later($at);
        $count = $this->db->prepare('SELECT COUNT(*) FROM chat_scheduled WHERE tenant_id = :tid AND profile_id = :pid');
        $count->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);
        if ((int) $count->fetchColumn() >= self::MAX_SCHEDULED) {
            throw new ChatException('You can have up to ' . self::MAX_SCHEDULED . ' messages waiting to be sent.', reason: 'scheduled_full', values: ['max' => self::MAX_SCHEDULED]);
        }
        $stmt = $this->db->prepare(
            'INSERT INTO chat_scheduled (tenant_id, profile_id, conversation_id, thread_root_id, also_to_chat, body, mentions, attachments, send_at, created_at)
             VALUES (:tid, :pid, :cid, :root, :also, :body, :mentions, :files, :at, :now) RETURNING id'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $viewer->profileId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $chatId, PDO::PARAM_INT);
        $stmt->bindValue(':root', $threadRoot, $threadRoot === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':also', $threadRoot !== null && $alsoToChat, PDO::PARAM_BOOL);
        $stmt->bindValue(':body', $body);
        $stmt->bindValue(':mentions', self::encode(self::mentions($mentions)));
        $stmt->bindValue(':files', self::encode($attachmentIds));
        $stmt->bindValue(':at', $when);
        $stmt->bindValue(':now', $this->stamp());
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** Change its words or its time. One that could not be sent is tried again at the new time. */
    public function reschedule(int $tenantId, ChatViewer $viewer, int $id, ?string $body, ?string $at): void
    {
        $row = $this->own($tenantId, $viewer, $id);
        $body = $body !== null ? trim($body) : (string) $row['body'];
        if ($body === '' && self::decode($row['attachments']) === []) {
            throw new ChatException('The message is empty.', reason: 'message_empty');
        }
        if (mb_strlen($body) > ChatService::MAX_BODY) {
            throw new ChatException('The message is too long (' . ChatService::MAX_BODY . ' characters at most).', reason: 'message_too_long', values: ['max' => ChatService::MAX_BODY]);
        }
        $this->db->prepare('UPDATE chat_scheduled SET body = :body, send_at = :at, failed_reason = :failed WHERE tenant_id = :tid AND id = :id')->execute([
            ':body' => $body,
            ':at' => $at !== null ? $this->later($at) : $row['send_at'],
            ':failed' => $at !== null ? null : $row['failed_reason'],
            ':tid' => $tenantId,
            ':id' => $id,
        ]);
    }

    /** Don't send it. */
    public function cancel(int $tenantId, ChatViewer $viewer, int $id): void
    {
        $this->own($tenantId, $viewer, $id);
        $this->drop($tenantId, $id);
    }

    /** @return array<string, mixed> the message */
    public function sendNow(int $tenantId, ChatViewer $viewer, int $id): array
    {
        $message = $this->post($this->own($tenantId, $viewer, $id));
        $this->drop($tenantId, $id);

        return $message;
    }

    /** @return list<array<string, mixed>> */
    private function scheduled(int $tenantId, ChatViewer $viewer): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, conversation_id, thread_root_id, body, mentions, attachments, send_at, failed_reason FROM chat_scheduled
              WHERE tenant_id = :tid AND profile_id = :pid ORDER BY CASE WHEN failed_reason IS NULL THEN 1 ELSE 0 END, send_at, id'
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);

        return $this->titled($tenantId, $viewer, array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'chat_id' => (int) $r['conversation_id'],
            'thread_root' => $r['thread_root_id'] !== null ? (int) $r['thread_root_id'] : null,
            'body' => (string) $r['body'],
            'files' => count(self::decode($r['attachments'])),
            'send_at' => self::iso($r['send_at']),
            'not_sent' => $r['failed_reason'] !== null ? (string) $r['failed_reason'] : null,
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC))));
    }

    /** @return array<string, mixed> */
    private function own(int $tenantId, ChatViewer $viewer, int $id): array
    {
        self::personOnly($viewer);
        $stmt = $this->db->prepare('SELECT * FROM chat_scheduled WHERE tenant_id = :tid AND id = :id AND profile_id = :pid');
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':pid' => $viewer->profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new ChatException('This message was already sent or deleted.', 404, reason: 'already_sent');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function post(array $row): array
    {
        // The client id makes a second try return the message already there.
        return $this->chat->post(
            (int) $row['tenant_id'],
            ChatViewer::person((int) $row['profile_id']),
            (int) $row['conversation_id'],
            (string) $row['body'],
            self::decode($row['mentions']),
            threadRoot: $row['thread_root_id'] !== null ? (int) $row['thread_root_id'] : null,
            alsoToChat: DbBool::of($row['also_to_chat']),
            attachmentIds: array_values(array_filter(self::decode($row['attachments']), 'is_int')),
            clientId: 'scheduled-' . (int) $row['id'],
            reads: false,
        );
    }

    private function drop(int $tenantId, int $id): void
    {
        $this->db->prepare('DELETE FROM chat_scheduled WHERE tenant_id = :tid AND id = :id')->execute([':tid' => $tenantId, ':id' => $id]);
    }

    // ── Drafts ───────────────────────────────────────────────────────────────

    /**
     * Keep what someone is writing in a chat, or in a thread of it. Empty words
     * remove it.
     *
     * @param list<mixed> $mentions
     */
    public function draft(int $tenantId, ChatViewer $viewer, int $chatId, ?int $threadRoot, string $body, array $mentions): void
    {
        self::personOnly($viewer);
        $key = [':tid' => $tenantId, ':pid' => $viewer->profileId, ':cid' => $chatId, ':root' => $threadRoot ?? 0];
        if (trim($body) === '') {
            $this->db->prepare('DELETE FROM chat_drafts WHERE tenant_id = :tid AND profile_id = :pid AND conversation_id = :cid AND thread_root_id = :root')->execute($key);

            return;
        }
        $this->chat->assertMember($tenantId, $viewer, $chatId);
        if ($threadRoot !== null && (int) $this->chat->readable($tenantId, $viewer, $threadRoot)['conversation_id'] !== $chatId) {
            throw ChatException::notFound();
        }
        $this->db->prepare(
            'INSERT INTO chat_drafts (tenant_id, profile_id, conversation_id, thread_root_id, body, mentions, updated_at)
             VALUES (:tid, :pid, :cid, :root, :body, :mentions, :now)
             ON CONFLICT (tenant_id, profile_id, conversation_id, thread_root_id)
             DO UPDATE SET body = excluded.body, mentions = excluded.mentions, updated_at = excluded.updated_at'
        )->execute($key + [
            ':body' => mb_substr($body, 0, ChatService::MAX_BODY),
            ':mentions' => self::encode(self::mentions($mentions)),
            ':now' => $this->stamp(),
        ]);
    }

    /**
     * Those in chats the person is still in, newest first.
     *
     * @return list<array<string, mixed>>
     */
    private function drafts(int $tenantId, ChatViewer $viewer): array
    {
        $stmt = $this->db->prepare(
            'SELECT d.conversation_id, d.thread_root_id, d.body, d.mentions, d.updated_at FROM chat_drafts d
              WHERE d.tenant_id = :tid AND d.profile_id = :pid
                AND EXISTS (SELECT 1 FROM chat_members m WHERE m.tenant_id = d.tenant_id AND m.conversation_id = d.conversation_id
                               AND m.profile_id = d.profile_id AND m.removed_at IS NULL' . ChatAudience::memberStays('m') . ')
              ORDER BY d.updated_at DESC, d.conversation_id DESC LIMIT ' . self::MAX_DRAFTS
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $viewer->profileId]);

        return array_map(static fn (array $r): array => [
            'chat_id' => (int) $r['conversation_id'],
            'thread_root' => (int) $r['thread_root_id'] > 0 ? (int) $r['thread_root_id'] : null,
            'body' => (string) $r['body'],
            'mentions' => self::decode($r['mentions']),
            'updated_at' => self::iso($r['updated_at']),
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    // ── When the time comes ──────────────────────────────────────────────────

    /** Whether {@see run()} has something to do; asked every minute, for every workspace at once. */
    public static function anythingDue(PDO $db, ?int $now = null): bool
    {
        $at = gmdate('Y-m-d H:i:s', $now ?? time());
        // @tenant-guard-ignore: the minute check finds what is due in every workspace; it answers only yes or no
        foreach ([
            'SELECT 1 FROM chat_saved WHERE reminded_at IS NULL AND remind_at <= :now LIMIT 1',
            'SELECT 1 FROM chat_reminders WHERE reminded_at IS NULL AND remind_at <= :now LIMIT 1',
            'SELECT 1 FROM chat_scheduled WHERE failed_reason IS NULL AND send_at <= :now LIMIT 1',
        ] as $sql) {
            $stmt = $db->prepare($sql);
            $stmt->execute([':now' => $at]);
            if ($stmt->fetchColumn() !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * What is due in every workspace; each row is handled in its own.
     *
     * @return array{reminded: int, sent: int, not_sent: int}
     */
    public function run(): array
    {
        $out = ['reminded' => 0, 'sent' => 0, 'not_sent' => 0];
        // @tenant-guard-ignore: the minute check finds what is due in every workspace; each row is then handled with its own tenant_id
        $due = $this->db->prepare('SELECT * FROM chat_saved WHERE reminded_at IS NULL AND remind_at <= :now ORDER BY remind_at, id LIMIT ' . self::BATCH);
        $due->execute([':now' => $this->stamp()]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $out['reminded'] += $this->remind($row) ? 1 : 0;
            } catch (\Throwable $e) {
                $this->logger?->error('[chat] a reminder failed', ['id' => (int) $row['id'], 'error' => $e->getMessage()]);
            }
        }
        // @tenant-guard-ignore: the minute check finds what is due in every workspace; each row is then handled with its own tenant_id
        $due = $this->db->prepare('SELECT * FROM chat_reminders WHERE reminded_at IS NULL AND remind_at <= :now ORDER BY remind_at, id LIMIT ' . self::BATCH);
        $due->execute([':now' => $this->stamp()]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $out['reminded'] += $this->remindOwnWords($row) ? 1 : 0;
            } catch (\Throwable $e) {
                $this->logger?->error('[chat] a reminder failed', ['id' => (int) $row['id'], 'error' => $e->getMessage()]);
            }
        }
        // @tenant-guard-ignore: the minute check finds what is due in every workspace; each row is then handled with its own tenant_id
        $due = $this->db->prepare('SELECT * FROM chat_scheduled WHERE failed_reason IS NULL AND send_at <= :now ORDER BY send_at, id LIMIT ' . self::BATCH);
        $due->execute([':now' => $this->stamp()]);
        foreach ($due->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $sent = $this->send((int) $row['tenant_id'], (int) $row['profile_id'], (int) $row['id']);
                if ($sent !== null) {
                    $out[$sent ? 'sent' : 'not_sent']++;
                }
            } catch (\Throwable $e) {
                // Still due, so the next minute tries again.
                $this->logger?->error('[chat] a scheduled message failed', ['id' => (int) $row['id'], 'error' => $e->getMessage()]);
            }
        }

        return $out;
    }

    /** @param array<string, mixed> $row */
    private function remind(array $row): bool
    {
        $tenantId = (int) $row['tenant_id'];
        $profileId = (int) $row['profile_id'];
        // Claimed first, so two workers never remind twice.
        $claim = $this->db->prepare('UPDATE chat_saved SET reminded_at = :now WHERE tenant_id = :tid AND id = :id AND reminded_at IS NULL AND remind_at = :at');
        $claim->execute([':now' => $this->stamp(), ':tid' => $tenantId, ':id' => (int) $row['id'], ':at' => $row['remind_at']]);
        if ($claim->rowCount() === 0 || !$this->chat->repository()->isStaff($tenantId, $profileId)) {
            return false;
        }
        $viewer = ChatViewer::person($profileId);
        try {
            $message = $this->chat->readable($tenantId, $viewer, (int) $row['message_id']);
        } catch (ChatException) {
            // No longer in that chat.
            return false;
        }
        if ($message['deleted_at'] !== null) {
            return false;
        }
        $author = $this->chat->presentRows($tenantId, $viewer, [$message], 0)[0]['author'] ?? null;
        $name = is_array($author) ? (string) ($author['name'] ?? '') : '';
        $mine = !DbBool::of($message['by_agent']) && (int) ($message['author_profile_id'] ?? 0) === $profileId;
        [$subject, $subjectAr] = match (true) {
            $mine => ['Reminder: your message', 'تذكير: رسالتك'],
            $name !== '' => ["Reminder: a message from {$name}", "تذكير: رسالة من {$name}"],
            default => ['Reminder: a message', 'تذكير: رسالة'],
        };
        $chatId = (int) $message['conversation_id'];
        $url = '/chat?c=' . $chatId . '&m=' . (int) $message['id'] . ($message['thread_root_id'] !== null ? '&t=' . (int) $message['thread_root_id'] : '');
        $this->tell($tenantId, $profileId, self::TYPE_REMINDER, $subject, $subjectAr, (string) $message['body_text'], $url, $chatId);

        return true;
    }

    /** @param array<string, mixed> $row */
    private function remindOwnWords(array $row): bool
    {
        $tenantId = (int) $row['tenant_id'];
        $profileId = (int) $row['profile_id'];
        // Claimed first, so two workers never remind twice.
        $claim = $this->db->prepare('UPDATE chat_reminders SET reminded_at = :now WHERE tenant_id = :tid AND id = :id AND reminded_at IS NULL AND remind_at = :at');
        $claim->execute([':now' => $this->stamp(), ':tid' => $tenantId, ':id' => (int) $row['id'], ':at' => $row['remind_at']]);
        if ($claim->rowCount() === 0 || !$this->chat->repository()->isStaff($tenantId, $profileId)) {
            return false;
        }
        $this->tell($tenantId, $profileId, self::TYPE_REMINDER, 'Reminder', 'تذكير', (string) $row['body'], '/chat?view=later', (int) $row['conversation_id']);

        return true;
    }

    /** Whether it went out; null when there is nothing to send any more. */
    private function send(int $tenantId, int $profileId, int $id): ?bool
    {
        if (!$this->chat->repository()->isStaff($tenantId, $profileId)) {
            // They left the workspace: nothing goes out in their name. Somebody
            // suspended may come back, so theirs waits as not sent and only they
            // send it then (WHIT-2113).
            if (!$this->isSuspended($tenantId, $profileId)) {
                $this->drop($tenantId, $id);

                return null;
            }
            $this->db->prepare('UPDATE chat_scheduled SET failed_reason = :why WHERE tenant_id = :tid AND id = :id')
                ->execute([':why' => 'Your access was paused when this was due.', ':tid' => $tenantId, ':id' => $id]);

            return false;
        }
        try {
            // Read again: it may have been moved or deleted meanwhile.
            $row = $this->own($tenantId, ChatViewer::person($profileId), $id);
        } catch (ChatException) {
            return null;
        }
        if (strtotime($row['send_at'] . ' UTC') > $this->now()) {
            return null;
        }
        try {
            $this->post($row);
            $this->drop($tenantId, $id);

            return true;
        } catch (ChatException $e) {
            $this->db->prepare('UPDATE chat_scheduled SET failed_reason = :why WHERE tenant_id = :tid AND id = :id')
                ->execute([':why' => $e->status() === 404 ? 'You are no longer in this chat.' : $e->plain(), ':tid' => $tenantId, ':id' => $id]);
            $this->tell($tenantId, $profileId, self::TYPE_NOT_SENT, 'Your message was not sent', 'لم تُرسل رسالتك', (string) $row['body'], '/chat?view=later&show=scheduled', (int) $row['conversation_id']);

            return false;
        }
    }

    /** Not somebody whose registration was turned down: that is stored as suspended too. */
    private function isSuspended(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM memberships WHERE tenant_id = :tid AND profile_id = :pid AND kind = 'member' AND status = 'suspended' AND rejected_at IS NULL LIMIT 1"
        );
        $stmt->execute([':tid' => $tenantId, ':pid' => $profileId]);

        return $stmt->fetchColumn() !== false;
    }

    private function tell(int $tenantId, int $profileId, string $type, string $subject, string $subjectAr, string $body, string $url, int $chatId): void
    {
        $line = trim((string) preg_replace('/\s+/u', ' ', $body));
        $line = mb_strlen($line) <= self::PREVIEW ? $line : rtrim(mb_substr($line, 0, self::PREVIEW - 1)) . '…';
        try {
            $this->notices?->dispatch($tenantId, $profileId, $type, [
                'channels' => ['in_app'],
                'subject' => $subject,
                'body' => $line,
                'data' => ['subjectAr' => $subjectAr, 'bodyAr' => $line, 'url' => $url, 'chat_id' => $chatId],
            ]);
        } catch (\Throwable $e) {
            $this->logger?->warning('[chat] could not tell someone about a message put off', ['type' => $type, 'error' => $e->getMessage()]);
        }
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /**
     * @param list<array<string, mixed>> $rows each with a `chat_id`
     * @return list<array<string, mixed>> each with its `chat`
     */
    private function titled(int $tenantId, ChatViewer $viewer, array $rows): array
    {
        $titles = $this->chat->titles($tenantId, $viewer, array_values(array_unique(array_map(static fn (array $r): int => (int) $r['chat_id'], $rows))));

        return array_map(static fn (array $r): array => $r + ['chat' => $titles[(int) $r['chat_id']]], $rows);
    }

    /** A time still to come, within a year, as the database keeps it. */
    private function later(string $at): string
    {
        $ts = preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d/', $at) === 1 ? strtotime($at) : false;
        if ($ts === false || $ts <= $this->now() || $ts > $this->now() + 366 * 86400) {
            throw new ChatException('Choose a later time, within a year.', reason: 'later_time');
        }

        return gmdate('Y-m-d H:i:s', $ts);
    }

    /**
     * Who the words name, as the message box had them. Sending checks them.
     *
     * @param list<mixed> $mentions
     * @return list<array{type: string, id: int, name: string}>
     */
    private static function mentions(array $mentions): array
    {
        $kept = [];
        foreach (array_slice($mentions, 0, 20) as $m) {
            if (is_array($m) && in_array($m['type'] ?? null, ['person', 'agent', 'everyone', 'channel'], true) && is_int($m['id'] ?? null)) {
                $kept[] = ['type' => $m['type'], 'id' => $m['id'], 'name' => is_string($m['name'] ?? null) ? mb_substr($m['name'], 0, 200) : ''];
            }
        }

        return $kept;
    }

    /** @param list<mixed> $list */
    private static function encode(array $list): ?string
    {
        return $list === [] ? null : json_encode($list, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** @return list<mixed> */
    private static function decode(mixed $json): array
    {
        $list = is_string($json) ? json_decode($json, true) : null;

        return is_array($list) ? array_values($list) : [];
    }

    private static function personOnly(ChatViewer $viewer): void
    {
        if ($viewer->isAgent()) {
            throw new ChatException('Only people put messages off.', 403, reason: 'people_only');
        }
    }

    private static function iso(mixed $at): ?string
    {
        return is_string($at) && $at !== '' ? gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($at . ' UTC')) : null;
    }

    private function stamp(): string
    {
        return gmdate('Y-m-d H:i:s', $this->now());
    }

    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }
}
