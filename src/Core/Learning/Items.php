<?php

declare(strict_types=1);

namespace Whity\Core\Learning;

use PDO;

/**
 * Questions and their versions (design 57, sections 3 and 9).
 *
 * A version is a draft until it is approved, and never changes after that: an
 * edit to an approved or published question makes a new draft version, and
 * the published one (`current_version_id`) stays what learners get until the
 * new one is published. `status` says where the newest version is in review;
 * learners get the current version of every question that isn't retired.
 * The writer of a version can't approve it unless the workspace allows it.
 * Every query binds the workspace.
 */
final class Items
{
    private const DIFFICULTIES = ['easy', 'medium', 'hard'];

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * Adds a question, or a new draft version of the one with this uid.
     *
     * @param array<string, mixed> $draft stem, options, answer_key, explanation, key_point, refs, difficulty, est_seconds, stimulus_id
     *
     * @return array{item_id: int, version_id: int, version_no: int, created: bool}
     */
    public function saveDraft(int $tenantId, int $courseId, string $uid, string $type, array $draft, ?int $by, string $origin = 'person', string $source = 'own', ?string $sourceRef = null): array
    {
        if (!in_array($type, Marking::TYPES, true)) {
            throw LearningRefused::field('type_key', 'Learning can mark only one answer, several answers, true or false, and numbers');
        }
        if (preg_match('/^[A-Za-z0-9._-]{1,64}$/', $uid) !== 1) {
            throw LearningRefused::field('uid', 'A question id has letters, digits, dots, dashes or underscores, at most 64');
        }
        $row = $this->draftRow($draft, $type);
        if ($row[':stim'] !== null) {
            $own = $this->db->prepare('SELECT 1 FROM learn_stimuli WHERE tenant_id = :t AND course_id = :c AND id = :s');
            $own->execute([':t' => $tenantId, ':c' => $courseId, ':s' => $row[':stim']]);
            if ($own->fetchColumn() === false) {
                throw LearningRefused::field('stimulus_id', 'That case is not in this course');
            }
        }
        $item = $this->byUid($tenantId, $courseId, $uid);
        $created = false;
        if ($item === null) {
            $this->db->prepare(
                'INSERT INTO learn_items (tenant_id, course_id, uid, type_key, source, source_ref) VALUES (:t, :c, :u, :type, :s, :r)'
            )->execute([':t' => $tenantId, ':c' => $courseId, ':u' => $uid, ':type' => $type, ':s' => $source, ':r' => $sourceRef]);
            $itemId = (int) $this->db->lastInsertId();
            $created = true;
        } else {
            $itemId = (int) $item['id'];
            if ($item['type_key'] !== $type) {
                throw LearningRefused::field('type_key', "A question's type can't change; give it a new id");
            }
            if ($item['status'] === 'retired') {
                throw LearningRefused::conflict('This question was retired; give it a new id');
            }
        }
        $no = (int) $this->scalar('SELECT COALESCE(MAX(version_no), 0) + 1 FROM learn_item_versions WHERE tenant_id = :t AND item_id = :i', [':t' => $tenantId, ':i' => $itemId]);
        $this->db->prepare(
            'INSERT INTO learn_item_versions (tenant_id, item_id, version_no, stimulus_id, stem, options, answer_key, explanation, key_point, refs, difficulty, est_seconds, origin, created_by_profile_id)
             VALUES (:t, :i, :no, :stim, :stem, :options, :key, :expl, :kp, :refs, :diff, :est, :origin, :by)'
        )->execute([':t' => $tenantId, ':i' => $itemId, ':no' => $no, ':origin' => $origin, ':by' => $by] + $row);
        $versionId = (int) $this->db->lastInsertId();
        // The new version waits for review; a published one keeps its
        // current version for learners meanwhile.
        if ($item !== null && $item['status'] !== 'draft') {
            $this->setStatus($tenantId, $itemId, 'draft');
        }

        return ['item_id' => $itemId, 'version_id' => $versionId, 'version_no' => $no, 'created' => $created];
    }

