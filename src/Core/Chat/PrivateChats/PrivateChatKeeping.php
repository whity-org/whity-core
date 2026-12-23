<?php

declare(strict_types=1);

namespace Whity\Core\Chat\PrivateChats;

use PDO;
use Psr\Log\LoggerInterface;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatAttachments;
use Whity\Core\Chat\Lists\PrivateChatRule;

/**
 * Deletes private chats a year after they ended (WHIT-1747, design section 51
 * §10). One run a night for each workspace that has private chats on; while
 * they are off nothing is counted, planned or deleted.
 *
 * A chat goes through three steps, and never two in one night:
 *
 * 1. ENDED. The night it is first found read-only because its list ended, that
 *    day is written down. The year starts there and not on the list's own last
 *    day, so a list whose date is corrected to long ago still gives everybody
 *    the whole year. When the list goes on, the day is taken away again.
 * 2. PLANNED. A week before the year is over, the chats, messages and files
 *    that would go are counted, and the numbers and the day are written to the
 *    audit log. Nothing is deleted yet. The people in the chat see the day.
 * 3. DELETED. On that day, each chat on its own: its files, then all the rest.
 *    Everything is checked again first, with the chat locked.
 *
 * A report takes the plan away, when it is made and every night it is open. So
 * a chat always has a whole week again after the last report was decided.
 *
 * A plan nobody carried out within {@see self::STALE_DAYS} days, because
 * private chats were off or no worker ran, is made again with a new week.
 *
 * Nothing is planned, and nothing more is deleted, that the audit log doesn't
 * have ({@see NotInTheAuditLog}). The log and the audit log get numbers: no
 * name, no list and no word.
 */
final class PrivateChatKeeping
{
    /** From the count to the deletion. */
    public const NOTICE_DAYS = 7;

    /** How late a plan is still carried out. */
    public const STALE_DAYS = 3;

    /** Chats tried between two entries in the audit log. */
    public const PER_ENTRY = 100;

    private const OPEN_REPORT = 'EXISTS (SELECT 1 FROM private_chat_reports r WHERE r.tenant_id = g.tenant_id AND r.conversation_id = g.conversation_id AND r.decided_at IS NULL)';

    public function __construct(
        private readonly PDO $db,
        private readonly PrivateChatRule $rule,
        private readonly PrivateChatSwitch $switch,
        private readonly PrivateChatSettings $settings,
        private readonly ChatAttachments $files,
        private readonly AuditLogger $audit,
        private readonly ?LoggerInterface $logger = null,
        private readonly int $perEntry = self::PER_ENTRY,
    ) {
    }

    /** A report about this chat: whatever day it had, it gets a new week once the report is decided. */
    public static function reported(PDO $db, int $tenantId, int $id): void
    {
        $db->prepare('UPDATE private_chats SET delete_on = NULL WHERE tenant_id = :tid AND conversation_id = :id')->execute([':tid' => $tenantId, ':id' => $id]);
    }

    /** How many chats that have no day yet would get one tonight if people could read them for `$months` months. */
    public static function wouldPlan(PDO $db, int $tenantId, int $months, int $now): int
    {
        return count(self::toPlan($db, $tenantId, self::monthsBefore($months, $now, self::NOTICE_DAYS)));
    }

    /**
     * The day a chat that has ended is deleted, for the people who can still
     * read it. Null for one that hasn't.
     *
     * @param array<string, mixed> $chat a row of private_chats
     */
    public static function readableUntil(array $chat, int $keepMonths, int $now): ?string
    {
        if (($chat['ended_on'] ?? null) === null) {
            return null;
        }
        if (($chat['delete_on'] ?? null) !== null) {
            return substr((string) $chat['delete_on'], 0, 10);
        }

        return max(
            (new \DateTimeImmutable(substr((string) $chat['ended_on'], 0, 10), new \DateTimeZone('UTC')))->modify("+{$keepMonths} months")->format('Y-m-d'),
            self::day($now, self::NOTICE_DAYS)
        );
    }

    /**
     * One night's work in one workspace.
     *
     * @return array{planned: int, deleted: int, failed: int} chats
     * @throws NotInTheAuditLog when the numbers can't be written down; nothing more happens that night
     */
    public function run(int $tenantId, int $now): array
    {
        $out = ['planned' => 0, 'deleted' => 0, 'failed' => 0];
        if (!$this->switch->on($tenantId)) {
            return $out;
        }
        $this->markEnded($tenantId, $now);
        $this->dropPlans($tenantId, $now);

        $none = ['chats' => 0, 'messages' => 0, 'files' => 0, 'failed' => 0];
        $gone = $none;
        try {
            foreach ($this->due($tenantId, $now) as $id) {
                if ($gone['chats'] + $gone['failed'] >= $this->perEntry) {
                    // Taken out first: when it can't be written, `finally` has nothing to write twice.
                    [$numbers, $gone] = [$gone, $none];
                    $this->writeDown('private_chat.kept_time_over', $tenantId, $numbers);
                }
                try {
                    $one = $this->delete($tenantId, $id, $now);
                    if ($one !== null) {
                        $out['deleted']++;
                        $gone['chats']++;
                        $gone['messages'] += $one['messages'];
                        $gone['files'] += $one['files'];
                    }
                } catch (\Throwable $e) {
                    $out['failed']++;
                    $gone['failed']++;
                    // Numbers only: what went wrong can name the file.
                    $this->logger?->error('[chat] a private chat could not be deleted', ['tenant_id' => $tenantId, 'chat_id' => $id, 'error' => $e::class]);
                }
            }
        } finally {
            if ($gone !== $none) {
                $this->writeDown('private_chat.kept_time_over', $tenantId, $gone);
            }
        }

        $out['planned'] = $this->plan($tenantId, $now);

        return $out;
    }

