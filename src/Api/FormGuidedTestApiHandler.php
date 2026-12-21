<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Form\FormFieldRepository;
use Whity\Core\Form\FormFillAccess;
use Whity\Core\Form\FormRenderer;
use Whity\Core\Form\FormRepository;
use Whity\Core\Form\GuidedMode;
use Whity\Core\Form\GuidedResults;
use Whity\Core\Form\GuidedRunReport;
use Whity\Core\Form\GuidedRuns;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The guided way as a test on one form (WHIT-1707): a signed-in person's own version
 * and progress, and what the test shows. {@see PublicFormsApiHandler::guidedTest()}
 * is the first for somebody with no account.
 */
final class FormGuidedTestApiHandler
{
    private readonly FormFillAccess $access;

    public function __construct(
        \PDO $db,
        private readonly FormRepository $forms,
        private readonly FormFieldRepository $fields,
        private readonly GuidedRuns $runs,
        private readonly RoleChecker $roles,
        private readonly ?SettingsService $settings = null,
    ) {
        $this->access = new FormFillAccess($db, $forms, $roles);
    }

    /**
     * POST /api/v1/me/forms/{id}/guided-test — which version this person fills in, and
     * what happened since the page last said. No permission, like their draft: the row
     * is theirs alone, and the handler checks they may fill in the form.
     *
     * Somebody who already has unsent answers keeps the normal form and isn't counted,
     * and neither is somebody who manages forms here or is changing something they sent.
     *
     * @param array<string, string> $params
     */
    public function report(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            $profileId = is_object($request->user) && is_int($request->user->profile_id ?? null)
                ? $request->user->profile_id
                : null;
            $form = $tenantId === null || $profileId === null
                ? null
                : $this->access->form($tenantId, $profileId, (int) ($params['id'] ?? 0));
            if ($tenantId === null || $profileId === null || $form === null) {
                return Response::error('Form not found', 404);
            }
            if (GuidedMode::modeFor($this->settings, $form) !== GuidedMode::TEST) {
                return Response::json(['data' => ['version' => null]]);
            }

            $report = GuidedRunReport::from(JsonBody::parsed($request));
            if (is_string($report)) {
                return Response::error($report, 422);
            }

            $formId = (int) $form['id'];
            $run = $this->runs->find($tenantId, $formId, $profileId, null)
                ?? $this->runs->open($form, $profileId, null, $this->excluded($tenantId, $formId, $profileId, $report));

            return Response::json(['data' => ['version' => $report->apply($this->runs, $run, $this->sections($form))]]);
        } catch (\Exception $e) {
            ScrubbedErrorLog::failure('[FormGuidedTestApiHandler] report failed', $e);

            return Response::error('Failed to record progress on the form', 500);
        }
    }

    /**
     * GET /api/v1/forms/{id}/guided-test — both versions side by side (`forms:read`).
     *
     * @param array<string, string> $params
     */
    public function results(Request $request, array $params): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Tenant context is required', 403);
            }
            $form = $this->forms->find($tenantId, (int) ($params['id'] ?? 0));
            if ($form === null) {
                return Response::error('Form not found', 404);
            }

            return Response::json(['data' => [
                'mode' => GuidedMode::modeFor($this->settings, $form),
                'share' => $form['guided_share'],
            ] + GuidedResults::of(
                $this->runs->listForForm($tenantId, (int) $form['id']),
                $this->sections($form),
                $this->runs->now(),
            )]);
        } catch (\Exception $e) {
            ScrubbedErrorLog::failure('[FormGuidedTestApiHandler] results failed', $e);

            return Response::error('Failed to read the test results', 500);
        }
    }

    private function excluded(int $tenantId, int $formId, int $profileId, GuidedRunReport $report): ?string
    {
        if ($report->editing) {
            return GuidedRuns::EXCLUDED_EDIT;
        }
        if ($this->runs->hasDraft($tenantId, $formId, $profileId)) {
            return GuidedRuns::EXCLUDED_DRAFT;
        }

        return $this->roles->hasPermissionForProfile($profileId, CorePermissions::FORMS_MANAGE, $tenantId)
            ? GuidedRuns::EXCLUDED_STAFF
            : null;
    }

    /**
     * @param array<string, mixed> $form
     * @return list<array{key: ?string, field_keys: list<string>, title: array<string, string>|null, description: array<string, string>|null}>
     */
    private function sections(array $form): array
    {
        return FormRenderer::sectionsOf(
            $this->fields->listForForm((int) $form['tenant_id'], (int) $form['id']),
            FormRenderer::sectionMeta($form),
        );
    }
}
