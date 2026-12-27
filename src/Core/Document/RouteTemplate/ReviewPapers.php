<?php

declare(strict_types=1);

namespace Whity\Core\Document\RouteTemplate;

use PDO;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteApprovals;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteStepInputs;
use Whity\Core\Document\Routing\RouteStepKind;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectFinaliseInterface;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormSubmissionRouteSubject;
use Whity\Core\Form\Print\FormPrintLabels;
use Whity\Core\Form\Print\FormPrintoutService;
use Whity\Core\Form\Print\ReviewSheet;
use Whity\Core\Form\SubmissionHeadline;

/**
 * Two papers of the easy review pages (WHIT-2156), made when somebody asks and
 * kept nowhere: the certificate as an approval would make it, for whoever is
 * about to approve; and the application with the questions of the reader's own
 * stage, for whoever reviews with a pen.
 *
 * Each is a payload for Whity Render, or null when it isn't theirs to read.
 */
final class ReviewPapers
{
    /** A step's text longer than this gets more than one line to write on. */
    private const ONE_LINE = 60;

    public function __construct(
        private readonly PDO $db,
        private readonly GuidedReviewEmail $guided,
        private readonly RouteStepRepository $steps,
        private readonly RouteRecipientRepository $recipients,
        private readonly RouteOpinionRepository $opinions,
        private readonly RouteSubjectRegistry $subjects,
        private readonly FormSubmissionRepository $submissions,
        private readonly FormFieldRepository $fields,
        private readonly FormPrintoutService $printouts,
    ) {
    }

    /**
     * Whether an approval ends in the automatic certificate, so there is one to
     * show before it. A design with a final template of its own prints that.
     */
    public function hasCertificate(int $tenantId, int $routeId, int $submissionId): bool
    {
        $provider = $this->subjects->get(FormSubmissionRouteSubject::TYPE);
        foreach ($this->steps->listForRoute($routeId, $tenantId) as $step) {
            if ($step['kind'] === RouteStepKind::FINALISE) {
                return $step['final_template_id'] === null
                    && (!$provider instanceof RouteSubjectFinaliseInterface || $provider->finalTemplateId($tenantId, $submissionId) === null);
            }
        }

        return false;
    }

    /**
     * The certificate as it would be if this person approved now, with what they
     * typed for their stage. It says it is a preview, and carries no code.
     *
     * @param array<mixed> $typed the stage's values as they stand, complete or not
     * @return array<string, mixed>|null null unless they decide on it and it ends in a certificate
     */
    public function certificate(int $tenantId, int $callerId, int $routeId, array $typed): ?array
    {
        $route = $this->guided->route($tenantId, $routeId);
        $held = $route !== null ? $this->held($tenantId, $callerId, $routeId) : null;
        if ($route === null || $held === null || $held['step']['decision'] !== true || !$this->hasCertificate($tenantId, $routeId, (int) $route['subject_id'])) {
            return null;
        }
        $values = [];
        foreach ($held['step']['inputs'] as $input) {
            $value = $typed[$input['key']] ?? null;
            if (is_string($value) && trim($value) !== '') {
                $values[$input['key']] = mb_substr(trim($value), 0, RouteStepInputs::MAX_LENGTH);
            }
        }

        return $this->printouts->payload($tenantId, (int) $route['subject_id'], [
            'routeId' => $routeId,
            'approved' => true,
            'certificate' => true,
            'draft' => ['values' => $values, 'approver' => [
                'name' => $this->recipients->memberName($tenantId, $callerId),
                'step' => $held['step']['label'],
                'position' => $held['step']['position'],
                'took_over' => $this->tookOver($tenantId, $callerId, $held['item']),
            ]],
        ]);
    }

