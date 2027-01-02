<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Dashboard\ListOrders;
use Whity\Core\Form\FieldCondition;
use Whity\Core\Form\ChangedFiles;
use Whity\Core\Form\EarlierFiles;
use Whity\Core\Form\FieldType;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRejectedException;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormUploadPolicy;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\i18n\LocalizedText;
use Whity\Core\Form\SubmissionHeadline;
use Whity\Core\Form\SubmissionBrief;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Form\SubmissionProgress;
use Whity\Core\Form\UsualAnswerTime;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageException;
use Whity\Http\JsonBody;

/**
 * Submitting a form, and reading back what was submitted.
 *
 * THREE READ SURFACES, AND THE SPLIT IS AN AUTHORIZATION DECISION MADE IN THE
 * ROUTE TABLE RATHER THAN INSIDE A HANDLER
 * ---------------------------------------------------------------------------
 *   `GET /api/v1/form-submissions`         `forms:read`   — the tenant's
 *                                                            submissions.
 *   `GET /api/v1/form-submissions/{id}`    `forms:read`   — one of them.
 *   `GET /api/v1/me/form-submissions`      no permission  — ONLY the caller's own.
 *
 * The alternative — one endpoint gated on `forms:submit` that narrows itself to
 * the caller's own rows when they lack `forms:read` — would move the decision
 * INSIDE the handler, where it is a line of code that can be edited without
 * anybody reviewing an authorization change. Two routes put the rule in the route
 * table beside every other rule, where `RbacMiddleware` enforces it and the
 * route-catalogue gate lists it.
 *
 * `/me/…` needs no permission at all because the rows it returns already name
 * exactly one person — a tenant-wide permission has nothing left to decide, and a
 * member who filled in a form opened to them (migration 198) holds none. Same argument migration 113 makes about routing
 * ("being a recipient IS the authorization") and #978 about the inbox.
 *
 * THERE IS NO PATCH AND NO DELETE, AND ONE PUT
 * ---------------------------------------------
 * WHIT-920: `PUT /api/v1/me/form-submissions/{id}` is the author changing a
 * submission the route SENT BACK to them, which resubmits it and records a new
 * version the reviewers can compare. Nothing else edits one.
 *
 * A submission is what somebody declared, at a moment, under their own name, and
 * other people have already acted on it — the document it produced may be halfway
 * through an approval whose trail records approvals of a thing that would no
 * longer be what was approved. Somebody who got it wrong submits again; two
 * submissions with two timestamps is a true account, one edited submission is
 * not. See {@see FormSubmissionRepository}.
 */
final class FormSubmissionsApiHandler
{
    public function __construct(
        private readonly FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly FormSubmissionRepository $submissions,
        private readonly SubmissionIssuer $issuer,
        private readonly FormUploadRepository $uploads,
        private readonly StorageDriverInterface $storage,
        // WHIT-920: where the caller's own submission is, for My submissions.
        private readonly ?SubmissionProgress $progress = null,
        // WHIT-921: the final document a submission's route made.
        private readonly ?\Whity\Core\Document\Routing\RouteFinalisationRepository $finalisations = null,
        private readonly ?\Whity\Core\Document\Routing\RouteFinalDocumentFile $finalFile = null,
        // WHIT-1970: which have waited for the office longer than is usual.
        private readonly ?UsualAnswerTime $usual = null,
        // WHIT-2151: the order each reader chose for the responses.
        private readonly ?ListOrders $orders = null,
    ) {
    }

    /**
     * POST /api/v1/forms/{id}/submissions — submit a form.
     *
     * The answers arrive under `data`, keyed by `field_key`. Everything else in
     * the body is ignored: a submission is answers and nothing else, and a body
     * that could also set `form_version` or `submitted_by_profile_id` would let a
     * caller sign a declaration in somebody else's name.
     *
     * @param array<string, string> $params
     */
    public function submit(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Tenant context is required', 403);
            }

            $formId = (int) ($params['id'] ?? 0);
            $form = $this->forms->find($tenantId, $formId);
            if ($form === null) {
                return Response::error('Form not found', 404);
            }

