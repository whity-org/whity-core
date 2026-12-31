<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Form\FormDraftRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormFillAccess;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\Form\UnsentFiles;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Http\QueryString;

/**
 * A person's own unsent answers (migration 210), so they can carry on from another
 * device.
 *
 * No route permission, like `/api/me/inbox`: every row names the caller. The handler
 * checks they may fill this form in at all, which means holding `forms:submit` or being
 * an active member of a workspace that opened it to members. Nobody else reads a draft,
 * including an administrator, because nobody has declared it yet.
 *
 * NOT VALIDATED, on purpose: half-finished answers are what a draft is. Only the shape
 * is bounded, and staff questions are dropped because they were never asked of this
 * person.
 *
 * FILES ARE KEPT (WHIT-1684). A `file` answer is an upload reference, and a draft holds
 * one only if it is this person's own upload on this form that nobody has submitted yet:
 * anything else is refused with the same `bad_file_reference` for every reason. Reading
 * the draft drops a reference whose upload has gone and sends each file's name and size,
 * so the page can show what is attached. While the draft names an upload, the daily
 * sweep keeps it ({@see \Whity\Core\Form\FormUploadRepository::sweepUnclaimed()}).
 */
final class FormDraftsApiHandler
{
    /** A draft is one form's typed answers, and text answers are capped per question. */
    private const MAX_BYTES = 256 * 1024;

    /**
     * What became of a suggested answer (WHIT-1710): still as suggested, chosen by the
     * person all the same, changed or cleared by them, or theirs from the start.
     */
    private const SUGGESTED = ['filled', 'kept', 'changed', 'own'];

    private readonly FormFillAccess $access;
    private readonly UnsentFiles $files;

    public function __construct(
        PDO $db,
        FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly FormDraftRepository $drafts,
        RoleChecker $roles,
        FormUploadRepository $uploads,
    ) {
        $this->files = new UnsentFiles($uploads);
        $this->access = new FormFillAccess($db, $forms, $roles);
    }

    /**
     * GET /api/v1/me/form-drafts — "Continue where you left off".
     */
    public function list(Request $request): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = self::actorProfileId($request);
            if ($tenantId === null || $profileId === null) {
                return Response::json(['data' => []]);
            }

            $mayFillAny = $this->access->mayFillAny($tenantId, $profileId);
            $member = $this->access->isActiveMember($tenantId, $profileId);

            $rows = array_values(array_filter(
                $this->drafts->listForProfile($tenantId, $profileId),
                static fn (array $row): bool => $mayFillAny || ($member && $row['open_to_members'] === true),
            ));