    /** Sends a draft for review. Only a draft: a retired question stays retired. */
    public function submit(int $tenantId, int $itemId): void
    {
        if ($this->find($tenantId, $itemId)['status'] !== 'draft') {
            throw LearningRefused::conflict('Only a draft can be sent for review');
        }
        $this->latestDraft($tenantId, $itemId);
        $this->setStatus($tenantId, $itemId, 'in_review');
    }

    /** Returns a question in review to its writer. Only from review. */
    public function giveBack(int $tenantId, int $itemId): void
    {
        if ($this->find($tenantId, $itemId)['status'] !== 'in_review') {
            throw LearningRefused::conflict('Only a question in review can be given back');
        }
        $this->setStatus($tenantId, $itemId, 'draft');
    }

    /**
     * Approves the version waiting for review. `$versionId` is the one the
     * reviewer read: a newer draft that came in since is a conflict, so
     * nobody approves what they didn't see.
     */
    public function approve(int $tenantId, int $itemId, int $by, bool $writerMayApprove, int $versionId): void
    {
        $item = $this->find($tenantId, $itemId);
        if ($item['status'] !== 'in_review') {
            throw LearningRefused::conflict('Only a question in review can be approved');
        }
        $version = $this->latestDraft($tenantId, $itemId);
        if ((int) $version['id'] !== $versionId) {
            throw LearningRefused::conflict('A newer draft is waiting: read it before approving', ['waiting_version_id' => (int) $version['id']]);
        }
        if (!$writerMayApprove && (int) ($version['created_by_profile_id'] ?? 0) === $by) {
            throw new LearningRefused('Somebody else approves what you wrote', 403);
        }
        $this->db->prepare(
            'UPDATE learn_item_versions SET approved_by_profile_id = :by, approved_at = :at WHERE tenant_id = :t AND id = :v AND approved_at IS NULL'
        )->execute([':by' => $by, ':at' => Clock::at(), ':t' => $tenantId, ':v' => $version['id']]);
        $this->setStatus($tenantId, $itemId, 'approved');
    }

    /** Makes the newest approved version the one learners get. */
    public function publish(int $tenantId, int $itemId): void
    {
        $item = $this->find($tenantId, $itemId);
        $version = $this->db->prepare(
            'SELECT id FROM learn_item_versions WHERE tenant_id = :t AND item_id = :i AND approved_at IS NOT NULL ORDER BY version_no DESC LIMIT 1'
        );
        $version->execute([':t' => $tenantId, ':i' => $itemId]);
        $id = $version->fetchColumn();
        if ($id === false || $item['status'] !== 'approved') {
            throw LearningRefused::conflict('Approve the question before publishing it');
        }
        $this->db->prepare(
            "UPDATE learn_items SET current_version_id = :v, status = 'published', updated_at = :at WHERE tenant_id = :t AND id = :i"
        )->execute([':v' => (int) $id, ':at' => Clock::at(), ':t' => $tenantId, ':i' => $itemId]);
    }

    /** Learners stop getting it; its versions stay while answers point at them. */
    public function retire(int $tenantId, int $itemId): void
    {
        $this->find($tenantId, $itemId);
        $this->setStatus($tenantId, $itemId, 'retired');
    }

