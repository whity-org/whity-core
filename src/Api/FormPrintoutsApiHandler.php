<?php

declare(strict_types=1);

namespace Whity\Api;

use PDO;
use Whity\Core\Document\Issuing\DocumentIssuing;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Document\Theme\DocumentThemeTokens;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\Form\Print\FormPrintoutService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Form printouts on screen (design 3.4, P1).
 *
 *  - `GET /api/form-submissions/{id}/printout?lang=en|ar`: one response in the
 *    automatic layout, as it would print now. Not stored and not a document:
 *    the stored record is the PDF a route's final step makes, which never
 *    changes.
 *  - `POST /api/document-themes/form-printout-preview`: the Form printouts tab's
 *    live preview (`TplFormPrintStyle`), the workspace's latest response (or
 *    `submissionId`) printed with the unsaved `form` and `letterhead` options in
 *    the body. A free workspace sees the standard layout, as it would print.
 *
 * Each preview is one render against the workspace's render limits.
 *
 * The theme preview prints a REAL response, so it needs `forms:read` on top of
 * the route's `documents:themes` (#2243): without it a person allowed to style
 * documents could read every response, office-only steps and decisions
 * included, by walking `submissionId`.
 */
final class FormPrintoutsApiHandler
{
    public function __construct(
        private readonly PDO $db,
        private readonly FormPrintoutService $printouts,
        private readonly ?FlowDocumentRenderer $renderer,
        private readonly ?MeterService $meters = null,
        /**
         * Whether the caller may read form responses in this workspace
         * (`forms:read`). Null refuses every theme preview: the preview shows a
         * real response, so an unwired check must not read as "allowed".
         *
         * @var (\Closure(Request, int): bool)|null
         */
        private readonly ?\Closure $mayReadResponses = null,
        /**
         * WHIT-1712: whether the caller reads a response only because they were
         * asked for an opinion. Its printout carries what the office recorded,
         * which is not for them.
         *
         * @var (\Closure(Request, int, int): bool)|null
         */
        private readonly ?\Closure $isOnlyReviewer = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function submission(Request $request, array $params): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        if ($this->onlyReviews($request, $tenantId, (int) ($params['id'] ?? 0))) {
            return Response::error('Submission not found', 404);
        }
        $lang = self::query($request)['lang'] ?? null;
        $payload = $this->printouts->payload($tenantId, (int) ($params['id'] ?? 0), [
            'lang' => in_array($lang, ['en', 'ar'], true) ? $lang : null,
        ]);
        if ($payload === null) {
            return Response::error('Submission not found', 404);
        }

        return $this->pdf($tenantId, $payload);
    }

    public function themePreview(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $body = JsonBody::parsed($request);
        $theme = [];
        foreach (['form', 'letterhead', 'accent'] as $key) {
            if (array_key_exists($key, $body)) {
                $theme[$key] = $body[$key];
            }
        }
        $errors = DocumentThemeTokens::errors($theme);
        if ($errors !== []) {
            return Response::error('Some options are not valid', 422, ['errors' => $errors]);
        }
        // #2243: before any response is looked up, so the answer never says
        // whether one exists.
        if ($this->mayReadResponses === null || !($this->mayReadResponses)($request, $tenantId)) {
            return Response::error(
                'The preview prints a real form response, so it needs permission to read form responses',
                403,
                ['required' => 'forms:read']
            );
        }
        $submissionId = is_int($body['submissionId'] ?? null) ? $body['submissionId'] : $this->latestSubmission($request, $tenantId, is_string($body['formKey'] ?? null) ? $body['formKey'] : null);
        if ($submissionId === null) {
            return Response::error('There is no form response to preview yet. Send one form first.', 404);
        }
        if ($this->onlyReviews($request, $tenantId, $submissionId)) {
            return Response::error('Submission not found', 404);
        }
        $lang = $body['lang'] ?? null;
        $payload = $this->printouts->payload($tenantId, $submissionId, [
            'lang' => in_array($lang, ['en', 'ar'], true) ? $lang : null,
            'theme' => DocumentThemeTokens::normalize($theme),
        ]);
        if ($payload === null) {
            return Response::error('Submission not found', 404);
        }

        return $this->pdf($tenantId, $payload);
    }

    /** @param array<string, mixed> $payload */
    private function pdf(int $tenantId, array $payload): Response
    {
        if ($this->renderer === null || !$this->renderer->isEnabled($tenantId)) {
            return Response::error('PDFs are turned off on this workspace', 503);
        }
        $metered = false;
        if ($this->meters !== null) {
            if (!$this->meters->consume($tenantId, DocumentIssuing::RENDER_METERS)->allowed) {
                return Response::error('The document render limit has been reached', 429);
            }
            $metered = true;
        }
        try {
            $pdf = $this->renderer->render($tenantId, $payload)->bytes;
        } catch (DocumentRenderRejectedException $e) {
            $this->refund($tenantId, $metered);

            return Response::error($e->clientMessage, 422);
        } catch (RenderServiceUnavailableException $e) {
            $this->refund($tenantId, $metered);
            error_log('[FormPrintoutsApiHandler] render failed: ' . $e->getMessage());

            return Response::error($this->renderer->failureReason($tenantId), 503);
        }

        return new Response(200, $pdf, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="printout.pdf"',
            'Cache-Control' => 'no-store',
        ]);
    }

    /** WHIT-1712: asked only for an opinion on it, so what the office recorded is not for them. */
    private function onlyReviews(Request $request, int $tenantId, int $submissionId): bool
    {
        return $this->isOnlyReviewer !== null && ($this->isOnlyReviewer)($request, $tenantId, $submissionId);
    }

    /** How many responses the preview looks through for one the caller may see. */
    private const LOOKED_AT = 200;

    /** The newest response the caller may see printed. */
    private function latestSubmission(Request $request, int $tenantId, ?string $formKey = null): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT id FROM form_submissions WHERE tenant_id = :tenant_id AND withdrawn_at IS NULL AND id < CAST(:before AS BIGINT)'
            . ($formKey === null ? '' : ' AND form_id = (SELECT id FROM forms WHERE tenant_id = :form_tenant AND form_key = :form_key)')
            . ' ORDER BY id DESC LIMIT 1'
        );
        $before = PHP_INT_MAX;
        for ($i = 0; $i < self::LOOKED_AT; $i++) {
            $stmt->execute([':tenant_id' => $tenantId, ':before' => $before] + ($formKey === null ? [] : [':form_tenant' => $tenantId, ':form_key' => $formKey]));
            $id = $stmt->fetchColumn();
            if ($id === false) {
                return null;
            }
            $before = (int) $id;
            if (!$this->onlyReviews($request, $tenantId, $before)) {
                return $before;
            }
        }

        return null;
    }

    private function refund(int $tenantId, bool $metered): void
    {
        if ($metered && $this->meters !== null) {
            $this->meters->refund($tenantId, DocumentIssuing::RENDER_METERS);
        }
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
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
}
