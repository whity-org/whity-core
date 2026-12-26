<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;

/**
 * A learner's tests, answers, question states and notes (design 57, sections
 * 3 and 9). The caller has already found the learner's contact in the course
 * through {@see Enrolments::learnerIn()}; everything here is that contact's
 * own, and another learner's row answers 404. Every query binds the
 * workspace.
 *
 * The phone sends each test and answer with its own `client_uuid`: the same
 * one twice is stored once and answered with what was stored, and the same
 * id with a different answer is a conflict.
 */
final class Practice
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/';

    public const MAX_QUESTIONS = 200;
    public const MAX_FILTERS_BYTES = 2000;
    public const MAX_FILTERS_DEPTH = 3;
    /** Six hours: longer than any sitting. */
    public const MAX_TIME_LIMIT = 21600;

    /**
     * A timed test whose start reached core within this many seconds of the
     * test starting on the phone is timed by core; later (started offline),
     * core can't know when it really began, so it is "timed on the phone".
     */
    public const START_SLACK = 120;

    /** Seconds past a timed test's limit before an answer counts as late. */
    public const GRACE = 60;

    /** The longest a phone may say an answer or a start waited before it was sent. */
    private const MAX_WAITED = 90 * 86400;

    /**
     * Answers that count in results and question states: not late, and not
     * in a timed test that is still open. For a query with `learn_responses r`.
     */
    public const COUNTED = "NOT r.late AND NOT EXISTS (SELECT 1 FROM learn_sessions cs WHERE cs.tenant_id = r.tenant_id AND cs.id = r.session_id AND cs.mode = 'timed' AND cs.state <> 'submitted')";

    public function __construct(private readonly PDO $db, private readonly Items $items)
    {
    }

    /**
     * Starts a test, or answers with the one already made for this
     * `client_uuid`. Every question it names must be a published one of
     * this course; the filters are the phone's own and kept small.
     *
     * `$elapsed`: seconds the test had run on the phone when its start was
     * sent (the phone's own clock difference, so a wrong date doesn't
     * matter). Within START_SLACK, core times the test from its own clock.
     *
     * @param array<mixed>         $versionIds as sent: checked here
     * @param array<string, mixed> $filters
     *
     * @return array<string, mixed> the stored test
     */
    public function startSession(int $tenantId, int $courseId, int $contactId, string $clientUuid, string $mode, array $versionIds, array $filters = [], ?int $timeLimit = null, ?int $elapsed = null): array
    {
        $this->uuid($clientUuid);
        if (!in_array($mode, ['tutor', 'timed'], true)) {
            throw LearningRefused::field('mode', 'A test is tutor or timed');
        }
        if ($versionIds === [] || count($versionIds) > self::MAX_QUESTIONS || array_filter($versionIds, static fn (mixed $v): bool => !is_int($v) || $v < 1) !== []) {
            throw LearningRefused::field('item_version_ids', 'A test has 1 to ' . self::MAX_QUESTIONS . ' questions');
        }
        /** @var list<int> $versionIds checked just above */
        $versionIds = array_values($versionIds);
        $filtersJson = json_encode($filters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($filtersJson) > self::MAX_FILTERS_BYTES || !self::shallow($filters, self::MAX_FILTERS_DEPTH)) {
            throw LearningRefused::field('filters', 'Filters are at most ' . self::MAX_FILTERS_BYTES . ' bytes and ' . self::MAX_FILTERS_DEPTH . ' levels deep');
        }
        if ($mode === 'tutor' && $this->timedOnly($tenantId, $courseId)) {
            throw LearningRefused::field('mode', 'This course has timed tests only');
        }
        if ($timeLimit !== null && ($timeLimit < 1 || $timeLimit > self::MAX_TIME_LIMIT)) {
            throw LearningRefused::field('time_limit_s', 'A time limit is 1 to ' . self::MAX_TIME_LIMIT . ' seconds');
        }
        if ($elapsed !== null && ($elapsed < 0 || $elapsed > self::MAX_WAITED)) {
            throw LearningRefused::field('elapsed_s', 'Seconds since the test started are 0 to ' . self::MAX_WAITED);
        }
        $existing = $this->sessionByUuid($tenantId, $clientUuid);
        if ($existing === null) {
            $this->items->checkHeld($tenantId, $courseId, $versionIds);
            $this->db->prepare(
                'INSERT INTO learn_sessions (tenant_id, client_uuid, contact_id, course_id, mode, filters, item_version_ids, time_limit_s, started_at, timed_by)
                 VALUES (:t, :u, :p, :c, :m, :f, :v, :l, :st, :by) ON CONFLICT DO NOTHING'
            )->execute([
                ':t' => $tenantId, ':u' => $clientUuid, ':p' => $contactId, ':c' => $courseId, ':m' => $mode, ':f' => $filtersJson,
                ':v' => json_encode(array_values(array_unique($versionIds)), JSON_THROW_ON_ERROR), ':l' => $mode === 'timed' ? $timeLimit : null,
                ':st' => Clock::at((new \DateTimeImmutable('now'))->modify('-' . ($elapsed ?? 0) . ' seconds')),
                ':by' => $mode !== 'timed' ? null : (($elapsed ?? 0) <= self::START_SLACK ? 'core' : 'phone'),
            ]);
            // Another device may have made it a moment ago: read what is stored.
            $existing = $this->sessionByUuid($tenantId, $clientUuid);
        }
        if ($existing === null || (int) $existing['contact_id'] !== $contactId || (int) $existing['course_id'] !== $courseId) {
            throw LearningRefused::conflict('That test id is already used');
        }

        return $this->sessionOut($existing);
    }

    /**
     * Time used and state, only when `$ifMatch` is the stored version; two
     * devices at once get one success and one conflict. Submitting a timed
     * test is when its answers start to count.
     *
     * @return array<string, mixed>
     */
    public function updateSession(int $tenantId, int $contactId, int $sessionId, int $ifMatch, ?int $timeUsed, ?string $state): array
    {
        $s = $this->session($tenantId, $contactId, $sessionId);
        if ((int) $s['version'] !== $ifMatch) {
            throw LearningRefused::conflict('This test changed on another device', ['current' => $this->sessionOut($s)]);
        }
        if ($s['state'] === 'submitted') {
            throw LearningRefused::conflict('This test was already submitted', ['current' => $this->sessionOut($s)]);
        }
        if ($state !== null && !in_array($state, ['open', 'paused', 'submitted'], true)) {
            throw LearningRefused::field('state', 'A test is open, paused or submitted');
        }
        if ($timeUsed !== null && ($timeUsed < 0 || $timeUsed > 86400)) {
            throw LearningRefused::field('time_used_s', 'Time used is 0 to 86400 seconds');
        }
        $now = Clock::at();
        $newState = $state ?? (string) $s['state'];
        if ($newState === 'submitted' && self::timedByCore($s)) {
            // Core's clock counts: no more time used than really passed.
            $passed = max(0, (new \DateTimeImmutable($now . ' UTC'))->getTimestamp() - (new \DateTimeImmutable($s['started_at'] . ' UTC'))->getTimestamp());
            $timeUsed = min($timeUsed ?? (int) $s['time_used_s'], $passed);
        }
        $changed = $this->inTransaction(function () use ($tenantId, $contactId, $sessionId, $ifMatch, $timeUsed, $s, $newState, $now): bool {
            $update = $this->db->prepare(
                'UPDATE learn_sessions SET time_used_s = :used, state = :state, version = version + 1, updated_at = :at,
                        submitted_at = CASE WHEN :state2 = \'submitted\' THEN :at2 ELSE submitted_at END
                  WHERE tenant_id = :t AND id = :i AND contact_id = :p AND version = :v'
            );
            $update->execute([
                ':used' => $timeUsed ?? (int) $s['time_used_s'], ':state' => $newState, ':state2' => $newState,
                ':at' => $now, ':at2' => $now, ':t' => $tenantId, ':i' => $sessionId, ':p' => $contactId, ':v' => $ifMatch,
            ]);
            if ($update->rowCount() === 0) {
                return false;
            }
            if ($newState === 'submitted' && $s['mode'] === 'timed') {
                $this->countTimedAnswers($tenantId, $contactId, $sessionId);
            }

            return true;
        });
        $current = $this->session($tenantId, $contactId, $sessionId);
        if (!$changed) {
            throw LearningRefused::conflict('This test changed on another device', ['current' => $this->sessionOut($current)]);
        }

        return $this->sessionOut($current);
    }

    /**
     * Stores one answer, marked here; the phone's own mark is kept beside it.
     * Only the marked parts of the answer are stored.
     *
     * In a test, the question must be one the test holds. In a timed test
     * that is still open, the reply says nothing about right or wrong and the
     * answer doesn't count yet; it counts once the test is submitted. An
     * answer that arrives after submitting (a phone's queue) counts if it was
     * given before submitting and the review wasn't opened yet; otherwise it
     * is kept, marked late, and never counts. In a timed test core times
     * ([timedByCore]), an answer given after the limit and GRACE is kept and
     * marked late too, never refused.
     *
     * `$waited`: seconds the answer waited on the phone before it was sent
     * (the phone's own clock difference). Core then knows when it was given
     * on its own clock: the time it arrived, less that wait. Without it, the
     * time it arrived.
     *
     * @param array<string, mixed> $answer
     *
     * @return array{stored: bool, response: array<string, mixed>}
     */
    public function answer(int $tenantId, int $courseId, int $contactId, string $clientUuid, ?int $sessionId, int $itemId, int $versionId, array $answer, ?bool $clientCorrect, int $seconds, bool $changed, \DateTimeImmutable $answeredAt, ?int $waited = null): array
    {
        $this->uuid($clientUuid);
        $session = $sessionId === null ? null : $this->session($tenantId, $contactId, $sessionId);
        if ($session !== null && (int) $session['course_id'] !== $courseId) {
            throw LearningRefused::notFound('Test');
        }
        if ($session === null && $this->timedOnly($tenantId, $courseId)) {
            // Marked at once, an answer outside a test would tell its key.
            throw LearningRefused::field('session_uuid', 'In this course every answer belongs to a timed test');
        }
        $existing = $this->responseByUuid($tenantId, $clientUuid);
        if ($existing === null) {
            $version = $this->items->answerable($tenantId, $courseId, $itemId, $versionId);
            if (!Marking::isWellFormed($version['type_key'], $answer)) {
                throw LearningRefused::field('answer', "This answer doesn't fit the question");
            }
            $body = json_encode(Marking::stored($version['type_key'], $answer), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($session !== null && !in_array($versionId, self::heldIds($session), true)) {
                throw LearningRefused::field('item_version_id', "This test doesn't hold that question");
            }
            $at = Clock::at($answeredAt);
            $given = Clock::at((new \DateTimeImmutable('now'))->modify('-' . max(0, min($waited ?? 0, self::MAX_WAITED)) . ' seconds'));
            $late = $session !== null && $session['state'] === 'submitted'
                && ($session['review_opened_at'] !== null || ($waited === null ? $at : $given) > (string) $session['submitted_at']);
            if ($session !== null && self::timedByCore($session) && $session['time_limit_s'] !== null) {
                $deadline = Clock::at((new \DateTimeImmutable($session['started_at'] . ' UTC'))->modify('+' . ((int) $session['time_limit_s'] + self::GRACE) . ' seconds'));
                $late = $late || $given > $deadline;
            }
            $countsNow = !$late && !($session !== null && $session['mode'] === 'timed' && $session['state'] !== 'submitted');
            $correct = Marking::isCorrect($version['type_key'], $version['answer_key'], $answer);
            $stored = $this->inTransaction(function () use ($tenantId, $clientUuid, $sessionId, $contactId, $courseId, $itemId, $versionId, $body, $correct, $clientCorrect, $seconds, $changed, $late, $at, $countsNow): bool {
                $insert = $this->db->prepare(
                    'INSERT INTO learn_responses (tenant_id, client_uuid, session_id, contact_id, course_id, item_id, item_version_id, answer, correct, client_correct, seconds, changed, late, answered_at)
                     VALUES (:t, :u, :s, :p, :c, :i, :v, :a, :ok, :cok, :sec, :ch, :late, :at) ON CONFLICT DO NOTHING'
                );
                $insert->execute([
                    ':t' => $tenantId, ':u' => $clientUuid, ':s' => $sessionId, ':p' => $contactId, ':c' => $courseId, ':i' => $itemId, ':v' => $versionId,
                    ':a' => $body, ':ok' => $correct ? 1 : 0, ':cok' => $clientCorrect === null ? null : ($clientCorrect ? 1 : 0),
                    ':sec' => max(0, min($seconds, 86400)), ':ch' => $changed ? 1 : 0, ':late' => $late ? 1 : 0, ':at' => $at,
                ]);
                if ($insert->rowCount() === 0) {
                    return false;
                }
                if (!$late) {
                    $this->seen($tenantId, $contactId, $itemId, $countsNow ? $correct : null);
                }

                return true;
            });
            if ($stored) {
                return ['stored' => true, 'response' => $this->responseOut((array) $this->responseByUuid($tenantId, $clientUuid))];
            }
            $existing = $this->responseByUuid($tenantId, $clientUuid);
            if ($existing === null) {
                throw LearningRefused::conflict('That answer id is already used for another answer');
            }
            $answer = json_decode($body, true, 4, JSON_THROW_ON_ERROR);
        }
        $same = (int) $existing['contact_id'] === $contactId && (int) $existing['item_version_id'] === $versionId
            && json_decode((string) $existing['answer'], true, 4, JSON_THROW_ON_ERROR) == self::storedShape($existing, $answer);
        if (!$same) {
            throw LearningRefused::conflict('That answer id is already used for another answer');
        }

        return ['stored' => false, 'response' => $this->responseOut($existing)];
    }

    /**
     * A submitted test's questions as the test held them, with keys and
     * reasons only for the questions answered in it (a test submitted empty
     * gives no keys), and the answers. Opening it is noted: an answer that
     * arrives after that is late and never counts.
     *
     * @return array{session: array<string, mixed>, items: list<array<string, mixed>>, answers: list<array<string, mixed>>}
     */
    public function review(int $tenantId, int $contactId, int $sessionId): array
    {
        $s = $this->session($tenantId, $contactId, $sessionId);
        if ($s['state'] !== 'submitted') {
            throw LearningRefused::conflict('Finish the test to see its answers');
        }
        if ($s['review_opened_at'] === null) {
            $this->db->prepare('UPDATE learn_sessions SET review_opened_at = :at WHERE tenant_id = :t AND id = :i AND contact_id = :p AND review_opened_at IS NULL')
                ->execute([':at' => Clock::at(), ':t' => $tenantId, ':i' => $sessionId, ':p' => $contactId]);
        }
        $answers = $this->db->prepare('SELECT * FROM learn_responses WHERE tenant_id = :t AND session_id = :s AND contact_id = :p ORDER BY answered_at, id');
        $answers->execute([':t' => $tenantId, ':s' => $sessionId, ':p' => $contactId]);
        $rows = $answers->fetchAll(PDO::FETCH_ASSOC);
        $answered = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['item_version_id'], $rows)));

        return [
            'session' => $this->sessionOut($s),
            'items' => $this->items->held($tenantId, (int) $s['course_id'], self::heldIds($s), $answered),
            'answers' => array_values(array_map(fn (array $r): array => $this->responseOut($r, true), $rows)),
        ];
    }

    /**
     * Flag and crossed-out choices, only when `$ifMatch` is the stored version
     * (0 for a question with no state yet). Two devices at once: one wins,
     * the other gets a conflict with what is stored.
     *
     * @param array<mixed>|null $struck as sent: checked here
     *
     * @return array<string, mixed>
     */
    public function setState(int $tenantId, int $courseId, int $contactId, int $itemId, int $ifMatch, ?bool $flagged, ?array $struck): array
    {
        $this->inCourse($tenantId, $courseId, $itemId);
        if ($struck !== null && (count($struck) > 12 || !array_is_list($struck) || array_filter($struck, static fn (mixed $s): bool => !is_string($s) || $s === '' || strlen($s) > 64) !== [])) {
            throw LearningRefused::field('struck', 'Cross out at most 12 choices, by id');
        }
        $row = $this->stateRow($tenantId, $contactId, $itemId);
        if ((int) ($row['version'] ?? 0) !== $ifMatch) {
            throw LearningRefused::conflict('This changed on another device', ['current' => $this->stateOut($row, $itemId)]);
        }
        $struckJson = $struck === null ? null : json_encode(array_values(array_unique($struck)), JSON_THROW_ON_ERROR);
        if ($row === null) {
            $write = $this->db->prepare(
                'INSERT INTO learn_item_state (tenant_id, contact_id, item_id, flagged, struck, updated_at) VALUES (:t, :p, :i, :f, :s, :at) ON CONFLICT DO NOTHING'
            );
            $write->execute([':t' => $tenantId, ':p' => $contactId, ':i' => $itemId, ':f' => $flagged ? 1 : 0, ':s' => $struckJson ?? '[]', ':at' => Clock::at()]);
        } else {
            $write = $this->db->prepare(
                'UPDATE learn_item_state SET flagged = :f, struck = :s, version = version + 1, updated_at = :at
                  WHERE tenant_id = :t AND contact_id = :p AND item_id = :i AND version = :v'
            );
            $write->execute([
                ':f' => ($flagged ?? $this->bool($row['flagged'])) ? 1 : 0, ':s' => $struckJson ?? $row['struck'], ':at' => Clock::at(),
                ':t' => $tenantId, ':p' => $contactId, ':i' => $itemId, ':v' => $ifMatch,
            ]);
        }
        $now = $this->stateRow($tenantId, $contactId, $itemId);
        if ($write->rowCount() === 0) {
            throw LearningRefused::conflict('This changed on another device', ['current' => $this->stateOut($now, $itemId)]);
        }

        return $this->stateOut($now, $itemId);
    }

    /**
     * The learner's note; an empty one deletes it. `$ifMatch` is 0 for none.
     * Two devices at once: one wins, the other gets a conflict.
     *
     * @return array{item_id: int, body: string, version: int}
     */
    public function setNote(int $tenantId, int $courseId, int $contactId, int $itemId, int $ifMatch, string $body): array
    {
        $this->inCourse($tenantId, $courseId, $itemId);
        if (!mb_check_encoding($body, 'UTF-8') || str_contains($body, "\0")) {
            throw LearningRefused::field('body', 'A note is plain text');
        }
        if (mb_strlen($body) > 5000) {
            throw LearningRefused::field('body', 'A note is at most 5000 characters');
        }
        $current = function () use ($tenantId, $contactId, $itemId): array {
            $stmt = $this->db->prepare('SELECT body, version FROM learn_notes WHERE tenant_id = :t AND contact_id = :p AND item_id = :i');
            $stmt->execute([':t' => $tenantId, ':p' => $contactId, ':i' => $itemId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);

            return ['item_id' => $itemId, 'body' => is_array($row) ? (string) $row['body'] : '', 'version' => is_array($row) ? (int) $row['version'] : 0];
        };
        $before = $current();
        if ($before['version'] !== $ifMatch) {
            throw LearningRefused::conflict('This note changed on another device', ['current' => $before]);
        }
        $body = trim($body);
        $p = [':t' => $tenantId, ':p' => $contactId, ':i' => $itemId];
        if ($body === '') {
            $write = $this->db->prepare('DELETE FROM learn_notes WHERE tenant_id = :t AND contact_id = :p AND item_id = :i AND version = :v');
            $write->execute($p + [':v' => $ifMatch]);
            if ($ifMatch !== 0 && $write->rowCount() === 0) {
                throw LearningRefused::conflict('This note changed on another device', ['current' => $current()]);
            }

            return ['item_id' => $itemId, 'body' => '', 'version' => 0];
        }
        if ($ifMatch === 0) {
            $write = $this->db->prepare('INSERT INTO learn_notes (tenant_id, contact_id, item_id, body, updated_at) VALUES (:t, :p, :i, :b, :at) ON CONFLICT DO NOTHING');
            $write->execute($p + [':b' => $body, ':at' => Clock::at()]);
        } else {
            $write = $this->db->prepare('UPDATE learn_notes SET body = :b, version = version + 1, updated_at = :at WHERE tenant_id = :t AND contact_id = :p AND item_id = :i AND version = :v');
            $write->execute($p + [':b' => $body, ':at' => Clock::at(), ':v' => $ifMatch]);
        }
        if ($write->rowCount() === 0) {
            throw LearningRefused::conflict('This note changed on another device', ['current' => $current()]);
        }

        return $current();
    }

    /**
     * Everything of the learner's own in a course, for a phone to start from.
     *
     * @return array{states: list<array<string, mixed>>, notes: list<array<string, mixed>>, open_sessions: list<array<string, mixed>>}
     */
    public function state(int $tenantId, int $courseId, int $contactId): array
    {
        $q = fn (string $sql): array => (function () use ($sql, $tenantId, $courseId, $contactId): array {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([':t' => $tenantId, ':c' => $courseId, ':p' => $contactId]);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        })();
        $states = $q('SELECT s.* FROM learn_item_state s JOIN learn_items i ON i.tenant_id = s.tenant_id AND i.id = s.item_id
                       WHERE s.tenant_id = :t AND i.course_id = :c AND s.contact_id = :p ORDER BY s.item_id');
        $notes = $q('SELECT n.item_id, n.body, n.version FROM learn_notes n JOIN learn_items i ON i.tenant_id = n.tenant_id AND i.id = n.item_id
                      WHERE n.tenant_id = :t AND i.course_id = :c AND n.contact_id = :p ORDER BY n.item_id');
        $open = $q("SELECT * FROM learn_sessions WHERE tenant_id = :t AND course_id = :c AND contact_id = :p AND state <> 'submitted' ORDER BY id");

        return [
            'states' => array_values(array_map(fn (array $r): array => $this->stateOut($r, (int) $r['item_id']), $states)),
            'notes' => array_values(array_map(static fn (array $r): array => ['item_id' => (int) $r['item_id'], 'body' => (string) $r['body'], 'version' => (int) $r['version']], $notes)),
            'open_sessions' => array_values(array_map(fn (array $r): array => $this->sessionOut($r), $open)),
        ];
    }

    /**
     * One more time seen. `$correct` null leaves the last result as it was
     * (an answer in an open timed test doesn't count yet).
     */
    private function seen(int $tenantId, int $contactId, int $itemId, ?bool $correct): void
    {
        $p = [':t' => $tenantId, ':p' => $contactId, ':i' => $itemId, ':at' => Clock::at()];
        $sql = $correct === null
            ? 'UPDATE learn_item_state SET seen = seen + 1, version = version + 1, updated_at = :at WHERE tenant_id = :t AND contact_id = :p AND item_id = :i'
            : 'UPDATE learn_item_state SET seen = seen + 1, last_correct = :ok, version = version + 1, updated_at = :at WHERE tenant_id = :t AND contact_id = :p AND item_id = :i';
        $withOk = $correct === null ? $p : $p + [':ok' => $correct ? 1 : 0];
        $update = $this->db->prepare($sql);
        $update->execute($withOk);
        if ($update->rowCount() > 0) {
            return;
        }
        $insert = $this->db->prepare('INSERT INTO learn_item_state (tenant_id, contact_id, item_id, seen, last_correct, updated_at) VALUES (:t, :p, :i, 1, :ok, :at) ON CONFLICT DO NOTHING');
        $insert->execute($p + [':ok' => $correct === null ? null : ($correct ? 1 : 0)]);
        if ($insert->rowCount() === 0) {
            // Made by another request a moment ago: count on it.
            $this->db->prepare($sql)->execute($withOk);
        }
    }

    /** Submitting a timed test: its answers' results become the questions' last results. */
    private function countTimedAnswers(int $tenantId, int $contactId, int $sessionId): void
    {
        $stmt = $this->db->prepare('SELECT item_id, correct FROM learn_responses WHERE tenant_id = :t AND session_id = :s AND contact_id = :p AND NOT late ORDER BY answered_at, id');
        $stmt->execute([':t' => $tenantId, ':s' => $sessionId, ':p' => $contactId]);
        $last = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $last[(int) $r['item_id']] = $this->bool($r['correct']);
        }
        $update = $this->db->prepare('UPDATE learn_item_state SET last_correct = :ok, version = version + 1, updated_at = :at WHERE tenant_id = :t AND contact_id = :p AND item_id = :i');
        foreach ($last as $itemId => $ok) {
            $update->execute([':ok' => $ok ? 1 : 0, ':at' => Clock::at(), ':t' => $tenantId, ':p' => $contactId, ':i' => $itemId]);
        }
    }

    /**
     * @param array<string, mixed> $session
     *
     * @return list<int>
     */
    private static function heldIds(array $session): array
    {
        $ids = json_decode((string) $session['item_version_ids'], true, 4, JSON_THROW_ON_ERROR);

        return is_array($ids) ? array_values(array_filter($ids, 'is_int')) : [];
    }

    /** Whether no value is nested deeper than `$depth` levels. */
    private static function shallow(mixed $value, int $depth): bool
    {
        if (!is_array($value)) {
            return true;
        }
        if ($depth <= 0) {
            return false;
        }
        foreach ($value as $v) {
            if (!self::shallow($v, $depth - 1)) {
                return false;
            }
        }

        return true;
    }

    /**
     * The answer a replay sent, in the shape it was stored in.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $answer
     *
     * @return array<string, mixed>
     */
    private static function storedShape(array $existing, array $answer): array
    {
        $stored = json_decode((string) $existing['answer'], true, 4, JSON_THROW_ON_ERROR);
        $type = is_array($stored) && array_key_exists('value', $stored) ? 'numeric' : 'mcq_multi';

        return Marking::isWellFormed($type, $answer) ? Marking::stored($type, $answer) : ['not' => 'the same'];
    }

    /**
     * @template T
     * @param \Closure(): T $work
     * @return T
     */
    private function inTransaction(\Closure $work): mixed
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

    private function inCourse(int $tenantId, int $courseId, int $itemId): void
    {
        $stmt = $this->db->prepare("SELECT 1 FROM learn_items WHERE tenant_id = :t AND course_id = :c AND id = :i AND status <> 'retired' AND current_version_id IS NOT NULL");
        $stmt->execute([':t' => $tenantId, ':c' => $courseId, ':i' => $itemId]);
        if ($stmt->fetchColumn() === false) {
            throw LearningRefused::notFound('Question');
        }
    }

    /** @return array<string, mixed> */
    private function session(int $tenantId, int $contactId, int $sessionId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_sessions WHERE tenant_id = :t AND id = :i AND contact_id = :p');
        $stmt->execute([':t' => $tenantId, ':i' => $sessionId, ':p' => $contactId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw LearningRefused::notFound('Test');
        }

        return $row;
    }

    /** @return array<string, mixed>|null */
    private function sessionByUuid(int $tenantId, string $uuid): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_sessions WHERE tenant_id = :t AND client_uuid = :u');
        $stmt->execute([':t' => $tenantId, ':u' => $uuid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function responseByUuid(int $tenantId, string $uuid): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_responses WHERE tenant_id = :t AND client_uuid = :u');
        $stmt->execute([':t' => $tenantId, ':u' => $uuid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return array<string, mixed>|null */
    private function stateRow(int $tenantId, int $contactId, int $itemId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_item_state WHERE tenant_id = :t AND contact_id = :p AND item_id = :i');
        $stmt->execute([':t' => $tenantId, ':p' => $contactId, ':i' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @param array<string, mixed>|null $r
     *
     * @return array<string, mixed>
     */
    private function stateOut(?array $r, int $itemId): array
    {
        $struck = $r === null ? [] : json_decode((string) $r['struck'], true, 4, JSON_THROW_ON_ERROR);

        return [
            'item_id' => $itemId,
            'seen' => (int) ($r['seen'] ?? 0),
            'last_correct' => $r === null || $r['last_correct'] === null ? null : $this->bool($r['last_correct']),
            'flagged' => $r !== null && $this->bool($r['flagged']),
            'struck' => is_array($struck) ? $struck : [],
            'version' => (int) ($r['version'] ?? 0),
        ];
    }

    /**
     * A course whose keys reach a learner only after their hand-in is
     * recorded: no tutor mode, no keys in content, no answer outside a test.
     */
    public function timedOnly(int $tenantId, int $courseId): bool
    {
        $stmt = $this->db->prepare('SELECT timed_only FROM learn_courses WHERE tenant_id = :t AND id = :c');
        $stmt->execute([':t' => $tenantId, ':c' => $courseId]);

        return $this->bool($stmt->fetchColumn());
    }

    /** @param array<string, mixed> $s */
    private static function timedByCore(array $s): bool
    {
        return $s['mode'] === 'timed' && ($s['timed_by'] ?? null) === 'core' && $s['started_at'] !== null;
    }

    /**
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private function sessionOut(array $r): array
    {
        return [
            'id' => (int) $r['id'],
            'client_uuid' => (string) $r['client_uuid'],
            'course_id' => (int) $r['course_id'],
            'mode' => (string) $r['mode'],
            'filters' => json_decode((string) $r['filters'], true, 8, JSON_THROW_ON_ERROR),
            'item_version_ids' => json_decode((string) $r['item_version_ids'], true, 4, JSON_THROW_ON_ERROR),
            'time_limit_s' => $r['time_limit_s'] === null ? null : (int) $r['time_limit_s'],
            'time_used_s' => (int) $r['time_used_s'],
            // Who kept the time: core ("timed by the school") or, for a test
            // whose start reached core late, the phone ("timed on the phone").
            'timed_by' => $r['timed_by'] === null ? null : (string) $r['timed_by'],
            'state' => (string) $r['state'],
            'version' => (int) $r['version'],
        ];
    }

    /**
     * An answer as the learner gets it back. In a timed test that is still
     * open, `correct` is left out: right or wrong is shown only after
     * submitting.
     *
     * @param array<string, mixed> $r
     *
     * @return array<string, mixed>
     */
    private function responseOut(array $r, bool $submitted = false): array
    {
        $out = [
            'client_uuid' => (string) $r['client_uuid'],
            'item_id' => (int) $r['item_id'],
            'item_version_id' => (int) $r['item_version_id'],
            'answer' => json_decode((string) $r['answer'], true, 4, JSON_THROW_ON_ERROR),
            'correct' => $this->bool($r['correct']),
            'late' => $this->bool($r['late'] ?? false),
            'seconds' => (int) $r['seconds'],
        ];
        if (!$submitted && $r['session_id'] !== null) {
            $stmt = $this->db->prepare('SELECT mode, state FROM learn_sessions WHERE tenant_id = :t AND id = :s');
            $stmt->execute([':t' => (int) $r['tenant_id'], ':s' => (int) $r['session_id']]);
            $s = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($s) && $s['mode'] === 'timed' && $s['state'] !== 'submitted') {
                unset($out['correct']);
            }
        }

        return $out;
    }

    private function bool(mixed $v): bool
    {
        return $v === true || $v === 1 || $v === '1' || $v === 't' || $v === 'true';
    }

    private function uuid(string $uuid): void
    {
        if (preg_match(self::UUID, $uuid) !== 1) {
            throw LearningRefused::field('client_uuid', 'Send a UUID made on the device');
        }
    }
}
