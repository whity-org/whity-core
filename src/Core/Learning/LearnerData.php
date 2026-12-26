<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * What happens to a learner's data (design 57, sections 5 and 6): forgetting
 * one learner, a deleted Whity account, two contacts merged, and the nightly
 * keeping time. Each step works in one workspace, in one transaction, and
 * returns counts, never content, for the audit log.
 */
final class LearnerData
{
    /** How long a removal waits in the sync feed for the learner's devices. */
    public const REMOVALS_KEPT_DAYS = 90;

    /**
     * @param \Closure(): void|null $afterPick tests only: runs after the keeping job picked
     *                                       the enrolments to clear, before it clears them
     */
    public function __construct(private readonly PDO $db, private readonly ?\Closure $afterPick = null)
    {
    }

    /**
     * Deletes one learner's tests, answers, states and notes in this
     * workspace, ends their enrolments and open tests, and tells their
     * devices at the next sync.
     *
     * @return array{courses: int, sessions: int, responses: int, states: int, notes: int}
     */
    public function forget(int $tenantId, int $contactId, ?\DateTimeImmutable $at = null): array
    {
        return $this->inTransaction(function () use ($tenantId, $contactId, $at): array {
            $courses = $this->coursesOf($tenantId, $contactId);
            $counts = ['courses' => count($courses)];
            $counts['responses'] = $this->delete('learn_responses', $tenantId, $contactId);
            $counts['sessions'] = $this->delete('learn_sessions', $tenantId, $contactId);
            $counts['states'] = $this->delete('learn_item_state', $tenantId, $contactId);
            $counts['notes'] = $this->delete('learn_notes', $tenantId, $contactId);
            $this->db->prepare(
                "UPDATE learn_enrolments SET status = 'ended', ended_at = COALESCE(ended_at, :at), updated_at = :at2 WHERE tenant_id = :t AND contact_id = :p"
            )->execute([':at' => Clock::at($at), ':at2' => Clock::at($at), ':t' => $tenantId, ':p' => $contactId]);
            $this->removals($tenantId, $contactId, $courses, 'forgotten', $at);

            return $counts;
        });
    }

    /**
     * A customer deleted their Whity account: their notes, states and open
     * tests go, their answers stay but no longer point at them, so a
     * question's totals still count and nobody can tell whose they were.
     *
     * @param list<int> $contactIds the person's contacts in this workspace
     *
     * @return array{responses_unlinked: int, sessions: int, states: int, notes: int}
     */
    public function accountDeleted(int $tenantId, array $contactIds, ?\DateTimeImmutable $at = null): array
    {
        $counts = ['responses_unlinked' => 0, 'sessions' => 0, 'states' => 0, 'notes' => 0];
        foreach ($contactIds as $contactId) {
            $c = $this->inTransaction(function () use ($tenantId, $contactId, $at): array {
                $courses = $this->coursesOf($tenantId, $contactId);
                // Unlinked, and with new ids: the person's phone knows the old ones.
                $ids = $this->db->prepare('SELECT id FROM learn_responses WHERE tenant_id = :t AND contact_id = :p');
                $ids->execute([':t' => $tenantId, ':p' => $contactId]);
                $unlink = $this->db->prepare('UPDATE learn_responses SET contact_id = NULL, session_id = NULL, client_uuid = :u WHERE tenant_id = :t AND id = :i');
                $unlinked = 0;
                foreach ($ids->fetchAll(PDO::FETCH_COLUMN) as $id) {
                    $unlink->execute([':u' => self::newUuid(), ':t' => $tenantId, ':i' => (int) $id]);
                    $unlinked += $unlink->rowCount();
                }
                $out = [
                    'responses_unlinked' => $unlinked,
                    'sessions' => $this->delete('learn_sessions', $tenantId, $contactId),
                    'states' => $this->delete('learn_item_state', $tenantId, $contactId),
                    'notes' => $this->delete('learn_notes', $tenantId, $contactId),
                ];
                $this->db->prepare(
                    "UPDATE learn_enrolments SET status = 'ended', ended_at = COALESCE(ended_at, :at), updated_at = :at2 WHERE tenant_id = :t AND contact_id = :p"
                )->execute([':at' => Clock::at($at), ':at2' => Clock::at($at), ':t' => $tenantId, ':p' => $contactId]);
                $this->removals($tenantId, $contactId, $courses, 'deleted', $at);

                return $out;
            });
            foreach ($c as $k => $v) {
                $counts[$k] += $v;
            }
        }

        return $counts;
    }

