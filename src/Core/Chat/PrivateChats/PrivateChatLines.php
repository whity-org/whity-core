<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Chat\ChatAttachmentPolicy;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\Lists\PrivateChatRule;

/**
 * What groups and one to one do the same way with the lines and files of a
 * private chat. It asks nobody whether they may: {@see PrivateGroups},
 * {@see PrivateDirects} and {@see PrivateChatReports} do that first.
 */
final class PrivateChatLines
{
    /** `source` of a line somebody wrote, and of one that says what changed. */
    public const WRITTEN = 'chat.private';
    public const SAID = 'chat.private_event';

    public const PAGE = 50;

    /** Who took a line away: the person who wrote it, the group's managers, or the workspace after a report. */
    public const BY_AUTHOR = 'author';
    public const BY_MANAGERS = 'managers';
    public const BY_MODERATORS = 'moderators';

    /** What happened to words that are kept apart: `was`. */
    public const CHANGED = 'changed';
    public const TAKEN_BACK = 'taken_back';
    public const REMOVED = 'removed';

    /** How long they are kept, for a report's copy and for nothing else. */
    public const KEEP_DAYS = 30;

    /** How often one line can be changed: every wording is kept. */
    public const CHANGES = 20;

    /** How fast a private person writes in one chat, and sends files in all of them. */
    public const LINES_IN_TEN_MINUTES = 20;
    public const FILES_IN_AN_HOUR = 10;

    /** Photos, PDF and office documents: what a private person sends. */
    private const FROM_PRIVATE = [
        'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'application/pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /** @param (\Closure(int, int): void)|null $changed told of every change: (workspace, chat) */
    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $repo,
        private readonly ?ChatAttachments $attachments = null,
        private readonly ?\Closure $changed = null,
    ) {
    }

