<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\Issuing\DocumentIssuing;
use Whity\Core\Document\Print\ScreenSnapshotPrinter;
use Whity\Core\Document\Render\DocumentRenderRejectedException;
use Whity\Core\Document\Render\FlowDocumentRenderer;
use Whity\Core\Document\Render\RenderServiceUnavailableException;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * `POST /api/screens/{featureId}/print` (#2864): a blocks screen as a dated
 * PDF snapshot, "what the board looked like on 18 December".
 *
 * WHO MAY PRINT WHAT
 * ------------------
 * The route needs only a signed-in person; the screen itself is the gate. It
 * is looked up in the features the frontend-features endpoint serves THIS
 * caller, which already applies the screen's `requiredPermission` and the
 * plugin's state, so a screen the person cannot open is a 404 here exactly as
 * it is in the app, and a screen whose plugin opted out (`printable: false`)
 * is refused before anything is rendered.
 *
 * The content is what the person's screen showed, fetched with their own
 * session (see {@see ScreenSnapshotPrinter} for why the server does not fetch
 * it again). Who made it, when, and in which workspace come from the session
 * and the server's clock, never from the request.
 *
 * Each print is one render against the workspace's render limits, like every
 * other PDF. Nothing is stored: the PDF goes back to the person who asked.
 */
final class ScreenPrintApiHandler
{
    /**
     * @param \Closure(Request): list<array<string, mixed>> $visibleFeatures the features this caller may open
     * @param \Closure(int, int): string $personName the caller's name, by profile and workspace
     * @param \Closure(int): string $workspaceName
     * @param \Closure(int): \DateTimeZone $timeZone the workspace's time zone
     * @param \Closure(): \DateTimeImmutable|null $clock
     * @param \Closure(int, array<string, mixed>): array<string, mixed>|null $frame the workspace's official page frame, when its theme has one (WHIT-1708)
     */
    public function __construct(
        private readonly \Closure $visibleFeatures,
        private readonly ScreenSnapshotPrinter $printer,
        private readonly ?FlowDocumentRenderer $renderer,
        private readonly \Closure $personName,
        private readonly \Closure $workspaceName,
        private readonly \Closure $timeZone,
        private readonly ?MeterService $meters = null,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $frame = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function print(Request $request, array $params): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null) {
            return Response::error('Tenant context is required', 403);
        }
        $user = $request->user;
        $profileId = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
        if ($profileId === null) {
            return Response::error('Authentication required', 403);
        }

        $featureId = (string) ($params['featureId'] ?? '');
        $feature = null;
        foreach (($this->visibleFeatures)($request) as $candidate) {
            if (($candidate['id'] ?? null) === $featureId) {
                $feature = $candidate;
                break;
            }
        }
        if ($feature === null || ($feature['screen'] ?? null) !== 'blocks') {
            return Response::error('Screen not found', 404);
        }
        $print = is_array($feature['print'] ?? null) ? $feature['print'] : [];
        if (($print['printable'] ?? true) === false) {
            return Response::error('This screen can’t be printed', 422);
        }

        $body = JsonBody::parsed($request);
        $errors = $this->printer->errors($body);
        if ($errors !== []) {
            return Response::error('The screen could not be printed as sent', 422, ['errors' => $errors]);
        }

        if ($this->renderer === null || !$this->renderer->isEnabled($tenantId)) {
            $reason = $this->renderer?->unavailableReason($tenantId) ?? 'PDFs are turned off on this workspace';

            return Response::error($reason, 503);
        }

        $madeAt = ($this->clock !== null ? ($this->clock)() : new \DateTimeImmutable('now'))
            ->setTimezone(($this->timeZone)($tenantId));
        $payload = $this->printer->payload($body, [
            'title' => (string) ($feature['label'] ?? ''),
            'madeBy' => ($this->personName)($profileId, $tenantId),
            'madeAt' => $madeAt,
            'workspace' => ($this->workspaceName)($tenantId),
            'orientation' => (string) ($print['orientation'] ?? 'portrait'),
        ]);
        if ($this->frame !== null) {
            $payload = ($this->frame)($tenantId, $payload);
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
            \Whity\Core\Log\ScrubbedErrorLog::failure('[ScreenPrintApiHandler] render failed', $e);

            return Response::error($this->renderer->failureReason($tenantId), 503);
        }

        $file = ScreenSnapshotPrinter::fileName($featureId, $madeAt);

        return new Response(200, $pdf, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $file . '"',
            'Cache-Control' => 'no-store',
        ]);
    }

    private function refund(int $tenantId, bool $metered): void
    {
        if ($metered && $this->meters !== null) {
            $this->meters->refund($tenantId, DocumentIssuing::RENDER_METERS);
        }
    }
}