    /** Write down which chats have ended since last night, and which go on again. */
    private function markEnded(int $tenantId, int $now): void
    {
        $ended = self::ended();
        $since = $this->rule->since($tenantId, $now);
        $this->db->prepare("UPDATE private_chats AS g SET ended_on = :today WHERE g.tenant_id = :tid AND g.ended_on IS NULL AND {$ended}")
            ->execute([':tid' => $tenantId, ':today' => self::day($now), ':since' => $since, ':since2' => $since]);
        $this->db->prepare("UPDATE private_chats AS g SET ended_on = NULL, delete_on = NULL WHERE g.tenant_id = :tid AND g.ended_on IS NOT NULL AND NOT {$ended}")
            ->execute([':tid' => $tenantId, ':since' => $since, ':since2' => $since]);
    }

    /** Take back the plans that are too old, that a longer period has overtaken, or whose chat has an open report. */
    private function dropPlans(int $tenantId, int $now): void
    {
        $this->db->prepare('UPDATE private_chats AS g SET delete_on = NULL WHERE g.tenant_id = :tid AND g.delete_on IS NOT NULL AND (g.delete_on < :stale OR g.ended_on > :over OR ' . self::OPEN_REPORT . ')')
            ->execute([':tid' => $tenantId, ':stale' => self::day($now, -self::STALE_DAYS), ':over' => $this->over($tenantId, $now, self::NOTICE_DAYS)]);
    }

