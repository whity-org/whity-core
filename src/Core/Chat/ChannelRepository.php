<?php

declare(strict_types=1);

namespace Whity\Core\Chat;

use PDO;
use PDOException;
use Whity\Core\Db\DbBool;

/**
 * Storage for what only channels have (migration 395, WHIT-1496): their names,
 * who finds them, and who is in them without being asked. Everything else
 * about a channel is a chat's, in {@see ChatRepository}.
 *
 * Every statement binds `tenant_id`.
 */
final class ChannelRepository
{
    private const LIMIT = 200;

    public function __construct(
        private readonly PDO $db,
        private readonly ChatRepository $chats,
    ) {
    }

    /**
     * A new channel, or null when the workspace already has one by that name
     * (or, for the general one, has it already). `$name` is in its stored form.
     */
    public function create(int $tenantId, string $name, string $topic, string $visibility, bool $general, ?int $createdBy): ?int
    {
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $id = $this->chats->createChat($tenantId, 'channel', $name, null, null, $createdBy);
            $stmt = $this->db->prepare(
                'UPDATE chats SET channel_name = :name, topic = :topic, visibility = :visibility, is_general = :general
                  WHERE tenant_id = :tid AND conversation_id = :id'
            );
            $stmt->bindValue(':name', $name);
            $stmt->bindValue(':topic', $topic !== '' ? $topic : null);
            $stmt->bindValue(':visibility', $visibility);
            $stmt->bindValue(':general', $general, PDO::PARAM_BOOL);
            $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
            $stmt->bindValue(':id', $id, PDO::PARAM_INT);
            $stmt->execute();
            if ($own) {
                $this->db->commit();
            }

            return $id;
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($own && self::isTaken($e)) {
                return null;
            }
            throw $e;
        }
    }

    /** The general channel's id, archived or not. */
    public function general(int $tenantId): ?int
    {
        $stmt = $this->db->prepare('SELECT conversation_id FROM chats WHERE tenant_id = :tid AND is_general = TRUE');
        $stmt->execute([':tid' => $tenantId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** @return bool false when the workspace has another channel by that name */
    public function rename(int $tenantId, int $id, string $name): bool
    {
        try {
            $this->db->prepare('UPDATE chats SET channel_name = :name WHERE tenant_id = :tid AND conversation_id = :id')
                ->execute([':name' => $name, ':tid' => $tenantId, ':id' => $id]);
        } catch (PDOException $e) {
            if (self::isTaken($e)) {
                return false;
            }
            throw $e;
        }
        $this->chats->rename($tenantId, $id, $name);

        return true;
    }

    public function setTopic(int $tenantId, int $id, string $topic): void
    {
        $this->db->prepare('UPDATE chats SET topic = :topic WHERE tenant_id = :tid AND conversation_id = :id')
            ->execute([':topic' => $topic !== '' ? $topic : null, ':tid' => $tenantId, ':id' => $id]);
    }

    public function setPosting(int $tenantId, int $id, string $posting): void
    {
        $this->db->prepare('UPDATE chats SET posting = :posting WHERE tenant_id = :tid AND conversation_id = :id')
            ->execute([':posting' => $posting, ':tid' => $tenantId, ':id' => $id]);
    }

    /** Only its members see it from now on, so nobody new joins it by themselves. */
    public function makePrivate(int $tenantId, int $id): void
    {
        $this->db->prepare("UPDATE chats SET visibility = 'private', is_default = FALSE WHERE tenant_id = :tid AND conversation_id = :id")
            ->execute([':tid' => $tenantId, ':id' => $id]);
    }

    public function setDefault(int $tenantId, int $id, bool $default): void
    {
        $stmt = $this->db->prepare('UPDATE chats SET is_default = :default WHERE tenant_id = :tid AND conversation_id = :id');
        $stmt->bindValue(':default', $default, PDO::PARAM_BOOL);
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function setArchived(int $tenantId, int $id, bool $archived): void
    {
        $this->db->prepare('UPDATE chats SET archived_at = ' . ($archived ? 'NOW()' : 'NULL') . ' WHERE tenant_id = :tid AND conversation_id = :id')
            ->execute([':tid' => $tenantId, ':id' => $id]);
    }

    /**
     * The channels this person can find: the public ones, and the private ones
     * they are in. By name.
     *
     * @return list<array{id: int, name: string, topic: string, visibility: string, general: bool, default: bool, archived: bool, joined: bool, people_count: int}>
     */
    public function visible(int $tenantId, int $profileId, string $q, bool $archived): array
    {
        $sql = "SELECT h.conversation_id, c.subject, h.topic, h.visibility, h.is_general, h.is_default, h.archived_at,
                       (SELECT COUNT(*) FROM chat_members n WHERE n.tenant_id = h.tenant_id AND n.conversation_id = h.conversation_id
                           AND n.removed_at IS NULL AND n.profile_id IS NOT NULL" . ChatAudience::memberStays('n') . ") AS people,
                       CASE WHEN me.id IS NULL THEN 0 ELSE 1 END AS joined
                  FROM chats h
                  JOIN conversations c ON c.id = h.conversation_id AND c.tenant_id = h.tenant_id
                  LEFT JOIN chat_members me ON me.tenant_id = h.tenant_id AND me.conversation_id = h.conversation_id
                       AND me.profile_id = :pid AND me.removed_at IS NULL" . ChatAudience::memberStays('me') . "
                 WHERE h.tenant_id = :tid AND h.type = 'channel' AND h.archived_at IS " . ($archived ? 'NOT NULL' : 'NULL') . "
                   AND (h.visibility = 'public' OR me.id IS NOT NULL)";
        $params = [];
        if ($q !== '') {
            $like = '%' . addcslashes(mb_strtolower($q), '%_\\') . '%';
            $sql .= " AND (h.channel_name LIKE :q ESCAPE '\\' OR LOWER(h.topic) LIKE :q2 ESCAPE '\\')";
            $params = [':q' => $like, ':q2' => $like];
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY h.is_general DESC, h.channel_name, h.conversation_id LIMIT ' . self::LIMIT);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->execute();

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['conversation_id'],
            'name' => (string) $r['subject'],
            'topic' => (string) ($r['topic'] ?? ''),
            'visibility' => (string) $r['visibility'],
            'general' => DbBool::of($r['is_general']),
            'default' => DbBool::of($r['is_default']),
            'archived' => $r['archived_at'] !== null,
            'joined' => (int) $r['joined'] === 1,
            'people_count' => (int) $r['people'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** The person joins, with everything written so far read. Already in it: nothing happens. */
    public function join(int $tenantId, int $id, int $profileId): void
    {
        $stmt = $this->db->prepare(
            "INSERT INTO chat_members (tenant_id, conversation_id, profile_id, reads, last_read_message_id, joined_at)
             VALUES (:tid, :cid, :pid, 'all', :read, NOW())
             ON CONFLICT DO NOTHING"
        );
        $stmt->bindValue(':tid', $tenantId, PDO::PARAM_INT);
        $stmt->bindValue(':cid', $id, PDO::PARAM_INT);
        $stmt->bindValue(':pid', $profileId, PDO::PARAM_INT);
        $stmt->bindValue(':read', $this->chats->maxMessageId($tenantId, $id), PDO::PARAM_INT);
        $stmt->execute();
    }

    /**
     * Everyone who works here is in the general channel and the ones new people
     * join, except where they left or were taken out. Nothing to do costs one
     * read.
     */
    public function addStaff(int $tenantId): void
    {
        $this->db->prepare(
            "INSERT INTO chat_members (tenant_id, conversation_id, profile_id, reads, last_read_message_id, joined_at)
             SELECT DISTINCT h.tenant_id, h.conversation_id, ms.profile_id, 'all',
                    (SELECT COALESCE(MAX(x.id), 0) FROM messages x WHERE x.tenant_id = h.tenant_id AND x.conversation_id = h.conversation_id), NOW()
               FROM chats h
               JOIN memberships ms ON ms.tenant_id = h.tenant_id AND ms.kind = 'member' AND ms.status = 'active' AND " . ChatAudience::allows('ms.profile_id', 'ms.tenant_id') . "
              WHERE h.tenant_id = :tid AND h.type = 'channel' AND h.archived_at IS NULL AND (h.is_general = TRUE OR h.is_default = TRUE)
                AND NOT EXISTS (SELECT 1 FROM chat_members m
                                 WHERE m.tenant_id = h.tenant_id AND m.conversation_id = h.conversation_id AND m.profile_id = ms.profile_id
                                   AND (m.removed_at IS NULL OR m.removed_by_profile_id IS NOT NULL))
             ON CONFLICT DO NOTHING"
        )->execute([':tid' => $tenantId]);
    }

    /** People who no longer work here, or became private people ({@see ChatAudience}), leave every channel. Nobody took them out, so coming back brings them back. */
    public function dropFormerStaff(int $tenantId): void
    {
        $this->db->prepare(
            "UPDATE chat_members SET removed_at = NOW()
              WHERE tenant_id = :tid AND removed_at IS NULL AND profile_id IS NOT NULL
                AND conversation_id IN (SELECT h.conversation_id FROM chats h WHERE h.tenant_id = :tid2 AND h.type = 'channel')
                AND NOT EXISTS (SELECT 1 FROM memberships ms WHERE ms.tenant_id = chat_members.tenant_id
                                   AND ms.profile_id = chat_members.profile_id AND ms.kind = 'member' AND ms.status = 'active'" . ChatAudience::memberStays('chat_members') . ')'
        )->execute([':tid' => $tenantId, ':tid2' => $tenantId]);
    }

    private static function isTaken(\Throwable $e): bool
    {
        // 23505 on Postgres, 23000 on SQLite: another row has this name.
        return $e instanceof PDOException && in_array((string) $e->getCode(), ['23505', '23000'], true);
    }
}
