<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use PDO;
use Throwable;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\Fields\DocumentFieldRegistry;
use Whity\Core\Document\Fields\RouteValueFieldProvider;
use Whity\Core\Document\Issuing\ActingAs;
use Whity\Core\Document\Issuing\DocumentIssuing;
use Whity\Core\Document\Issuing\DocumentOriginKeyConflictException;
use Whity\Core\Document\Issuing\IssueRequest;
use Whity\Core\Document\Numbering\DocumentNumbering;
use Whity\Core\Document\Print\PrintLabels;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * Makes a route's final document (WHIT-921, #1725): the work of a `finalise`
 * step, which nobody acts on.
 *
 * When a route reaches its finalise step the engine records it
 * ({@see RouteFinalisationRepository::reach()}), in the same transaction as the
 * act that got there, and calls this after the OUTERMOST commit (a caller
 * holding its own transaction runs it after committing). This then:
 *
 *  1. raises the document for a subject that has none (a form submission),
 *     from the step's template, under an origin key naming the route, so a
 *     retry finds the same document rather than raising a second one; and
 *     records it on the subject;
 *  2. hands out the document's number, when its template numbers documents
 *     and it has none yet, and announces it at once, whatever happens to the
 *     PDF;
 *  3. renders the APPROVED version (the subject version current when the route
 *     reached the step) with the template, with the verification QR and a
 *     closing line naming the version and its SHA-256, and stores the PDF on
 *     the document as an immutable artifact.
 *
 * WAITING IS ONLY FOR WHAT A RETRY CAN MEND: the render service or storage
 * being unreachable. A queued job ({@see Jobs\FinaliseRouteJob}) tries again
 * with growing pauses, and after {@see self::MAX_ATTEMPTS} the step is marked
 * failed. Everything a retry cannot change (the template was deleted, PDFs are
 * turned off, a limit was reached, a plugin refused it, the render service
 * refused its content) fails at once with the reason. A person who may manage
 * the route can ask for another try ({@see retry()}).
 *
 * MADE ONCE, WHEREVER IT IS CUT OFF (WHIT-2033): the document is found by its
 * origin key, the PDF is noted in the transaction that records it, and what is
 * still to be announced stays owed on the row. The next attempt goes on from
 * there. Listeners can hear of the same end twice, never not at all.
 *
 * It never throws to its caller: the act that reached the step has already
 * been committed and reported, and a PDF problem must not undo it.
 */
final class RouteFinaliser implements RouteFinaliseService
{
    public const DONE = 'done';
    public const WAITING = 'waiting';
    public const FAILED = 'failed';
    /** The route has not reached its finalise step, or something on it is still open. */
    public const NOT_YET = 'not_yet';
    /** Another attempt is making it right now. */
    public const BUSY = 'busy';

    /** Reasons recorded on a waiting or failed step. */
    public const REASON_RENDER_UNAVAILABLE = 'render_unavailable';
    public const REASON_PDFS_OFF = 'pdfs_off';
    public const REASON_LIMIT = 'limit';
    public const REASON_TEMPLATE_MISSING = 'template_missing';
    public const REASON_TEMPLATE_UNPUBLISHED = 'template_unpublished';
    public const REASON_RENDER_REFUSED = 'render_refused';
    public const REASON_REFUSED_BY_PLUGIN = 'refused_by_plugin';
    public const REASON_DOCUMENT_CONFLICT = 'document_conflict';
    public const REASON_WITHDRAWN = 'withdrawn';
    public const REASON_NO_SUBJECT = 'no_subject';
    public const REASON_NOT_APPROVED = 'not_approved';
    public const REASON_GAVE_UP = 'gave_up';
    public const REASON_ERROR = 'error';

    /**
     * Core's own event (WHIT-1625), not part of the SDK: a route's final
     * document failed for good. Fired once each time the step is marked failed,
     * with `tenant_id`, `route_id`, `subject_type`, `subject_id`, `reason` and
     * `document_id` (null when none was raised). A route whose last word was a
     * rejection makes no final document and fires nothing.
     */
    public const FINALISE_FAILED = 'route.finalise_failed';