    /**
     * Two contacts are one person: everything of `$from` moves to `$into`.
     * Where both had a state for a question the newer stays; where both had a
     * note they are joined, the newer first. Enrolments keep the earlier start
     * and stay active if either was. Run inside the merge's own transaction.
     */
    public function merge(int $tenantId, int $from, int $into): void
    {
        if ($from === $into) {
            return;
        }
        $p = [':t' => $tenantId, ':from' => $from, ':into' => $into];
        // Enrolments: one per course and contact.
        $rows = $this->db->prepare('SELECT * FROM learn_enrolments WHERE tenant_id = :t AND contact_id = :from');
        $rows->execute([':t' => $tenantId, ':from' => $from]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $e) {
            $other = $this->db->prepare('SELECT * FROM learn_enrolments WHERE tenant_id = :t AND contact_id = :into AND course_id = :c');
            $other->execute([':t' => $tenantId, ':into' => $into, ':c' => $e['course_id']]);
            $o = $other->fetch(PDO::FETCH_ASSOC);
            if (!is_array($o)) {
                $this->db->prepare('UPDATE learn_enrolments SET contact_id = :into WHERE tenant_id = :t AND id = :id')->execute([':into' => $into, ':t' => $tenantId, ':id' => $e['id']]);
                continue;
            }
            $active = $e['status'] === 'active' || $o['status'] === 'active';
            $this->db->prepare(
                'UPDATE learn_enrolments SET status = :s, started_at = :start, ended_at = :end, group_ref = COALESCE(group_ref, :g) WHERE tenant_id = :t AND id = :id'
            )->execute([
                ':s' => $active ? 'active' : 'ended', ':start' => min((string) $e['started_at'], (string) $o['started_at']),
                ':end' => $active ? null : max((string) $e['ended_at'], (string) $o['ended_at']), ':g' => $e['group_ref'], ':t' => $tenantId, ':id' => $o['id'],
            ]);
            $this->db->prepare('DELETE FROM learn_enrolments WHERE tenant_id = :t AND id = :id')->execute([':t' => $tenantId, ':id' => $e['id']]);
        }
        $this->db->prepare('UPDATE learn_sessions SET contact_id = :into WHERE tenant_id = :t AND contact_id = :from')->execute($p);
        $this->db->prepare('UPDATE learn_responses SET contact_id = :into WHERE tenant_id = :t AND contact_id = :from')->execute($p);
        $this->mergeRows('learn_item_state', $tenantId, $from, $into, function (array $a, array $b): ?array {
            return strcmp((string) $a['updated_at'], (string) $b['updated_at']) >= 0 ? null : $b;
        });
        $this->mergeRows('learn_notes', $tenantId, $from, $into, function (array $kept, array $moved): array {
            [$newer, $older] = strcmp((string) $kept['updated_at'], (string) $moved['updated_at']) >= 0 ? [$kept, $moved] : [$moved, $kept];

            return ['body' => $newer['body'] . "\n\n" . $older['body'], 'updated_at' => $newer['updated_at']];
        });
        $this->db->prepare('UPDATE learn_sync_removals SET contact_id = :into WHERE tenant_id = :t AND contact_id = :from')->execute($p);
    }

