<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Auth\RoleChecker;
use Whity\Core\Form\FieldType;
use Whity\Core\Form\FormDraftRepository;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\FormStatus;
use Whity\Core\Form\FormUploadRepository;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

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

    public function __construct(
        private readonly PDO $db,
        private readonly FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly FormDraftRepository $drafts,
        private readonly RoleChecker $roles,
        private readonly FormUploadRepository $uploads,
    ) {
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

            $mayFillAny = $this->roles->hasPermissionForProfile($profileId, CorePermissions::FORMS_SUBMIT, $tenantId);
            $member = $this->isActiveMember($tenantId, $profileId);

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
     * PUT /api/v1/me/forms/{id}/draft — replace it with these answers.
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

            $kept = [];
            /** @var array<string, list<string>> $fileAnswers */
            $fileAnswers = [];
            foreach ($this->fields->listForForm($tenantId, $formId) as $field) {
                $key = (string) $field['field_key'];
                if (!array_key_exists($key, $data)) {
                    continue;
                }
                if ($field['field_type'] === FieldType::FILE) {
                    $references = self::references($data[$key]);
                    if ($references === null) {
                        return self::badFile($key);
                    }
                    if ($references === []) {
                        continue;
                    }
                    $fileAnswers[$key] = $references;
                }
                $kept[$key] = $data[$key];
            }

            if ($fileAnswers !== []) {
                $own = $this->uploads->ownUnclaimed($tenantId, $formId, $profileId, array_merge(...array_values($fileAnswers)));
                foreach ($fileAnswers as $key => $references) {
                    foreach ($references as $reference) {
                        if (!isset($own[$reference])) {
                            return self::badFile($key);
                        }
                    }
                }
            }

            if (strlen((string) json_encode($kept)) > self::MAX_BYTES) {
                return Response::error('This draft is too large to save', 422, ['reason' => 'draft_too_large']);
            }

            $this->drafts->save($tenantId, $profileId, $formId, $kept, $step);

            return Response::json(['data' => $this->withFiles($tenantId, $profileId, $formId)]);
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

            $this->drafts->delete($tenantId, $profileId, (int) ($params['id'] ?? 0));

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
        $form = $this->forms->find($tenantId, $formId);
        if ($form === null || !FormStatus::acceptsSubmissions((string) ($form['status'] ?? ''))) {
            return null;
        }

        $mayFill = $this->roles->hasPermissionForProfile($profileId, CorePermissions::FORMS_SUBMIT, $tenantId)
            || (MemberFormsApiHandler::openToSignedIn($form) && $this->isActiveMember($tenantId, $profileId));

        return $mayFill ? [$tenantId, $profileId, $formId] : null;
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

        $data = is_array($draft['data']) ? $draft['data'] : [];
        $fileKeys = [];
        foreach ($this->fields->listForForm($tenantId, $formId) as $field) {
            if ($field['field_type'] === FieldType::FILE && array_key_exists((string) $field['field_key'], $data)) {
                $fileKeys[] = (string) $field['field_key'];
            }
        }

        $wanted = [];
        foreach ($fileKeys as $key) {
            $wanted = array_merge($wanted, self::references($data[$key]) ?? []);
        }
        $own = $this->uploads->ownUnclaimed($tenantId, $formId, $profileId, $wanted);

        $files = [];
        foreach ($fileKeys as $key) {
            $value = $data[$key];
            $kept = array_values(array_filter(self::references($value) ?? [], static fn (string $ref): bool => isset($own[$ref])));
            foreach ($kept as $reference) {
                $files[$reference] = ['filename' => $own[$reference]['filename'], 'byte_size' => $own[$reference]['byte_size']];
            }
            if ($kept === []) {
                unset($data[$key]);
            } else {
                $data[$key] = is_array($value) ? $kept : $kept[0];
            }
        }

        $draft['data'] = $data === [] ? new \stdClass() : $data;
        $draft['files'] = $files === [] ? new \stdClass() : $files;

        return $draft;
    }

    /**
     * A `file` answer's references: one string, or a list of them. Empty means no
     * file; null means the answer isn't shaped like one.
     *
     * @return list<string>|null
     */
    private static function references(mixed $value): ?array
    {
        if ($value === null || $value === '') {
            return [];
        }
        if (is_string($value)) {
            return [$value];
        }
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                return null;
            }
            if ($item !== '') {
                $out[] = $item;
            }
        }

        return $out;
    }

    private static function badFile(string $fieldKey): Response
    {
        return Response::error(
            'A file in this draft is not one you attached to this form',
            422,
            ['reason' => 'bad_file_reference', 'field_key' => $fieldKey],
        );
    }

    private function isActiveMember(int $tenantId, int $profileId): bool
    {
        $stmt = $this->db->prepare(
            'SELECT 1 FROM memberships
              WHERE tenant_id = :tenant_id AND profile_id = :profile_id AND status = :status
              LIMIT 1'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':profile_id' => $profileId, ':status' => 'active']);

        return $stmt->fetch(PDO::FETCH_ASSOC) !== false;
    }

    private static function actorProfileId(Request $request): ?int
    {
        $actor = $request->user;

        return is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
            ? $actor->profile_id
            : null;
    }
}