    /** An issued document shows other dates than the application (WHIT-2345). */
    public const DATES_SET = 'forms.certificate_dates_set';

    /** How long the first retry waits (seconds); the queue doubles it after each failure. */
    private const RETRY_DELAY = 60;

    /** How many attempts in all before the step is marked failed. */
    public const MAX_ATTEMPTS = 20;

    private readonly DocumentNumbering $numbering;

    private readonly RouteStepValueRepository $stepValues;

    private readonly RouteApprovals $approvals;

    /** @var DocumentIssuing|\Closure(): DocumentIssuing */
    private DocumentIssuing|\Closure $issuing;

    /** @var \Closure(int): bool */
    private \Closure $renderAvailable;

    private PDO $db;

    /**
     * @param DocumentIssuing|\Closure(): DocumentIssuing $issuing built on first
     *        use when a closure: a worker that never finalises needs no render
     *        service or storage
     * @param \Closure(int): bool $renderAvailable tenant id => whether a PDF can be
     *        rendered AND stored there; see {@see self::pdfsCanBeMade()}
     */
    public function __construct(
        PDO $db,
        private readonly RouteRepository $routes,
        private readonly RouteRecipientRepository $recipients,
        private readonly RouteEventRepository $events,
        private readonly RouteFinalisationRepository $finalisations,
        private readonly RouteSubjectRegistry $subjects,
        private readonly RouteSubjectVersionRepository $versions,
        private readonly DocumentSourceRepository $sources,
        private readonly DocumentRepository $documents,
        DocumentIssuing|\Closure $issuing,
        \Closure $renderAvailable,
        private readonly ?DocumentFieldRegistry $fields = null,
        private readonly ?QueueService $queue = null,
        private readonly ?HookManager $hooks = null,
        private readonly PrintLabels $labels = new PrintLabels(),
    ) {
        $this->db = $db;
        $this->issuing = $issuing;
        $this->renderAvailable = $renderAvailable;
        $this->numbering = new DocumentNumbering($db);
        $this->stepValues = new RouteStepValueRepository($db);
        $this->approvals = new RouteApprovals($db);
    }

    /**
     * The one answer to "can a final document be made here": rendering is on
     * and the render service is configured, and the workspace stores PDFs.
     *
     * @return \Closure(int): bool
     */
    public static function pdfsCanBeMade(FlowDocumentRenderer $renderer, SettingsService $settings): \Closure
    {
        return static fn (int $tenantId): bool => $renderer->isEnabled($tenantId)
            && ($settings->effective($tenantId)[SettingsRegistry::DOCUMENTS_PERSIST_ENABLED] ?? 'true') === 'true';
    }