    /**
     * A learner's own learning in one workspace, for their own export
     * (design 57, section 6): their courses, tests, answers, question states
     * and notes. Empty when they have none.
     *
     * @param list<int> $contactIds
     *
     * @return array<string, array<int, array<string, mixed>>>
     */
    public function export(int $tenantId, array $contactIds): array
    {
        if ($contactIds === []) {
            return [];
        }
        $p = [':t' => $tenantId];
        $in = [];
        foreach ($contactIds as $i => $c) {
            $in[] = ':c' . $i;
            $p[':c' . $i] = $c;
        }
        $mine = 'contact_id IN (' . implode(', ', $in) . ')';
        $rows = function (string $sql) use ($p): array {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($p);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };
        $json = static fn (?string $v): mixed => $v === null ? null : json_decode($v, true, 16, JSON_THROW_ON_ERROR);
        $out = [
            'courses' => array_map(static fn (array $r): array => ['course' => (string) $r['handle'], 'title' => $json($r['title']), 'group' => $r['group_ref'], 'status' => (string) $r['status'], 'started_at' => $r['started_at'], 'ended_at' => $r['ended_at']],
                $rows("SELECT c.handle, c.title, e.group_ref, e.status, e.started_at, e.ended_at FROM learn_enrolments e JOIN learn_courses c ON c.tenant_id = e.tenant_id AND c.id = e.course_id WHERE e.tenant_id = :t AND e.{$mine} ORDER BY e.id")),
            'tests' => array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'course' => (string) $r['handle'], 'mode' => (string) $r['mode'], 'state' => (string) $r['state'], 'time_used_s' => (int) $r['time_used_s'], 'started_at' => $r['created_at'], 'submitted_at' => $r['submitted_at']],
                $rows("SELECT s.id, c.handle, s.mode, s.state, s.time_used_s, s.created_at, s.submitted_at FROM learn_sessions s JOIN learn_courses c ON c.tenant_id = s.tenant_id AND c.id = s.course_id WHERE s.tenant_id = :t AND s.{$mine} ORDER BY s.id")),
            'answers' => array_map(static fn (array $r): array => ['question' => (string) $r['uid'], 'test_id' => $r['session_id'] === null ? null : (int) $r['session_id'], 'answer' => $json($r['answer']), 'correct' => $r['correct'] === null ? null : DbBool::of($r['correct']), 'seconds' => $r['seconds'] === null ? null : (int) $r['seconds'], 'answered_at' => $r['answered_at']],
                // An open timed test's answers say nothing about right or wrong, here either.
                $rows("SELECT i.uid, r.session_id, r.answer, CASE WHEN s.mode = 'timed' AND s.state <> 'submitted' THEN NULL ELSE r.correct END AS correct, r.seconds, r.answered_at
                         FROM learn_responses r JOIN learn_items i ON i.tenant_id = r.tenant_id AND i.id = r.item_id
                         LEFT JOIN learn_sessions s ON s.tenant_id = r.tenant_id AND s.id = r.session_id
                        WHERE r.tenant_id = :t AND r.{$mine} ORDER BY r.id")),
            'question_states' => array_map(static fn (array $r): array => ['question' => (string) $r['uid'], 'seen' => (int) $r['seen'], 'flagged' => DbBool::of($r['flagged']), 'crossed_out' => $json($r['struck'])],
                $rows("SELECT i.uid, s.seen, s.flagged, s.struck FROM learn_item_state s JOIN learn_items i ON i.tenant_id = s.tenant_id AND i.id = s.item_id WHERE s.tenant_id = :t AND s.{$mine} ORDER BY s.id")),
            'notes' => array_map(static fn (array $r): array => ['question' => (string) $r['uid'], 'note' => (string) $r['body'], 'updated_at' => $r['updated_at']],
                $rows("SELECT i.uid, n.body, n.updated_at FROM learn_notes n JOIN learn_items i ON i.tenant_id = n.tenant_id AND i.id = n.item_id WHERE n.tenant_id = :t AND n.{$mine} ORDER BY n.id")),
        ];

        return array_filter($out, static fn (array $v): bool => $v !== []);
    }

