<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\Issuing\DocumentIssuing;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\Response;

/**
 * A PDF made for one person on the spot, and stored nowhere. Each is one render
 * against the workspace's limits, given back when no PDF came of it.
 */
final class PdfResponse
{
    public function __construct(
        private readonly ?FlowDocumentRenderer $renderer,
        private readonly ?MeterService $meters = null,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function of(int $tenantId, array $payload, string $filename): Response
    {
        if ($this->renderer === null || !$this->renderer->isEnabled($tenantId)) {
            return Response::error('PDFs are turned off on this workspace', 503);
        }
        if ($this->meters !== null && !$this->meters->consume($tenantId, DocumentIssuing::RENDER_METERS)->allowed) {
            return Response::error('The document render limit has been reached', 429);
        }
        try {
            $pdf = $this->renderer->render($tenantId, $payload)->bytes;
        } catch (DocumentRenderRejectedException $e) {
            $this->meters?->refund($tenantId, DocumentIssuing::RENDER_METERS);

            return Response::error($e->clientMessage, 422);
        } catch (RenderServiceUnavailableException $e) {
            $this->meters?->refund($tenantId, DocumentIssuing::RENDER_METERS);
            error_log('[PdfResponse] render failed: ' . $e->getMessage());

            return Response::error($this->renderer->failureReason($tenantId), 503);
        }

        return new Response(200, $pdf, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