    public function isAvailable(int $tenantId): bool
    {
        try {
            return ($this->renderAvailable)($tenantId);
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] checking the render service failed: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @param bool $scheduleRetry false when a queued job is the caller: the queue
     *        retries that job itself, so scheduling another would double it.
     */
    public function finalise(int $tenantId, int $routeId, bool $scheduleRetry = true): string
    {
        $row = $this->finalisations->findForRoute($tenantId, $routeId);
        if ($row === null) {
            return self::NOT_YET;
        }
        $id = (int) $row['id'];
        if (!$this->finalisations->hold($id)) {
            // Another process is still at it, even if its PDF takes very long.
            return self::BUSY;
        }
        try {
            // Read again: the one that held it a moment ago may have finished it.
            $row = $this->finalisations->findForRoute($tenantId, $routeId);

            return $row === null ? self::NOT_YET : $this->finaliseHeld($tenantId, $routeId, $row, $scheduleRetry);
        } finally {
            try {
                $this->finalisations->letGo($id);
            } catch (Throwable $e) {
                // The connection is gone, and the lock with it; or a caller's transaction
                // failed, and the lock ends with this request.
                \Whity\Core\Log\ScrubbedErrorLog::failure('[RouteFinaliser] letting go of route ' . $routeId . ' failed', $e);
            }
        }
    }

    /** @param array<string, mixed> $row the step, held by this process */
    private function finaliseHeld(int $tenantId, int $routeId, array $row, bool $scheduleRetry): string
    {
        if ($row['status'] !== RouteFinalisationRepository::WAITING) {
            if ($row['tell_owed'] === true && !$this->tellAgain($tenantId, $row)) {
                return self::BUSY;
            }

            return $row['status'] === RouteFinalisationRepository::DONE ? self::DONE : self::FAILED;
        }
        // The route is complete only when nothing on it is open: another chain
        // may still be travelling, or the subject was sent back afterwards.
        if ($this->recipients->hasOpenOnRoute($tenantId, $routeId)) {
            return self::NOT_YET;
        }
        if ($scheduleRetry && $row['attempts'] === 0) {
            // This process may be gone before it is made: then the queue goes on.
            $this->schedule($tenantId, $routeId, RouteFinalisationRepository::CLAIM_SECONDS + 60, 'watch-' . bin2hex(random_bytes(4)), true);
        }
        $token = $this->finalisations->claim($tenantId, (int) $row['id']);
        // Read again: what an earlier attempt left may be newer than the first look.
        $row = $token === null ? null : $this->finalisations->findForRoute($tenantId, $routeId);
        if ($token === null || $row === null) {
            return self::BUSY;
        }
        $attempt = (int) $row['attempts'];

        // Taken back unfinished: what one branch approved is not the outcome.
        if ($this->events->endedUnfinished($routeId, $tenantId)) {
            $this->finalisations->fail($tenantId, (int) $row['id'], $token, self::REASON_WITHDRAWN, null);

            return self::FAILED;
        }

        // A final document is made from what was approved. A route whose last
        // word was a rejection (another branch ended it) makes none.
        if ($this->events->latestVerdictOnRoute($routeId, $tenantId) === RouteVerdict::REJECTED) {
            $this->finalisations->fail($tenantId, (int) $row['id'], $token, self::REASON_NOT_APPROVED, null, false);

            return self::FAILED;
        }

        $documentId = null;
        try {
            [$outcome, $reason, $documentId, $artifactId] = $this->attempt($tenantId, $row, $token);
        } catch (RouteAttemptOvertaken) {
            return self::BUSY;
        } catch (HookVetoException $e) {
            [$outcome, $reason, $artifactId] = [self::FAILED, self::REASON_REFUSED_BY_PLUGIN, null];
        } catch (DocumentOriginKeyConflictException $e) {
            [$outcome, $reason, $artifactId] = [self::FAILED, self::REASON_DOCUMENT_CONFLICT, null];
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] making the final document of route ' . $routeId . ' failed: ' . $e->getMessage());
            [$outcome, $reason, $artifactId] = [self::WAITING, self::REASON_ERROR, null];
        }

        if ($outcome === self::DONE && $documentId !== null && $artifactId !== null) {
            // False when a slower attempt was overtaken: the faster one finishes it.
            if ($this->finalisations->complete($tenantId, (int) $row['id'], $token, $documentId, $artifactId)) {
                $this->announceFinalised($tenantId, $row, $documentId, $artifactId);
                $this->finalisations->told($tenantId, (int) $row['id'], $token);
            }

            return self::DONE;
        }
        if ($outcome === self::WAITING && $attempt >= self::MAX_ATTEMPTS) {
            $outcome = self::FAILED;
            $reason = self::REASON_GAVE_UP;
        }
        if ($outcome === self::FAILED) {
            // False when a slower attempt was overtaken: the other one says what happened.
            $failed = $this->finalisations->fail($tenantId, (int) $row['id'], $token, $reason, $documentId);
            $this->reprintOwedNumber($tenantId, $row);
            if ($failed) {
                $this->announceFailed($tenantId, $row, $reason, $documentId);
                $this->finalisations->told($tenantId, (int) $row['id'], $token);
            }

            return self::FAILED;
        }

        $this->finalisations->release($tenantId, (int) $row['id'], $token, $reason, $documentId);
        if ($scheduleRetry) {
            $this->schedule($tenantId, $routeId, self::RETRY_DELAY, (string) $attempt);
        }

        return self::WAITING;
    }

