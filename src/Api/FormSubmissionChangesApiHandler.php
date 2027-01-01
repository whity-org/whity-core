<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormSubmissionRepository;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\PublicFormView;
use Whity\Core\Form\SubmissionChanges;
use Whity\Core\Form\SubmissionIssuer;
use Whity\Core\Form\UnsentFiles;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\QueryString;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;

/**
 * What the sender of a returned submission has changed and not sent yet (WHIT-2110).
 *
 * Only that person reads or writes it, signed in themselves: not the reviewers, not
 * whoever manages the form, and not an AI app or a key acting for them. The rows
 * reach no export and no activity log.
 *
 * It can be kept only while the submission waits for that person's changes. Sending it
 * again ({@see SubmissionIssuer::resubmit()}) and withdrawing it both delete the row.
 */
final class FormSubmissionChangesApiHandler
{
    private const MAX_BYTES = 256 * 1024;

    public function __construct(
        private readonly PDO $db,
        private readonly FormSubmissionRepository $submissions,
        private readonly FormFieldRepository $fields,
        private readonly SubmissionChanges $changes,
        private readonly SubmissionIssuer $issuer,
        private readonly UnsentFiles $files,
        private readonly FormUploadRepository $uploads,
    ) {
    }

    /**
     * GET /api/v1/me/form-submissions/{id}/changes — null when nothing is kept.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        return $this->as($request, $params, 'read', function (int $tenantId, int $profileId, int $id, int $formId): Response {
            $kept = $this->changes->find($tenantId, $profileId, $id);
            if ($kept === null) {
                return Response::json(['data' => null]);
            }
            $shown = $this->files->named($tenantId, $formId, $profileId, $this->questions($tenantId, $formId), $kept['data']);

            return Response::json(['data' => $shown + [
                'step' => $kept['step'],
                'version' => $kept['version'],
                'updated_at' => $kept['updated_at'],
            ]]);
        });
    }

    /**
     * PUT /api/v1/me/form-submissions/{id}/changes — keep these answers.
     *
     * Refused with reason `changed_elsewhere` when another open page saved since this
     * one last read or saved. Nothing is written then.
     *
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        return $this->as($request, $params, 'save', function (int $tenantId, int $profileId, int $id, int $formId) use ($request): Response {
            $body = JsonBody::parsed($request);
            $data = $body['data'] ?? null;
            if (!is_array($data)) {
                return Response::error('data must be an object of answers keyed by field key', 422);
            }
            $step = $body['step'] ?? null;
            if ($step !== null && (!is_int($step) || $step < 0)) {
                return Response::error('step must be a whole number or null', 422);
            }
            $place = self::place($body);
            if ($place === null) {
                return Response::error('page must name the open page, and seen the version it read', 422);
            }

            $sent = $this->submissions->find($tenantId, $id, $profileId)['data'] ?? null;
            [$kept, $badFile] = $this->files->answers(
                $tenantId,
                $formId,
                $profileId,
                $this->questions($tenantId, $formId),
                $data,
                true,
                is_array($sent) ? $sent : [],
                $this->uploads->forSubmission($tenantId, $id),
            );
            if ($badFile !== null) {
                return Response::error('A file here is not one you attached to this form', 422, ['reason' => 'bad_file_reference', 'field_key' => $badFile]);
            }
            if (strlen((string) json_encode($kept)) > self::MAX_BYTES) {
                return Response::error('These changes are too large to save', 422, ['reason' => 'draft_too_large']);
            }
            if (!$this->changes->save($tenantId, $profileId, $id, $kept, $step, $place['page'], $place['seen'])) {
                return self::changedElsewhere();
            }
            $now = $this->changes->find($tenantId, $profileId, $id);

            return Response::json(['data' => ['version' => $now['version'] ?? '', 'updated_at' => $now['updated_at'] ?? '']]);
        });
    }

    /**
     * DELETE /api/v1/me/form-submissions/{id}/changes — go back to what was sent.
     * `page` and `seen` as for a save, so a page can't throw away what it never showed.
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        return $this->as($request, $params, 'delete', function (int $tenantId, int $profileId, int $id) use ($request): Response {
            $place = self::place(QueryString::of($request));
            if ($place === null) {
                return Response::error('page must name the open page, and seen the version it read', 422);
            }
            if ($this->changes->find($tenantId, $profileId, $id) !== null
                && !$this->changes->known($tenantId, $profileId, $id, $place['page'], $place['seen'])) {
                return self::changedElsewhere();
            }
            $this->changes->deleteOwn($tenantId, $profileId, $id);

            return Response::json(['data' => ['deleted' => true]]);
        });
    }

    /**
     * The open page and the version it has read, or null when they aren't shaped like that.
     *
     * @param array<mixed> $from
     * @return array{page: string, seen: string|null}|null
     */
    public static function place(array $from): ?array
    {
        $page = $from['page'] ?? null;
        $seen = $from['seen'] ?? null;
        if (!is_string($page) || preg_match('/^[A-Za-z0-9-]{8,64}$/D', $page) !== 1
            || ($seen !== null && (!is_string($seen) || preg_match('/^[a-f0-9]{32}$/D', $seen) !== 1))) {
            return null;
        }

        return ['page' => $page, 'seen' => $seen];
    }

    public static function changedElsewhere(): Response
    {
        return Response::error('These changes were also edited on another open page', 409, ['reason' => 'changed_elsewhere']);
    }

    /** @return list<array<string, mixed>> The questions the sender answers. */
    private function questions(int $tenantId, int $formId): array
    {
        return PublicFormView::answerableFields($this->fields->listForForm($tenantId, $formId));
    }

    /**
     * Holds the submission, so a save never lands behind a send or a withdrawal.
     *
     * @param array<string, string> $params
     * @param \Closure(int, int, int, int): Response $do
     */
    private function as(Request $request, array $params, string $what, \Closure $do): Response
    {
        $actor = $request->user;
        if (McpCallerScope::active() !== null || $request->isAgent() || ActiveApiKey::current() !== null
            || ($actor->type ?? null) === 'mcp' || ($actor->principal_kind ?? null) === McpPrincipal::KIND_AGENT) {
            return Response::error('Only the person who sent it can use its unsent changes.', 403);
        }
        $tenantId = TenantContext::getTenantId();
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        $id = (int) ($params['id'] ?? 0);
        if ($tenantId === null || $profileId === null) {
            return Response::error('Submission not found', 404);
        }

        try {
            $this->db->beginTransaction();
            $this->changes->lock($tenantId, $id);
            $submission = $this->submissions->find($tenantId, $id, $profileId);
            $route = $submission === null ? null : $this->issuer->sentBackRoute($tenantId, $id, $profileId);
            if ($submission === null) {
                $response = Response::error('Submission not found', 404);
            } elseif ($route === null || $route['document_id'] !== null) {
                $response = Response::error('This submission is not waiting for your changes', 409, ['reason' => 'not_sent_back']);
            } else {
                $response = $do($tenantId, $profileId, $id, (int) $submission['form_id']);
            }
            $this->db->commit();

            return $response;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            ScrubbedErrorLog::failure("[FormSubmissionChangesApiHandler] {$what} failed", $e);

            return Response::error('Could not ' . $what . ' these changes', 500);
        }
    }
}
