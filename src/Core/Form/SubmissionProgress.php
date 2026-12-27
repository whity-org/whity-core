<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\Routing\DocumentRouteSubject;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\RouteTemplate\GuidedReview;
use Whity\Core\Document\RouteTemplate\RouteCertificateRepository;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Where a submission is, as the person who SENT it sees it (WHIT-920, #1724, A9).
 *
 * The applicant sees the route's STAGES and what became of each, and the notes
 * written for them: a send-back's request, a rejection's reason, a note marked
 * for the author. They do not see internal notes, and by default they do not
 * see who the reviewers are: a stage reads "Head of department: approved", not
 * a name. `forms.show_reviewer_names` lets a workspace show the names.
 *
 * Built from the newest route on the submission (or, for a submission sent
 * before migration 233 whose route stayed on its document, that route). A read,
 * and nothing here decides anything: the trail and the open items are the
 * record.
 *
 * WHIT-921: a route that ends with a final document shows it as its last
 * stage. While the PDF is being made (or waits for the render service) it reads
 * "Final document waiting"; once it exists, `final_document.can_open` says
 * whether the applicant may open it, which the form decides.
 * `final_document.to_applicant` says what the form decided before the PDF
 * exists too, so a client never promises a document that will not come
 * (WHIT-1613).
 *
 * Stateless apart from injected handles — worker-safe.
 */
final class SubmissionProgress
{
    public const STAGE_DONE = 'done';
    public const STAGE_CURRENT = 'current';
    public const STAGE_WAITING = 'waiting';
    public const STAGE_SENT_BACK = 'sent_back';
    public const STAGE_NOT_APPROVED = 'not_approved';

    public function __construct(
        private readonly PDO $db,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEventRepository $events,
        private readonly RouteRecipientRepository $recipients,
        private readonly SettingsService $settings,
        // WHIT-921: what the route's finalise step did, if it has one.
        private readonly ?RouteFinalisationRepository $finalisations = null,
        private readonly ?UsualAnswerTime $usual = null,
    ) {
    }

    /**
     * @param array<string, mixed> $submission A row from {@see FormSubmissionRepository::find()}.
     *
     * @return array{state: string, stages: list<array<string, mixed>>, notes: list<array<string, mixed>>,
     *               can_resubmit: bool, resume_from: ?string, shows_reviewers: bool,
     *               final_document: array{status: string, can_open: bool, to_applicant: bool}|null,
     *               easy: bool, route_id: ?int, certificate: array{told_at: string, place: string}|null, usual_answer_days: ?int, longer_than_usual: bool}
     */
    public function forSubmission(int $tenantId, array $submission, ?int $viewerProfileId): array
    {
        $state = (string) ($submission['state'] ?? 'not routed');
        $showNames = $this->showsReviewerNames($tenantId);
        $routes = $this->routesFor($tenantId, $submission);
        $route = $routes[0] ?? null;

        if ($route === null) {
            return [
                'state' => $state,
                'stages' => [],
                'notes' => [],
                'can_resubmit' => false,
                'resume_from' => null,
                'shows_reviewers' => $showNames,
                'final_document' => null,
                'easy' => false,
                'route_id' => null,
                'certificate' => null,
                'usual_answer_days' => null,
                'longer_than_usual' => false,
            ];
        }

        $routeId = (int) $route['id'];
        // WHIT-1866: approved, and not told yet because the certificate has to be signed.
        $certificate = (new RouteCertificateRepository($this->db))->find($tenantId, $routeId);
        $untold = $certificate !== null && $certificate['told_at'] === null;
        $steps = $this->steps->listForRoute($routeId, $tenantId);
        // WHIT-1867: read on the applicant's own easy page, where nobody is ever named.
        $easy = (new GuidedReview(new RouteTemplateRepository($this->db)))
            ->appliesTo($tenantId, $route, $steps, (new RouteEdgeRepository($this->db))->listForRoute($routeId, $tenantId));
        $showNames = $showNames && !$easy;
        $trail = $this->events->listForRoute($routeId, $tenantId);
        $items = $this->recipients->listForRoute($routeId, $tenantId);
        // WHIT-1714: the notes written for the applicant before the office moved
        // the form here are still theirs to read. Oldest first, like a trail.
        $labels = [];
        foreach ($steps as $step) {
            $labels[(int) $step['id']] = ['label' => $step['label'] ?? null, 'position' => (int) $step['position']];
        }
        $noted = $trail;
        foreach (array_slice($routes, 1) as $older) {
            if (($older['superseded_by_route_id'] ?? null) === null) {
                continue;
            }
            foreach ($this->steps->listForRoute((int) $older['id'], $tenantId) as $step) {
                $labels[(int) $step['id']] = ['label' => $step['label'] ?? null, 'position' => (int) $step['position']];
            }
            $noted = [...$this->events->listForRoute((int) $older['id'], $tenantId), ...$noted];
        }

        // The latest send-back, if the route is waiting for the author now.
        $openAuthorItem = null;
        $reached = [];
        $openAt = [];
        // WHIT-1873: when it came to each stage, and when each was last acted on.
        $cameTo = [];
        $actedAt = [];
        // WHIT-1856: a stage it was taken back from was never dealt with there.
        $takenBack = [];
        foreach ($trail as $event) {
            if ($event['action'] === RouteAction::TAKEN_BACK) {
                $takenBack[(int) $event['id']] = true;
            }
        }
        foreach ($items as $item) {
            if ($item['closed_by_event_id'] !== null && isset($takenBack[(int) $item['closed_by_event_id']])) {
                continue;
            }
            if ($item['role'] === RouteRecipientRepository::ROLE_AUTHOR) {
                // The viewer's own, when somebody else was given it too (WHIT-2132).
                if ($item['closed_by_event_id'] === null && ($openAuthorItem === null || $openAuthorItem['profile_id'] !== $viewerProfileId)) {
                    $openAuthorItem = $item;
                }
                continue;
            }
            $reached[(int) $item['step_id']] = true;
            $arrived = (string) $item['created_at'];
            // A stage can be reached again after changes: the latest visit counts.
            $cameTo[(int) $item['step_id']] = max($cameTo[(int) $item['step_id']] ?? $arrived, $arrived);
            if ($item['closed_by_event_id'] === null) {
                $openAt[(int) $item['step_id']] = true;
            }
        }

        $sentBackFrom = null;
        $resumeFrom = null;
        if ($openAuthorItem !== null) {
            foreach ($trail as $event) {
                if ((int) $event['id'] === (int) $openAuthorItem['created_by_event_id']) {
                    $sentBackFrom = $event['step_id'];
                    $resumeFrom = $event['resume_from'];
                }
            }
        }

        // What each stage concluded: the newest verdict given there, and who acted.
        $outcomeAt = [];
        $actorsAt = [];
        $endedBy = null;
        foreach ($trail as $event) {
            $stepId = $event['step_id'];
            if ($stepId === null || DbBool::of($event['withdrawal'] ?? false)) {
                continue;
            }
            $acted = in_array($event['action'], [
                RouteAction::ACKNOWLEDGED,
                RouteAction::FORWARDED,
                RouteAction::RETURNED,
                RouteAction::SENT_BACK,
            ], true);
            if (!$acted) {
                continue;
            }
            if ($untold && $event['verdict'] === RouteVerdict::APPROVED) {
                $openAt[$stepId] = true;
                continue;
            }
            $actedAt[$stepId] = (string) $event['occurred_at'];
            if ($event['verdict'] !== null) {
                $outcomeAt[$stepId] = (string) $event['verdict'];
                if ($event['verdict'] === RouteVerdict::REJECTED) {
                    $endedBy = $stepId;
                } elseif ($endedBy === $stepId) {
                    $endedBy = null;
                }
            }
            if ($event['actor_profile_id'] !== null) {
                $actorsAt[$stepId][(int) $event['actor_profile_id']] = true;
            }
        }
        $notApproved = $state === 'not approved' ? $endedBy : null;

        $actorIds = [];
        foreach ($noted as $event) {
            if ($event['actor_profile_id'] !== null) {
                $actorIds[] = (int) $event['actor_profile_id'];
            }
        }
        $names = $showNames ? $this->names($tenantId, $actorIds) : [];

        $finalisation = $untold ? null : $this->finalisations?->findForRoute($tenantId, $routeId);
        $finalDocument = null;
        if ($finalisation !== null && $finalisation['step_id'] !== null) {
            $toApplicant = $this->applicantGetsFinalDocument($tenantId, (int) $submission['form_id']);
            $finalDocument = [
                // `waiting` while it is being made or the render service is down;
                // `ready` once the PDF exists; `failed` when it could not be made.
                'status' => match ($finalisation['status']) {
                    RouteFinalisationRepository::DONE => 'ready',
                    RouteFinalisationRepository::FAILED => 'failed',
                    default => 'waiting',
                },
                'can_open' => $finalisation['status'] === RouteFinalisationRepository::DONE && $toApplicant,
                'to_applicant' => $toApplicant,
            ];
        }

        $stages = [];
        foreach ($steps as $step) {
            $stepId = (int) $step['id'];
            if (($step['kind'] ?? null) === RouteStepKind::FINALISE) {
                // Nobody acts here: its status is what the engine has done.
                $stages[] = [
                    'position' => (int) $step['position'],
                    'label' => is_string($step['label'] ?? null) && $step['label'] !== '' ? (string) $step['label'] : null,
                    'kind' => RouteStepKind::FINALISE,
                    'status' => $certificate !== null && !$untold ? self::STAGE_DONE : match ($finalDocument['status'] ?? null) {
                        'ready' => self::STAGE_DONE,
                        'waiting', 'failed' => self::STAGE_CURRENT,
                        default => self::STAGE_WAITING,
                    },
                    'outcome' => null,
                    'since' => null,
                ];
                continue;
            }
            $status = match (true) {
                $stepId === $notApproved => self::STAGE_NOT_APPROVED,
                $openAuthorItem !== null && $stepId === $sentBackFrom => self::STAGE_SENT_BACK,
                isset($openAt[$stepId]) => self::STAGE_CURRENT,
                isset($reached[$stepId]) => self::STAGE_DONE,
                default => self::STAGE_WAITING,
            };
            $stage = [
                'position' => (int) $step['position'],
                // Null when the route's author gave the stage no name; a client
                // then says "Stage 2".
                'label' => is_string($step['label'] ?? null) && $step['label'] !== '' ? (string) $step['label'] : null,
                'status' => $status,
                'outcome' => $outcomeAt[$stepId] ?? null,
                // WHIT-1873: since when it waits here, or when this stage was done.
                'since' => match ($status) {
                    self::STAGE_WAITING => null,
                    self::STAGE_CURRENT => $cameTo[$stepId] ?? null,
                    default => $actedAt[$stepId] ?? null,
                },
            ];
            if ($showNames) {
                $stage['reviewers'] = array_values(array_filter(array_map(
                    static fn (int $id): ?string => $names[$id] ?? null,
                    array_keys($actorsAt[$stepId] ?? []),
                )));
            }
            $stages[] = $stage;
        }

        $notes = [];
        foreach ($noted as $event) {
            // Why it was given to somebody else is for the administrators (WHIT-2132).
            if (!DbBool::of($event['to_author'] ?? false) || $event['action'] === RouteAction::HANDED_ON || $event['note'] === null || ($untold && $event['verdict'] === RouteVerdict::APPROVED)) {
                continue;
            }
            $stepId = $event['step_id'];
            $note = [
                'kind' => match (true) {
                    $event['action'] === RouteAction::SENT_BACK => 'sent_back',
                    $event['verdict'] === RouteVerdict::REJECTED => 'not_approved',
                    default => 'note',
                },
                'note' => (string) $event['note'],
                'stage' => $stepId !== null && isset($labels[$stepId]) ? $labels[$stepId]['label'] : null,
                'stage_position' => $stepId !== null && isset($labels[$stepId]) ? $labels[$stepId]['position'] : null,
                'at' => (string) $event['occurred_at'],
            ];
            if ($showNames) {
                $note['from'] = $event['actor_profile_id'] !== null ? ($names[(int) $event['actor_profile_id']] ?? null) : null;
            }
            $notes[] = $note;
        }

        return [
            'state' => $state,
            'stages' => $stages,
            'notes' => $notes,
            // Only a route with no document: one re-pointed from a document by
            // migration 233 goes on treating it as a document (WHIT-920).
            'can_resubmit' => $openAuthorItem !== null
                && $route['document_id'] === null
                && $viewerProfileId !== null
                && (int) $openAuthorItem['profile_id'] === $viewerProfileId,
            'resume_from' => $openAuthorItem !== null ? $resumeFrom : null,
            'shows_reviewers' => $showNames,
            'final_document' => $finalDocument,
            'easy' => $easy,
            // Where a question about one of their answers is read and answered.
            'route_id' => $easy ? $routeId : null,
            // Signed by hand: where to collect it, once somebody said it is ready.
            'certificate' => $certificate !== null && $certificate['told_at'] !== null
                ? ['told_at' => $certificate['told_at'], 'place' => (string) $certificate['place']]
                : null,
            // WHIT-1970: what the office says an answer usually takes, in working days.
            'usual_answer_days' => $this->usualAnswerDays($tenantId, (int) $submission['form_id']),
            // Once it is, saying what is usual would be false to the person still waiting.
            'longer_than_usual' => $state === 'in progress'
                && ($this->usual ?? new UsualAnswerTime($this->db, $this->settings))->longer($tenantId, [(int) $submission['id']]) !== [],
        ];
    }

    /**
     * Which of these are on a route with easy review on, so a list opens their
     * own page (WHIT-1867).
     *
     * @param list<int> $submissionIds
     * @return array<int, true>
     */
    public function easyOnes(int $tenantId, array $submissionIds): array
    {
        if ($submissionIds === []) {
            return [];
        }
        $marks = implode(', ', array_fill(0, count($submissionIds), '?'));
        $stmt = $this->db->prepare(
            "SELECT DISTINCT r.subject_id FROM document_routes r
               JOIN document_route_templates t ON t.id = r.template_id AND t.tenant_id = r.tenant_id
              WHERE r.tenant_id = ? AND r.subject_type = ? AND r.superseded_by_route_id IS NULL
                AND t.guided_review = TRUE AND r.subject_id IN ({$marks})"
        );
        $stmt->execute([$tenantId, FormSubmissionRouteSubject::TYPE, ...$submissionIds]);

        return array_fill_keys(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    }

    /** WHIT-921: whether the form lets the person who sent it open its final document. */
    private function usualAnswerDays(int $tenantId, int $formId): ?int
    {
        $stmt = $this->db->prepare('SELECT usual_answer_days FROM forms WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => $formId, ':tenant_id' => $tenantId]);
        $value = $stmt->fetchColumn();

        return $value === false || $value === null ? null : (int) $value;
    }

    private function applicantGetsFinalDocument(int $tenantId, int $formId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT final_document_to_applicant FROM forms WHERE id = :id AND tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => $formId, ':tenant_id' => $tenantId]);
        $value = $stmt->fetchColumn();

        return $value !== false && DbBool::of($value);
    }

    public function showsReviewerNames(int $tenantId): bool
    {
        $value = $this->settings->effective($tenantId)[SettingsRegistry::FORMS_SHOW_REVIEWER_NAMES] ?? null;
        if (!is_string($value)) {
            $value = SettingsRegistry::defaults()[SettingsRegistry::FORMS_SHOW_REVIEWER_NAMES] ?? 'false';
        }

        return $value === 'true';
    }

    /**
     * The routes on the submission, newest first, or on its document for one
     * routed before migration 233 whose route was not re-pointed.
     *
     * @param array<string, mixed> $submission
     * @return list<array<string, mixed>>
     */
    private function routesFor(int $tenantId, array $submission): array
    {
        $routes = $this->routes->listForSubject(FormSubmissionRouteSubject::TYPE, (int) $submission['id'], $tenantId);
        if ($routes === [] && is_int($submission['document_id'] ?? null)) {
            $routes = $this->routes->listForSubject(DocumentRouteSubject::TYPE, (int) $submission['document_id'], $tenantId);
        }

        return $routes;
    }

    /**
     * Display names of the people who acted, limited to this workspace's members.
     *
     * @param list<int> $ids
     * @return array<int, string>
     */
    private function names(int $tenantId, array $ids): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(', ', array_fill(0, count($ids), '?'));
        $stmt = $this->db->prepare(
            'SELECT p.id, p.display_name FROM profiles p
              WHERE p.id IN (' . $placeholders . ')
                AND EXISTS (SELECT 1 FROM memberships m WHERE m.profile_id = p.id AND m.tenant_id = ?)'
        );
        $stmt->execute([...$ids, $tenantId]);

        $names = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = trim((string) ($row['display_name'] ?? ''));
            if ($name !== '') {
                $names[(int) $row['id']] = $name;
            }
        }

        return \Whity\Core\Privacy\PrivatePeople::names($this->db, $names, $tenantId);
    }
}