    /**
     * Whether the process that was making it is gone: an attempt began and
     * never ended, or its end was never told. A step that waits for its next
     * try has a job of its own.
     */
    public function wasCutOff(int $tenantId, int $routeId): bool
    {
        $row = $this->finalisations->findForRoute($tenantId, $routeId);
        if ($row === null) {
            return false;
        }

        return $row['tell_owed'] === true
            || ($row['status'] === RouteFinalisationRepository::WAITING && ($row['attempts'] === 0 || $row['attempt_started_at'] !== null));
    }

    /**
     * The end that was never told, or only in part. False while the process
     * that made it may still be telling.
     *
     * @param array<string, mixed> $row
     */
    private function tellAgain(int $tenantId, array $row): bool
    {
        $token = $this->finalisations->claimTelling($tenantId, (int) $row['id']);
        if ($token === null) {
            return false;
        }
        if ($row['status'] === RouteFinalisationRepository::DONE) {
            $this->announceFinalised($tenantId, $row, (int) $row['document_id'], (int) $row['artifact_id']);
        } else {
            $this->reprintOwedNumber($tenantId, $row);
            $this->announceFailed($tenantId, $row, (string) $row['reason'], $row['document_id']);
        }
        $this->finalisations->told($tenantId, (int) $row['id'], $token);

        return true;
    }

    /**
     * Ask for the final document to be made later, by the queue: for a caller
     * still inside a transaction (the job row commits or rolls back with it),
     * and for a person asking for another try.
     */
    public function defer(int $tenantId, int $routeId): void
    {
        $this->schedule($tenantId, $routeId, 0, 'deferred-' . bin2hex(random_bytes(4)));
    }

    /**
     * Another try, asked for by a person who may manage the route: a failed or
     * waiting step goes back to waiting, with its attempts counted afresh, and
     * the queue makes it. False when there was nothing to try again.
     */
    public function retry(int $tenantId, int $routeId): bool
    {
        if ($this->events->endedUnfinished($routeId, $tenantId) || !$this->finalisations->reopen($tenantId, $routeId)) {
            return false;
        }
        $this->schedule($tenantId, $routeId, 0, 'retry-' . bin2hex(random_bytes(4)));

        return true;
    }