    /** @return list<int> the chats whose day has come */
    private function due(int $tenantId, int $now): array
    {
        $stmt = $this->db->prepare('SELECT g.conversation_id FROM private_chats g WHERE g.tenant_id = :tid AND g.delete_on <= :today AND g.ended_on <= :over AND NOT ' . self::OPEN_REPORT . ' ORDER BY g.conversation_id');
        $stmt->execute([':tid' => $tenantId, ':today' => self::day($now), ':over' => $this->over($tenantId, $now)]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** Count what goes in a week, say so in the audit log, and give each chat its day. */
    private function plan(int $tenantId, int $now): int
    {
        $ids = self::toPlan($this->db, $tenantId, $this->over($tenantId, $now, self::NOTICE_DAYS));
        if ($ids === []) {
            return 0;
        }
        $sum = ['chats' => 0, 'messages' => 0, 'files' => 0];
        $day = self::day($now, self::NOTICE_DAYS);
        $write = $this->db->prepare('UPDATE private_chats SET delete_on = :day WHERE tenant_id = :tid AND conversation_id = :id AND delete_on IS NULL');
        $this->db->beginTransaction();
        try {
            foreach ($ids as $id) {
                $one = $this->count($tenantId, $id);
                $sum['chats']++;
                $sum['messages'] += $one['messages'];
                $sum['files'] += $one['files'];
                $write->execute([':day' => $day, ':tid' => $tenantId, ':id' => $id]);
            }
            $this->writeDown('private_chat.deletion_planned', $tenantId, $sum + ['on' => $day]);
            $this->db->commit();
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }

        return $sum['chats'];
    }

    /** @return list<int> the chats without a day that ended on `$over` or before */
    private static function toPlan(PDO $db, int $tenantId, string $over): array
    {
        $stmt = $db->prepare('SELECT g.conversation_id FROM private_chats g WHERE g.tenant_id = :tid AND g.delete_on IS NULL AND g.ended_on <= :over AND NOT ' . self::OPEN_REPORT . ' ORDER BY g.conversation_id');
        $stmt->execute([':tid' => $tenantId, ':over' => $over]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Delete one chat. A file that can't be deleted stops it, with every row
     * still there. Files before it are gone already; the next night deletes them
     * again, which every storage takes as done.
     *
     * @return array{messages: int, files: int}|null null when it must stay after all
     */
    private function delete(int $tenantId, int $id, int $now): ?array
    {
        $this->db->beginTransaction();
        try {
            // A new report waits for this lock, and one that came first is seen by the next query.
            $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';
            $this->db->prepare("SELECT conversation_id FROM private_chats WHERE tenant_id = :tid AND conversation_id = :id{$lock}")->execute([':tid' => $tenantId, ':id' => $id]);
            $stmt = $this->db->prepare(
                'SELECT 1 FROM private_chats g WHERE g.tenant_id = :tid AND g.conversation_id = :id AND g.delete_on <= :today AND g.ended_on <= :over AND ' . self::ended() . ' AND NOT ' . self::OPEN_REPORT
            );
            $since = $this->rule->since($tenantId, $now);
            $stmt->execute([':tid' => $tenantId, ':id' => $id, ':today' => self::day($now), ':over' => $this->over($tenantId, $now), ':since' => $since, ':since2' => $since]);
            if ($stmt->fetchColumn() === false || !$this->switch->on($tenantId)) {
                $this->db->rollBack();

                return null;
            }
            $count = $this->count($tenantId, $id);
            $this->files->deleteForConversation($tenantId, $id);
            // Its messages, people, reports, kept words and settings go with it.
            $this->db->prepare("DELETE FROM conversations WHERE tenant_id = :tid AND id = :id AND kind = 'private'")->execute([':tid' => $tenantId, ':id' => $id]);
            $this->db->commit();

            return $count;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{messages: int, files: int} */
    private function count(int $tenantId, int $id): array
    {
        $stmt = $this->db->prepare(
            "SELECT (SELECT COUNT(*) FROM messages m WHERE m.tenant_id = c.tenant_id AND m.conversation_id = c.id) AS messages,
                    (SELECT COUNT(*) FROM chat_attachments a WHERE a.tenant_id = c.tenant_id AND a.conversation_id = c.id) AS files
               FROM conversations c WHERE c.tenant_id = :tid AND c.id = :id AND c.kind = 'private'"
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return ['messages' => (int) ($row['messages'] ?? 0), 'files' => (int) ($row['files'] ?? 0)];
    }

    /** The latest day a chat can have ended on to be over its time `$ahead` days from now. */
    private function over(int $tenantId, int $now, int $ahead = 0): string
    {
        return self::monthsBefore($this->settings->get($tenantId)['keep_months'], $now, $ahead);
    }

    private static function monthsBefore(int $months, int $now, int $ahead): string
    {
        return (new \DateTimeImmutable(self::day($now, $ahead), new \DateTimeZone('UTC')))->modify("-{$months} months")->format('Y-m-d');
    }

    /**
     * Whether the chat `g` has ended: a group whose list has, and two people
     * whom no list that goes on has on its two sides. It doesn't ask whether
     * the plugin is on, whether somebody takes messages, or whether they are
     * still in the workspace: when in doubt a chat is kept. Binds `:since` and
     * `:since2`.
     */
    private static function ended(): string
    {
        return "((g.type = 'group' AND NOT EXISTS (
                    SELECT 1 FROM chat_lists l WHERE l.tenant_id = g.tenant_id AND l.id = g.chat_list_id AND l.gone_at IS NULL AND (l.ends_on IS NULL OR l.ends_on >= :since)))
              OR (g.type = 'direct' AND NOT EXISTS (
                    SELECT 1 FROM chat_lists l
                      JOIN chat_list_people a ON a.tenant_id = l.tenant_id AND a.chat_list_id = l.id AND a.profile_id = g.low_profile_id
                      JOIN chat_list_people b ON b.tenant_id = l.tenant_id AND b.chat_list_id = l.id AND b.profile_id = g.high_profile_id AND b.side <> a.side
                     WHERE l.tenant_id = g.tenant_id AND l.gone_at IS NULL AND (l.ends_on IS NULL OR l.ends_on >= :since2))))";
    }

    private static function day(int $now, int $ahead = 0): string
    {
        return gmdate('Y-m-d', $now + $ahead * 86400);
    }

    /**
     * Write numbers in the audit log and make sure they are there: the logger
     * itself never says that it failed.
     *
     * @param array<string, int|string> $numbers
     */
    private function writeDown(string $action, int $tenantId, array $numbers): void
    {
        $before = $this->entries($action, $tenantId);
        $this->audit->record($action, ['tenant_id' => $tenantId, 'actor_user_id' => null, 'target_type' => 'private_chat', 'metadata' => $numbers]);
        try {
            $there = $this->entries($action, $tenantId) === $before + 1;
        } catch (\PDOException) {
            // PostgreSQL answers nothing more in a transaction where a write failed.
            $there = false;
        }
        if (!$there) {
            // The numbers are at least in the log.
            $this->logger?->error('[chat] the audit log does not have these numbers about private chats', ['tenant_id' => $tenantId, 'what' => $action] + $numbers);
            throw new NotInTheAuditLog("The audit entry {$action} was not written.");
        }
    }

    private function entries(string $action, int $tenantId): int
    {
        $stmt = $this->db->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id = :tid AND action = :action AND target_type = 'private_chat'");
        $stmt->execute([':tid' => $tenantId, ':action' => $action]);

        return (int) $stmt->fetchColumn();
    }
}