            $body = JsonBody::parsed($request);
            $data = $body['data'] ?? [];
            if (!is_array($data)) {
                return Response::error('data must be an object of answers keyed by field key', 422);
            }

            /** @var array<string, mixed> $answers */
            $answers = [];
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $answers[$key] = $value;
                }
            }

            $result = $this->issuer->submit(
                $tenantId,
                self::actorProfileId($request),
                $form,
                $this->fields->listForForm($tenantId, $formId),
                $answers,
            );

            return Response::json([
                'data' => $result['submission'],
                'meta' => [
                    // Whether the submission actually started circulating. A form
                    // with no route template records the answers and stops there,
                    // which is a legitimate configuration — and a client that
                    // cannot tell the two apart would tell the submitter their
                    // request is "on its way" when nothing is moving.
                    'routed' => $result['routed'],
                    // Answer keys that matched no field on the form. Reported
                    // rather than swallowed: the realistic cause is a stale client
                    // whose author removed a field mid-session, and refusing the
                    // whole submission would throw away everything the person
                    // typed to punish them for a race they did not cause.
                    'ignored_keys' => $result['ignored'],
                ],
            ], 201);
        } catch (FormRejectedException $e) {
            // ->clientMessage, never ->getMessage() (WC-186). The messages this
            // path produces name the person's OWN field label — "Contact number
            // is required" — because they are written for whoever is looking at
            // the form, not for its author.
            return Response::error($e->clientMessage, 422, $e->details());
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] submit failed: ' . $e->getMessage());

            return Response::error('Failed to record the submission', 500);
        }
    }

    /**
     * GET /api/v1/form-submissions — the tenant's submissions, newest first
     * unless `order` says otherwise (`oldest`, or `chosen` for the reader's own),
     * optionally narrowed to one form or one submitter.
     */
    public function list(Request $request): Response
    {
        return $this->listing($request, null);
    }

    /**
     * GET /api/v1/me/form-submissions — only the caller's own.
     *
     * A caller with no profile (a service principal) gets an EMPTY list rather
     * than a 403. It is a true answer — a principal that is not a person has made
     * no submissions — and it keeps an integration polling this endpoint from
     * looking like an authorization failure somebody has to investigate.
     */
    public function listMine(Request $request): Response
    {
        $profileId = self::actorProfileId($request);
        if ($profileId === null) {
            return Response::json(['data' => []]);
        }

        return $this->listing($request, $profileId);
    }

    /**
     * GET /api/v1/form-submissions/{id} — one submission, with the fields it was
     * answering.
     *
     * The fields travel with the submission because the two facts are useless
     * apart: `{"applicant_ref": 41}` means nothing without the field that says
     * what was asked. They are TODAY's fields — see
     * {@see \Whity\Core\Form\FormStatus} for exactly what `form_version` does and
     * does not promise about that — and the version is returned beside them so a
     * reader can see when the two do not line up.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Tenant context is required', 403);
            }

            $submission = $this->submissions->find($tenantId, (int) ($params['id'] ?? 0));
            if ($submission === null) {
                return Response::error('Submission not found', 404);
            }

            $form = $this->forms->find($tenantId, (int) $submission['form_id']);
            $fields = $this->fields->listForForm($tenantId, (int) $submission['form_id']);

            $query = self::queryParams($request);
            if (self::wantsBrief($request, $query)) {
                $only = self::answersAsked($query);
                $unknown = self::unknownAnswer($only, $fields);
                if ($unknown !== null) {
                    return $unknown;
                }

                return Response::json(['data' => SubmissionBrief::one(
                    $this->submissions->shown($tenantId, [$submission])[0],
                    $fields,
                    self::publicFiles($this->filesOf($tenantId, (int) $submission['id'], $fields, $submission['data'] ?? null)),
                    $this->submissions->answerNames($tenantId, $fields, $submission['data'] ?? null),
                    self::language($request),
                    $only,
                ) + ['form_changed_since' => $form !== null && (int) $form['version'] !== (int) $submission['form_version']]]);
            }

            return Response::json([
                'data' => $this->submissions->shown($tenantId, [$submission])[0] + [
                    'fields' => $fields,
                    'files' => self::publicFiles($this->filesOf($tenantId, (int) $submission['id'], $fields, $submission['data'] ?? null)),
                    // Stated rather than left for a client to compare: an answer
                    // set given against version 3 and read through version 5's
                    // fields is drift, not a bug, and a reader who cannot see the
                    // mismatch will report it as one.
                    'form_version_now' => $form === null ? null : (int) $form['version'],
                ],
            ]);
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] show failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the submission', 500);
        }
    }

    /**
     * GET /api/v1/me/form-submissions/{id} — one of the caller's own submissions.
     *
     * No permission, like {@see listMine()}: the route decides whose. Somebody else's is
     * the same 404 as one that doesn't exist. Only the questions they were asked, and
     * only their answers to those: what the office recorded has its own permission, and
     * the applicant has no route to it. A file answer says one was attached, because its
     * storage key means nothing to a reader and shouldn't leave the system.
     *
     * @param array<string, string> $params
     */
    public function showMine(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = self::actorProfileId($request);
            if ($tenantId === null || $profileId === null) {
                return Response::error('Submission not found', 404);
            }

            $submission = $this->submissions->find($tenantId, (int) ($params['id'] ?? 0), $profileId);
            if ($submission === null) {
                return Response::error('Submission not found', 404);
            }

            $formId = (int) $submission['form_id'];
            $form = $this->forms->find($tenantId, $formId);
            $fields = $this->fields->listForForm($tenantId, $formId);
            $asked = array_flip(array_map(static fn (array $field): string => (string) $field['field_key'], $fields));
            $data = array_intersect_key(is_array($submission['data'] ?? null) ? $submission['data'] : [], $asked);
            $files = self::publicFiles($this->filesOf($tenantId, (int) $submission['id'], $fields, $data));
            foreach ($fields as $field) {
                $key = (string) $field['field_key'];
                if ($field['field_type'] === FieldType::FILE && isset($data[$key])) {
                    $data[$key] = true;
                }
            }

            $progress = $this->progress?->forSubmission($tenantId, $submission, $profileId);
            // WHIT-1867: how their own easy page shows it, section by section.
            $reading = ($progress['easy'] ?? false) ? $this->contentForReviewer($tenantId, (int) $submission['id']) : null;

            return Response::json([
                'data' => ['data' => (object) $data] + $submission + [
                    'fields' => $fields,
                    'files' => $files,
                    'form_version_now' => $form === null ? null : (int) $form['version'],
                    // WHIT-920: the stages and outcomes, the notes written for
                    // them, and whether they can edit and resubmit it now.
                    'progress' => $progress,
                    'reading' => $reading === null ? null : [
                        'headline' => $reading['headline'],
                        'sections' => $reading['sections'],
                        'hidden' => $reading['hidden'],
                        'references' => (object) $reading['references'],
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] showMine failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the submission', 500);
        }
    }

    /**
     * PUT /api/v1/me/form-submissions/{id} — change a submission that was sent
     * back to the caller, and send it again (WHIT-920).
     *
     * Body: `{ "data": { ...answers }, "note": "optional" }`. The answers are
     * checked as a new submission's are. A file question left unanswered keeps
     * the file already attached, so the author only uploads what they replace.
     * Refused with reason `not_sent_back` unless the route is waiting for this
     * person's changes; somebody else's submission is the same 404 as one that
     * does not exist.
     *
     * @param array<string, string> $params
     */
    public function resubmitMine(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = self::actorProfileId($request);
            if ($tenantId === null || $profileId === null) {
                return Response::error('Submission not found', 404);
            }

            $submission = $this->submissions->find($tenantId, (int) ($params['id'] ?? 0), $profileId);
            if ($submission === null) {
                return Response::error('Submission not found', 404);
            }

            $body = JsonBody::parsed($request);
            $data = $body['data'] ?? [];
            if (!is_array($data)) {
                return Response::error('data must be an object of answers keyed by field key', 422);
            }
            $note = $body['note'] ?? null;
            if ($note !== null && (!is_string($note) || mb_strlen($note) > 4000)) {
                return Response::error("'note' must be text of 4000 characters or fewer", 422);
            }

            // WHIT-2110: a page that keeps unsent changes says which one it is.
            $place = isset($body['page']) ? FormSubmissionChangesApiHandler::place($body) : null;
            if (isset($body['page']) && $place === null) {
                return Response::error('page must name the open page, and seen the version it read', 422);
            }

            // #2682: filter internal reference fields (profile_ref/ou_ref) so
            // resubmitMine() cannot be used as a membership/OU ID oracle.
            $fields = \Whity\Core\Form\PublicFormView::answerableFields(
                $this->fields->listForForm($tenantId, (int) $submission['form_id'])
            );
            $before = is_array($submission['data'] ?? null) ? $submission['data'] : [];

            /** @var array<string, mixed> $answers */
            $answers = [];
            foreach ($data as $key => $value) {
                if (is_string($key)) {
                    $answers[$key] = $value;
                }
            }
            $uploads = null;
            $replaced = [];
            foreach ($fields as $field) {
                $key = (string) $field['field_key'];
                $given = $answers[$key] ?? null;
                if ($field['field_type'] === FieldType::FILE && EarlierFiles::isGiven($given)) {
                    $uploads ??= $this->uploads->forSubmission($tenantId, (int) $submission['id']);
                    $files = EarlierFiles::resolve($given, $before[$key] ?? null, $uploads);
                    if ($files === false) {
                        throw SubmissionIssuer::fileNotFound($field, $tenantId);
                    }
                    $replaced += EarlierFiles::replacements($given, $before[$key] ?? null, $uploads);
                    $answers[$key] = $files;
                    continue;
                }
                if ($field['field_type'] === FieldType::FILE
                    && ($given === null || $given === '' || $given === [] || $given === true)
                    && isset($before[$key])) {
                    $answers[$key] = $before[$key];
                }
            }

            $result = $this->issuer->resubmit(
                $tenantId,
                $profileId,
                $submission,
                $fields,
                $answers,
                is_string($note) && trim($note) !== '' ? trim($note) : null,
                $place,
                $replaced,
            );

            return Response::json([
                'data' => $result['submission'],
                'meta' => ['ignored_keys' => $result['ignored']],
            ]);
        } catch (FormRejectedException $e) {
            $status = in_array($e->reason, ['not_sent_back', 'has_document', 'changed_elsewhere'], true) ? 409 : 422;

            return Response::error($e->clientMessage, $status, $e->details());
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] resubmitMine failed: ' . $e->getMessage());

            return Response::error('Failed to send the submission again', 500);
        }
    }

    /**
     * One file on a submission, for a reviewer the route reached (WHIT-920).
     * The caller has already decided they may read the submission; this only
     * finds the file among the answers and sends it: the answers as they are now, or
     * those of a version sent before (WHIT-2337). A file that was never sent isn't there.
     *
     * @param list<array<mixed>> $versions the answers of this submission's recorded versions
     */
    public function fileForReviewer(int $tenantId, int $submissionId, int $fileId, array $versions = []): Response
    {
        try {
            $submission = $this->submissions->find($tenantId, $submissionId);
            if ($submission === null) {
                return Response::error('File not found', 404);
            }
            $fields = $this->fields->listForForm($tenantId, (int) $submission['form_id']);

            return $this->sendFile($this->filesOf($tenantId, $submissionId, $fields, $submission['data'] ?? null, ...$versions), $fileId);
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] fileForReviewer failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the file', 500);
        }
    }

    /**
     * What changed since a version, as a reviewer may read it (WHIT-2337): each file
     * question says what happened to its files, and no answer names a stored file.
     *
     * @param list<array{key: string, before: mixed, after: mixed}> $changes
     * @param list<array<mixed>> $versions the answers of every recorded version, oldest first
     * @return list<array<string, mixed>>
     */
    public function changesForReviewer(int $tenantId, int $submissionId, array $changes, array $versions): array
    {
        $questions = [];
        $formId = (int) ($this->submissions->find($tenantId, $submissionId)['form_id'] ?? 0);
        foreach ($this->fields->listForForm($tenantId, $formId) as $field) {
            if (($field['field_type'] ?? null) === FieldType::FILE) {
                $questions[] = (string) $field['field_key'];
            }
        }

        return (new ChangedFiles($this->uploads->forSubmission($tenantId, $submissionId)))->in($questions, $changes, $versions);
    }

    /**
     * The questions and files of a submission, for a reviewer the route reached
     * (WHIT-920): every question, the applicant's and the office's, with the
     * files described rather than addressed by their storage key.
     *
     * @return array{fields: list<array<string, mixed>>, files: list<array<string, mixed>>, data: mixed, references: array<string, list<array{value: string, label: string}>>, headline: ?string, sections: list<array<string, mixed>>, hidden: list<string>}|null
     */
    public function contentForReviewer(int $tenantId, int $submissionId): ?array
    {
        $submission = $this->submissions->find($tenantId, $submissionId);
        if ($submission === null) {
            return null;
        }
        $fields = $this->fields->listForForm($tenantId, (int) $submission['form_id']);

        return [
            'fields' => $fields,
            'files' => self::publicFiles($this->filesOf($tenantId, $submissionId, $fields, $submission['data'] ?? null)),
            'data' => $submission['data'] ?? new \stdClass(),
            // WHIT-1858: the people and units the answers name.
            'references' => $this->submissions->answerNames($tenantId, $fields, $submission['data'] ?? null),
            // WHIT-1858: what it is about, when the form asks for a title.
            'headline' => SubmissionHeadline::of($fields, $submission['data'] ?? null),
            // WHIT-1857: the pages the applicant filled in, and the questions
            // that weren't asked because of an earlier answer.
            'sections' => FormRenderer::sectionsOf($fields, FormRenderer::sectionMeta($this->forms->find($tenantId, (int) $submission['form_id']) ?? [])),
            'hidden' => array_map('strval', array_keys(array_filter(
                FieldCondition::visibility($fields, is_array($submission['data'] ?? null) ? $submission['data'] : []),
                static fn (bool $asked): bool => !$asked,
            ))),
        ];
    }

    /**
     * GET /api/v1/form-submissions/{id}/files/{fileId} — download a file somebody attached.
     *
     * `forms:read`, the same permission that reads the answer it belongs to.
     *
     * @param array<string, string> $params
     */
    public function fileContent(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('File not found', 404);
            }
            $submission = $this->submissions->find($tenantId, (int) ($params['id'] ?? 0));
            if ($submission === null) {
                return Response::error('File not found', 404);
            }
            $fields = $this->fields->listForForm($tenantId, (int) $submission['form_id']);

            return $this->sendFile($this->filesOf($tenantId, (int) $submission['id'], $fields, $submission['data'] ?? null), (int) ($params['fileId'] ?? 0));
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] fileContent failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the file', 500);
        }
    }

    /**
     * GET /api/v1/me/form-submissions/{id}/final-document — the final document
     * the submission's route made (WHIT-921), for the person who sent it, when
     * the form lets applicants have it. Somebody else's submission, a form that
     * keeps it in the office, and a document still waiting are all the same 404.
     *
     * @param array<string, string> $params
     */
    public function myFinalDocument(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = self::actorProfileId($request);
            if ($tenantId === null || $profileId === null || $this->finalisations === null || $this->finalFile === null) {
                return Response::error('There is no final document yet', 404);
            }
            $submission = $this->submissions->find($tenantId, (int) ($params['id'] ?? 0), $profileId);
            if ($submission === null) {
                return Response::error('There is no final document yet', 404);
            }
            $form = $this->forms->find($tenantId, (int) $submission['form_id']);
            if ($form === null || ($form['final_document_to_applicant'] ?? true) !== true) {
                return Response::error('There is no final document yet', 404);
            }
            $finalisation = $this->finalisations->latestForSubject(
                $tenantId,
                \Whity\Core\Form\FormSubmissionRouteSubject::TYPE,
                (int) $submission['id'],
            );
            if ($finalisation === null || $this->submissions->certificateWaits($tenantId, (int) $submission['id'])) {
                // WHIT-1866: also while the applicant hasn't been told that the certificate is ready.
                return Response::error('There is no final document yet', 404);
            }
            /** @var array<string, string> $name */
            $name = is_array($submission['form_name'] ?? null) ? $submission['form_name'] : [];
            $title = LocalizedText::resolve($name);

            return $this->finalFile->forRoute($tenantId, (int) $finalisation['route_id'], $title !== '' ? $title : 'final-document', $request);
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] myFinalDocument failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the final document', 500);
        }
    }

    /**
     * GET /api/v1/me/form-submissions/{id}/files/{fileId} — download a file you attached.
     *
     * No permission, like {@see showMine()}: the route decides whose, and somebody else's
     * is the same 404 as one that doesn't exist. Only files answering a question the
     * person was asked.
     *
     * @param array<string, string> $params
     */
    public function myFileContent(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = self::actorProfileId($request);
            if ($tenantId === null || $profileId === null) {
                return Response::error('File not found', 404);
            }
            $submission = $this->submissions->find($tenantId, (int) ($params['id'] ?? 0), $profileId);
            if ($submission === null) {
                return Response::error('File not found', 404);
            }
            $fields = $this->fields->listForForm($tenantId, (int) $submission['form_id']);

            return $this->sendFile($this->filesOf($tenantId, (int) $submission['id'], $fields, $submission['data'] ?? null), (int) ($params['fileId'] ?? 0));
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] myFileContent failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the file', 500);
        }
    }

    /**
     * The files answering these questions on this submission.
     *
     * An upload has to be spent on THIS submission and named by an answer to one of
     * THESE questions. So the reader's list of questions decides what they can reach,
     * and an upload id is never a capability by itself.
     *
     * @param list<array<string, mixed>> $fields
     * @param mixed ...$data the answers, and those of earlier versions when they count too
     * @return list<array{id: int, field_key: string, storage_key: string, content_type: string, byte_size: int, filename: ?string}>
     */
    private function filesOf(int $tenantId, int $submissionId, array $fields, mixed ...$data): array
    {
        $uploads = [];
        foreach ($this->uploads->forSubmission($tenantId, $submissionId) as $upload) {
            $uploads[$upload['storage_key']] = $upload;
        }

        $files = [];
        foreach ($fields as $field) {
            if (($field['field_type'] ?? null) !== FieldType::FILE) {
                continue;
            }
            $key = (string) $field['field_key'];
            $references = [];
            foreach ($data as $answers) {
                $answer = is_array($answers) ? ($answers[$key] ?? null) : null;
                array_push($references, ...(is_array($answer) ? array_values($answer) : [$answer]));
            }
            foreach ($references as $reference) {
                if (!is_string($reference) || !isset($uploads[$reference])) {
                    continue;
                }
                $upload = $uploads[$reference];
                $files[] = [
                    'id' => $upload['id'],
                    'field_key' => $key,
                    'storage_key' => $upload['storage_key'],
                    'content_type' => $upload['content_type'],
                    'byte_size' => $upload['byte_size'],
                    'filename' => $upload['client_filename'],
                ];
            }
        }

        return $files;
    }

    /**
     * The same list without the storage key, which means nothing to a reader.
     *
     * @param list<array{id: int, field_key: string, storage_key: string, content_type: string, byte_size: int, filename: ?string}> $files
     * @return list<array{id: int, field_key: string, content_type: string, byte_size: int, filename: ?string}>
     */
    private static function publicFiles(array $files): array
    {
        return array_map(static function (array $file): array {
            unset($file['storage_key']);

            return $file;
        }, $files);
    }

    /**
     * One of the reader's files, always as an attachment.
     *
     * The bytes came from whoever filled in the form, possibly a visitor with no account,
     * and they're served from the application's own origin. `attachment` and `nosniff`
     * stop a browser running them as a page, and the sandbox policy is there for one that
     * ignores both. A storage failure is a 503 because the record is real and the bytes
     * were written, so "not found" would send the reader looking in the wrong place.
     *
     * @param list<array{id: int, field_key: string, storage_key: string, content_type: string, byte_size: int, filename: ?string}> $files
     */
    private function sendFile(array $files, int $fileId): Response
    {
        foreach ($files as $file) {
            if ($file['id'] !== $fileId) {
                continue;
            }
            try {
                $bytes = $this->storage->get($file['storage_key']);
            } catch (StorageException $e) {
                error_log('[FormSubmissionsApiHandler] reading an attached file failed: ' . $e->getMessage());

                return Response::error('This file is temporarily unavailable', 503);
            }

            return new Response(200, $bytes, [
                'Content-Type' => $file['content_type'],
                'Content-Disposition' => self::attachment($file['filename'], $file['content_type']),
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
                // Somebody's papers, so no shared cache keeps them for the next caller.
                'Cache-Control' => 'private, no-store',
            ]);
        }

        return Response::error('File not found', 404);
    }

    /** The header naming a download. The name is the sender's, so it can't be trusted in a header. */
    private static function attachment(?string $filename, string $contentType): string
    {
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f"\\\\\/;]+/u', '_', (string) $filename));
        if ($name === '') {
            $name = 'attachment.' . FormUploadPolicy::extensionFor($contentType);
        }
        $plain = (string) preg_replace('/[^A-Za-z0-9._ -]/u', '_', $name);

        return 'attachment; filename="' . $plain . '"; filename*=UTF-8\'\'' . rawurlencode($name);
    }

    /**
     * The shared body of {@see list()} and {@see listMine()}.
     *
     * `$forcedProfileId` is not a filter the caller supplies — it is the route's
     * decision, and passing it here rather than reading it from the query string
     * is what makes `/me/…` unable to return anybody else's rows however the
     * request is spelled.
     */
    private function listing(Request $request, ?int $forcedProfileId): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Tenant context is required', 403);
            }
            $query = self::queryParams($request);

            $formId = self::intQuery($query, 'form_id');
            if ($formId !== null && $this->forms->find($tenantId, $formId) === null) {
                return Response::error('form_id does not name a form in this tenant', 422);
            }

            $profileId = $forcedProfileId ?? self::intQuery($query, 'submitted_by');
            // WHIT-2354: an AI app reads short rows; a person's own list stays as it is.
            $brief = $forcedProfileId === null && self::wantsBrief($request, $query);
            $only = $brief ? self::answersAsked($query) : [];
            if ($only !== [] && $formId !== null) {
                $unknown = self::unknownAnswer($only, $this->fields->listForForm($tenantId, $formId));
                if ($unknown !== null) {
                    return $unknown;
                }
            }

            // The late ones are the oldest, so a page of the newest would not have them.
            $late = $forcedProfileId === null && $this->usual !== null && ($query['late'] ?? '') === '1'
                ? $this->usual->late($tenantId, $formId)
                : null;
            $reader = self::actorProfileId($request);
            $order = match (true) {
                ($query['order'] ?? '') === ListOrders::OLDEST => ListOrders::OLDEST,
                ($query['order'] ?? '') === ListOrders::CHOSEN && $forcedProfileId === null && $reader !== null => $this->orders?->of($tenantId, $reader, ListOrders::RESPONSES),
                default => null,
            } ?? ListOrders::NEWEST;
            $rows = $this->submissions->shown($tenantId, $this->submissions->listForTenant(
                $tenantId,
                $formId,
                $profileId,
                self::intQuery($query, 'limit') ?? ($brief ? SubmissionBrief::LIST_LIMIT : 50),
                self::intQuery($query, 'offset') ?? 0,
                $late,
                $order === ListOrders::OLDEST,
            ));
            if ($forcedProfileId === null && $this->usual !== null) {
                $waiting = array_values(array_filter($rows, static fn (array $row): bool => ($row['state'] ?? null) === 'in progress'));
                $longer = $this->usual->longer($tenantId, array_map(static fn (array $row): int => (int) $row['id'], $waiting));
                $rows = array_map(static fn (array $row): array => $row + ['late' => isset($longer[(int) $row['id']])], $rows);
                if ($late !== null) {
                    $rows = array_values(array_filter($rows, static fn (array $row): bool => $row['late']));
                }
            }
            if ($forcedProfileId !== null && $this->progress !== null) {
                $easy = $this->progress->easyOnes($tenantId, array_map(static fn (array $row): int => (int) $row['id'], $rows));
                $rows = array_map(static fn (array $row): array => $row + ['easy' => isset($easy[(int) $row['id']])], $rows);
            }

            if ($brief) {
                return $this->briefList($tenantId, $rows, $only, $order, self::language($request), $this->submissions->countFor($tenantId, $formId, $profileId, $late), self::intQuery($query, 'offset') ?? 0);
            }

            return Response::json(['data' => $rows, 'order' => $order]);
        } catch (\Exception $e) {
            error_log('[FormSubmissionsApiHandler] list failed: ' . $e->getMessage());

            return Response::error('Failed to fetch submissions', 500);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string>               $only the questions whose answers were asked for
     */
    private function briefList(int $tenantId, array $rows, array $only, string $order, string $language, int $total, int $offset): Response
    {
        $forms = [];
        $brief = [];
        foreach ($rows as $row) {
            $answers = [];
            if ($only !== []) {
                $fields = $forms[(int) $row['form_id']] ??= array_values(array_filter(
                    $this->fields->listForForm($tenantId, (int) $row['form_id']),
                    static fn (array $field): bool => in_array($field['field_key'], $only, true),
                ));
                $files = in_array(FieldType::FILE, array_column($fields, 'field_type'), true)
                    ? self::publicFiles($this->filesOf($tenantId, (int) $row['id'], $fields, $row['data'] ?? null))
                    : [];
                $answers = SubmissionBrief::answers($row['data'] ?? null, $fields, $files, $this->submissions->answerNames($tenantId, $fields, $row['data'] ?? null), $language, [], SubmissionBrief::LIST_CUT)['answers'];
            }
            $brief[] = SubmissionBrief::row($row, $language, $answers);
        }

        return Response::json(['data' => $brief, 'order' => $order, 'total' => $total]
            + ($offset + count($rows) < $total && $rows !== [] ? ['next_offset' => $offset + count($rows)] : []));
    }

    /**
     * Whether to answer in few words: what the call asks for, and otherwise an
     * AI app, which pays for every character it reads (WHIT-2354).
     *
     * @param array<string, string> $query
     */
    private static function wantsBrief(Request $request, array $query): bool
    {
        return match ($query['view'] ?? '') {
            'brief' => true,
            'full'  => false,
            default => is_object($request->user ?? null) && ($request->user->type ?? null) === 'mcp',
        };
    }

    /**
     * @param array<string, string> $query
     * @return list<string>
     */
    private static function answersAsked(array $query): array
    {
        return array_values(array_unique(array_filter(array_map(trim(...), explode(',', $query['answers'] ?? '')), static fn (string $key): bool => $key !== '')));
    }

    /**
     * @param list<string>               $only
     * @param list<array<string, mixed>> $fields
     */
    private static function unknownAnswer(array $only, array $fields): ?Response
    {
        $keys = array_map(strval(...), array_column($fields, 'field_key'));

        return array_diff($only, $keys) === [] ? null : Response::error('answers names a question this form does not have. Its questions: ' . implode(', ', $keys), 422);
    }

    private static function language(Request $request): string
    {
        $language = $request->getAttribute(Request::ATTR_LANGUAGE);

        return is_string($language) && $language !== '' ? $language : 'en';
    }

    /**
     * Query params from $_GET (production) merged with the path query string
     * (tests), path last — the same precedence {@see TimeWindowsApiHandler} uses.
     *
     * @return array<string, string>
     */
    private static function queryParams(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }

    /**
     * @param array<string, string> $query
     */
    private static function intQuery(array $query, string $name): ?int
    {
        $raw = $query[$name] ?? null;

        return is_string($raw) && preg_match('/^\d+$/', $raw) === 1 ? (int) $raw : null;
    }

    private static function actorProfileId(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;
    }
}