    /**
     * One attempt. Writes the document and its PDF; leaves the finalisation row
     * to the caller.
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string, 2: ?int, 3: ?int} outcome, reason, document id, artifact id
     */
    private function attempt(int $tenantId, array $row, string $token): array
    {
        $subjectType = (string) $row['subject_type'];
        $subjectId = (int) $row['subject_id'];
        $provider = $this->subjects->get($subjectType);
        if (!$provider instanceof RouteSubjectFinaliseInterface || $provider->title($tenantId, $subjectId) === null) {
            return [self::FAILED, self::REASON_NO_SUBJECT, null, null];
        }
        if ($provider->isWithdrawn($tenantId, $subjectId)) {
            return [self::FAILED, self::REASON_WITHDRAWN, null, null];
        }
        if ($row['document_id'] !== null && $row['artifact_id'] !== null) {
            // An attempt before this one stored it, and was gone before it could say so.
            return [self::DONE, '', $row['document_id'], $row['artifact_id']];
        }
        $existingDocumentId = $provider->documentId($tenantId, $subjectId);
        $existing = $existingDocumentId !== null ? $this->documents->findById($existingDocumentId, $tenantId) : null;

        $templateId = $row['template_id'] ?? $provider->finalTemplateId($tenantId, $subjectId);
        if ($templateId === null && $subjectType === \Whity\Core\Form\FormSubmissionRouteSubject::TYPE) {
            // Design 3.4 (FP.1): a form with no final document template prints
            // its response in the automatic layout.
            return $this->attemptPrintout($tenantId, $row, $provider, $subjectId, $existingDocumentId, $token);
        }
        $source = is_int($templateId) ? $this->sources->findById($templateId, $tenantId) : null;
        if ($source === null) {
            return [self::FAILED, self::REASON_TEMPLATE_MISSING, $existingDocumentId, null];
        }
        $issuing = $this->issuing();
        $templateVersion = $this->templateVersion($tenantId, $source, $existing, $issuing);
        if ($templateVersion === null) {
            return [self::FAILED, self::REASON_TEMPLATE_UNPUBLISHED, $existingDocumentId, null];
        }

        if (!$this->isAvailable($tenantId)) {
            // Checked before anything is raised, so a submission does not gain a
            // document with no PDF on it. PDFs being turned off is a decision a
            // retry will not change.
            return [self::FAILED, self::REASON_PDFS_OFF, $existingDocumentId, null];
        }

        $approved = $this->approvedVersion($tenantId, $row);
        $values = $this->sharedValues($tenantId)
            + $this->routeValues($tenantId, (int) $row['route_id'])
            // WHIT-1018: who approved, a table row each.
            + $this->approvals->values(
                $tenantId,
                (int) $row['route_id'],
                ($source['lang'] ?? 'en') === 'ar',
            )
            + $provider->finalValues($tenantId, $subjectId, $approved, (string) ($source['lang'] ?? 'en'), $templateVersion);
        $actor = ActingAs::engine($tenantId);

        if ($existingDocumentId === null) {
            $route = $this->routes->findById((int) $row['route_id'], $tenantId);
            $issued = $issuing->issue(new IssueRequest(
                $source,
                $templateVersion,
                $values,
                (string) ($route['title'] ?? $provider->title($tenantId, $subjectId)),
                render: false,
                record: $provider->finalRecord($tenantId, $subjectId),
                originKey: 'route-finalise:' . (int) $row['route_id'],
            ), $actor);
            $existingDocumentId = (int) $issued['document']['id'];
            $provider->attachDocument($tenantId, $subjectId, $existingDocumentId);
        }

        // Announced as soon as it exists, whatever happens to the PDF.
        $this->number($tenantId, $row, $existingDocumentId);
        $document = $this->documents->findById($existingDocumentId, $tenantId);
        if ($document === null) {
            return [self::FAILED, self::REASON_NO_SUBJECT, null, null];
        }

        $footnote = $approved['version'] > 0
            ? $this->labels->onPaper((string) ($source['lang'] ?? 'en'))->madeFrom($approved['version'], $approved['content_hash'])
            : '';
        // #1730: who signed and stamped on this route, and the evidence page.
        $evidence = (new \Whity\Core\Document\Signing\SignatureEvidence($this->db))
            ->blocksForRoute($tenantId, (int) $row['route_id'], (string) ($source['lang'] ?? 'en'));
        [$outcome, $artifact] = $issuing->renderFinal($actor, $source, $templateVersion, $values, $document, $footnote, $evidence, $this->keep($tenantId, $row, $token, $existingDocumentId));

        if ($artifact !== null) {
            return [self::DONE, '', $existingDocumentId, (int) $artifact['id']];
        }

        // Only an unreachable render service or storage is worth waiting for.
        return match ($outcome['reason']) {
            'unavailable', 'storage_unavailable' => [self::WAITING, self::REASON_RENDER_UNAVAILABLE, $existingDocumentId, null],
            'limit' => [self::FAILED, self::REASON_LIMIT, $existingDocumentId, null],
            'disabled', 'persist_disabled' => [self::FAILED, self::REASON_PDFS_OFF, $existingDocumentId, null],
            default => [self::FAILED, self::REASON_RENDER_REFUSED, $existingDocumentId, null],
        };
    }