    /**
     * The nightly keeping job for one workspace: tests, answers and states of
     * enrolments that ended more than `$months` ago are deleted, unless the
     * learner is enrolled in that course again; removals older than 90 days go
     * too. It runs whether learning is on or off.
     *
     * @return array{responses: int, sessions: int, states: int, notes: int, removals: int}
     */
    public function keep(int $tenantId, int $months, \DateTimeImmutable $now, bool $count = false): array
    {
        $cut = Clock::at($now->modify('-' . max(3, min(60, $months)) . ' months'));
        // A dry run counts what tonight would end too, so its numbers are tonight's.
        $wouldEnd = $this->endUnused($tenantId, $cut, $count);
        $ended = "SELECT e.contact_id, e.course_id FROM learn_enrolments e
                   WHERE e.tenant_id = :t AND e.status = 'ended' AND e.ended_at IS NOT NULL AND e.ended_at < :cut";
        $pairs = $this->db->prepare($ended);
        $pairs->execute([':t' => $tenantId, ':cut' => $cut]);
        $picked = [...$pairs->fetchAll(PDO::FETCH_ASSOC), ...$wouldEnd];
        $counts = ['responses' => 0, 'sessions' => 0, 'states' => 0, 'notes' => 0, 'removals' => 0];
        if ($this->afterPick !== null) {
            ($this->afterPick)();
        }
        foreach ($picked as $pair) {
            $c = $this->inTransaction(function () use ($tenantId, $pair, $count, $cut, $now): array {
                $q = [':t' => $tenantId, ':p' => (int) $pair['contact_id'], ':c' => (int) $pair['course_id']];
                if (!$count) {
                    // Still ended, and long enough ago? Someone enrolled again since the
                    // pick keeps everything. The row stays locked until this commits.
                    // The lock is PostgreSQL's; SQLite (local tests) holds the whole database in a write.
                    $lock = $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql' ? ' FOR UPDATE' : '';
                    $still = $this->db->prepare(
                        "SELECT id FROM learn_enrolments WHERE tenant_id = :t AND contact_id = :p AND course_id = :c
                            AND status = 'ended' AND ended_at IS NOT NULL AND ended_at < :cut{$lock}"
                    );
                    $still->execute($q + [':cut' => $cut]);
                    if ($still->fetchColumn() === false) {
                        return [];
                    }
                }
                $items = 'SELECT id FROM learn_items WHERE tenant_id = :t AND course_id = :c';
                $parts = [
                    'responses' => ['learn_responses', 'tenant_id = :t AND contact_id = :p AND course_id = :c'],
                    'sessions' => ['learn_sessions', 'tenant_id = :t AND contact_id = :p AND course_id = :c'],
                    'states' => ['learn_item_state', "tenant_id = :t AND contact_id = :p AND item_id IN ({$items})"],
                    'notes' => ['learn_notes', "tenant_id = :t AND contact_id = :p AND item_id IN ({$items})"],
                ];
                $out = [];
                foreach ($parts as $name => [$table, $where]) {
                    $stmt = $this->db->prepare(($count ? "SELECT COUNT(*) FROM {$table}" : "DELETE FROM {$table}") . " WHERE {$where}");
                    $stmt->execute($q);
                    $out[$name] = $count ? (int) $stmt->fetchColumn() : $stmt->rowCount();
                }

                if (!$count && array_sum($out) > 0) {
                    // The learner's devices drop their copy of this course too.
                    $this->removals($tenantId, (int) $pair['contact_id'], [(int) $pair['course_id']], 'expired', $now);
                }

                return $out;
            });
            foreach ($c as $k => $v) {
                $counts[$k] += $v;
            }
        }
        // Answers of deleted accounts point at nobody; they go with the same keeping time.
        $unlinked = $this->db->prepare(($count ? 'SELECT COUNT(*) FROM' : 'DELETE FROM') . ' learn_responses WHERE tenant_id = :t AND contact_id IS NULL AND answered_at < :cut');
        $unlinked->execute([':t' => $tenantId, ':cut' => $cut]);
        $counts['responses'] += $count ? (int) $unlinked->fetchColumn() : $unlinked->rowCount();
        $old = Clock::at($now->modify('-' . self::REMOVALS_KEPT_DAYS . ' days'));
        $removals = $this->db->prepare(($count ? 'SELECT COUNT(*) FROM' : 'DELETE FROM') . ' learn_sync_removals WHERE tenant_id = :t AND created_at < :old');
        $removals->execute([':t' => $tenantId, ':old' => $old]);
        $counts['removals'] = $count ? (int) $removals->fetchColumn() : $removals->rowCount();

        return $counts;
    }

