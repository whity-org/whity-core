<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\Opinion\OpinionParts;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteSeen;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionHeadline;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Privacy\PrivatePeople;

/**
 * The applications that wait for one person on easy review pages, and what is
 * next with each (WHIT-1858): the first page those people see.
 *
 * Only what they hold themselves, or for somebody away who named them. What
 * came back to them is before what is new, and the longest waiting comes first
 * in each (WHIT-2253).
 *
 * {@see all()} is the other page (WHIT-2156): every application that reached
 * them at a review stage, finished or not, how far it is and who has it now.
 */
final class GuidedReviewList
{
    /** Returned to them with a question. */
    public const RETURNED = 'returned';
    /** Opinions came in that they haven't kept, edited or removed. */
    public const OPINIONS = 'opinions';
    /** The applicant sent it again with the changes they were asked for. */
    public const CHANGED = 'changed';
    public const DECIDE = 'decide';
    public const FRESH = 'new';
    /** They were asked for their opinion themselves (WHIT-1864). */
    public const GIVE_OPINION = 'give_opinion';
    /** They approved it, and its certificate waits for their signature (WHIT-1866). */
    public const CERTIFICATE = 'certificate';
    /** People were asked for an opinion, and one of them is late (WHIT-2355). */
    public const LATE = 'late';
    /** People were asked for an opinion, and it waits for them: nobody is late. */
    public const ASKED = 'asked';

    private const ORDER = [self::GIVE_OPINION, self::RETURNED, self::CHANGED, self::OPINIONS, self::LATE, self::CERTIFICATE, self::DECIDE, self::FRESH, self::ASKED];

    /** Nobody reads through more than this; the ordinary inbox has them all. */
    private const MOST = 200;

    /** People named on one row before it says how many more there are. */
    private const MOST_NAMED = 2;

    /** Opinions already given that a reviewer finds again. */
    private const MOST_ANSWERED = 50;

    private readonly RouteOpinionRepository $opinionRows;
    private readonly ReviewSettled $settled;

    public function __construct(
        private readonly PDO $db,
        private readonly RouteStepRepository $steps,
        private readonly RouteEdgeRepository $edges,
        private readonly RouteRecipientRepository $recipients,
        private readonly FormFieldRepository $fields,
        ?ReviewSettled $settled = null,
        /** @var (\Closure(): string)|null The time in UTC, `Y-m-d H:i:s`. */
        private readonly ?\Closure $now = null,
    ) {
        $this->opinionRows = new RouteOpinionRepository($db);
        $this->settled = $settled ?? new ReviewSettled($db, $this->opinionRows, new RouteEventRepository($db), new RouteSubjectVersionRepository($db));
    }