    /**
     * The automatic printout of a form response (design 3.4, P1): a document
     * with no template, its PDF laid out from the form's sections and questions
     * with the approved answers, the decision, the approvals and the
     * verification code, behind a one-page approval certificate
     * ({@see \Whity\Core\Form\Print\ApprovalCertificate}).
     *
     * @param array<string, mixed> $row
     * @return array{0: string, 1: string, 2: ?int, 3: ?int}
     */
    private function attemptPrintout(int $tenantId, array $row, RouteSubjectFinaliseInterface&RouteSubjectProviderInterface $provider, int $subjectId, ?int $documentId, string $token): array
    {
        if (!$this->isAvailable($tenantId)) {
            return [self::FAILED, self::REASON_PDFS_OFF, $documentId, null];
        }
        $issuing = $this->issuing();
        $routeId = (int) $row['route_id'];
        $approved = $this->approvedVersion($tenantId, $row);
        $data = is_array($approved['data'] ?? null) ? $approved['data'] : [];
        $answers = is_array($data['values'] ?? null) ? $data['values'] : null;
        $actor = ActingAs::engine($tenantId);

        if ($documentId === null) {
            $route = $this->routes->findById($routeId, $tenantId);
            $raised = $issuing->raiseBuilt($tenantId, null, (string) ($route['title'] ?? $provider->title($tenantId, $subjectId)), 'route-finalise:' . $routeId);
            $documentId = (int) $raised['document']['id'];
            $provider->attachDocument($tenantId, $subjectId, $documentId);
        }
        $document = $this->documents->findById($documentId, $tenantId);
        if ($document === null) {
            return [self::FAILED, self::REASON_NO_SUBJECT, null, null];
        }
        $labels = $this->labels;
        $printouts = $issuing->formPrintouts($this->db);
        $evidence = new \Whity\Core\Document\Signing\SignatureEvidence($this->db);
        /** @var \ArrayObject<string, string> $datesSet */
        $datesSet = new \ArrayObject();

        [$outcome, $artifact] = $issuing->renderBuiltPayload($actor, $document, static function (?\Whity\Core\Document\Qr\DocumentQrStamp $stamp) use ($printouts, $tenantId, $subjectId, $answers, $routeId, $approved, $labels, $evidence, $datesSet): ?array {
            $closing = static function (string $lang) use ($tenantId, $routeId, $approved, $labels, $evidence): array {
                return [
                    // WHIT-921: which version a final document was made from.
                    ...($approved['version'] > 0 ? [['type' => 'paragraph', 'text' => $labels->onPaper($lang)->madeFrom($approved['version'], $approved['content_hash'])]] : []),
                    // #1730: a submission route that still carries a document can be signed.
                    ...$evidence->blocksForRoute($tenantId, $routeId, $lang),
                ];
            };

            return $printouts->payload($tenantId, $subjectId, [
                'answers' => $answers,
                'routeId' => $routeId,
                'approved' => true,
                // The approval certificate prints in front (its page is a cover:
                // the printout after it keeps its own page numbers).
                'certificate' => true,
                'verify' => $stamp !== null ? ['url' => $stamp->url, 'reference' => $stamp->reference] : null,
                'closing' => $closing,
                'datesSet' => static function (array $set) use ($datesSet): void {
                    $datesSet->exchangeArray($set);
                },
            ]);
        }, $this->keep($tenantId, $row, $token, $documentId));
        if ($artifact !== null) {
            if (count($datesSet) > 0) {
                (new AuditLogger($this->db))->record(self::DATES_SET, [
                    'tenant_id' => $tenantId,
                    'actor' => Actor::system(),
                    'target_type' => $provider->type(),
                    'target_id' => $subjectId,
                    'metadata' => ['route_id' => $routeId, 'document_id' => $documentId] + $datesSet->getArrayCopy(),
                ]);
            }
            return [self::DONE, '', $documentId, (int) $artifact['id']];
        }

        return match ($outcome['reason']) {
            'unavailable', 'storage_unavailable' => [self::WAITING, self::REASON_RENDER_UNAVAILABLE, $documentId, null],
            'limit' => [self::FAILED, self::REASON_LIMIT, $documentId, null],
            'disabled', 'persist_disabled' => [self::FAILED, self::REASON_PDFS_OFF, $documentId, null],
            default => [self::FAILED, self::REASON_RENDER_REFUSED, $documentId, null],
        };
    }

    /**
     * The template version to print. A document's own template prints the
     * version the document was approved with; any other template (and a form
     * submission's) prints its published version.
     *
     * @param array<string, mixed>      $source
     * @param array<string, mixed>|null $document
     * @return array<string, mixed>|null
     */
    private function templateVersion(int $tenantId, array $source, ?array $document, DocumentIssuing $issuing): ?array
    {
        if ($document !== null
            && ($document['document_source_id'] ?? null) === (int) $source['id']
            && isset($document['document_source_version'])) {
            $own = $issuing->version($tenantId, (int) $source['id'], (int) $document['document_source_version']);
            if ($own !== null) {
                return $own;
            }
        }

        return $issuing->published($tenantId, $source);
    }