    /**
     * What a learner's devices must remove since `$since`.
     *
     * @param list<int> $contactIds
     *
     * @return list<array{course_id: int, reason: string, at: string}>
     */
    public function removalsSince(int $tenantId, array $contactIds, string $since, ?int $profileId = null): array
    {
        if ($contactIds === [] && $profileId === null) {
            return [];
        }
        $who = [];
        $args = [$tenantId];
        if ($contactIds !== []) {
            $who[] = 'contact_id IN (' . implode(',', array_fill(0, count($contactIds), '?')) . ')';
            $args = [...$args, ...$contactIds];
        }
        if ($profileId !== null) {
            $who[] = 'profile_id = ?';
            $args[] = $profileId;
        }
        $stmt = $this->db->prepare('SELECT course_id, reason, created_at FROM learn_sync_removals WHERE tenant_id = ? AND (' . implode(' OR ', $who) . ') AND created_at > ? ORDER BY created_at, id');
        $stmt->execute([...$args, $since]);

        return array_values(array_map(static fn (array $r): array => ['course_id' => (int) $r['course_id'], 'reason' => (string) $r['reason'], 'at' => (string) $r['created_at']], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * An enrolment nobody ended, with no test or answer for the keeping time,
     * ends by itself, dated its last use; the rule for ended enrolments then
     * applies (design 57, section 5). Counting changes nothing.
     */
    /**
     * @return list<array{contact_id: int, course_id: int}> in a dry run, the
     *         enrolments it would end (and changes nothing); otherwise none
     */
    private function endUnused(int $tenantId, string $cut, bool $count): array
    {
        $items = 'SELECT i.id FROM learn_items i WHERE i.tenant_id = e.tenant_id AND i.course_id = e.course_id';
        $stmt = $this->db->prepare(
            "SELECT e.id, e.contact_id, e.course_id, e.started_at,
                    (SELECT MAX(r.answered_at) FROM learn_responses r WHERE r.tenant_id = e.tenant_id AND r.course_id = e.course_id AND r.contact_id = e.contact_id) AS last_answer,
                    (SELECT MAX(s.updated_at) FROM learn_sessions s WHERE s.tenant_id = e.tenant_id AND s.course_id = e.course_id AND s.contact_id = e.contact_id) AS last_test,
                    (SELECT MAX(n.updated_at) FROM learn_notes n WHERE n.tenant_id = e.tenant_id AND n.contact_id = e.contact_id AND n.item_id IN ({$items})) AS last_note,
                    (SELECT MAX(st.updated_at) FROM learn_item_state st WHERE st.tenant_id = e.tenant_id AND st.contact_id = e.contact_id AND st.item_id IN ({$items}) AND (st.flagged OR st.struck <> '[]')) AS last_flag
               FROM learn_enrolments e
              WHERE e.tenant_id = :t AND e.status = 'active' AND e.started_at < :cut"
        );
        $stmt->execute([':t' => $tenantId, ':cut' => $cut]);
        $end = $this->db->prepare("UPDATE learn_enrolments SET status = 'ended', ended_at = :at, updated_at = :now WHERE tenant_id = :t AND id = :i AND status = 'active'");
        $would = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $e) {
            // Notes and flags are use too: someone still reading isn't gone. (A
            // question's state row alone isn't: answering touches it with today's date.)
            $last = max((string) $e['started_at'], (string) ($e['last_answer'] ?? ''), (string) ($e['last_test'] ?? ''), (string) ($e['last_note'] ?? ''), (string) ($e['last_flag'] ?? ''));
            if ($last >= $cut) {
                continue;
            }
            if ($count) {
                $would[] = ['contact_id' => (int) $e['contact_id'], 'course_id' => (int) $e['course_id']];
            } else {
                $end->execute([':at' => $last, ':now' => Clock::at(), ':t' => $tenantId, ':i' => (int) $e['id']]);
            }
        }

        return $would;
    }

    /** A random version 4 UUID. */
    private static function newUuid(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);

        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20);
    }