    /** @return list<array<string, mixed>> */
    public function forPerson(int $tenantId, int $profileId): array
    {
        // Somebody away's items wait here too, but not at a step that leaves this person out.
        $people = [$profileId, ...$this->recipients->coveredBy($tenantId, $profileId)];
        $theirs = fn (array $row): bool => (int) $row['profile_id'] === $profileId || !$this->recipients->leavesOut($tenantId, (int) $row['step_id'], $profileId);
        $rows = array_values(array_filter($this->held($tenantId, $people), $theirs));
        $requests = $this->requests($tenantId, $profileId);
        $certificates = array_values(array_filter($this->certificates($tenantId, $people), $theirs));
        if ($rows === [] && $requests === [] && $certificates === []) {
            return [];
        }
        // Their own item first, when they also hold the same one for somebody away.
        usort($rows, static fn (array $a, array $b): int => ((int) $b['profile_id'] === $profileId) <=> ((int) $a['profile_id'] === $profileId));
        $byRoute = [];
        foreach ($rows as $row) {
            $byRoute[(int) $row['route_id']] ??= $row;
        }
        $byRoute = array_filter($byRoute, fn (array $row): bool => $this->fits($tenantId, (int) $row['route_id']));
        $opinions = $this->opinions($tenantId, $byRoute);
        foreach ($requests as $row) {
            if (!isset($byRoute[(int) $row['route_id']]) && $this->fits($tenantId, (int) $row['route_id'])) {
                $byRoute[(int) $row['route_id']] = $row;
            }
        }
        foreach ($certificates as $row) {
            $byRoute[(int) $row['route_id']] ??= $row;
        }
        $names = $this->names($tenantId, $byRoute);

        $fields = [];
        $list = [];
        foreach ($byRoute as $routeId => $row) {
            $formId = (int) $row['form_id'];
            $fields[$formId] ??= $this->fields->listForForm($tenantId, $formId);
            $asked = $opinions[$routeId] ?? ['undecided' => 0, 'waiting' => 0, 'late' => 0, 'last' => ''];
            $holder = (int) $row['profile_id'];
            $state = match (true) {
                isset($row['due_at']) => self::GIVE_OPINION,
                isset($row['approved_at']) => self::CERTIFICATE,
                default => self::state($row, $asked),
            };
            $settled = $state === self::DECIDE ? $this->settled->of($tenantId, $routeId, (int) $row['subject_id'], null) : null;
            $list[] = [
                'route_id' => $routeId,
                'subject_type' => FormSubmissionRouteSubject::TYPE,
                'subject_id' => (int) $row['subject_id'],
                'headline' => SubmissionHeadline::of($fields[$formId], json_decode((string) $row['data'], true)),
                'form' => LocalizedText::decode($row['form_name'] !== null ? (string) $row['form_name'] : null, languages: LocalizedText::BILINGUAL),
                'reference' => $row['reference'] !== null ? (string) $row['reference'] : null,
                'applicant' => $row['submitted_by_profile_id'] !== null ? ($names[(int) $row['submitted_by_profile_id']] ?? null) : null,
                'sent_at' => (string) $row['submitted_at'],
                'since' => (string) $row['created_at'],
                'state' => $state,
                'from' => $row['actor_profile_id'] !== null ? ($names[(int) $row['actor_profile_id']] ?? null) : null,
                'due_at' => isset($row['due_at']) ? substr((string) $row['due_at'], 0, 19) : null,
                'opinions' => ['undecided' => $asked['undecided'], 'waiting' => $asked['waiting']],
                // Who it waits for, and when the first is due.
                'with_reviewers' => $state === self::ASKED || $state === self::LATE ? ($this->opinionRows->waitedFor($tenantId, [$routeId])[$routeId] ?? null) : null,
                // What the one who asked wants looked at.
                'message' => $row['message'] ?? null,
                'answers' => $state === self::OPINIONS ? $this->answers($tenantId, $routeId, (int) $row['step_id'], $fields[$formId], $row['sections'] ?? null) : null,
                'settled' => $settled === null ? null : ['notes' => $settled['notes'], 'settled' => $settled['settled'], 'readers' => $settled['readers']],
                'paper' => $state === self::CERTIFICATE ? self::paper($row) : null,
                // Whether a reviewer can be asked about it first.
                'can_ask' => in_array($state, [self::FRESH, self::CHANGED, self::RETURNED], true) && ($row['opinion_role_id'] ?? null) !== null && $holder === $profileId,
                'on_behalf_of' => $holder !== $profileId ? ['profile_id' => $holder, 'name' => $this->recipients->memberName($tenantId, $holder)] : null,
            ];
        }
        $rank = array_flip(self::ORDER);
        usort($list, static fn (array $a, array $b): int => [$rank[$a['state']], $a['since'], $a['route_id']] <=> [$rank[$b['state']], $b['since'], $b['route_id']]);

        return $list;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{undecided: int, waiting: int, late: int, last: string} $opinions
     */
    private static function state(array $row, array $opinions): string
    {
        return match (true) {
            // The Inbox's rule ({@see RouteRecipientRepository::withReviewers()}): theirs again once
            // everybody asked has answered, or one is late.
            $opinions['waiting'] > 0 && $opinions['late'] === 0 => self::ASKED,
            // A question that came back leads, over opinions from before it.
            $opinions['undecided'] > 0
                && ($row['arrived_by'] !== RouteAction::RETURNED || $opinions['last'] >= (string) $row['created_at']) => self::OPINIONS,
            $opinions['waiting'] > 0 => self::LATE,
            $row['arrived_by'] === RouteAction::RETURNED => self::RETURNED,
            $row['arrived_by'] === RouteAction::RESUBMITTED => self::CHANGED,
            DbBool::of($row['decision']) => self::DECIDE,
            default => self::FRESH,
        };
    }

    /** Whether the route's own steps have a shape the pages can show. */
    private function fits(int $tenantId, int $routeId): bool
    {
        $steps = $this->steps->listForRoute($routeId, $tenantId);

        return GuidedReview::problems($steps, GuidedReview::edgesByPosition($steps, $this->edges->listForRoute($routeId, $tenantId))) === [];
    }

    /**
     * Open items on routes whose template has the easy pages on.
     *
     * @param list<int> $profileIds
     * @return list<array<string, mixed>>
     */
    private function held(int $tenantId, array $profileIds): array
    {
        $marks = implode(', ', array_fill(0, count($profileIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT r.route_id, r.step_id, r.profile_id, r.created_at, e.action AS arrived_by, e.actor_profile_id,
                    s.decision, s.opinion_role_id, dr.subject_id, fs.data, fs.submitted_by_profile_id, fs.submitted_at, fs.reference,
                    f.id AS form_id, f.name AS form_name, f.sections
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               JOIN document_route_templates t ON t.id = dr.template_id AND t.tenant_id = r.tenant_id AND t.guided_review = TRUE
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = r.tenant_id
               JOIN document_route_events e ON e.id = r.created_by_event_id AND e.tenant_id = r.tenant_id
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
               JOIN forms f ON f.id = fs.form_id AND f.tenant_id = r.tenant_id
              WHERE r.tenant_id = ? AND r.profile_id IN ({$marks}) AND r.role = ? AND r.closed_by_event_id IS NULL
                AND dr.subject_type = ? AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
              ORDER BY r.id ASC LIMIT " . self::MOST
        );
        $stmt->execute([$tenantId, ...$profileIds, RouteRecipientRepository::ROLE_STEP, FormSubmissionRouteSubject::TYPE]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * Open requests for this person's own opinion, on routes with the easy
     * pages. Like the page itself, they don't say who applied.
     *
     * @return list<array<string, mixed>>
     */
    private function requests(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.route_id, o.step_id, o.reviewer_profile_id AS profile_id, o.requested_at AS created_at, o.requested_by AS actor_profile_id, o.due_at, o.message,
                    dr.subject_id, fs.data, NULL AS submitted_by_profile_id, fs.submitted_at, fs.reference, f.id AS form_id, f.name AS form_name
               FROM route_opinions o
               JOIN document_routes dr ON dr.id = o.route_id AND dr.tenant_id = o.tenant_id
               JOIN document_route_templates t ON t.id = dr.template_id AND t.tenant_id = o.tenant_id AND t.guided_review = TRUE
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = o.tenant_id
               JOIN forms f ON f.id = fs.form_id AND f.tenant_id = o.tenant_id
              WHERE o.tenant_id = ? AND o.reviewer_profile_id = ? AND o.closed_at IS NULL
                AND dr.subject_type = ? AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
              ORDER BY o.due_at ASC, o.id ASC LIMIT ' . self::MOST
        );
        $stmt->execute([$tenantId, $profileId, FormSubmissionRouteSubject::TYPE]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * What these people approved and nobody has said is signed. Whether the easy
     * pages are still on or not: nobody else would tell the applicant.
     *
     * @param non-empty-list<int> $profileIds the reader, and whoever they stand in for
     * @return list<array<string, mixed>>
     */
    private function certificates(int $tenantId, array $profileIds): array
    {
        $marks = implode(', ', array_fill(0, count($profileIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT c.route_id, e.step_id, e.actor_profile_id AS profile_id, e.occurred_at AS created_at, e.occurred_at AS approved_at, NULL AS actor_profile_id,
                    dr.subject_id, fs.data, fs.submitted_by_profile_id, fs.submitted_at, fs.reference, f.id AS form_id, f.name AS form_name,
                    c.printed_at, c.signed_at, c.paper_reason, c.paper_note, c.paper_at, c.paper_by
               FROM route_certificates c
               JOIN document_routes dr ON dr.id = c.route_id AND dr.tenant_id = c.tenant_id
               JOIN document_route_events e ON e.route_id = c.route_id AND e.tenant_id = c.tenant_id
                AND e.id = (SELECT MAX(v.id) FROM document_route_events v WHERE v.route_id = c.route_id AND v.tenant_id = c.tenant_id AND v.verdict IS NOT NULL)
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = c.tenant_id
               JOIN forms f ON f.id = fs.form_id AND f.tenant_id = c.tenant_id
              WHERE c.tenant_id = ? AND c.told_at IS NULL AND e.verdict = ? AND e.actor_profile_id IN ({$marks})
                AND dr.subject_type = ? AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM document_route_recipients r WHERE r.route_id = c.route_id AND r.tenant_id = c.tenant_id AND r.closed_by_event_id IS NULL)
              ORDER BY c.route_id ASC LIMIT " . self::MOST
        );
        $stmt->execute([$tenantId, RouteVerdict::APPROVED, ...$profileIds, FormSubmissionRouteSubject::TYPE]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * This round's opinions at the stage each is at: answered and not yet kept,
     * edited or removed, and still waited for.
     *
     * @param array<int, array<string, mixed>> $rows by route
     * @return array<int, array{undecided: int, waiting: int, late: int, last: string}>
     */
    private function opinions(int $tenantId, array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($rows), '?'));
        $stmt = $this->db->prepare(
            "SELECT o.route_id, o.step_id, MAX(o.answered_at) AS last_answer,
                    SUM(CASE WHEN o.closed_at IS NULL THEN 1 ELSE 0 END) AS waiting,
                    SUM(CASE WHEN o.closed_at IS NULL AND o.due_at <= ? THEN 1 ELSE 0 END) AS late,
                    SUM(CASE WHEN o.answered_at IS NOT NULL AND o.used_event_id IS NULL AND EXISTS (
                        SELECT 1 FROM route_opinion_notes n
                         WHERE n.opinion_id = o.id AND n.tenant_id = o.tenant_id AND n.kind = ? AND NOT EXISTS (
                            SELECT 1 FROM route_opinion_notes d
                             WHERE d.opinion_id = o.id AND d.tenant_id = o.tenant_id AND d.kind <> ? AND (d.part IS NULL OR d.part = n.part))
                    ) THEN 1 ELSE 0 END) AS undecided
               FROM route_opinions o
              WHERE o.tenant_id = ? AND o.route_id IN ({$marks})
              GROUP BY o.route_id, o.step_id"
        );
        $now = $this->now !== null ? ($this->now)() : gmdate('Y-m-d H:i:s');
        $stmt->execute([$now, RouteOpinionRepository::NOTE_ORIGINAL, RouteOpinionRepository::NOTE_ORIGINAL, $tenantId, ...array_keys($rows)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $routeId = (int) $row['route_id'];
            if ((int) $rows[$routeId]['step_id'] === (int) $row['step_id']) {
                $out[$routeId] = ['undecided' => (int) $row['undecided'], 'waiting' => (int) $row['waiting'], 'late' => (int) $row['late'], 'last' => (string) $row['last_answer']];
            }
        }

        return $out;
    }

    /**
     * Who applied and who passed it on, while they belong to this workspace.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, string>
     */
    private function names(int $tenantId, array $rows): array
    {
        $ids = array_values(array_unique(array_filter([
            ...array_map(intval(...), array_column($rows, 'submitted_by_profile_id')),
            ...array_map(intval(...), array_column($rows, 'actor_profile_id')),
        ])));
        if ($ids === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            "SELECT p.id, p.display_name FROM profiles p
              WHERE p.id IN ({$marks}) AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = ?)"
        );
        $stmt->execute([...$ids, $tenantId]);
        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim((string) $row['display_name']);
            if ($name !== '') {
                $names[(int) $row['id']] = $name;
            }
        }

        return $names === [] ? [] : PrivatePeople::names($this->db, $names, $tenantId);
    }

    /**
     * What each reviewer said in one word, and how many notes are in which section.
     *
     * @param list<array<string, mixed>> $fields the form's
     * @param mixed $sections `forms.sections`
     * @return array{people: list<array{name: string, overall: string|null, notes: int}>, sections: list<array{title: array<string, string>|null, notes: int}>, notes: int}
     */
    private function answers(int $tenantId, int $routeId, int $stepId, array $fields, mixed $sections): array
    {
        $rows = array_values(array_filter(
            $this->opinionRows->listForRoute($routeId, $tenantId),
            static fn (array $row): bool => $row['step_id'] === $stepId && $row['answered_at'] !== null && $row['used_event_id'] === null,
        ));
        $history = $this->opinionRows->notesForRoute($routeId, $tenantId);
        $names = $this->opinionRows->namesShown($tenantId, array_column($rows, 'reviewer_profile_id'));
        $meta = FormRenderer::sectionMeta(['sections' => is_string($sections) ? json_decode($sections, true) : $sections]);
        $in = [];
        $titles = [];
        foreach (FormRenderer::sectionsOf($fields, $meta) as $section) {
            $key = (string) $section['key'];
            $titles[$key] = $section['title'];
            $in[$key] = $key;
            foreach ($section['field_keys'] as $field) {
                $in[RouteOpinions::FIELD . $field] = $key;
            }
        }
        $people = [];
        $counts = [];
        $total = 0;
        foreach ($rows as $row) {
            $parts = OpinionParts::of($history[$row['id']] ?? []);
            $people[] = ['name' => $names[$row['reviewer_profile_id']] ?? '', 'overall' => $row['overall'], 'notes' => count($parts)];
            $total += count($parts);
            foreach ($parts as $part) {
                $key = $in[(string) $part['part']] ?? '';
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
        }
        $by = [];
        foreach ($titles as $key => $title) {
            if (isset($counts[$key])) {
                $by[] = ['title' => $title, 'notes' => $counts[$key]];
            }
        }

        return ['people' => $people, 'sections' => $by, 'notes' => $total];
    }

    /**
     * Every application that reached this person at a review stage, the newest
     * first, and the opinions they gave themselves.
     *
     * @return array{applications: list<array<string, mixed>>, answered: list<array<string, mixed>>}
     */
    public function all(int $tenantId, int $profileId): array
    {
        return [
            'applications' => array_map(static fn (array $one): array => array_diff_key($one, ['form_id' => true]), $this->applications($tenantId, $profileId)),
            'answered' => $this->answered($tenantId, $profileId),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function applications(int $tenantId, int $profileId): array
    {
        $people = [$profileId, ...$this->recipients->coveredBy($tenantId, $profileId)];
        $rows = [];
        foreach ($this->reached($tenantId, $people) as $row) {
            if ((int) $row['profile_id'] === $profileId || !$this->recipients->leavesOut($tenantId, (int) $row['step_id'], $profileId)) {
                $rows[(int) $row['route_id']] ??= $row;
            }
        }
        $rows = array_filter($rows, fn (array $row): bool => $this->fits($tenantId, (int) $row['route_id']));

        return $rows === [] ? [] : $this->described($tenantId, $rows, $people);
    }

    /** Applications on one page of {@see queue()}. */
    public const QUEUE_PAGE = 50;

    /** Who can have an application in {@see queue()}. */
    public const WITH = ['you', 'reviewers', 'decision', 'applicant', 'others', 'certificate', 'nobody', 'finished'];

    /**
     * The same applications as {@see all()} in few words, for an AI app that works
     * through them (WHIT-2357): the stage, who holds it, who was asked, by when,
     * and for how long it has been there. The longest waiting first. Finished ones
     * only when they are asked for, or one application is.
     *
     * @param array{with?: string, late?: bool, reviewer?: string, form_id?: int, submission_id?: int, min_days?: int} $filters
     * @return array{applications: list<array<string, mixed>>, total: int}
     */
    public function queue(int $tenantId, int $profileId, array $filters = [], int $page = 1): array
    {
        $now = $this->now !== null ? ($this->now)() : gmdate('Y-m-d H:i:s');
        $days = static fn (string $since): int => max(0, intdiv((int) strtotime($now . ' UTC') - (int) strtotime($since . ' UTC'), 86400));
        $found = [];
        foreach ($this->applications($tenantId, $profileId) as $one) {
            $asked = $one['due_at'] === null ? null : ($this->opinionRows->waitedFor($tenantId, [(int) $one['route_id']])[(int) $one['route_id']] ?? null);
            $due = $asked['due_at'] ?? null;
            $late = $due !== null && $due < $now;
            $waiting = $days((string) $one['since']);
            $fits = (isset($filters['submission_id']) ? $one['subject_id'] === $filters['submission_id'] : ($one['with'] !== 'finished' || ($filters['with'] ?? null) === 'finished'))
                && (!isset($filters['with']) || $one['with'] === $filters['with'])
                && (!isset($filters['late']) || $late === $filters['late'])
                && (!isset($filters['form_id']) || $one['form_id'] === $filters['form_id'])
                && (!isset($filters['min_days']) || $waiting >= $filters['min_days'])
                && (!isset($filters['reviewer']) || array_filter($asked['people'] ?? [], static fn (string $name): bool => mb_stripos($name, (string) $filters['reviewer']) !== false) !== []);
            if ($fits) {
                $found[] = [
                    'route_id' => $one['route_id'],
                    'submission_id' => $one['subject_id'],
                    'form_id' => $one['form_id'],
                    'headline' => $one['headline'],
                    'form' => $one['form'],
                    'reference' => $one['reference'],
                    'applicant' => $one['applicant'],
                    'sent_at' => $one['sent_at'],
                    'with' => $one['with'],
                    'since' => $one['since'],
                    'waiting_days' => $waiting,
                    'reviewers' => $asked['people'] ?? [],
                    'answered' => $asked['answered'] ?? 0,
                    'due_at' => $due,
                    'late' => $late,
                    'undecided' => $one['undecided'],
                    'outcome' => $one['outcome'],
                ];
            }
        }
        usort($found, static fn (array $a, array $b): int => [$a['since'], $a['route_id']] <=> [$b['since'], $b['route_id']]);
        $shown = array_slice($found, (max(1, $page) - 1) * self::QUEUE_PAGE, self::QUEUE_PAGE);

        return ['applications' => $shown === [] ? [] : $this->withHolders($tenantId, $shown), 'total' => count($found)];
    }

    /**
     * @param non-empty-list<array<string, mixed>> $applications
     * @return list<array<string, mixed>>
     */
    private function withHolders(int $tenantId, array $applications): array
    {
        $ids = array_map(static fn (array $one): int => (int) $one['route_id'], $applications);
        $stmt = $this->db->prepare(
            'SELECT r.route_id, r.profile_id AS actor_profile_id, NULL AS submitted_by_profile_id, r.role, s.label
               FROM document_route_recipients r
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = r.tenant_id
              WHERE r.tenant_id = ? AND r.route_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ') AND r.closed_by_event_id IS NULL
              ORDER BY r.id ASC'
        );
        $stmt->execute([$tenantId, ...$ids]);
        $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
        $names = $this->names($tenantId, $rows);
        $seen = new RouteSeen($this->db);

        return array_map(static function (array $one) use ($tenantId, $rows, $names, $seen): array {
            $here = array_values(array_filter($rows, static fn (array $row): bool => (int) $row['route_id'] === (int) $one['route_id']));

            return $one + [
                // Null while the applicant has it: no stage does.
                'stage' => ($here[0]['role'] ?? null) === RouteRecipientRepository::ROLE_STEP ? ($here[0]['label'] ?? null) : null,
                'holders' => array_values(array_unique(array_filter(array_map(static fn (array $row): string => $names[(int) $row['actor_profile_id']] ?? '', $here), static fn (string $name): bool => $name !== ''))),
                'state' => $seen->state($tenantId, (int) $one['route_id']),
            ];
        }, $applications);
    }

    /**
     * @param non-empty-array<int, array<string, mixed>> $rows by route
     * @param list<int> $people the reader, and whoever they stand in for
     * @return list<array<string, mixed>>
     */
    private function described(int $tenantId, array $rows, array $people): array
    {
        $ids = array_keys($rows);
        $marks = implode(', ', array_fill(0, count($ids), '?'));
        $read = function (string $sql) use ($tenantId, $ids): array {
            $stmt = $this->db->prepare($sql);
            $stmt->execute([$tenantId, ...$ids]);
            $by = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $by[(int) $row['route_id']][] = $row;
            }

            return $by;
        };
        $open = $read("SELECT route_id, step_id, profile_id, role, created_at FROM document_route_recipients
                        WHERE tenant_id = ? AND route_id IN ({$marks}) AND closed_by_event_id IS NULL ORDER BY id ASC");
        $steps = $read("SELECT s.route_id, s.id, s.position, s.kind, s.decision, s.label, s.opinion_role_id, r.name AS role_name
                          FROM document_route_steps s
                          LEFT JOIN roles r ON s.rule_kind = 'role' AND CAST(r.id AS TEXT) = " . $this->roleIn('s.rule_config') . "
                         WHERE s.tenant_id = ? AND s.route_id IN ({$marks}) ORDER BY s.position ASC");
        $verdicts = $read("SELECT route_id, verdict, occurred_at, actor_profile_id FROM document_route_events
                            WHERE tenant_id = ? AND route_id IN ({$marks}) AND verdict IS NOT NULL ORDER BY id ASC");
        $asked = $read("SELECT route_id, step_id, reviewer_profile_id, requested_at, due_at, answered_at, closed_at FROM route_opinions
                         WHERE tenant_id = ? AND route_id IN ({$marks}) ORDER BY due_at ASC, id ASC");
        $certificates = $read("SELECT route_id, told_at, printed_at, signed_at, paper_reason, paper_note, paper_at, paper_by FROM route_certificates WHERE tenant_id = ? AND route_id IN ({$marks})");
        $undecided = $this->opinions($tenantId, array_map(
            static fn (array $row): array => ['step_id' => (int) ($open[(int) $row['route_id']][0]['step_id'] ?? 0)],
            $rows,
        ));
        $named = $this->names($tenantId, [
            ...array_map(static fn (array $row): array => ['submitted_by_profile_id' => $row['submitted_by_profile_id'], 'actor_profile_id' => null], array_values($rows)),
            ...array_map(static fn (array $row): array => ['submitted_by_profile_id' => null, 'actor_profile_id' => $row['profile_id'] ?? $row['reviewer_profile_id'] ?? $row['actor_profile_id']], array_merge(...array_values($open), ...array_values($asked), ...array_values($verdicts))),
        ]);

        $fields = [];
        $list = [];
        $now = gmdate('Y-m-d H:i:s');
        foreach ($rows as $routeId => $row) {
            $formId = (int) $row['form_id'];
            $fields[$formId] ??= $this->fields->listForForm($tenantId, $formId);
            $here = $open[$routeId] ?? [];
            $line = $steps[$routeId] ?? [];
            $deciding = array_values(array_filter($line, static fn (array $step): bool => DbBool::of($step['decision'])))[0] ?? null;
            $certificate = $certificates[$routeId][0] ?? null;
            $verdict = $verdicts[$routeId][count($verdicts[$routeId] ?? []) - 1] ?? null;
            $waiting = array_values(array_filter($asked[$routeId] ?? [], static fn (array $one): bool => $one['closed_at'] === null));
            $answers = count(array_filter($asked[$routeId] ?? [], static fn (array $one): bool => $one['answered_at'] !== null));
            $holders = array_map(static fn (array $item): int => (int) $item['profile_id'], $here);
            $with = match (true) {
                $here !== [] && $here[0]['role'] === RouteRecipientRepository::ROLE_AUTHOR => 'applicant',
                $here !== [] && $deciding !== null && (int) $here[0]['step_id'] === (int) $deciding['id'] => 'decision',
                $waiting !== [] => 'reviewers',
                array_intersect($holders, $people) !== [] => 'you',
                $here !== [] => 'others',
                $verdict === null => 'nobody',
                $certificate !== null && $certificate['told_at'] === null && $verdict['verdict'] === RouteVerdict::APPROVED => 'certificate',
                default => 'finished',
            };
            $who = match ($with) {
                'reviewers' => array_map(static fn (array $one): int => (int) $one['reviewer_profile_id'], $waiting),
                'you' => [],
                // Whoever approved it signs its certificate.
                'certificate' => array_filter([(int) $verdict['actor_profile_id']]),
                default => $holders,
            };
            $who = array_values(array_unique($who));
            $due = $with === 'reviewers' ? substr((string) $waiting[0]['due_at'], 0, 19) : null;
            $list[] = [
                'route_id' => $routeId,
                'subject_type' => FormSubmissionRouteSubject::TYPE,
                'subject_id' => (int) $row['subject_id'],
                'headline' => SubmissionHeadline::of($fields[$formId], json_decode((string) $row['data'], true)),
                'form' => LocalizedText::decode($row['form_name'] !== null ? (string) $row['form_name'] : null, languages: LocalizedText::BILINGUAL),
                'reference' => $row['reference'] !== null ? (string) $row['reference'] : null,
                'applicant' => $row['submitted_by_profile_id'] !== null ? ($named[(int) $row['submitted_by_profile_id']] ?? null) : null,
                'sent_at' => (string) $row['submitted_at'],
                'form_id' => $formId,
                'with' => $with,
                'people' => array_map(static fn (int $id): string => $named[$id] ?? '', array_slice($who, 0, self::MOST_NAMED)),
                'more' => max(0, count($who) - self::MOST_NAMED),
                'since' => substr((string) match ($with) {
                    'finished' => $certificate['told_at'] ?? $verdict['occurred_at'] ?? $row['submitted_at'],
                    'certificate' => $verdict['occurred_at'] ?? $row['submitted_at'],
                    'reviewers' => min(array_column($waiting, 'requested_at')),
                    default => $here[0]['created_at'] ?? $row['submitted_at'],
                }, 0, 19),
                'due_at' => $due,
                'late' => $due !== null && $due < $now,
                'paper' => $with === 'certificate' ? self::paper($certificate) : null,
                'outcome' => $with === 'finished' ? (string) $verdict['verdict'] : null,
                'decider' => $deciding === null ? null : ($deciding['role_name'] ?? $deciding['label']),
                'undecided' => $with === 'you' || $with === 'reviewers' ? ($undecided[$routeId]['undecided'] ?? 0) : 0,
                // How many notes the applicant is working on.
                'sent_notes' => $with === 'applicant'
                    ? array_sum(array_column(array_filter($this->settled->of($tenantId, $routeId, (int) $row['subject_id'], null)['items'], static fn (array $item): bool => $item['state'] === ReviewSettled::SENT), 'notes'))
                    : 0,
                'progress' => self::progress($line, $with, $answers > 0, $verdict['verdict'] ?? null),
            ];
        }

        return $list;
    }

    /**
     * Whether its certificate is printed and signed, and why not yet.
     *
     * @param array<string, mixed> $row
     * @return array{printed: bool, signed: bool, reason: string|null, note: string|null}
     */
    private static function paper(array $row): array
    {
        return array_intersect_key(RouteCertificateRepository::paperOf($row), ['printed' => 1, 'signed' => 1, 'reason' => 1, 'note' => 1]);
    }

    /**
     * The few parts an application goes through, and how far it is.
     *
     * @param list<array<string, mixed>> $steps
     * @return list<array{part: string, state: string}>
     */
    private static function progress(array $steps, string $with, bool $answered, ?string $verdict): array
    {
        $parts = ['sent', 'review'];
        foreach ($steps as $step) {
            if ($step['opinion_role_id'] !== null) {
                $parts[] = 'opinions';
                break;
            }
        }
        $parts[] = 'decision';
        if (in_array(RouteStepKind::FINALISE, array_column($steps, 'kind'), true)) {
            $parts[] = 'certificate';
        }
        $now = match ($with) {
            'reviewers' => 'opinions',
            'decision' => 'decision',
            'certificate' => 'certificate',
            'finished' => null,
            default => 'review',
        };
        if ($now !== null && !in_array($now, $parts, true)) {
            $now = 'decision';
        }
        $at = $now === null ? count($parts) : (int) array_search($now, $parts, true);

        return array_map(static function (string $part, int $i) use ($at, $with, $answered, $verdict): array {
            // Refused: there is no certificate to come. Nobody was asked: that part was passed over.
            $skipped = ($part === 'certificate' && $with === 'finished' && $verdict !== RouteVerdict::APPROVED)
                || ($part === 'opinions' && $i < $at && !$answered);

            return ['part' => $part, 'state' => match (true) {
                $skipped => 'skipped',
                $part === 'opinions' && $i > $at && $answered => 'done',
                $i < $at => 'done',
                $i === $at => 'now',
                default => 'next',
            }];
        }, $parts, array_keys($parts));
    }

    /** The role a step's rule names, as text, on both databases. */
    private function roleIn(string $column): string
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
            ? "CAST(json_extract({$column}, '$.role_id') AS TEXT)"
            : "(CAST({$column} AS jsonb) ->> 'role_id')";
    }

    /**
     * Routes with the easy pages on where one of these people has, or had, an
     * item at a stage that reviews.
     *
     * @param list<int> $profileIds
     * @return list<array<string, mixed>>
     */
    private function reached(int $tenantId, array $profileIds): array
    {
        $marks = implode(', ', array_fill(0, count($profileIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT DISTINCT dr.id AS route_id, r.profile_id, r.step_id, dr.subject_id, CAST(fs.data AS TEXT) AS data, fs.submitted_by_profile_id, fs.submitted_at, fs.reference,
                    f.id AS form_id, CAST(f.name AS TEXT) AS form_name
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               JOIN document_route_templates t ON t.id = dr.template_id AND t.tenant_id = r.tenant_id AND t.guided_review = TRUE
               JOIN document_route_steps s ON s.id = r.step_id AND s.tenant_id = r.tenant_id AND s.decision = FALSE
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
               JOIN forms f ON f.id = fs.form_id AND f.tenant_id = r.tenant_id
              WHERE r.tenant_id = ? AND r.profile_id IN ({$marks}) AND r.role = ?
                AND dr.subject_type = ? AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
              ORDER BY fs.submitted_at DESC, dr.id DESC LIMIT " . self::MOST
        );
        $stmt->execute([$tenantId, ...$profileIds, RouteRecipientRepository::ROLE_STEP, FormSubmissionRouteSubject::TYPE]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The opinions this person gave, the newest first. Like their page, it
     * doesn't say who applied.
     *
     * @return list<array<string, mixed>>
     */
    private function answered(int $tenantId, int $profileId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.route_id, o.requested_by AS actor_profile_id, NULL AS submitted_by_profile_id, o.answered_at, dr.subject_id, fs.data, f.id AS form_id, f.name AS form_name
               FROM route_opinions o
               JOIN document_routes dr ON dr.id = o.route_id AND dr.tenant_id = o.tenant_id
               JOIN document_route_templates t ON t.id = dr.template_id AND t.tenant_id = o.tenant_id AND t.guided_review = TRUE
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = o.tenant_id
               JOIN forms f ON f.id = fs.form_id AND f.tenant_id = o.tenant_id
              WHERE o.tenant_id = ? AND o.reviewer_profile_id = ? AND o.answered_at IS NOT NULL
                AND dr.subject_type = ? AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
              ORDER BY o.answered_at DESC, o.id DESC LIMIT ' . self::MOST_ANSWERED
        );
        $stmt->execute([$tenantId, $profileId, FormSubmissionRouteSubject::TYPE]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $names = $this->names($tenantId, $rows);
        $fields = [];
        $list = [];
        foreach ($rows as $row) {
            $formId = (int) $row['form_id'];
            $fields[$formId] ??= $this->fields->listForForm($tenantId, $formId);
            $list[] = [
                'route_id' => (int) $row['route_id'],
                'subject_type' => FormSubmissionRouteSubject::TYPE,
                'subject_id' => (int) $row['subject_id'],
                'headline' => SubmissionHeadline::of($fields[$formId], json_decode((string) $row['data'], true)),
                'form' => LocalizedText::decode($row['form_name'] !== null ? (string) $row['form_name'] : null, languages: LocalizedText::BILINGUAL),
                'to' => $row['actor_profile_id'] === null ? null : ($names[(int) $row['actor_profile_id']] ?? null),
                'answered_at' => substr((string) $row['answered_at'], 0, 19),
            ];
        }

        return $list;
    }
}