    /**
     * A document route numbers its document when it is approved, and leaves the
     * printing to this step. When this step fails, the number is printed the
     * way it would have been without one: a reprint of the document as issued.
     *
     * @param array<string, mixed> $row
     */
    private function reprintOwedNumber(int $tenantId, array $row): void
    {
        if ($row['subject_type'] !== DocumentRouteSubject::TYPE) {
            return;
        }
        try {
            $document = $this->documents->findById((int) $row['subject_id'], $tenantId);
            if ($document === null || ($document['number'] ?? null) === null || !isset($document['document_source_id'])) {
                return;
            }
            $source = $this->sources->findById((int) $document['document_source_id'], $tenantId);
            if ($source !== null) {
                $this->issuing()->reprintNumbered(ActingAs::engine($tenantId), $source, $document);
            }
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] reprinting the number of document ' . (string) $row['subject_id'] . ' failed: ' . $e->getMessage());
        }
    }

    /**
     * The version the route approved: the one current when it reached the
     * step. A route issued before versions were recorded has none, and prints
     * no closing line.
     *
     * @param array<string, mixed> $row
     * @return array{version: int, content_hash: string, data: mixed}
     */
    private function approvedVersion(int $tenantId, array $row): array
    {
        $subjectType = (string) $row['subject_type'];
        $subjectId = (int) $row['subject_id'];
        $version = is_int($row['subject_version']) ? $row['subject_version'] : null;
        $found = $version !== null ? $this->versions->find($tenantId, $subjectType, $subjectId, $version) : null;
        if ($found !== null) {
            return $found;
        }
        $snapshot = $this->subjects->get($subjectType)?->snapshot($tenantId, $subjectId);

        return ['version' => 0, 'content_hash' => '', 'data' => $snapshot ?? []];
    }

    /**
     * The fields every template has (Company, Today), as nobody in particular
     * reads them.
     *
     * @return array<string, string|null>
     */
    private function sharedValues(int $tenantId): array
    {
        if ($this->fields === null) {
            return [];
        }
        $resolved = $this->fields->resolve($tenantId, 0, static fn (string $permission): bool => false, null, null);

        return $resolved['values'] ?? [];
    }

    /**
     * WHIT-1016: the values people entered at this route's steps, as
     * `route.value.<key>`.
     *
     * @return array<string, string|null>
     */
    private function routeValues(int $tenantId, int $routeId): array
    {
        // A choice prints its option's label, not the value it is stored as.
        $inputs = [];
        foreach ((new RouteStepRepository($this->db))->listForRoute($routeId, $tenantId) as $step) {
            foreach (RouteStepInputs::decode($step['inputs'] ?? []) as $input) {
                $inputs[$input['key']] = $input;
            }
        }
        $out = [];
        foreach ($this->stepValues->valuesForRoute($tenantId, $routeId) as $key => $value) {
            $out[RouteValueFieldProvider::path($key)] = isset($inputs[$key]) ? RouteStepInputs::display($inputs[$key], $value) : $value;
        }

        return $out;
    }

    /**
     * `document.finalised` (SDK 1.94): after the row says done, ids only.
     *
     * @param array<string, mixed> $row
     */
    private function announceFinalised(int $tenantId, array $row, int $documentId, int $artifactId): void
    {
        if ($this->hooks === null) {
            return;
        }
        $payload = [
            'id' => $documentId,
            'document_id' => $documentId,
            'tenant_id' => $tenantId,
            'route_id' => (int) $row['route_id'],
            'subject_type' => (string) $row['subject_type'],
            'subject_id' => (int) $row['subject_id'],
            'artifact_id' => $artifactId,
        ];
        try {
            $this->hooks->dispatch(Events::DOCUMENT_FINALISED, $payload);
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] a listener on document.finalised failed: ' . $e->getMessage());
        }
        try {
            $this->hooks->dispatchAsync(Events::DOCUMENT_FINALISED_ASYNC, $payload);
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] could not record document.finalised: ' . $e->getMessage());
        }
    }

    /**
     * {@see self::FINALISE_FAILED}: after the row says failed, so the person
     * waiting for the document and the people who can try again hear of it.
     *
     * @param array<string, mixed> $row
     */
    private function announceFailed(int $tenantId, array $row, string $reason, ?int $documentId): void
    {
        if ($this->hooks === null) {
            return;
        }
        try {
            $this->hooks->dispatch(self::FINALISE_FAILED, [
                'tenant_id' => $tenantId,
                'route_id' => (int) $row['route_id'],
                'subject_type' => (string) $row['subject_type'],
                'subject_id' => (int) $row['subject_id'],
                'reason' => $reason,
                'document_id' => $documentId,
            ]);
        } catch (Throwable $e) {
            \Whity\Core\Log\ScrubbedErrorLog::failure('[RouteFinaliser] a listener on ' . self::FINALISE_FAILED . ' failed', $e);
        }
    }

    /**
     * Notes the stored PDF on the step, in the transaction that records it.
     *
     * @param array<string, mixed> $row
     * @return \Closure(int): void
     */
    private function keep(int $tenantId, array $row, string $token, int $documentId): \Closure
    {
        return function (int $artifactId) use ($tenantId, $row, $token, $documentId): void {
            if (!$this->finalisations->made($tenantId, (int) $row['id'], $token, $documentId, $artifactId)) {
                throw new RouteAttemptOvertaken('Another attempt has taken over.');
            }
        };
    }

    /**
     * Hands out the document's number when it has none yet, and announces it:
     * also one that an attempt before this one handed out without saying so.
     *
     * @param array<string, mixed> $row
     */
    private function number(int $tenantId, array $row, int $documentId): void
    {
        $number = null;
        if ($this->numbering->isPending($tenantId, $documentId)) {
            $this->finalisations->oweNumber($tenantId, (int) $row['id'], true);
            $assigned = $this->numbering->assign($tenantId, $documentId);
            $number = $assigned['minted'] ? $assigned['number'] : null;
        } elseif ($row['number_owed'] === true) {
            $number = $this->documents->findById($documentId, $tenantId)['number'] ?? null;
        } else {
            return;
        }
        if ($number !== null) {
            $this->announceNumber($tenantId, $documentId, (string) $number, (int) $row['route_id']);
        }
        $this->finalisations->oweNumber($tenantId, (int) $row['id'], false);
    }

    private function announceNumber(int $tenantId, int $documentId, string $number, int $routeId): void
    {
        if ($this->hooks === null) {
            return;
        }
        $payload = [
            'id' => $documentId,
            'document_id' => $documentId,
            'tenant_id' => $tenantId,
            'number' => $number,
            'route_id' => $routeId,
            'actor_profile_id' => null,
            // The final document prints it, so nothing should reprint it.
            'finalising' => true,
        ];
        try {
            $this->hooks->dispatch(Events::DOCUMENT_NUMBERED, $payload);
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] a listener on ' . Events::DOCUMENT_NUMBERED . ' failed: ' . $e->getMessage());
        }
        try {
            $this->hooks->dispatchAsync(Events::DOCUMENT_NUMBERED . '.async', $payload);
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] recording ' . Events::DOCUMENT_NUMBERED . '.async failed: ' . $e->getMessage());
        }
    }

    /**
     * Queue the job. The idempotency key names this request, not just the
     * route: a dead job keeps its key, and a key per route would drop every
     * later retry without a word.
     */
    private function schedule(int $tenantId, int $routeId, int $delay, string $suffix, bool $watch = false): void
    {
        if ($this->queue === null) {
            return;
        }
        try {
            $this->queue->dispatch(Jobs\FinaliseRouteJob::NAME, ['route_id' => $routeId] + ($watch ? ['watch' => true] : []), [
                'tenant_id' => $tenantId,
                'delay' => $delay,
                'max_attempts' => self::MAX_ATTEMPTS,
                'idempotency_key' => 'route-finalise:' . $routeId . ':' . $suffix,
            ]);
        } catch (Throwable $e) {
            error_log('[RouteFinaliser] queueing the final document of route ' . $routeId . ' failed: ' . $e->getMessage());
        }
    }

    private function issuing(): DocumentIssuing
    {
        if ($this->issuing instanceof \Closure) {
            $this->issuing = ($this->issuing)();
        }

        return $this->issuing;
    }
}
