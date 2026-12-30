<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\Issuing\DocumentIssuing;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Document\Render\PageImagesInterface;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\Response;

/**
 * A PDF made for one person on the spot, and stored nowhere. Each is one render
 * against the workspace's limits, given back when no PDF came of it. Something
 * nobody should print goes out as {@see self::pictures()} instead.
 */
final class PdfResponse
{
    /** Sharp enough to read on a screen, and small enough to send. */
    private const SCREEN_DPI = 144;

    public function __construct(
        private readonly ?FlowDocumentRenderer $renderer,
        private readonly ?MeterService $meters = null,
        private readonly ?PageImagesInterface $images = null,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public function of(int $tenantId, array $payload, string $filename): Response
    {
        return $this->make($tenantId, $payload, static fn (string $pdf): Response => new Response(200, $pdf, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control' => 'no-store',
        ]));
    }

    /**
     * The same pages as pictures for the page to draw: no PDF leaves the server.
     *
     * @param array<string, mixed> $payload
     */
    public function pictures(int $tenantId, array $payload): Response
    {
        return $this->make($tenantId, $payload, function (string $pdf): Response {
            $images = $this->images?->pageImages($pdf, self::SCREEN_DPI, false);
            if ($images === null) {
                throw new RenderServiceUnavailableException('This render service makes no pictures of pages');
            }

            return new Response(200, (string) json_encode(['data' => ['pages' => array_map(base64_encode(...), $images->pages())]]), [
                'Content-Type' => 'application/json',
                'Cache-Control' => 'no-store',
            ]);
        });
    }

    /**
     * @param array<string, mixed>       $payload
     * @param \Closure(string): Response $answer
     */
    private function make(int $tenantId, array $payload, \Closure $answer): Response
    {
        if ($this->renderer === null || !$this->renderer->isEnabled($tenantId)) {
            return Response::error('PDFs are turned off on this workspace', 503);
        }
        if ($this->meters !== null && !$this->meters->consume($tenantId, DocumentIssuing::RENDER_METERS)->allowed) {
            return Response::error('The document render limit has been reached', 429);
        }
        try {
            return $answer($this->renderer->render($tenantId, $payload)->bytes);
        } catch (DocumentRenderRejectedException $e) {
            $this->meters?->refund($tenantId, DocumentIssuing::RENDER_METERS);

            return Response::error($e->clientMessage, 422);
        } catch (RenderServiceUnavailableException $e) {
            $this->meters?->refund($tenantId, DocumentIssuing::RENDER_METERS);
            error_log('[PdfResponse] render failed: ' . $e->getMessage());

            return Response::error($this->renderer->failureReason($tenantId), 503);
        }
    }
}
