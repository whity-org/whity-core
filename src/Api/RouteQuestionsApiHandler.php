<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\Question\RouteQuestions;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * Asking the applicant about one of their answers (WHIT-2156).
 *
 *   GET  /api/v1/routes/{routeId}/questions       both sides read them here
 *   POST /api/v1/routes/{routeId}/questions       {"field": "...", "text": "..."}
 *   POST /api/v1/route-questions/{id}/messages    {"text": "..."}, from either side
 *   POST /api/v1/route-questions/{id}/close       it is answered
 *
 * Session-gated: holding a review stage lets a person ask, having applied lets
 * a person answer, and everybody else gets a 404.
 */
final class RouteQuestionsApiHandler
{
    public function __construct(private readonly RouteQuestions $questions)
    {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($params): Response {
            $page = $this->questions->page($tenantId, $callerId, (int) ($params['routeId'] ?? 0));

            return $page === null ? Response::error('Not found', 404) : Response::json(['data' => $page]);
        });
    }

    /** @param array<string, string> $params */
    public function ask(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $body = JsonBody::parsed($request);
            $field = $body['field'] ?? null;
            $text = $body['text'] ?? null;
            if (!is_string($field) || $field === '' || !is_string($text)) {
                return Response::error("'field' and 'text' are required", 422);
            }

            return self::done($this->questions->ask($tenantId, $callerId, (int) ($params['routeId'] ?? 0), $field, $text));
        });
    }

    /** @param array<string, string> $params */
    public function write(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $text = JsonBody::parsed($request)['text'] ?? null;

            return is_string($text)
                ? self::done($this->questions->write($tenantId, $callerId, (int) ($params['id'] ?? 0), $text))
                : Response::error("'text' is required", 422);
        });
    }

    /** @param array<string, string> $params */
    public function close(Request $request, array $params): Response
    {
        return $this->with($request, fn (int $tenantId, int $callerId): Response => self::done($this->questions->close($tenantId, $callerId, (int) ($params['id'] ?? 0))));
    }

    private static function done(bool $done): Response
    {
        return $done ? Response::json(['data' => ['ok' => true]]) : Response::error('Not found', 404);
    }

    /** @param \Closure(int, int): Response $answer */
    private function with(Request $request, \Closure $answer): Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $callerId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $callerId === null) {
            return Response::error('Authentication required', 401);
        }
        try {
            return $answer($tenantId, $callerId);
        } catch (RoutingRejectedException $e) {
            return RoutingPresenter::refused($e);
        }
    }
}
