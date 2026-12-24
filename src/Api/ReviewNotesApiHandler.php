<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\RouteTemplate\ReviewNotes;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The caller's own notes beside the answers of an application they review on the
 * easy pages (WHIT-1862).
 *
 *   GET /api/v1/routes/{routeId}/notes
 *   PUT /api/v1/routes/{routeId}/notes      {"field": "...", "text": "..."}
 *
 * Session-gated: nobody reads or writes anybody else's. A 404 for a person with
 * nothing to review there, and wherever the easy pages are off.
 */
final class ReviewNotesApiHandler
{
    public function __construct(private readonly ReviewNotes $notes)
    {
    }

    /** @param array<string, string> $params */
    public function mine(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($params): Response {
            $notes = $this->notes->mine($tenantId, $callerId, (int) ($params['routeId'] ?? 0));

            return $notes === null ? Response::error('Not found', 404) : Response::json(['data' => ['notes' => (object) $notes]]);
        });
    }

    /** @param array<string, string> $params */
    public function write(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $field = $body['field'] ?? null;
            $text = $body['text'] ?? null;
            if (!is_string($field) || $field === '' || !is_string($text)) {
                return Response::error("'field' and 'text' are required", 422);
            }
            if (mb_strlen(trim($text)) > ReviewNotes::MAX) {
                return Response::error('A note can have at most ' . ReviewNotes::MAX . ' characters.', 422);
            }

            return $this->notes->write($tenantId, $callerId, (int) ($params['routeId'] ?? 0), $field, $text)
                ? Response::json(['data' => ['ok' => true]])
                : Response::error('Not found', 404);
        });
    }

    /** @param \Closure(int, int): Response $answer */
    private function with(Request $request, \Closure $answer): Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $callerId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;

        return $tenantId === null || $callerId === null ? Response::error('Authentication required', 401) : $answer($tenantId, $callerId);
    }
}
