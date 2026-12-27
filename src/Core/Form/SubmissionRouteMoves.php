<?php

declare(strict_types=1);

namespace Whity\Core\Form;

use PDO;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteFinalisationRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteReplacement;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteSatisfaction;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\RouteTemplate\RouteTemplateInstantiation;
use Whity\Core\Document\RouteTemplate\RouteTemplateRejectedException;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;

/**
 * Move forms already on a route to another route template (WHIT-1714).
 *
 * A route keeps the steps it was issued with, so changing a form's route changes
 * nothing for the forms already sent. This moves those: the old route is closed
 * with a line in its trail and kept, and a new one starts at the template's first
 * step (or waits for the sender, when the old one was waiting for them).
 *
 * WHAT IS REFUSED: a form that is finished, withdrawn or making its final
 * document, one with no route, one already on the same steps, and one that would
 * reach nobody. Everything else about the template is checked by the router, as
 * for a new form.
 *
 * NOTHING IS ANNOUNCED PER FORM ({@see RouteReplacement}): the sender hears nothing.
 * The people it now waits for get one message for the whole move, however many forms
 * it was (WHIT-1957), when `$tell` is given. The server's own command gives none.
 *
 * A PREVIEW IS THE MOVE, ROLLED BACK, so it can't promise something the move then
 * refuses. Each form is its own transaction: one that can't move stops nothing.
 */
final class SubmissionRouteMoves
{
    public const NOT_FOUND = 'not_found';
    public const WITHDRAWN = 'withdrawn';
    public const NO_ROUTE = 'no_route';
    public const HAS_DOCUMENT = 'has_document';
    public const SEVERAL_ROUTES = 'several_routes';
    public const FINALISING = 'finalising';
    public const FINISHED = 'finished';
    public const SAME_ROUTE = 'same_route';
    public const NOBODY = 'nobody';
    public const TEMPLATE = 'template';

    /** The columns that make two steps the same step. */
    private const STEP_FACTS = [
        'position', 'rule_kind', 'rule_config', 'label', 'decision', 'decision_quorum', 'satisfied_by', 'kind',
        'allow_send_back', 'sign_capacity', 'sign_on_behalf_of', 'final_template_id', 'inputs', 'exclude_named_in',
        'stamp_id', 'opinion_role_id', 'opinion_days', 'first_act_closes', 'answer_days',
    ];

    private readonly RouteOpinionRepository $opinions;
    private readonly RouteFinalisationRepository $finalisations;
    private readonly RouteEdgeRepository $edges;

    public function __construct(
        private readonly PDO $db,
        private readonly FormSubmissionRepository $submissions,
        private readonly RouteTemplateRepository $templates,
        private readonly DocumentRouter $router,
        private readonly RouteRepository $routes,
        private readonly RouteStepRepository $steps,
        private readonly RouteEventRepository $events,
        private readonly RouteRecipientRepository $recipients,
        private readonly SettingsService $settings,
        private readonly ?AuditLoggerInterface $audit = null,
        /** @var (\Closure(int, int, list<int>): void)|null Tenant, person, and the forms that now wait for them. */
        private readonly ?\Closure $tell = null,
    ) {
        $this->opinions = new RouteOpinionRepository($db);
        $this->finalisations = new RouteFinalisationRepository($db);
        $this->edges = new RouteEdgeRepository($db);
    }

