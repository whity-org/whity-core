<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\Opinion\OpinionParts;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;

/**
 * How many notes an application has, on which answers, and what became of each
 * (WHIT-2156): the few lines over the pages where somebody sends it back, sends
 * it on or decides.
 *
 * Never what a note says, or who wrote it: whoever decides reads that three
 * notes are settled, and not the reviewers' words. A note somebody is still
 * writing is counted for its writer only.
 *
 * @phpstan-type Item array{field: string|null, title: array<string, string>|null, notes: int, state: string}
 */
final class ReviewSettled
{
    /** A reviewer wrote it, and nobody chose yet what to do with it. */
    public const UNDECIDED = 'undecided';
    /** It goes to the applicant when the application is sent back. */
    public const TO_SEND = 'to_send';
    /** The applicant was asked in chat and hasn't answered. */
    public const ASKED = 'asked';
    /** Sent to the applicant, who left that answer as it was. */
    public const SENT = 'sent';
    /** Sent to the applicant, who changed that answer since. */
    public const CHANGED = 'changed';
    /** The applicant answered in chat. */
    public const CHAT = 'chat';
    public const LEFT_OUT = 'left_out';

    /** With several about one answer, the first of these says how it stands. */
    private const ORDER = [self::UNDECIDED, self::TO_SEND, self::ASKED, self::SENT, self::CHANGED, self::CHAT, self::LEFT_OUT];

    /** Nothing more has to happen with these. */
    private const DONE = [self::CHANGED, self::CHAT, self::LEFT_OUT];

    public function __construct(
        private readonly PDO $db,
        private readonly RouteOpinionRepository $opinions,
        private readonly RouteEventRepository $events,
        private readonly RouteSubjectVersionRepository $versions,
    ) {
    }

    /**
     * @param int|null $writerId whose own unsent notes count too
     * @return array{notes: int, questions: int, settled: int, readers: int, items: list<Item>}
     */
    public function of(int $tenantId, int $routeId, int $submissionId, ?int $writerId): array
    {
        $sentBack = array_values(array_filter($this->events->listForRoute($routeId, $tenantId), static fn (array $event): bool => $event['action'] === RouteAction::SENT_BACK));
        $changed = $this->changedSince($tenantId, $submissionId);
        $rows = $this->opinions->listForRoute($routeId, $tenantId);
        $reviewers = array_column($rows, 'reviewer_profile_id');

        /** @var list<array{part: string, title: array<string, string>|null, state: string, note: bool}> $found */
        $found = [];
        $readers = [];
        $history = $this->opinions->notesForRoute($routeId, $tenantId);
        foreach ($rows as $row) {
            if ($row['answered_at'] !== null) {
                $readers[$row['reviewer_profile_id']] = true;
            }
            $version = null;
            foreach ($sentBack as $event) {
                $version = (int) $event['id'] === $row['used_event_id'] ? $event['subject_version'] : $version;
            }
            foreach (OpinionParts::of($history[$row['id']] ?? []) as $part) {
                $key = (string) $part['part'];
                $found[] = ['part' => $key, 'title' => $part['title'], 'note' => true, 'state' => match (true) {
                    $part['text'] === null => self::LEFT_OUT,
                    $row['used_event_id'] === null => $part['decision'] === null ? self::UNDECIDED : self::TO_SEND,
                    // Sent back without a choice about it: it never reached the applicant.
                    $part['decision'] === null => self::LEFT_OUT,
                    default => $changed($key, $version) ? self::CHANGED : self::SENT,
                }];
            }
        }
        foreach ($this->own($tenantId, $routeId) as $note) {
            $sent = $note['used_at'] !== null;
            // A reviewer's notes became their opinion, which is counted above.
            if ($sent ? in_array($note['profile_id'], $reviewers, true) : $note['profile_id'] !== $writerId) {
                continue;
            }
            $version = null;
            foreach ($sentBack as $event) {
                if ((int) $event['actor_profile_id'] === $note['profile_id'] && ($version === null || (string) $event['occurred_at'] <= (string) $note['used_at'])) {
                    $version = $event['subject_version'];
                }
            }
            $key = RouteOpinions::FIELD . $note['field_key'];
            $found[] = ['part' => $key, 'title' => null, 'note' => true, 'state' => match (true) {
                !$sent => self::TO_SEND,
                default => $changed($key, $version) ? self::CHANGED : self::SENT,
            }];
        }
        foreach ($this->questions($tenantId, $routeId) as $question) {
            $found[] = ['part' => RouteOpinions::FIELD . $question['field_key'], 'title' => null, 'note' => false, 'state' => $question['answered'] ? self::CHAT : self::ASKED];
        }

        return $this->grouped($tenantId, $submissionId, $found) + ['readers' => count($readers)];
    }

