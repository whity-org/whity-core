<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\SubmissionHeadline;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Privacy\PrivatePeople;

/**
 * The applications that wait for one person on easy review pages, and what is
 * next with each (WHIT-1858): the first page those people see.
 *
 * Only what they hold themselves, or for somebody away who named them. Ordered
 * by what is next, then the one sent first.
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
    /** People were asked for an opinion, and nobody has answered. */
    public const ASKED = 'asked';

    private const ORDER = [self::GIVE_OPINION, self::RETURNED, self::OPINIONS, self::CHANGED, self::CERTIFICATE, self::DECIDE, self::FRESH, self::ASKED];

    /** Nobody reads through more than this; the ordinary inbox has them all. */
    private const MOST = 200;

    public function __construct(
        private readonly PDO $db,
        private readonly RouteStepRepository $steps,
        private readonly RouteEdgeRepository $edges,
        private readonly RouteRecipientRepository $recipients,
        private readonly FormFieldRepository $fields,
    ) {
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
            $asked = $opinions[$routeId] ?? ['undecided' => 0, 'waiting' => 0, 'last' => ''];
            $holder = (int) $row['profile_id'];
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
                'state' => match (true) {
                    isset($row['due_at']) => self::GIVE_OPINION,
                    isset($row['approved_at']) => self::CERTIFICATE,
                    default => self::state($row, $asked),
                },
                'from' => $row['actor_profile_id'] !== null ? ($names[(int) $row['actor_profile_id']] ?? null) : null,
                'due_at' => isset($row['due_at']) ? substr((string) $row['due_at'], 0, 19) : null,
                'opinions' => ['undecided' => $asked['undecided'], 'waiting' => $asked['waiting']],
                'on_behalf_of' => $holder !== $profileId ? ['profile_id' => $holder, 'name' => $this->recipients->memberName($tenantId, $holder)] : null,
            ];
        }
        $rank = array_flip(self::ORDER);
        usort($list, static fn (array $a, array $b): int => [$rank[$a['state']], $a['sent_at'], $a['route_id']] <=> [$rank[$b['state']], $b['sent_at'], $b['route_id']]);

        return $list;
    }

    /**
     * @param array<string, mixed> $row
     * @param array{undecided: int, waiting: int, last: string} $opinions
     */
    private static function state(array $row, array $opinions): string
    {
        return match (true) {
            // A question that came back leads, over opinions from before it.
            $opinions['undecided'] > 0
                && ($row['arrived_by'] !== RouteAction::RETURNED || $opinions['last'] >= (string) $row['created_at']) => self::OPINIONS,
            $opinions['waiting'] > 0 => self::ASKED,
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
                    s.decision, dr.subject_id, fs.data, fs.submitted_by_profile_id, fs.submitted_at, fs.reference,
                    f.id AS form_id, f.name AS form_name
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
            'SELECT o.route_id, o.step_id, o.reviewer_profile_id AS profile_id, o.requested_at AS created_at, o.requested_by AS actor_profile_id, o.due_at,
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
                    dr.subject_id, fs.data, fs.submitted_by_profile_id, fs.submitted_at, fs.reference, f.id AS form_id, f.name AS form_name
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
     * @return array<int, array{undecided: int, waiting: int, last: string}>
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
        $stmt->execute([RouteOpinionRepository::NOTE_ORIGINAL, RouteOpinionRepository::NOTE_ORIGINAL, $tenantId, ...array_keys($rows)]);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $routeId = (int) $row['route_id'];
            if ((int) $rows[$routeId]['step_id'] === (int) $row['step_id']) {
                $out[$routeId] = ['undecided' => (int) $row['undecided'], 'waiting' => (int) $row['waiting'], 'last' => (string) $row['last_answer']];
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
}