    /**
     * The forms of one kind that still have somebody to wait for, or that wait to
     * start because nobody could do the first step (WHIT-1373), oldest first.
     *
     * @return list<int>
     */
    public function openSubmissions(int $tenantId, int $formId): array
    {
        $stmt = $this->db->prepare(
            "SELECT s.id FROM form_submissions s
              WHERE s.tenant_id = :tenant_id AND s.form_id = :form_id AND s.withdrawn_at IS NULL
                AND (s.route_waits_since IS NOT NULL OR EXISTS (
                    SELECT 1 FROM document_routes r
                      JOIN document_route_recipients i ON i.route_id = r.id AND i.tenant_id = r.tenant_id AND i.closed_by_event_id IS NULL
                     WHERE r.tenant_id = s.tenant_id AND r.subject_type = 'form_submission' AND r.subject_id = s.id
                ))
              ORDER BY s.id"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':form_id' => $formId]);

        return array_values(array_map(intval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /**
     * Move, or say what moving would do.
     *
     * @param list<int> $submissionIds
     * @return list<array{submission_id: int, reference: ?string, from: ?string, from_step: ?string,
     *     to_step: ?string, people: int, waits_for_sender: bool, can_move: bool, reason: ?string, message: ?string}>
     */
    public function run(int $tenantId, int $formId, int $templateId, array $submissionIds, bool $apply, ?int $movedBy): array
    {
        $template = $this->templates->findById($templateId, $tenantId);
        $steps = [];
        $refused = $template === null ? 'That route does not exist any more.' : null;
        if ($template !== null) {
            try {
                $steps = RouteTemplateInstantiation::toRouteSteps(
                    $this->templates->stepsFor($templateId, $tenantId),
                    $this->templates->edgesFor($templateId, $tenantId),
                );
            } catch (RouteTemplateRejectedException $e) {
                $refused = $e->clientMessage;
            }
        }

        $out = [];
        $waiting = [];
        foreach (array_values(array_unique($submissionIds)) as $id) {
            $holders = [];
            $out[] = $this->one($tenantId, $formId, $id, $templateId, (string) ($template['name'] ?? ''), $steps, $refused, $apply, $movedBy, $holders);
            foreach ($holders as $profileId) {
                // Whoever moved them knows.
                if ($profileId !== $movedBy) {
                    $waiting[$profileId][] = $id;
                }
            }
        }
        if ($this->tell !== null) {
            foreach ($waiting as $profileId => $ids) {
                try {
                    ($this->tell)($tenantId, $profileId, $ids);
                } catch (\Throwable $e) {
                    // They are moved already, and each one is in the inbox.
                    ScrubbedErrorLog::failure('[SubmissionRouteMoves] telling a new holder failed', $e);
                }
            }
        }

        return $out;
    }

    /**
     * @param list<array<string, mixed>> $steps
     * @param list<int> $holders Filled with who has it now, once it really moved.
     * @return array{submission_id: int, reference: ?string, from: ?string, from_step: ?string,
     *     to_step: ?string, people: int, waits_for_sender: bool, can_move: bool, reason: ?string, message: ?string}
     */
    private function one(int $tenantId, int $formId, int $id, int $templateId, string $templateName, array $steps, ?string $refused, bool $apply, ?int $movedBy, array &$holders): array
    {
        $result = [
            'submission_id' => $id, 'reference' => null, 'from' => null, 'from_step' => null,
            'to_step' => null, 'people' => 0, 'waits_for_sender' => false, 'can_move' => false, 'reason' => null, 'message' => null,
        ];
        $submission = $this->submissions->find($tenantId, $id);
        if ($submission === null || (int) $submission['form_id'] !== $formId) {
            return ['reason' => self::NOT_FOUND] + $result;
        }
        $result['reference'] = $submission['reference'] !== null ? (string) $submission['reference'] : null;
        $result['from_step'] = isset($submission['current_step']) ? (string) $submission['current_step'] : null;

        $this->db->beginTransaction();
        try {
            // The submission first: taking it back waits for this, and the other way round.
            $this->lockSubmission($tenantId, $id);
            $routes = $this->routes->listForSubject(FormSubmissionRouteSubject::TYPE, $id, $tenantId);
            $old = $routes[0] ?? null;
            $result['from'] = $old['template_name'] ?? null;
            if ($old !== null) {
                $this->opinions->lockRoute($tenantId, (int) $old['id']);
            }

            $reason = $this->whyNot($tenantId, $id, $submission, $routes);
            if ($reason === null && $refused !== null) {
                $reason = self::TEMPLATE;
                $result['message'] = $refused;
            }
            if ($reason !== null) {
                $this->db->rollBack();

                return ['reason' => $reason] + $result;
            }

            $moved = $old !== null
                ? $this->replace($tenantId, $id, $old, $templateId, $templateName, $steps, $movedBy)
                : $this->start($tenantId, $id, $submission, $templateId, $templateName, $steps, $movedBy);
            if (is_string($moved)) {
                $this->db->rollBack();

                return ['reason' => $moved] + $result;
            }
            $result = ['can_move' => true, 'to_step' => $moved['step'], 'people' => $moved['people'], 'waits_for_sender' => $moved['waits']] + $result;

            if (!$apply) {
                $this->db->rollBack();

                return $result;
            }
            $this->db->commit();
            $holders = $moved['holders'];
        } catch (RoutingRejectedException $e) {
            $this->db->rollBack();

            return ($e->nobodyAt !== null ? ['reason' => self::NOBODY] : ['reason' => self::TEMPLATE, 'message' => $e->clientMessage]) + $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }

        $this->audit?->record('form_submission.route_moved', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $movedBy,
            'target_type' => 'form_submission',
            'target_id' => $id,
            'metadata' => ['from_route_id' => $old !== null ? (int) $old['id'] : null, 'to_route_id' => $moved['route_id'], 'route_template_id' => $templateId],
        ]);

        return $result;
    }

    /**
     * @param array<string, mixed>       $submission
     * @param list<array<string, mixed>> $routes Newest first.
     */
    private function whyNot(int $tenantId, int $id, array $submission, array $routes): ?string
    {
        $old = $routes[0] ?? null;
        if (($this->submissions->find($tenantId, $id)['withdrawn_at'] ?? null) !== null) {
            return self::WITHDRAWN;
        }
        if ($old === null && $this->waitsToStart($tenantId, $id)) {
            return null;
        }
        if ($old === null) {
            // One from before routes travelled on forms still has its document's route.
            return ($submission['document_id'] ?? null) !== null ? self::HAS_DOCUMENT : self::NO_ROUTE;
        }
        if ($old['document_id'] !== null) {
            return self::HAS_DOCUMENT;
        }
        if ($this->finalisations->findForRoute($tenantId, (int) $old['id']) !== null) {
            return self::FINALISING;
        }
        foreach (array_slice($routes, 1) as $other) {
            if ($this->recipients->hasOpenOnRoute($tenantId, (int) $other['id'])) {
                return self::SEVERAL_ROUTES;
            }
        }

        return $this->recipients->hasOpenOnRoute($tenantId, (int) $old['id']) ? null : self::FINISHED;
    }

    /**
     * @param array<string, mixed>       $old
     * @param list<array<string, mixed>> $steps
     * @return string|array{route_id: int, step: ?string, people: int, waits: bool, holders: list<int>} A reason, or where it is now.
     */
    private function replace(int $tenantId, int $id, array $old, int $templateId, string $templateName, array $steps, ?int $movedBy): string|array
    {
        $oldId = (int) $old['id'];
        $author = null;
        foreach ($this->recipients->listForRoute($oldId, $tenantId) as $item) {
            if ($item['closed_by_event_id'] === null && $item['role'] === RouteRecipientRepository::ROLE_AUTHOR) {
                $author = (int) $item['profile_id'];
            }
        }

        // Closed before the new one opens, so nobody holds it twice for a moment.
        $eventId = $this->events->append($tenantId, null, [
            'route_id' => $oldId,
            'actor_profile_id' => $movedBy,
            'action' => RouteAction::NOTED,
            'note' => $this->note($tenantId, $templateName),
        ]);
        $this->recipients->closeOpenOnRoute($tenantId, $oldId, $eventId);

        $issued = $this->router->issueOnSubject(
            $tenantId,
            // Whoever raised the old route, so people are found as they were then.
            $old['created_by'] !== null ? (int) $old['created_by'] : null,
            FormSubmissionRouteSubject::TYPE,
            $id,
            null,
            (string) $old['title'],
            $steps,
            $templateId,
            $templateName,
            new RouteReplacement($movedBy, $author),
        );
        $newId = (int) $issued['route']['id'];
        if ((int) ($old['template_id'] ?? 0) === $templateId
            && self::shape($this->steps->listForRoute($oldId, $tenantId), $this->edges->listForRoute($oldId, $tenantId))
                === self::shape($issued['steps'], $issued['edges'])) {
            return self::SAME_ROUTE;
        }

        $now = $this->whereNow($tenantId, $issued, $author !== null);
        if (is_array($now)) {
            $this->routes->supersede($tenantId, $oldId, $newId);
        }

        return $now;
    }

    /** WHIT-1373: nobody could do the first step when it was sent. */
    private function waitsToStart(int $tenantId, int $id): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id AND route_waits_since IS NOT NULL');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * Start the route of a form that waited for somebody to be there (WHIT-1373).
     *
     * @param array<string, mixed>       $submission
     * @param list<array<string, mixed>> $steps
     * @return array{route_id: int, step: ?string, people: int, waits: bool, holders: list<int>}|string A reason, or where it is now.
     */
    private function start(int $tenantId, int $id, array $submission, int $templateId, string $templateName, array $steps, ?int $movedBy): string|array
    {
        $issued = $this->router->issueOnSubject(
            $tenantId,
            // Whoever sent it, as when a form is sent.
            $submission['submitted_by_profile_id'] !== null ? (int) $submission['submitted_by_profile_id'] : null,
            FormSubmissionRouteSubject::TYPE,
            $id,
            null,
            (string) (new FormSubmissionRouteSubject($this->db))->title($tenantId, $id),
            $steps,
            $templateId,
            $templateName,
            new RouteReplacement($movedBy, null),
        );
        $this->db->prepare('UPDATE form_submissions SET route_waits_since = NULL WHERE tenant_id = :tenant_id AND id = :id')
            ->execute([':tenant_id' => $tenantId, ':id' => $id]);

        return $this->whereNow($tenantId, $issued, false);
    }

    /**
     * @param array<string, mixed> $issued
     * @return array{route_id: int, step: ?string, people: int, waits: bool, holders: list<int>}|string
     */
    private function whereNow(int $tenantId, array $issued, bool $waits): string|array
    {
        $newId = (int) $issued['route']['id'];
        $open = array_values(array_filter(
            $this->recipients->listForRoute($newId, $tenantId),
            static fn (array $item): bool => $item['closed_by_event_id'] === null,
        ));
        // Nobody at the first step, or a route that is over as soon as it starts:
        // moving it there would finish it with no decision.
        if ($open === []) {
            return self::NOBODY;
        }
        $label = null;
        $asked = [];
        foreach ($issued['steps'] as $step) {
            // Somebody it is only delivered to has nothing to do.
            $asked[(int) $step['id']] = !RouteSatisfaction::isDelivery($step['satisfied_by'] ?? null);
            if ((int) $step['id'] === (int) $open[0]['step_id']) {
                $label = $step['label'] !== null ? (string) $step['label'] : null;
            }
        }

        return [
            'route_id' => $newId, 'step' => $label, 'people' => $waits ? 0 : count($open), 'waits' => $waits,
            'holders' => $waits ? [] : array_values(array_unique(array_map(
                static fn (array $item): int => (int) $item['profile_id'],
                array_filter($open, static fn (array $item): bool => $asked[(int) $item['step_id']] ?? true),
            ))),
        ];
    }

    /** The line the old route's trail ends with, in the workspace's language. */
    private function note(int $tenantId, string $templateName): string
    {
        $locale = (string) ($this->settings->effective($tenantId)[SettingsRegistry::LOCALE] ?? 'en');

        return str_starts_with(strtolower($locale), 'ar')
            ? 'نُقل إلى مسار آخر: ' . $templateName
            : 'Moved to another route: ' . $templateName;
    }

    /**
     * What a route does, without the ids that differ on every route.
     *
     * @param list<array<string, mixed>> $steps
     * @param list<array<string, mixed>> $edges
     * @return list<array<string, mixed>>
     */
    private static function shape(array $steps, array $edges): array
    {
        $positions = array_column($steps, 'position', 'id');
        $shape = [];
        foreach ($steps as $step) {
            $facts = [];
            foreach (self::STEP_FACTS as $key) {
                $facts[$key] = $step[$key] ?? null;
            }
            foreach ($edges as $edge) {
                if ($edge['from_step_id'] === $step['id']) {
                    $facts['on_' . $edge['verdict']] = $positions[$edge['to_step_id']] ?? null;
                }
            }
            $shape[] = $facts;
        }

        return $shape;
    }

    private function lockSubmission(int $tenantId, int $id): void
    {
        if ($this->db->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            return;
        }
        $this->db->prepare('SELECT id FROM form_submissions WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE')
            ->execute([':tenant_id' => $tenantId, ':id' => $id]);
    }
}