    /** @return array<string, mixed> */
    public function find(int $tenantId, int $itemId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_items WHERE tenant_id = :t AND id = :i');
        $stmt->execute([':t' => $tenantId, ':i' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw LearningRefused::notFound('Question');
        }

        return $row;
    }

    /**
     * Every question of a course for staff, drafts and retired ones
     * included, with its newest version and the one learners get.
     *
     * @return list<array<string, mixed>>
     */
    public function forStaff(int $tenantId, int $courseId, ?string $status = null, int $limit = 100000, int $offset = 0): array
    {
        $sql = 'SELECT i.id, i.uid, i.type_key, i.status, i.source, i.current_version_id,
                       v.id AS version_id, v.version_no, v.stem, v.options, v.explanation, v.origin, v.created_by_profile_id, v.approved_by_profile_id
                  FROM learn_items i
                  JOIN learn_item_versions v ON v.tenant_id = i.tenant_id AND v.item_id = i.id
                 WHERE i.tenant_id = :t AND i.course_id = :c
                   AND v.version_no = (SELECT MAX(v2.version_no) FROM learn_item_versions v2 WHERE v2.tenant_id = i.tenant_id AND v2.item_id = i.id)';
        $p = [':t' => $tenantId, ':c' => $courseId];
        if ($status !== null) {
            $sql .= ' AND i.status = :s';
            $p[':s'] = $status;
        }
        $stmt = $this->db->prepare($sql . ' ORDER BY i.id LIMIT :limit OFFSET :offset');
        foreach ($p as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', max(1, $limit), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();

        return array_values(array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'uid' => (string) $r['uid'],
            'type' => (string) $r['type_key'],
            'status' => (string) $r['status'],
            'source' => (string) $r['source'],
            'published_version_id' => $r['current_version_id'] === null ? null : (int) $r['current_version_id'],
            'latest' => [
                'id' => (int) $r['version_id'],
                'version_no' => (int) $r['version_no'],
                'stem' => json_decode((string) $r['stem'], true, 8, JSON_THROW_ON_ERROR),
                'origin' => (string) $r['origin'],
                'written_by' => $r['created_by_profile_id'] === null ? null : (int) $r['created_by_profile_id'],
                'approved_by' => $r['approved_by_profile_id'] === null ? null : (int) $r['approved_by_profile_id'],
            ] + self::explained($r),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * How much the questions {@see self::forStaff()} lists explain, counted
     * on each one's newest version, so whoever approves a set sees "4 of 20
     * questions explain nothing" before approving. Reasons are optional; a
     * learner who answers wrong still sees the right answer.
     *
     * @return array{questions: int, explain_nothing: int, choices: int, choices_without_reason: int}
     */
    public function explainedForStaff(int $tenantId, int $courseId, ?string $status = null): array
    {
        $sql = 'SELECT v.options, v.explanation
                  FROM learn_items i
                  JOIN learn_item_versions v ON v.tenant_id = i.tenant_id AND v.item_id = i.id
                 WHERE i.tenant_id = :t AND i.course_id = :c
                   AND v.version_no = (SELECT MAX(v2.version_no) FROM learn_item_versions v2 WHERE v2.tenant_id = i.tenant_id AND v2.item_id = i.id)';
        $p = [':t' => $tenantId, ':c' => $courseId];
        if ($status !== null) {
            $sql .= ' AND i.status = :s';
            $p[':s'] = $status;
        }
        $stmt = $this->db->prepare($sql);
        $stmt->execute($p);
        $out = ['questions' => 0, 'explain_nothing' => 0, 'choices' => 0, 'choices_without_reason' => 0];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $e = self::explained($r);
            $out['questions']++;
            $out['explain_nothing'] += $e['explains_nothing'] ? 1 : 0;
            $out['choices'] += $e['choices'];
            $out['choices_without_reason'] += $e['choices_without_reason'];
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $r a version's options and explanation
     *
     * @return array{choices: int, choices_without_reason: int, explains_nothing: bool}
     */
    private static function explained(array $r): array
    {
        $said = static fn (mixed $t): bool => is_array($t) && array_filter($t, static fn (mixed $s): bool => is_string($s) && trim($s) !== '') !== [];
        $options = json_decode((string) ($r['options'] ?? '[]'), true);
        $options = is_array($options) ? $options : [];
        $without = count(array_filter($options, static fn (mixed $o): bool => !is_array($o) || !$said($o['reason'] ?? null)));
        $explanation = json_decode((string) ($r['explanation'] ?? 'null'), true);

        return [
            'choices' => count($options),
            'choices_without_reason' => $without,
            'explains_nothing' => !$said($explanation) && $without === count($options),
        ];
    }

    /** @return array<string, mixed>|null */
    public function byUid(int $tenantId, int $courseId, string $uid): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM learn_items WHERE tenant_id = :t AND course_id = :c AND uid = :u');
        $stmt->execute([':t' => $tenantId, ':c' => $courseId, ':u' => $uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * The published questions of a course as a learner gets them: never a
     * draft, in-review or retired version. Without keys for a timed test
     * (section 8, answer keys and exams).
     *
     * @return list<array<string, mixed>>
     */
    public function published(int $tenantId, int $courseId, bool $withKeys): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.id, i.uid, i.type_key, v.id AS version_id, v.stem, v.options, v.answer_key, v.explanation, v.key_point, v.refs, v.difficulty, v.est_seconds, v.stimulus_id
               FROM learn_items i
               JOIN learn_item_versions v ON v.tenant_id = i.tenant_id AND v.id = i.current_version_id
              WHERE i.tenant_id = :t AND i.course_id = :c AND i.status <> 'retired' AND v.approved_at IS NOT NULL
              ORDER BY i.id"
        );
        $stmt->execute([':t' => $tenantId, ':c' => $courseId]);

        return array_values(array_map(static fn (array $row): array => self::forLearner($row, $withKeys), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** How many questions {@see self::forStaff()} has for these filters. */
    public function countForStaff(int $tenantId, int $courseId, ?string $status = null): int
    {
        $sql = 'SELECT COUNT(*) FROM learn_items WHERE tenant_id = :t AND course_id = :c';
        $p = [':t' => $tenantId, ':c' => $courseId];
        if ($status !== null) {
            $sql .= ' AND status = :s';
            $p[':s'] = $status;
        }

        return (int) $this->scalar($sql, $p);
    }

    /**
     * Refuses a test whose questions are not all answerable in this course:
     * approved, of a question still in use, and not newer than the version
     * learners get. A draft's id is never accepted.
     *
     * @param list<int> $versionIds
     */
    public function checkHeld(int $tenantId, int $courseId, array $versionIds): void
    {
        $ids = array_values(array_unique($versionIds));
        if ($ids === []) {
            return;
        }
        [$in, $p] = self::inList($ids, [':t' => $tenantId, ':c' => $courseId]);
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM learn_item_versions v
               JOIN learn_items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
               JOIN learn_item_versions cur ON cur.tenant_id = i.tenant_id AND cur.id = i.current_version_id
              WHERE v.tenant_id = :t AND i.course_id = :c AND v.id IN ({$in})
                AND i.status <> 'retired' AND v.approved_at IS NOT NULL AND v.version_no <= cur.version_no"
        );
        $stmt->execute($p);
        if ((int) $stmt->fetchColumn() !== count($ids)) {
            throw LearningRefused::field('item_version_ids', 'A test holds only published questions of this course');
        }
    }

    /**
     * The questions a test holds, as they were when it was made: the
     * versions it names, even if a newer one was published or the question
     * retired since. Bound to the workspace and course, approved only. Keys,
     * explanations and reasons only for `$keysFor` (the ones answered).
     *
     * @param list<int> $versionIds
     * @param list<int> $keysFor
     *
     * @return list<array<string, mixed>>
     */
    public function held(int $tenantId, int $courseId, array $versionIds, array $keysFor): array
    {
        $ids = array_values(array_unique($versionIds));
        if ($ids === []) {
            return [];
        }
        [$in, $p] = self::inList($ids, [':t' => $tenantId, ':c' => $courseId]);
        $stmt = $this->db->prepare(
            "SELECT i.id, i.uid, i.type_key, v.id AS version_id, v.stem, v.options, v.answer_key, v.explanation, v.key_point, v.refs, v.difficulty, v.est_seconds, v.stimulus_id
               FROM learn_item_versions v
               JOIN learn_items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
              WHERE v.tenant_id = :t AND i.course_id = :c AND v.id IN ({$in}) AND v.approved_at IS NOT NULL
              ORDER BY i.id"
        );
        $stmt->execute($p);
        $keys = array_flip($keysFor);

        return array_values(array_map(static fn (array $row): array => self::forLearner($row, isset($keys[(int) $row['version_id']])), $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * @param list<int>             $ids
     * @param array<string, int>    $p
     *
     * @return array{string, array<string, int>}
     */
    private static function inList(array $ids, array $p): array
    {
        $marks = [];
        foreach ($ids as $n => $id) {
            $marks[] = ':v' . $n;
            $p[':v' . $n] = $id;
        }

        return [implode(', ', $marks), $p];
    }

    /**
     * One question as a learner gets it.
     *
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function forLearner(array $row, bool $withKeys): array
    {
        $options = json_decode((string) $row['options'], true, 16, JSON_THROW_ON_ERROR);
        $item = [
            'id' => (int) $row['id'],
            'uid' => (string) $row['uid'],
            'version_id' => (int) $row['version_id'],
            'type_key' => (string) $row['type_key'],
            'stem' => json_decode((string) $row['stem'], true, 8, JSON_THROW_ON_ERROR),
            'difficulty' => (string) $row['difficulty'],
            'est_seconds' => $row['est_seconds'] === null ? null : (int) $row['est_seconds'],
            'stimulus_id' => $row['stimulus_id'] === null ? null : (int) $row['stimulus_id'],
        ];
        if ($withKeys) {
            $item['options'] = $options;
            $item['answer_key'] = json_decode((string) $row['answer_key'], true, 8, JSON_THROW_ON_ERROR);
            foreach (['explanation', 'key_point', 'refs'] as $field) {
                $item[$field] = json_decode((string) $row[$field], true, 8, JSON_THROW_ON_ERROR);
            }
        } else {
            $item['options'] = array_map(static fn (array $o): array => ['id' => $o['id'] ?? null, 'text' => $o['text'] ?? []], is_array($options) ? $options : []);
        }

        return $item;
    }

    /**
     * The version a learner may answer: in this course, not retired, and the
     * current version or an earlier approved one (an answer queued on a phone
     * before a new version went out still counts). Never a newer one.
     *
     * @return array{item_id: int, version_id: int, type_key: string, answer_key: array<string, mixed>}
     */
    public function answerable(int $tenantId, int $courseId, int $itemId, int $versionId): array
    {
        $stmt = $this->db->prepare(
            "SELECT i.id, i.type_key, v.id AS version_id, v.answer_key
               FROM learn_items i
               JOIN learn_item_versions v ON v.tenant_id = i.tenant_id AND v.item_id = i.id
              JOIN learn_item_versions cur ON cur.tenant_id = i.tenant_id AND cur.id = i.current_version_id
              WHERE i.tenant_id = :t AND i.course_id = :c AND i.id = :i AND v.id = :v
                AND i.status <> 'retired' AND v.approved_at IS NOT NULL AND v.version_no <= cur.version_no"
        );
        $stmt->execute([':t' => $tenantId, ':c' => $courseId, ':i' => $itemId, ':v' => $versionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw LearningRefused::notFound('Question');
        }
        $key = json_decode((string) $row['answer_key'], true, 8, JSON_THROW_ON_ERROR);

        return ['item_id' => (int) $row['id'], 'version_id' => (int) $row['version_id'], 'type_key' => (string) $row['type_key'], 'answer_key' => is_array($key) ? $key : []];
    }

    /** @return array<string, mixed> */
    private function latestDraft(int $tenantId, int $itemId): array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM learn_item_versions WHERE tenant_id = :t AND item_id = :i ORDER BY version_no DESC LIMIT 1'
        );
        $stmt->execute([':t' => $tenantId, ':i' => $itemId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw LearningRefused::notFound('Question');
        }
        if ($row['approved_at'] !== null) {
            throw LearningRefused::conflict('There is no new draft of this question to review');
        }

        return $row;
    }

    private function setStatus(int $tenantId, int $itemId, string $status): void
    {
        $stmt = $this->db->prepare('UPDATE learn_items SET status = :s, updated_at = :at WHERE tenant_id = :t AND id = :i');
        $stmt->execute([':s' => $status, ':at' => Clock::at(), ':t' => $tenantId, ':i' => $itemId]);
        if ($stmt->rowCount() === 0) {
            throw LearningRefused::notFound('Question');
        }
    }

    /**
     * @param array<string, mixed> $draft
     *
     * @return array<string, mixed>
     */
    private function draftRow(array $draft, string $type): array
    {
        $text = static function (mixed $v, string $field, bool $required): string {
            if ($v === null && !$required) {
                return '{}';
            }
            if (!is_array($v) || $v === [] || array_is_list($v)) {
                throw LearningRefused::field($field, 'Give the text by language, for example {"en": "…"}');
            }
            foreach ($v as $lang => $s) {
                if (!is_string($lang) || preg_match('/^[a-z]{2}$/', $lang) !== 1 || !is_string($s) || mb_strlen($s) > 20000) {
                    throw LearningRefused::field($field, 'Give the text by language, for example {"en": "…"}');
                }
            }

            return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        };
        $options = $draft['options'] ?? [];
        if ($type !== 'numeric') {
            if (!is_array($options) || !array_is_list($options) || count($options) < 2 || count($options) > 12) {
                throw LearningRefused::field('options', 'A question needs 2 to 12 choices');
            }
            $ids = [];
            foreach ($options as $i => $o) {
                if (!is_array($o) || !is_string($o['id'] ?? null) || isset($ids[$o['id']])) {
                    throw LearningRefused::field('options', 'Each choice needs its own id');
                }
                $ids[$o['id']] = true;
                $options[$i] = ['id' => $o['id'], 'text' => json_decode($text($o['text'] ?? null, 'options', true), true), 'reason' => json_decode($text($o['reason'] ?? null, 'options', false), true)];
            }
            $correct = $draft['answer_key']['correct'] ?? null;
            if (!is_array($correct) || $correct === [] || array_diff($correct, array_keys($ids)) !== [] || ($type !== 'mcq_multi' && count($correct) !== 1)) {
                throw LearningRefused::field('answer_key', $type === 'mcq_multi' ? 'Say which choices are right' : 'Say which one choice is right');
            }
            $key = ['correct' => array_values(array_map('strval', $correct))];
        } else {
            $value = $draft['answer_key']['value'] ?? null;
            $tolerance = $draft['answer_key']['tolerance'] ?? 0;
            if (!(is_int($value) || is_float($value)) || !(is_int($tolerance) || is_float($tolerance)) || $tolerance < 0) {
                throw LearningRefused::field('answer_key', 'Give the right number, and a tolerance of 0 or more');
            }
            $unit = $draft['answer_key']['unit'] ?? null;
            $key = ['value' => $value, 'tolerance' => $tolerance] + (is_string($unit) && $unit !== '' ? ['unit' => mb_substr($unit, 0, 20)] : []);
            $options = [];
        }
        $difficulty = $draft['difficulty'] ?? 'medium';
        if (!in_array($difficulty, self::DIFFICULTIES, true)) {
            throw LearningRefused::field('difficulty', 'Difficulty is easy, medium or hard');
        }
        $est = $draft['est_seconds'] ?? null;
        if ($est !== null && (!is_int($est) || $est < 5 || $est > 3600)) {
            throw LearningRefused::field('est_seconds', 'Give the time in seconds, 5 to 3600');
        }

        return [
            ':stim' => is_int($draft['stimulus_id'] ?? null) ? $draft['stimulus_id'] : null,
            ':stem' => $text($draft['stem'] ?? null, 'stem', true),
            ':options' => json_encode($options, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ':key' => json_encode($key, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            ':expl' => $text($draft['explanation'] ?? null, 'explanation', false),
            ':kp' => $text($draft['key_point'] ?? null, 'key_point', false),
            ':refs' => $text($draft['refs'] ?? null, 'refs', false),
            ':diff' => $difficulty,
            ':est' => $est,
        ];
    }

    /** @param array<string, mixed> $params */
    private function scalar(string $sql, array $params): mixed
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchColumn();
    }
}
