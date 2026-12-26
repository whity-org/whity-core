<?php

declare(strict_types=1);

namespace Whity\Core\Messaging;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * `messages` (migration 243). Every statement binds `tenant_id`.
 */
final class MessageRepository
{
    public const KIND_INBOUND = 'inbound';
    public const KIND_OUTBOUND = 'outbound';
    public const KIND_NOTE = 'note';

    /** An answer by email from somebody a conversation was copied to; `channel_address` is theirs (WHIT-2051). */
    public const SOURCE_COPIED = 'copied';

    /** A status only moves forward along this order; `failed` and `cancelled` end it. */
    private const RANK = ['queued' => 1, 'sent' => 2, 'delivered' => 3, 'read' => 4];

    private const COLUMNS = 'm.id, m.tenant_id, m.conversation_id, m.kind, m.author_profile_id, m.by_agent, m.source,
        m.body_text, m.body_html, m.external_id, m.in_reply_to, m.status, m.status_detail, m.attachments_not_shown,
        m.send_after, m.sent_at, m.created_at, p.display_name AS author_name, m.chat_meta, m.channel, m.channel_address';

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * @param array{kind: string, status: string, body_text: string, body_html?: ?string, author_profile_id?: ?int,
     *              by_agent?: bool, source?: ?string, external_id?: ?string, in_reply_to?: ?string,
     *              attachments_not_shown?: int, send_after_seconds?: int, chat_meta?: array<string, mixed>,
     *              channel?: ?string, channel_address?: ?string} $m
     */
    public function insert(int $tenantId, int $conversationId, array $m): int
    {
        $hold = max(0, (int) ($m['send_after_seconds'] ?? 0));
        $sendAfter = $hold > 0 ? gmdate('Y-m-d H:i:s', time() + $hold) : null;

        $stmt = $this->db->prepare(
            'INSERT INTO messages (tenant_id, conversation_id, kind, author_profile_id, by_agent, source, body_text, body_html,
                                   external_id, in_reply_to, status, attachments_not_shown, send_after, chat_meta, channel, channel_address, created_at)
             VALUES (:tid, :cid, :kind, :author, :by_agent, :source, :body, :html, :external, :reply_to, :status, :attachments,
                     :send_after, :meta, :channel, :channel_address, NOW())
             RETURNING id'
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $conversationId, PDO::PARAM_INT);
        $stmt->bindValue(':kind', $m['kind']);
        $author = $m['author_profile_id'] ?? null;
        $stmt->bindValue(':author', $author, $author === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':by_agent', ($m['by_agent'] ?? false) === true, PDO::PARAM_BOOL);
        $stmt->bindValue(':source', $m['source'] ?? null);
        $stmt->bindValue(':body', $m['body_text']);
        $stmt->bindValue(':html', $m['body_html'] ?? null);
        $stmt->bindValue(':external', isset($m['external_id']) ? mb_substr((string) $m['external_id'], 0, 512) : null);
        $stmt->bindValue(':reply_to', isset($m['in_reply_to']) ? mb_substr((string) $m['in_reply_to'], 0, 512) : null);
        $stmt->bindValue(':status', $m['status']);
        $stmt->bindValue(':attachments', (int) ($m['attachments_not_shown'] ?? 0), PDO::PARAM_INT);
        $stmt->bindValue(':send_after', $sendAfter);
        // One chat (UC.5): a block the team sees on a reply (booking times, a form, a payment link).
        $chatMeta = array_key_exists('chat_meta', $m) ? $m['chat_meta'] : [];
        $meta = $chatMeta !== [] ? json_encode($chatMeta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : false;
        $stmt->bindValue(':meta', $meta === false ? null : $meta, $meta === false ? PDO::PARAM_NULL : PDO::PARAM_STR);
        // C5: how this message came or went, so one conversation can span channels.
        $stmt->bindValue(':channel', $m['channel'] ?? null);
        $stmt->bindValue(':channel_address', isset($m['channel_address']) ? mb_substr((string) $m['channel_address'], 0, 320) : null);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    /** When the customer last wrote on this channel in this conversation, or null. */
    public function lastInboundAt(int $tenantId, int $conversationId, string $channel): ?string
    {
        $stmt = $this->db->prepare(
            "SELECT MAX(created_at) FROM messages
              WHERE tenant_id = :tid AND conversation_id = :cid AND kind = 'inbound' AND channel = :channel"
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $conversationId, ':channel' => $channel]);
        $at = $stmt->fetchColumn();

        return is_string($at) && $at !== '' ? $at : null;
    }

