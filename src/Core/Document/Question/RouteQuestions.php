<?php

declare(strict_types=1);

namespace Whity\Core\Document\Question;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Privacy\PrivatePeople;

/**
 * A short conversation with the person who applied, about one of their answers,
 * while somebody reads the application on the easy review pages (WHIT-2156).
 *
 * Nothing moves: the application stays at its stage and its answers stay as
 * they are. Two sides read it: whoever holds or held a review stage of this
 * route, and the applicant. A reviewer asked for an opinion and whoever decides
 * read none of it.
 *
 * It takes words while the stage it was asked at still has the application.
 * After that it can only be read.
 *
 * @phpstan-type Message array{id: int, mine: bool, from_applicant: bool, name: string|null, text: string, at: string}
 * @phpstan-type Question array{id: int, field: string, title: array<string, string>|null, open: bool, answered: bool, waits_for_applicant: bool, messages: list<Message>}
 */
final class RouteQuestions
{
    public const MAX = 2000;

    /** In one conversation. A person who needs more needs the application back. */
    private const MOST = 100;

    private const HANDLER = 'handler';
    private const APPLICANT = 'applicant';

    private ?RouteQuestionNotifier $notifier = null;

    /** @var \Closure(): DateTimeImmutable */
    private readonly \Closure $clock;

    /** @param (\Closure(): DateTimeImmutable)|null $clock */
    public function __construct(
        private readonly PDO $db,
        private readonly GuidedReview $guided,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEdgeRepository $edges,
        private readonly RouteRecipientRepository $recipients,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn (): DateTimeImmutable => new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /** Boot builds the emails after the routes, so they arrive here. */
    public function notifyWith(RouteQuestionNotifier $notifier): void
    {
        $this->notifier = $notifier;
    }

    /**
     * Null when none of it is this person's business.
     *
     * @return array{can_ask: bool, applicant: string|null, emailed: bool, questions: list<Question>}|null
     */
    public function page(int $tenantId, int $callerId, int $routeId): ?array
    {
        $route = $this->route($tenantId, $routeId);
        $side = $route === null ? null : $this->side($tenantId, $callerId, $route);
        if ($route === null || $side === null) {
            return null;
        }
        $applicantId = $this->applicantId($tenantId, $route);
        $rows = $this->rows($tenantId, $routeId);
        $names = $side === self::HANDLER ? $this->names($tenantId, [$applicantId, ...array_column(array_merge(...array_column($rows, 'messages')), 'profile_id')]) : [];

        $questions = [];
        foreach ($rows as $row) {
            $last = $row['messages'][count($row['messages']) - 1] ?? null;
            $questions[] = [
                'id' => $row['id'],
                'field' => $row['field_key'],
                'title' => $row['title'],
                'open' => $row['closed_at'] === null && $this->isHeld($tenantId, $routeId, $row['step_id']),
                'answered' => in_array(true, array_column($row['messages'], 'from_applicant'), true),
                'waits_for_applicant' => $last !== null && !$last['from_applicant'],
                'messages' => array_map(static fn (array $message): array => [
                    'id' => $message['id'],
                    'mine' => $message['profile_id'] === $callerId,
                    'from_applicant' => $message['from_applicant'],
                    // The applicant is never told who handles their application.
                    'name' => $side === self::HANDLER ? ($names[(int) $message['profile_id']] ?? '') : null,
                    'text' => $message['body'],
                    'at' => $message['created_at'],
                ], $row['messages']),
            ];
        }

        return [
            'can_ask' => $side === self::HANDLER && $applicantId !== null && $this->heldReviewStep($tenantId, $callerId, $routeId) !== null,
            'applicant' => $side === self::HANDLER && $applicantId !== null ? ($names[$applicantId] ?? '') : null,
            'emailed' => $side === self::HANDLER && $applicantId !== null && ($this->notifier?->emails($tenantId, $applicantId) ?? false),
            'questions' => $questions,
        ];
    }

    /**
     * Ask the applicant about one answer, or go on with what was asked about it.
     *
     * @return bool False when this person has nothing to review here.
     *
     * @throws RoutingRejectedException
     */
    public function ask(int $tenantId, int $callerId, int $routeId, string $fieldKey, string $text): bool
    {
        $route = $this->route($tenantId, $routeId);
        $stepId = $route === null ? null : $this->heldReviewStep($tenantId, $callerId, $routeId);
        if ($route === null || $stepId === null) {
            return false;
        }
        if ($this->applicantId($tenantId, $route) === null) {
            throw RoutingRejectedException::because('Nobody is known to have sent this application, so there is nobody to ask.', ['code' => 'sender_unknown']);
        }
        $label = $this->label($tenantId, (int) $route['subject_id'], $fieldKey);
        if ($label === null) {
            throw RoutingRejectedException::because('This application has no such question. Open it again.', ['code' => 'question_gone']);
        }
        $body = self::text($text);

        $this->db->prepare(
            'INSERT INTO route_questions (tenant_id, route_id, step_id, field_key, field_title, asked_by, created_at)
             VALUES (:tid, :rid, :step, :key, :title, :by, :now)
             ON CONFLICT (tenant_id, route_id, field_key) WHERE closed_at IS NULL DO NOTHING'
        )->execute([':tid' => $tenantId, ':rid' => $routeId, ':step' => $stepId, ':key' => $fieldKey, ':title' => $label, ':by' => $callerId, ':now' => $this->now()]);
        $stmt = $this->db->prepare('SELECT id FROM route_questions WHERE tenant_id = :tid AND route_id = :rid AND field_key = :key AND closed_at IS NULL');
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':key' => $fieldKey]);
        $this->say($tenantId, $route, (int) $stmt->fetchColumn(), $callerId, false, $body);