            return Response::json(['data' => array_map(static function (array $row): array {
                unset($row['open_to_members']);

                return $row;
            }, $rows)]);
        } catch (\Exception $e) {
            error_log('[FormDraftsApiHandler] list failed: ' . $e->getMessage());

            return Response::error('Failed to fetch drafts', 500);
        }
    }

    /**
     * GET /api/v1/me/forms/{id}/draft — null when there isn't one, which is ordinary.
     *
     * @param array<string, string> $params
     */
    public function show(Request $request, array $params): Response
    {
        try {
            $context = $this->context($request, $params);
            if ($context === null) {
                return Response::error('Form not found', 404);
            }
            [$tenantId, $profileId, $formId] = $context;

            return Response::json(['data' => $this->withFiles($tenantId, $profileId, $formId)]);
        } catch (\Exception $e) {
            error_log('[FormDraftsApiHandler] show failed: ' . $e->getMessage());

            return Response::error('Failed to fetch the draft', 500);
        }
    }

    /**
     * The open page and the version it read. A page opened before drafts had versions
     * names neither, and must still be able to save what somebody is typing on it.
     *
     * @param array<mixed> $from
     * @return array{page: string|null, seen: string|null}|null null when they aren't shaped like that
     */
    private static function place(array $from): ?array
    {
        return isset($from['page']) || isset($from['seen'])
            ? FormSubmissionChangesApiHandler::place($from)
            : ['page' => null, 'seen' => null];
    }

    /**
     * PUT /api/v1/me/forms/{id}/draft — keep these answers if this page saw the current draft.
     *
     * @param array<string, string> $params
     */
    public function save(Request $request, array $params): Response
    {
        try {
            $context = $this->context($request, $params);
            if ($context === null) {
                return Response::error('Form not found', 404);
            }
            [$tenantId, $profileId, $formId] = $context;

            $body = JsonBody::parsed($request);
            $data = $body['data'] ?? [];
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

            $suggested = $body['suggested'] ?? [];
            if (!is_array($suggested)) {
                return Response::error('suggested must be an object keyed by field key', 422);
            }

            $fields = $this->fields->listForForm($tenantId, $formId);
            $marks = [];
            foreach ($fields as $field) {
                $key = (string) $field['field_key'];
                if (in_array($suggested[$key] ?? null, self::SUGGESTED, true)) {
                    $marks[$key] = $suggested[$key];
                }
            }
            [$kept, $badFile] = $this->files->answers($tenantId, $formId, $profileId, $fields, $data);
            if ($badFile !== null) {
                return self::badFile($badFile);
            }

            if (strlen((string) json_encode($kept)) > self::MAX_BYTES) {
                return Response::error('This draft is too large to save', 422, ['reason' => 'draft_too_large']);
            }

            $version = $this->drafts->save(
                $tenantId,
                $profileId,
                $formId,
                $kept,
                $step,
                $marks,
                $place['page'],
                $place['seen'],
            );
            if ($version === false) {
                return FormSubmissionChangesApiHandler::changedElsewhere();
            }
            $draft = $this->withFiles($tenantId, $profileId, $formId);
            if ($draft !== null) {
                $draft['version'] = $version;
            }

            return Response::json(['data' => $draft]);
        } catch (\Exception $e) {
            error_log('[FormDraftsApiHandler] save failed: ' . $e->getMessage());

            return Response::error('Failed to save the draft', 500);
        }
    }

    /**
     * DELETE /api/v1/me/forms/{id}/draft — start over. Idempotent, and it works on a
     * form the person can no longer fill in, because their answers are still theirs to
     * remove.
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = self::actorProfileId($request);
            if ($tenantId === null || $profileId === null) {
                return Response::error('Form not found', 404);
            }

            $place = self::place(QueryString::of($request));
            if ($place === null) {
                return Response::error('page must name the open page, and seen the version it read', 422);
            }
            if (!$this->drafts->delete(
                $tenantId,
                $profileId,
                (int) ($params['id'] ?? 0),
                $place['page'],
                $place['seen'],
            )) {
                return FormSubmissionChangesApiHandler::changedElsewhere();
            }

            return Response::json(['data' => ['deleted' => true]]);
        } catch (\Exception $e) {
            error_log('[FormDraftsApiHandler] delete failed: ' . $e->getMessage());

            return Response::error('Failed to delete the draft', 500);
        }
    }

    /**
     * The same 404 for every reason, so this can't be used to learn which forms exist.
     *
     * @param array<string, string> $params
     * @return array{0: int, 1: int, 2: int}|null
     */
    private function context(Request $request, array $params): ?array
    {
        $tenantId = TenantContext::getTenantId();
        $profileId = self::actorProfileId($request);
        if ($tenantId === null || $profileId === null) {
            return null;
        }

        $formId = (int) ($params['id'] ?? 0);

        return $this->access->form($tenantId, $profileId, $formId) === null ? null : [$tenantId, $profileId, $formId];
    }

    /**
     * The draft with every `file` answer checked again: a reference whose upload has
     * gone (sent, swept) is dropped, and `files` carries each kept file's name and size.
     *
     * @return array<string, mixed>|null
     */
    private function withFiles(int $tenantId, int $profileId, int $formId): ?array
    {
        $draft = $this->drafts->find($tenantId, $profileId, $formId);
        if ($draft === null) {
            return null;
        }

        return $this->files->named(
            $tenantId,
            $formId,
            $profileId,
            $this->fields->listForForm($tenantId, $formId),
            is_array($draft['data']) ? $draft['data'] : [],
        ) + $draft;
    }

    private static function badFile(string $fieldKey): Response
    {
        return Response::error(
            'A file in this draft is not one you attached to this form',
            422,
            ['reason' => 'bad_file_reference', 'field_key' => $fieldKey],
        );
    }

    private static function actorProfileId(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;
    }
}