    /** @return list<int> */
    private function coursesOf(int $tenantId, int $contactId): array
    {
        $stmt = $this->db->prepare(
            'SELECT course_id FROM learn_enrolments WHERE tenant_id = :t AND contact_id = :p
             UNION SELECT course_id FROM learn_sessions WHERE tenant_id = :t2 AND contact_id = :p2'
        );
        $stmt->execute([':t' => $tenantId, ':p' => $contactId, ':t2' => $tenantId, ':p2' => $contactId]);

        return array_values(array_unique(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
    }

    /** @param list<int> $courses */
    private function removals(int $tenantId, int $contactId, array $courses, string $reason, ?\DateTimeImmutable $at): void
    {
        foreach ($courses as $courseId) {
            // The person's profile too, so the note outlives a deleted contact.
            $this->db->prepare(
                'INSERT INTO learn_sync_removals (tenant_id, contact_id, profile_id, course_id, reason, created_at)
                 SELECT :t, :p, c.profile_id, :c, :r, :at FROM contacts c WHERE c.tenant_id = :t2 AND c.id = :p2'
            )->execute([':t' => $tenantId, ':p' => $contactId, ':c' => $courseId, ':r' => $reason, ':at' => Clock::at($at), ':t2' => $tenantId, ':p2' => $contactId]);
        }
    }

    private function delete(string $table, int $tenantId, int $contactId): int
    {
        $stmt = $this->db->prepare("DELETE FROM {$table} WHERE tenant_id = :t AND contact_id = :p");
        $stmt->execute([':t' => $tenantId, ':p' => $contactId]);

        return $stmt->rowCount();
    }

    /**
     * Moves per-question rows; where both contacts have one, `$decide` gets
     * (kept, moved) and returns the columns to set on the kept row, or null to
     * leave it, and the moved row is deleted.
     *
     * @param callable(array<string, mixed>, array<string, mixed>): ?array<string, mixed> $decide
     */
    private function mergeRows(string $table, int $tenantId, int $from, int $into, callable $decide): void
    {
        $rows = $this->db->prepare("SELECT * FROM {$table} WHERE tenant_id = :t AND contact_id = :from");
        $rows->execute([':t' => $tenantId, ':from' => $from]);
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $moved) {
            $kept = $this->db->prepare("SELECT * FROM {$table} WHERE tenant_id = :t AND contact_id = :into AND item_id = :i");
            $kept->execute([':t' => $tenantId, ':into' => $into, ':i' => $moved['item_id']]);
            $k = $kept->fetch(PDO::FETCH_ASSOC);
            if (!is_array($k)) {
                $this->db->prepare("UPDATE {$table} SET contact_id = :into WHERE tenant_id = :t AND id = :id")->execute([':into' => $into, ':t' => $tenantId, ':id' => $moved['id']]);
                continue;
            }
            $set = $decide($k, $moved);
            if ($set !== null) {
                $cols = array_values(array_diff(array_keys($set), ['id', 'tenant_id', 'contact_id', 'item_id', 'version']));
                $sql = implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", $cols));
                $params = [':t' => $tenantId, ':id' => $k['id']];
                foreach ($cols as $c) {
                    $params[':' . $c] = $set[$c];
                }
                $this->db->prepare("UPDATE {$table} SET {$sql}, version = version + 1 WHERE tenant_id = :t AND id = :id")->execute($params);
            }
            $this->db->prepare("DELETE FROM {$table} WHERE tenant_id = :t AND id = :id")->execute([':t' => $tenantId, ':id' => $moved['id']]);
        }
    }

    /**
     * @template T
     *
     * @param callable(): T $work
     *
     * @return T
     */
    private function inTransaction(callable $work): mixed
    {
        if ($this->db->inTransaction()) {
            return $work();
        }
        $this->db->beginTransaction();
        try {
            $out = $work();
            $this->db->commit();

            return $out;
        } catch (\Throwable $e) {
            $this->db->rollBack();
            throw $e;
        }
    }
}