        return true;
    }

    /**
     * Write in a conversation, from either side.
     *
     * @return bool False when it is not this person's.
     *
     * @throws RoutingRejectedException
     */
    public function write(int $tenantId, int $callerId, int $questionId, string $text): bool
    {
        $question = $this->find($tenantId, $questionId);
        $route = $question === null ? null : $this->route($tenantId, $question['route_id']);
        $side = $route === null ? null : $this->side($tenantId, $callerId, $route);
        if ($question === null || $route === null || $side === null) {
            return false;
        }
        $mayWrite = $side === self::APPLICANT || $this->heldReviewStep($tenantId, $callerId, $question['route_id']) === $question['step_id'];
        if ($question['closed'] || !$mayWrite || !$this->isHeld($tenantId, $question['route_id'], $question['step_id'])) {
            throw RoutingRejectedException::because('This question is closed. Nothing more is needed.', ['code' => 'question_closed']);
        }
        $this->say($tenantId, $route, $questionId, $callerId, $side === self::APPLICANT, self::text($text));

        return true;
    }

    /** Say that it is answered. Only whoever handles the application may; closing it twice changes nothing. */
    public function close(int $tenantId, int $callerId, int $questionId): bool
    {
        $question = $this->find($tenantId, $questionId);
        if ($question === null || $this->route($tenantId, $question['route_id']) === null
            || $this->heldReviewStep($tenantId, $callerId, $question['route_id']) !== $question['step_id']) {
            return false;
        }
        $this->db->prepare(
            'UPDATE route_questions SET closed_at = :now, closed_by = :by WHERE tenant_id = :tid AND id = :id AND closed_at IS NULL'
        )->execute([':now' => $this->now(), ':by' => $callerId, ':tid' => $tenantId, ':id' => $questionId]);

        return true;
    }

    /** @param array<string, mixed> $route */
    private function say(int $tenantId, array $route, int $questionId, int $callerId, bool $fromApplicant, string $body): void
    {
        $stmt = $this->db->prepare(
            'SELECT from_applicant FROM route_question_messages WHERE tenant_id = :tid AND question_id = :id ORDER BY id DESC LIMIT ' . self::MOST
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $questionId]);
        $before = array_map(DbBool::of(...), $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (count($before) >= self::MOST) {
            throw RoutingRejectedException::because('This conversation is full. Send the application back with a note instead.', ['code' => 'conversation_full']);
        }
        $this->db->prepare(
            'INSERT INTO route_question_messages (tenant_id, question_id, profile_id, from_applicant, body, created_at)
             VALUES (:tid, :id, :pid, ' . ($fromApplicant ? 'TRUE' : 'FALSE') . ', :body, :now)'
        )->execute([':tid' => $tenantId, ':id' => $questionId, ':pid' => $callerId, ':body' => $body, ':now' => $this->now()]);

        // One email for each turn: a second message before an answer doesn't send another.
        if ($this->notifier === null || ($before !== [] && $before[0] === $fromApplicant)) {
            return;
        }
        try {
            $question = $this->find($tenantId, $questionId);
            $about = ['route_id' => (int) $route['id'], 'submission_id' => (int) $route['subject_id'], 'title' => $question['title'] ?? null, 'text' => $body];
            if (!$fromApplicant) {
                $this->notifier->asked($tenantId, (int) $this->applicantId($tenantId, $route), $about);
            } elseif (($question['asked_by'] ?? null) !== null) {
                $this->notifier->answered($tenantId, (int) $question['asked_by'], $about);
            }
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[questions] somebody could not be told', $e);
        }
    }

    /** @return array<string, mixed>|null the route, when it is read on the easy pages */
    private function route(int $tenantId, int $routeId): ?array
    {
        $route = $this->routes->findById($routeId, $tenantId);

        return $route !== null
            && $this->guided->appliesTo($tenantId, $route, $this->steps->listForRoute($routeId, $tenantId), $this->edges->listForRoute($routeId, $tenantId)) ? $route : null;
    }

    /** @param array<string, mixed> $route */
    private function side(int $tenantId, int $callerId, array $route): ?string
    {
        if ($this->applicantId($tenantId, $route) === $callerId) {
            return self::APPLICANT;
        }
        $routeId = (int) $route['id'];
        if ($this->heldReviewStep($tenantId, $callerId, $routeId) !== null) {
            return self::HANDLER;
        }
        $reviews = $this->reviewSteps($tenantId, $routeId);
        foreach ($this->recipients->listForRoute($routeId, $tenantId) as $item) {
            if ((int) $item['profile_id'] === $callerId && $item['role'] === RouteRecipientRepository::ROLE_STEP && in_array((int) $item['step_id'], $reviews, true)) {
                return self::HANDLER;
            }
        }

        return null;
    }

    /** The review stage this person has the application at, themselves or for somebody away. */
    private function heldReviewStep(int $tenantId, int $callerId, int $routeId): ?int
    {
        $reviews = $this->reviewSteps($tenantId, $routeId);
        foreach ([$this->recipients->findOpenForProfile($tenantId, $routeId, $callerId), ...$this->recipients->coveredItems($tenantId, $routeId, $callerId)] as $item) {
            if ($item !== null && $item['role'] === RouteRecipientRepository::ROLE_STEP && in_array((int) $item['step_id'], $reviews, true)) {
                return (int) $item['step_id'];
            }
        }

        return null;
    }

    /** @return list<int> */
    private function reviewSteps(int $tenantId, int $routeId): array
    {
        $ids = [];
        foreach ($this->steps->listForRoute($routeId, $tenantId) as $step) {
            if (($step['decision'] ?? false) !== true) {
                $ids[] = (int) $step['id'];
            }
        }

        return $ids;
    }

    private function isHeld(int $tenantId, int $routeId, int $stepId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients
              WHERE tenant_id = :tid AND route_id = :rid AND step_id = :step AND role = :role AND closed_by_event_id IS NULL LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId, ':step' => $stepId, ':role' => RouteRecipientRepository::ROLE_STEP]);

        return $stmt->fetchColumn() !== false;
    }

    /** @param array<string, mixed> $route */
    private function applicantId(int $tenantId, array $route): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT s.submitted_by_profile_id FROM form_submissions s
              WHERE s.tenant_id = :tid AND s.id = :id AND s.withdrawn_at IS NULL
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = s.submitted_by_profile_id AND m.tenant_id = s.tenant_id)'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => (int) $route['subject_id']]);
        $id = $stmt->fetchColumn();

        return $id === false || $id === null ? null : (int) $id;
    }

    /** The question's own words as the form has them now, or null when it has no such question. */
    private function label(int $tenantId, int $submissionId, string $fieldKey): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT f.label FROM form_submissions s
               JOIN form_fields f ON f.form_id = s.form_id AND f.tenant_id = s.tenant_id
              WHERE s.tenant_id = :tid AND s.id = :id AND f.field_key = :key LIMIT 1'
        );
        $stmt->execute([':tid' => $tenantId, ':id' => $submissionId, ':key' => $fieldKey]);
        $label = $stmt->fetchColumn();

        return $label === false ? null : (string) $label;
    }

    /** @return array{id: int, route_id: int, step_id: int, asked_by: ?int, closed: bool, title: array<string, string>|null}|null */
    private function find(int $tenantId, int $questionId): ?array
    {
        $stmt = $this->db->prepare('SELECT id, route_id, step_id, asked_by, closed_at, field_title FROM route_questions WHERE tenant_id = :tid AND id = :id');
        $stmt->execute([':tid' => $tenantId, ':id' => $questionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return !is_array($row) ? null : [
            'id' => (int) $row['id'],
            'route_id' => (int) $row['route_id'],
            'step_id' => (int) $row['step_id'],
            'asked_by' => $row['asked_by'] === null ? null : (int) $row['asked_by'],
            'closed' => $row['closed_at'] !== null,
            'title' => self::title($row['field_title']),
        ];
    }

    /** @return list<array{id: int, step_id: int, field_key: string, title: array<string, string>|null, closed_at: ?string, messages: list<array{id: int, profile_id: ?int, from_applicant: bool, body: string, created_at: string}>}> */
    private function rows(int $tenantId, int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT q.id, q.step_id, q.field_key, q.field_title, q.closed_at, m.id AS message_id, m.profile_id, m.from_applicant, m.body, m.created_at
               FROM route_questions q
               JOIN route_question_messages m ON m.question_id = q.id AND m.tenant_id = q.tenant_id
              WHERE q.tenant_id = :tid AND q.route_id = :rid
              ORDER BY q.id ASC, m.id ASC'
        );
        $stmt->execute([':tid' => $tenantId, ':rid' => $routeId]);
        $rows = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int) $row['id'];
            $rows[$id] ??= [
                'id' => $id,
                'step_id' => (int) $row['step_id'],
                'field_key' => (string) $row['field_key'],
                'title' => self::title($row['field_title']),
                'closed_at' => $row['closed_at'] === null ? null : (string) $row['closed_at'],
                'messages' => [],
            ];
            $rows[$id]['messages'][] = [
                'id' => (int) $row['message_id'],
                'profile_id' => $row['profile_id'] === null ? null : (int) $row['profile_id'],
                'from_applicant' => DbBool::of($row['from_applicant']),
                'body' => (string) $row['body'],
                'created_at' => substr((string) $row['created_at'], 0, 19),
            ];
        }

        return array_values($rows);
    }

    /**
     * @param array<int|null> $ids
     * @return array<int, string>
     */
    private function names(int $tenantId, array $ids): array
    {
        $names = [];
        foreach (array_unique(array_filter($ids)) as $id) {
            $names[$id] = $this->recipients->memberName($tenantId, $id);
        }

        return $names === [] ? [] : PrivatePeople::names($this->db, $names, $tenantId);
    }

    /** @return array<string, string>|null */
    private static function title(mixed $json): ?array
    {
        $title = is_string($json) ? json_decode($json, true) : null;

        return is_array($title) && $title !== [] ? array_map(strval(...), array_filter($title, is_scalar(...))) : null;
    }

    private static function text(string $text): string
    {
        $text = trim($text);
        if ($text === '') {
            throw RoutingRejectedException::because('Write something first.', ['code' => 'text_empty']);
        }
        if (mb_strlen($text) > self::MAX) {
            throw RoutingRejectedException::because('A message can have at most ' . self::MAX . ' characters.', ['code' => 'text_long', 'limit' => self::MAX]);
        }

        return $text;
    }

    private function now(): string
    {
        return ($this->clock)()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