    private function tell(int $tenantId, int $id): void
    {
        if ($this->changed !== null) {
            ($this->changed)($tenantId, $id);
        }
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
     * @param string    $role  what they are in this chat now; kept with the line, so it stays true after they leave
     * @param list<int> $files their own uploads to this chat
     * @return array<string, mixed> the line
     */
    public function write(int $tenantId, int $id, int $me, string $role, string $body, ?string $clientId, ?int $quotes = null, array $files = []): array
    {
        $body = trim($body);
        if ($body === '' && $files === []) {
            throw new ChatException('The message is empty.', reason: 'message_empty');
        }
        self::notTooLong($body);
        $clientId = $clientId !== null && preg_match('/^[A-Za-z0-9_-]{8,64}$/D', $clientId) === 1 ? $clientId : null;
        $messageId = $clientId === null ? null : $this->repo->sentBefore($tenantId, $id, $me, $clientId);
        if ($messageId === null) {
            if ($role === PrivateChatRule::PERSON && $this->writtenLately($tenantId, $id, $me) >= self::LINES_IN_TEN_MINUTES) {
                throw new ChatException('That is a lot of messages at once. Please wait a few minutes.', 429, 'too_many_messages');
            }
            if ($files !== []) {
                $this->files()->assertSendable($tenantId, $id, $me, $files);
            }
            $messageId = $this->repo->insertMessage($tenantId, $id, $me, false, self::WRITTEN, $body, ['role' => $role], replyTo: $quotes, clientId: $clientId);
            if ($messageId !== null && $files !== []) {
                $this->files()->attach($tenantId, $messageId, $files);
            }
            // Null when the same line arrived twice at once: the other one's stands.
            $messageId ??= $this->repo->sentBefore($tenantId, $id, $me, (string) $clientId);
        }
        $line = $messageId === null ? null : ($this->repo->messagesByIds($tenantId, [$messageId])[$messageId] ?? null);
        if ($messageId === null || $line === null) {
            throw new ChatException('That did not work. Please try again.', 409, 'try_again');
        }
        $this->mark($tenantId, $id, $me, $messageId);
        $this->tell($tenantId, $id);

        return $line;
    }

    /**
     * A line somebody wrote in this chat that is still there, or "not found".
     *
     * @return array<string, mixed>
     */
    public function written(int $tenantId, int $id, int $messageId): array
    {
        $line = $this->repo->messagesByIds($tenantId, [$messageId])[$messageId] ?? null;
        if ($line === null || (int) $line['conversation_id'] !== $id || $line['source'] !== self::WRITTEN || $line['deleted_at'] !== null) {
            throw new ChatException('Message not found', 404, 'message_gone');
        }

        return $line;
    }

    /**
     * A line somebody wrote that can be reported, and its earlier wordings of
     * the last {@see KEEP_DAYS} days. One that is gone can be, as long as its
     * last words are kept.
     *
     * For {@see PrivateChatReports} alone: nothing else reads kept words.
     *
     * @return array{line: array<string, mixed>, earlier: list<array{body: string, was: string, written_at: string, gone_at: string}>}
     */
    public function reportable(int $tenantId, int $id, int $messageId): array
    {
        $line = $this->repo->messagesByIds($tenantId, [$messageId])[$messageId] ?? null;
        if ($line === null || (int) $line['conversation_id'] !== $id || $line['source'] !== self::WRITTEN) {
            throw new ChatException('Message not found', 404, 'message_gone');
        }
        $stmt = $this->db->prepare('SELECT body, was, written_at, gone_at FROM private_chat_kept_words WHERE tenant_id = :tid AND message_id = :mid AND gone_at > :since ORDER BY id');
        $stmt->execute([':tid' => $tenantId, ':mid' => $messageId, ':since' => self::keptSince()]);
        $earlier = array_map(static fn (array $row): array => [
            'body' => (string) $row['body'], 'was' => (string) $row['was'], 'written_at' => (string) $row['written_at'], 'gone_at' => (string) $row['gone_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC));
        if ($line['deleted_at'] !== null && array_diff(array_column($earlier, 'was'), [self::CHANGED]) === []) {
            throw new ChatException('Message not found', 404, 'message_gone');
        }

        return ['line' => $line, 'earlier' => array_values($earlier)];
    }

    /**
     * Change the words of one's own line, for as long as it can be taken back:
     * "edited" shows on it, and the earlier words are kept apart.
     *
     * @return array<string, mixed> the line
     */
    public function edit(int $tenantId, int $id, int $me, int $messageId, string $body): array
    {
        $line = $this->written($tenantId, $id, $messageId);
        if ((int) ($line['author_profile_id'] ?? 0) !== $me) {
            throw new ChatException('Only the person who wrote a message can change it.', 403, 'not_your_message');
        }
        if (!self::canChange($me, $line)) {
            throw new ChatException('A message can be changed up to 2 days after it was sent.', 403, 'change_too_late');
        }
        $body = trim($body);
        if ($body === '') {
            throw new ChatException('The message is empty. To take it back, delete it instead.', reason: 'message_emptied');
        }
        self::notTooLong($body);
        if ($body === (string) $line['body_text']) {
            return $line;
        }
        $this->inOneGo(function () use ($tenantId, $messageId, $body, $line): void {
            $this->keep($tenantId, $messageId, self::CHANGED);
            $stmt = $this->db->prepare('SELECT COUNT(*) FROM private_chat_kept_words WHERE tenant_id = :tid AND message_id = :mid');
            $stmt->execute([':tid' => $tenantId, ':mid' => $messageId]);
            if ((int) $stmt->fetchColumn() > self::CHANGES) {
                throw new ChatException('This message has been changed too many times. Please write a new one.', 429, 'changed_too_often');
            }
            $this->repo->editMessage($tenantId, $messageId, $body, self::meta($line));
        });
        $this->tell($tenantId, $id);

        return $this->written($tenantId, $id, $messageId);
    }

    /**
     * Whether this person can still change this line of theirs, or take it back for everyone.
     *
     * @param array<string, mixed> $line
     */
    public static function canChange(int $me, array $line): bool
    {
        $sent = strtotime($line['created_at'] . ' UTC');

        return (int) ($line['author_profile_id'] ?? 0) === $me && $sent !== false && time() - $sent <= ChatService::DELETE_WINDOW_SECONDS;
    }

    /**
     * Whether this line of somebody else can be reported: also the trace of one
     * that is gone, for as long as its words are kept.
     *
     * @param array<string, mixed> $line
     */
    public static function canReport(int $me, array $line): bool
    {
        return (int) ($line['author_profile_id'] ?? 0) !== $me && ($line['deleted_at'] === null || (string) $line['deleted_at'] > self::keptSince());
    }

    /**
     * Take a line and its files away for everyone. It leaves a trace that says
     * who did: "Removed by the managers". Its words are kept apart, and its
     * files where they are, until {@see forgetOld()}: only a report shows them.
     *
     * @param array<string, mixed> $line
     * @param self::BY_*           $by
     */
    public function remove(int $tenantId, array $line, string $by): void
    {
        $messageId = (int) $line['id'];
        $this->inOneGo(function () use ($tenantId, $messageId, $line, $by): void {
            $this->keep($tenantId, $messageId, $by === self::BY_AUTHOR ? self::TAKEN_BACK : self::REMOVED);
            $this->repo->deleteMessage($tenantId, $messageId);
            $this->repo->updateMessage($tenantId, $messageId, array_intersect_key(self::meta($line), ['role' => true]) + ['removed' => $by], (string) $line['status']);
        });
        $this->tell($tenantId, (int) $line['conversation_id']);
    }

    /**
     * Once a day: delete the words kept longer than {@see KEEP_DAYS} days, and
     * the files of lines that are gone, unless an open report holds the line.
     *
     * One that can't be deleted, because storage is down or its file is stuck,
     * keeps its row for the next run and never holds up the others.
     *
     * @return array{deleted: int, failed: int} how many wordings
     */
    public function forgetOld(?LoggerInterface $logger = null): array
    {
        $out = ['deleted' => 0, 'failed' => 0];
        $last = 0;
        do {
            // Kept 30 days everywhere, so this picks by age alone, and each row is deleted in its own workspace.
            $stmt = $this->db->prepare(
                "SELECT w.id, w.tenant_id, w.message_id,
                        CASE WHEN w.was <> 'changed' AND EXISTS (
                            SELECT 1 FROM chat_attachments a JOIN conversations c ON c.id = a.conversation_id AND c.tenant_id = a.tenant_id AND c.kind = 'private'
                             WHERE a.tenant_id = w.tenant_id AND a.message_id = w.message_id
                        ) THEN 1 ELSE 0 END AS with_files
                   FROM private_chat_kept_words w
                  WHERE w.id > :last AND w.gone_at <= :since
                    AND NOT EXISTS (SELECT 1 FROM private_chat_report_lines h WHERE h.tenant_id = w.tenant_id AND h.message_id = w.message_id)
                  ORDER BY w.id LIMIT 500"
            );
            $stmt->execute([':last' => $last, ':since' => self::keptSince()]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $last = (int) $row['id'];
                try {
                    // The files first: if this stops half way, the row brings it back next time.
                    if ((int) $row['with_files'] === 1) {
                        $this->files()->deleteForMessage((int) $row['tenant_id'], (int) $row['message_id'], true);
                    }
                    $this->db->prepare('DELETE FROM private_chat_kept_words WHERE tenant_id = :tid AND id = :id')->execute([':tid' => (int) $row['tenant_id'], ':id' => $last]);
                    $out['deleted']++;
                } catch (\Throwable $e) {
                    $out['failed']++;
                    // Numbers only: what went wrong can name the file.
                    $logger?->error('[chat] earlier words of a private chat could not be deleted', ['tenant_id' => (int) $row['tenant_id'], 'message_id' => (int) $row['message_id'], 'error' => $e::class]);
                }
            }
        } while ($rows !== []);

        return $out;
    }

    /**
     * Store a file for a chat, not yet on a line.
     *
     * @param int|null $maxMb for a private person: the largest they may send; null for staff
     * @return array<string, mixed>
     */
    public function upload(int $tenantId, int $id, int $me, ?int $maxMb, string $bytes, ?string $type, ?string $filename): array
    {
        if ($maxMb !== null) {
            $checked = ChatAttachmentPolicy::check($bytes, $type, $filename);
            if (!in_array($checked['content_type'], self::FROM_PRIVATE, true)) {
                throw new ChatException('You can send photos, PDF, Word, Excel and PowerPoint files here.', reason: 'file_kind');
            }
            if (strlen($bytes) > $maxMb * 1024 * 1024) {
                throw new ChatException("That file is too large. Files can be up to {$maxMb} MB.", reason: 'file_too_large', values: ['max' => $maxMb]);
            }
            if ($this->sentLately($tenantId, $me) >= self::FILES_IN_AN_HOUR) {
                throw new ChatException('That is a lot of files at once. Please try again in an hour.', 429, 'too_many_files');
            }
        }

        return self::file($this->files()->upload($tenantId, $id, $me, $bytes, $type, $filename));
    }

    /** @return array<string, mixed>|null the row of a file, in whatever chat it is */
    public function fileRow(int $tenantId, int $fileId): ?array
    {
        return $this->attachments?->row($tenantId, $fileId);
    }

    /**
     * The bytes of a file on a line that is still there, or of the person's
     * own that is not sent yet. The caller has found that they can read `$id`.
     *
     * @return array{bytes: string, content_type: string, filename: string, inline: bool}
     */
    public function download(int $tenantId, int $id, int $me, int $fileId): array
    {
        $row = $this->fileRow($tenantId, $fileId);
        if ($row === null || (int) $row['conversation_id'] !== $id) {
            throw new ChatException('File not found', 404, 'file_gone');
        }
        if ($row['message_id'] !== null) {
            $this->written($tenantId, $id, (int) $row['message_id']);
        } elseif ((int) ($row['uploaded_by_profile_id'] ?? 0) !== $me) {
            throw new ChatException('File not found', 404, 'file_gone');
        }

        return $this->open($row);
    }

    /**
     * @param array<string, mixed> $row {@see fileRow()}
     * @return array{bytes: string, content_type: string, filename: string, inline: bool}
     */
    public function open(array $row): array
    {
        try {
            $bytes = $this->files()->bytes((string) $row['storage_key']);
        } catch (\Whity\Storage\StorageException) {
            throw new ChatException('File not found', 404, 'file_gone');
        }

        return [
            'bytes' => $bytes,
            'content_type' => (string) $row['content_type'],
            'filename' => (string) ($row['filename'] ?? 'file'),
            'inline' => ChatAttachmentPolicy::showsInline((string) $row['content_type']),
        ];
    }

    /**
     * What every written line shows beside its words, by line id.
     *
     * @param list<array<string, mixed>> $lines
     * @return array<int, array{files: list<array<string, mixed>>, edited_at: string|null, removed: string|null}>
     */
    public function details(int $tenantId, array $lines): array
    {
        $there = array_filter($lines, static fn (array $l): bool => $l['deleted_at'] === null && $l['source'] === self::WRITTEN);
        $files = $this->filesOf($tenantId, array_values(array_map(static fn (array $l): int => (int) $l['id'], $there)));
        $out = [];
        foreach ($lines as $line) {
            $id = (int) $line['id'];
            $out[$id] = [
                'files' => $files[$id] ?? [],
                'edited_at' => $line['deleted_at'] !== null || ($line['edited_at'] ?? null) === null ? null : self::iso((string) $line['edited_at']),
                'removed' => $line['deleted_at'] === null ? null : (string) (self::meta($line)['removed'] ?? self::BY_AUTHOR),
            ];
        }

        return $out;
    }

    /**
     * @param list<int> $messageIds
     * @return array<int, list<array<string, mixed>>> by line id
     */
    public function filesOf(int $tenantId, array $messageIds): array
    {
        return array_map(
            static fn (array $files): array => array_map(self::file(...), $files),
            $this->attachments?->forMessages($tenantId, $messageIds) ?? []
        );
    }

    /**
     * @param array<string, mixed> $file as {@see ChatAttachments} presents it
     * @return array{id: int, kind: string, content_type: string, byte_size: int, filename: string|null}
     */
    public static function file(array $file): array
    {
        return [
            'id' => (int) $file['id'],
            'kind' => (string) $file['kind'],
            'content_type' => (string) $file['content_type'],
            'byte_size' => (int) $file['byte_size'],
            'filename' => $file['filename'] === null ? null : (string) $file['filename'],
        ];
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    public static function meta(array $line): array
    {
        return is_array($line['chat_meta'] ?? null) ? $line['chat_meta'] : [];
    }

    public function say(int $tenantId, int $id, string $event, string $text): void
    {
        $this->repo->insertMessage($tenantId, $id, null, false, self::SAID, $text, ['event' => $event]);
        $this->tell($tenantId, $id);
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

    /** What this person chose to be told of in this chat: one of {@see PrivateChatNotices::LEVELS}. */
    public function notify(int $tenantId, int $id, int $me): string
    {
        $stmt = $this->db->prepare('SELECT notify FROM private_chat_people WHERE tenant_id = :tid AND conversation_id = :id AND profile_id = :me');
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':me' => $me]);

        return (string) ($stmt->fetchColumn() ?: PrivateChatNotices::USUAL);
    }

    public function setNotify(int $tenantId, int $id, int $me, mixed $level): void
    {
        if (!is_string($level) || !in_array($level, PrivateChatNotices::LEVELS, true)) {
            throw new ChatException('Choose usual, all or nothing.');
        }
        $this->db->prepare(
            'INSERT INTO private_chat_people (conversation_id, profile_id, tenant_id, notify) VALUES (:id, :me, :tid, :level)
             ON CONFLICT (conversation_id, profile_id) DO UPDATE SET notify = excluded.notify'
        )->execute([':id' => $id, ':me' => $me, ':tid' => $tenantId, ':level' => $level]);
    }

    public static function iso(string $at): string
    {
        $ts = strtotime($at . ' UTC');

        return $ts === false ? $at : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /**
     * Do it all or not at all, inside what the caller began if it did.
     *
     * @template T
     * @param \Closure(): T $do
     * @return T
     */
    public function inOneGo(\Closure $do): mixed
    {
        if ($this->db->inTransaction()) {
            return $do();
        }
        $this->db->beginTransaction();
        try {
            $out = $do();
            $this->db->commit();

            return $out;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }

    /**
     * Keep the words a line has now, just before they change or go. The first
     * statement holds the line, so of two changes at once neither wording is
     * lost.
     *
     * @param self::CHANGED|self::TAKEN_BACK|self::REMOVED $was
     */
    private function keep(int $tenantId, int $messageId, string $was): void
    {
        $hold = $this->db->prepare(
            "UPDATE messages SET changed_at = NOW() WHERE tenant_id = :tid AND id = :mid AND deleted_at IS NULL
                AND conversation_id IN (SELECT c.id FROM conversations c WHERE c.tenant_id = :tid2 AND c.kind = 'private')"
        );
        $hold->execute([':tid' => $tenantId, ':mid' => $messageId, ':tid2' => $tenantId]);
        if ($hold->rowCount() !== 1) {
            throw new ChatException('Message not found', 404, 'message_gone');
        }
        $this->db->prepare(
            "INSERT INTO private_chat_kept_words (tenant_id, message_id, body, was, written_at)
             SELECT m.tenant_id, m.id, COALESCE(m.body_text, ''), CAST(:was AS VARCHAR(12)), COALESCE(m.edited_at, m.created_at)
               FROM messages m JOIN conversations c ON c.id = m.conversation_id AND c.tenant_id = m.tenant_id AND c.kind = 'private'
              WHERE m.tenant_id = :tid AND m.id = :mid"
        )->execute([':was' => $was, ':tid' => $tenantId, ':mid' => $messageId]);
    }

    private static function keptSince(): string
    {
        return gmdate('Y-m-d H:i:s', time() - self::KEEP_DAYS * 86400);
    }

    /** A line taken back still counts. */
    private function writtenLately(int $tenantId, int $id, int $me): int
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(*) FROM messages m WHERE m.tenant_id = :tid AND m.conversation_id = :id AND m.author_profile_id = :me AND m.created_at > :since'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id, ':me' => $me, ':since' => gmdate('Y-m-d H:i:s', time() - 600)]);

        return (int) $stmt->fetchColumn();
    }

    private function sentLately(int $tenantId, int $me): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM chat_attachments a
               JOIN conversations c ON c.id = a.conversation_id AND c.tenant_id = a.tenant_id AND c.kind = 'private'
              WHERE a.tenant_id = :tid AND a.uploaded_by_profile_id = :me AND a.created_at > :since"
        );
        $stmt->execute([':tid' => $tenantId, ':me' => $me, ':since' => gmdate('Y-m-d H:i:s', time() - 3600)]);

        return (int) $stmt->fetchColumn();
    }

    private static function notTooLong(string $body): void
    {
        if (mb_strlen($body) > ChatService::MAX_BODY) {
            throw new ChatException('The message is too long (' . ChatService::MAX_BODY . ' characters at most).', reason: 'message_too_long', values: ['max' => ChatService::MAX_BODY]);
        }
    }

    private function files(): ChatAttachments
    {
        return $this->attachments ?? throw new ChatException('Files are not available here.', 503, 'no_files_here');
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