    /**
     * @param list<array{part: string, title: array<string, string>|null, state: string, note: bool}> $found
     * @return array{notes: int, questions: int, settled: int, items: list<Item>}
     */
    private function grouped(int $tenantId, int $submissionId, array $found): array
    {
        $labels = $this->labels($tenantId, $submissionId);
        $order = array_flip(array_keys($labels));
        $rank = array_flip(self::ORDER);
        $items = [];
        $notes = $settled = 0;
        foreach ($found as $one) {
            $notes += $one['note'] ? 1 : 0;
            $settled += $one['note'] && in_array($one['state'], self::DONE, true) ? 1 : 0;
            $isField = str_starts_with($one['part'], RouteOpinions::FIELD);
            $field = $isField ? substr($one['part'], strlen(RouteOpinions::FIELD)) : null;
            $items[$one['part']] ??= [
                'field' => $field,
                'title' => ($field !== null ? ($labels[$field] ?? null) : null) ?? $one['title'],
                'notes' => 0,
                'state' => $one['state'],
            ];
            $items[$one['part']]['title'] ??= $one['title'];
            $items[$one['part']]['notes'] += $one['note'] ? 1 : 0;
            if ($rank[$one['state']] < $rank[$items[$one['part']]['state']]) {
                $items[$one['part']]['state'] = $one['state'];
            }
        }
        // In the order of the form; a whole section or the whole application after its questions.
        uasort($items, static fn (array $a, array $b): int => ($order[$a['field'] ?? ''] ?? PHP_INT_MAX) <=> ($order[$b['field'] ?? ''] ?? PHP_INT_MAX));

        return ['notes' => $notes, 'questions' => count($found) - $notes, 'settled' => $settled, 'items' => array_values($items)];
    }

    /**
     * Whether an answer is another one than it was in the version that was sent back.
     *
     * @return \Closure(string, int|null): bool
     */
    private function changedSince(int $tenantId, int $submissionId): \Closure
    {
        $latest = $this->versions->latest($tenantId, FormSubmissionRouteSubject::TYPE, $submissionId);
        /** @var array<int, array<string, mixed>> $read */
        $read = [];
        $answers = function (int $version) use (&$read, $tenantId, $submissionId): array {
            if (!isset($read[$version])) {
                $data = $this->versions->find($tenantId, FormSubmissionRouteSubject::TYPE, $submissionId, $version)['data'] ?? null;
                $read[$version] = is_array($data) && is_array($data['values'] ?? null) ? $data['values'] : [];
            }

            return $read[$version];
        };

        return static function (string $part, ?int $version) use ($latest, $answers): bool {
            if ($latest === null || $version === null || !str_starts_with($part, RouteOpinions::FIELD)) {
                // A section or the whole application: anything sent again since is its change.
                return $latest !== null && $version !== null && $latest['version'] > $version;
            }
            $key = substr($part, strlen(RouteOpinions::FIELD));

            return ($answers($version)[$key] ?? null) !== ($answers($latest['version'])[$key] ?? null);
        };
    }

    /** @return list<array{profile_id: int, field_key: string, used_at: string|null}> */
    private function own(int $tenantId, int $routeId): array
    {
        $stmt = $this->db->prepare('SELECT profile_id, field_key, used_at FROM review_notes WHERE tenant_id = :tid AND route_id = :rid ORDER BY id ASC');
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId]);

        return array_values(array_map(static fn (array $row): array => [
            'profile_id' => (int) $row['profile_id'],
            'field_key' => (string) $row['field_key'],
            'used_at' => $row['used_at'] === null ? null : (string) $row['used_at'],
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return list<array{field_key: string, answered: bool}> */
    private function questions(int $tenantId, int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT q.field_key, EXISTS (SELECT 1 FROM route_question_messages m
                                          WHERE m.question_id = q.id AND m.tenant_id = q.tenant_id AND m.from_applicant = TRUE) AS answered
               FROM route_questions q WHERE q.tenant_id = :tid AND q.route_id = :rid ORDER BY q.id ASC'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId]);

        return array_values(array_map(static fn (array $row): array => [
            'field_key' => (string) $row['field_key'],
            'answered' => DbBool::of($row['answered']),
        ], $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /** @return array<string, array<string, string>> the form's questions, in its order */
    private function labels(int $tenantId, int $submissionId): array
    {
        $stmt = $this->db->prepare(
            'SELECT f.field_key, f.label FROM form_submissions s
               JOIN form_fields f ON f.form_id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tid AND s.id = :id ORDER BY f.position ASC, f.id ASC'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId]);
        $labels = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $label = json_decode((string) $row['label'], true);
            $labels[(string) $row['field_key']] = is_array($label) ? array_map(strval(...), array_filter($label, is_scalar(...))) : [];
        }

        return $labels;
    }
}