    /**
     * Messages as whoever is reading may see them (WHIT-1735).
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function shown(int $tenantId, array $rows): array
    {
        return \Whity\Core\Privacy\PrivatePeople::onRecords($this->db, $rows, $tenantId, ['author_name' => 'author_profile_id']);
    }

    /** @return array<string, mixed>|null */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM messages m LEFT JOIN profiles p ON p.id = m.author_profile_id
            WHERE m.tenant_id = :tid AND m.id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::shape($row);
    }

    /**
     * A conversation's messages, oldest first.
     *
     * @param bool $customerView Leaves out notes, and outbound messages not yet sent
     *                           (held or queued), which the customer has not received.
     *
     * @return list<array<string, mixed>>
     */
    public function forConversation(int $tenantId, int $conversationId, ?int $afterId, int $limit, bool $customerView = false): array
    {
        $sql = 'SELECT ' . self::COLUMNS . ' FROM messages m LEFT JOIN profiles p ON p.id = m.author_profile_id
                 WHERE m.tenant_id = :tid AND m.conversation_id = :cid AND m.id > :after';
        if ($customerView) {
            $sql .= " AND m.kind <> 'note' AND m.status NOT IN ('queued', 'cancelled', 'failed')";
        }
        $sql .= ' ORDER BY m.id ASC LIMIT :limit';
        $stmt = $this->db->prepare($sql);
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $conversationId, PDO::PARAM_INT);
        $stmt->bindValue(':after', $afterId ?? 0, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return array_values(array_map([self::class, 'shape'], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * The conversation one of these channel ids belongs to, newest first.
     *
     * @param list<string> $externalIds
     */
    public function conversationForExternalIds(int $tenantId, array $externalIds): ?int
    {
        $externalIds = array_values(array_unique(array_filter($externalIds, static fn (string $id): bool => $id !== '')));
        if ($externalIds === []) {
            return null;
        }
        $externalIds = array_slice($externalIds, -50);
        $marks = implode(', ', array_map(static fn (int $i): string => ':e' . $i, array_keys($externalIds)));
        $stmt = $this->db->prepare(
            "SELECT conversation_id FROM messages WHERE tenant_id = :tid AND external_id IN ({$marks}) ORDER BY id DESC LIMIT 1"
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        foreach ($externalIds as $i => $id) {
            $stmt->bindValue(':e' . $i, $id);
        }
        $stmt->execute();
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    public function hasExternalId(int $tenantId, int $conversationId, string $externalId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM messages WHERE tenant_id = :tid AND conversation_id = :cid AND external_id = :e'
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $conversationId, ':e' => $externalId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * The message filed under [externalId] anywhere in the workspace, or null.
     *
     * @return array<string, mixed>|null
     */
    public function findByExternalIdInTenant(int $tenantId, string $externalId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::COLUMNS . ' FROM messages m LEFT JOIN profiles p ON p.id = m.author_profile_id
            WHERE m.tenant_id = :tid AND m.external_id = :e ORDER BY m.id LIMIT 1');
        $stmt->execute([':tid' => $tenantId, ':e' => $externalId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::shape($row);
    }

    /**
     * Check whether an external message ID already exists anywhere in the tenant
     * (prevents duplicate conversations on concurrent webhook retries, #2537).
     */
    public function hasExternalIdInTenant(int $tenantId, string $externalId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM messages WHERE tenant_id = :tid AND external_id = :e LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':e' => $externalId]);

        return $stmt->fetchColumn() !== false;
    }

    /** Whether this workspace sent a message under this external id. */
    public function wasSent(int $tenantId, string $externalId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM messages WHERE tenant_id = :tid AND external_id = :e AND kind = 'outbound' LIMIT 1"
        );
        $stmt->execute([':tid' => $tenantId, ':e' => $externalId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Serialize concurrent inbound webhook deliveries sharing (tenantId, externalId)
     * on PostgreSQL via a transaction-scoped advisory lock (#2537).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withInboundExternalLock(int $tenantId, string $externalId, callable $fn): mixed
    {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $key = crc32('inbound:' . $externalId);
                if ($key > 2147483647) {
                    $key -= 4294967296;
                }
                $stmt = $this->db->prepare('SELECT pg_advisory_xact_lock(:t, :k)');
                $stmt->execute([':t' => $tenantId, ':k' => $key]);
            }
            $result = $fn();
            if ($ownTx) {
                $this->db->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * The channel ids already in a conversation, oldest first, for an email's
     * References header and the id of the message being answered.
     *
     * @return list<string>
     */
    public function threadIds(int $tenantId, int $conversationId, ?string $channel = null): array
    {
        // C5: an email thread is only the email messages of a conversation that spans channels.
        $byChannel = $channel !== null ? ' AND (channel = :channel OR channel IS NULL)' : '';
        $stmt = $this->db->prepare(
            "SELECT external_id FROM messages
              WHERE tenant_id = :tid AND conversation_id = :cid AND external_id IS NOT NULL AND kind <> 'note'{$byChannel}
              ORDER BY id ASC"
        );
        $stmt->execute([':tid' => $tenantId, ':cid' => $conversationId] + ($channel !== null ? [':channel' => $channel] : []));

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Note that a waiting message is being sent now. False when it isn't due, or
     * when an earlier run noted it and never said how that ended.
     */
    public function startSending(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE messages SET send_started_at = :now
              WHERE tenant_id = :tid AND id = :id AND status = 'queued' AND send_started_at IS NULL
                AND (send_after IS NULL OR send_after <= :due)"
        );
        $now = gmdate('Y-m-d H:i:s');
        $stmt->execute([':now' => $now, ':due' => $now, ':tid' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /** The channel said it didn't go: it may be tried again. */
    public function notSent(int $tenantId, int $id): void
    {
        $this->db->prepare('UPDATE messages SET send_started_at = NULL WHERE tenant_id = :tid AND id = :id')
            ->execute([':tid' => $tenantId, ':id' => $id]);
    }

    public function markSent(int $tenantId, int $id, ?string $externalId): void
    {
        $stmt = $this->db->prepare(
            "UPDATE messages SET status = 'sent', sent_at = NOW(), status_detail = NULL,
                    external_id = COALESCE(:external, external_id)
              WHERE tenant_id = :tid AND id = :id AND status = 'queued'"
        );
        $stmt->execute([':external' => $externalId, ':tid' => $tenantId, ':id' => $id]);
    }

    public function markFailed(int $tenantId, int $id, string $detail): void
    {
        $this->db->prepare(
            "UPDATE messages SET status = 'failed', status_detail = :detail WHERE tenant_id = :tid AND id = :id AND status = 'queued'"
        )->execute([':detail' => mb_substr($detail, 0, 500), ':tid' => $tenantId, ':id' => $id]);
    }

    /** Somebody sent a failed message again, as a new one: this one isn't offered any more. */
    public function markSentAgain(int $tenantId, int $id): void
    {
        $this->db->prepare(
            "UPDATE messages SET status_detail = :detail WHERE tenant_id = :tid AND id = :id AND status = 'failed'"
        )->execute([':detail' => MessagingService::SENT_AGAIN, ':tid' => $tenantId, ':id' => $id]);
    }

    /** Cancel a message still waiting to be sent. False when it has gone or was never queued. */
    public function cancel(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE messages SET status = 'cancelled' WHERE tenant_id = :tid AND id = :id AND status = 'queued'"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Lock one message row FOR UPDATE (PostgreSQL) inside a transaction so
     * concurrent deliver() and cancel() calls serialize cleanly (#2532).
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function withDeliveryLock(int $tenantId, int $id, callable $fn): mixed
    {
        $ownTx = !$this->db->inTransaction();
        if ($ownTx) {
            $this->db->beginTransaction();
        }
        try {
            if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
                $lock = $this->db->prepare(
                    'SELECT id FROM messages WHERE tenant_id = :tid AND id = :id FOR UPDATE'
                );
                $lock->execute([':tid' => $tenantId, ':id' => $id]);
            }
            $result = $fn();
            if ($ownTx) {
                $this->db->commit();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($ownTx && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * A provider's delivery news, matched on the channel id. Moves forward only.
     *
     * @return int how many messages changed
     */
    public function applyStatus(int $tenantId, string $externalId, string $status, ?string $detail): int
    {
        $stmt = $this->db->prepare(
            "SELECT id, status FROM messages WHERE tenant_id = :tid AND external_id = :e AND kind = 'outbound'"
        );
        $stmt->execute([':tid' => $tenantId, ':e' => $externalId]);
        $changed = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $current = (string) $row['status'];
            if (!self::movesForward($current, $status)) {
                continue;
            }
            $this->db->prepare(
                'UPDATE messages SET status = :status, status_detail = :detail WHERE tenant_id = :tid AND id = :id'
            )->execute([
                ':status' => $status,
                ':detail' => $detail !== null ? mb_substr($detail, 0, 500) : null,
                ':tid' => $tenantId,
                ':id' => (int) $row['id'],
            ]);
            $changed++;
        }

        return $changed;
    }

    public static function movesForward(string $current, string $next): bool
    {
        if (in_array($current, ['failed', 'cancelled', 'received', 'noted'], true)) {
            return false;
        }
        if ($next === 'failed') {
            return in_array($current, ['queued', 'sent'], true);
        }

        return (self::RANK[$next] ?? 0) > (self::RANK[$current] ?? 0);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function shape(array $row): array
    {
        $row['by_agent'] = DbBool::of($row['by_agent'] ?? false);
        $row['id'] = (int) $row['id'];
        $row['conversation_id'] = (int) $row['conversation_id'];

        return $row;
    }
}