    /**
     * The questions of the reader's stage, then the application. Somebody asked
     * for an opinion gets no name of who applied, as on the screen; nobody gets
     * what the office or another reviewer wrote.
     *
     * @return array<string, mixed>|null null unless it waits for them
     */
    public function review(DocumentRouter $router, int $tenantId, int $callerId, int $routeId, string $lang): ?array
    {
        $route = $this->guided->route($tenantId, $routeId);
        $submission = $route !== null ? $this->submissions->find($tenantId, (int) $route['subject_id']) : null;
        if ($route === null || $submission === null) {
            return null;
        }
        $held = $this->held($tenantId, $callerId, $routeId);
        $opinion = $held === null ? $this->asked($tenantId, $callerId, $route) : null;
        if ($held === null && $opinion === null) {
            return null;
        }
        $fields = $this->fields->listForForm($tenantId, (int) $submission['form_id']);
        $lang = self::language($fields, $lang);
        $payload = $this->printouts->payload($tenantId, (int) $route['subject_id'], ['lang' => $lang, 'routeId' => $routeId, 'review' => ['applicant' => $held !== null]]);
        if ($payload === null) {
            return null;
        }
        $t = $this->printouts->labels($tenantId, $lang);
        $content = $payload['content'];
        $front = ($content[0]['type'] ?? '') === 'letterhead' ? [array_shift($content)] : [];
        $sheet = new ReviewSheet();
        $step = $held['step'] ?? null;
        $returnsTo = $step !== null && $step['decision'] === true ? $router->returnsTo($tenantId, $callerId, $route) : null;
        $asker = $opinion !== null && $opinion['requested_by'] !== null ? $this->recipients->memberName($tenantId, $opinion['requested_by']) : null;

        $payload['content'] = [
            ...$front,
            ...$sheet->build([
                'kind' => $step === null ? ReviewSheet::OPINION : ($step['decision'] === true ? ReviewSheet::DECISION : ReviewSheet::REVIEW),
                'stage' => $step['label'] ?? null,
                'subject' => SubmissionHeadline::of($fields, $submission['data'] ?? null) ?? (string) $payload['title'],
                'reference' => (string) ($submission['reference'] ?? ''),
                'receivedAt' => isset($submission['submitted_at']) ? (string) $submission['submitted_at'] : null,
                'dueAt' => $opinion['due_at'] ?? null,
                'asker' => $asker,
                'message' => $opinion['message'] ?? null,
                'person' => $this->recipients->memberName($tenantId, $callerId),
                'inputs' => $step === null ? [] : self::inputs($step['inputs'], $t),
                'canAsk' => ($step['opinion_role_id'] ?? null) !== null,
                'canSendBack' => $step !== null && $step['allow_send_back'] === true,
                'returnsTo' => $returnsTo === null ? null : $this->guided->nameOf($tenantId, $returnsTo, true),
                'boxed' => in_array('boxed', array_column($content, 'style'), true),
            ], $t),
            ['type' => 'pageBreak'],
            ...$sheet->withNotes($content, $t),
        ];

        return $payload;
    }

    /**
     * The reader's language when the form is written in it, else the form's own:
     * a page of English questions laid out from the right is hard to read.
     *
     * @param list<array<string, mixed>> $fields
     */
    private static function language(array $fields, string $wanted): string
    {
        $written = [];
        foreach ($fields as $field) {
            foreach (is_array($field['label'] ?? null) ? $field['label'] : [] as $lang => $words) {
                if (is_string($words) && trim($words) !== '') {
                    $written[(string) $lang] = true;
                }
            }
        }

        return isset($written[$wanted]) || !isset($written[$wanted === 'ar' ? 'en' : 'ar']) ? $wanted : ($wanted === 'ar' ? 'en' : 'ar');
    }

    /**
     * The stage that waits for them, themselves or for somebody away.
     *
     * @return array{item: array<string, mixed>, step: array<string, mixed>}|null
     */
    private function held(int $tenantId, int $callerId, int $routeId): ?array
    {
        foreach ([$this->recipients->findOpenForProfile($tenantId, $routeId, $callerId), ...$this->recipients->coveredItems($tenantId, $routeId, $callerId)] as $item) {
            $step = $item !== null && $item['role'] === RouteRecipientRepository::ROLE_STEP ? $this->steps->findById((int) $item['step_id'], $tenantId) : null;
            if ($item !== null && $step !== null) {
                return ['item' => $item, 'step' => $step];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $route
     * @return array<string, mixed>|null the opinion this route still waits for from them
     */
    private function asked(int $tenantId, int $callerId, array $route): ?array
    {
        foreach ($this->opinions->listForReviewer($tenantId, (string) $route['subject_type'], (int) $route['subject_id'], $callerId) as $opinion) {
            if ($opinion['route_id'] === (int) $route['id'] && $opinion['closed_at'] === null) {
                return $opinion;
            }
        }

        return null;
    }

    /**
     * Whether they had moved the approval to themselves, as {@see RouteApprovals}
     * says it on the certificate.
     *
     * @param array<string, mixed> $item
     */
    private function tookOver(int $tenantId, int $callerId, array $item): bool
    {
        if ((int) $item['profile_id'] !== $callerId) {
            return false;
        }
        $stmt = $this->db->prepare(
            'SELECT 1 FROM document_route_recipients r
               JOIN document_route_events h ON h.id = r.asked_by_event_id AND h.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.id = :id AND h.action = :action AND h.actor_profile_id = :profile_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':id' => (int) $item['id'], ':action' => RouteAction::HANDED_ON, ':profile_id' => $callerId]);

        return $stmt->fetchColumn() !== false;
    }

    /**
     * @param list<array<string, mixed>> $inputs
     * @return list<array{label: string, options: list<string>, long: bool}>
     */
    private static function inputs(array $inputs, FormPrintLabels $t): array
    {
        return array_map(static fn (array $input): array => [
            'label' => $t->pick(['en' => (string) $input['label'], 'ar' => (string) ($input['label_ar'] ?? '')]),
            'options' => $input['type'] === RouteStepInputs::TYPE_CHOICE
                ? array_values(array_map(static fn (array $option): string => RouteStepInputs::display($input, (string) $option['value'], $t->lang), $input['options'] ?? []))
                : [],
            'long' => $input['type'] === RouteStepInputs::TYPE_TEXT && (int) ($input['max_length'] ?? 0) > self::ONE_LINE,
        ], $inputs);
    }
}
