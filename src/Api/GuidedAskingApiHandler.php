<?php

declare(strict_types=1);

namespace Whity\Api;

use InvalidArgumentException;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\Opinion\RouteOpinions;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\RouteTemplate\GuidedAsking;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Asking reviewers on the easy review pages (WHIT-1863).
 *
 *   GET  /api/v1/routes/{routeId}/ask?days=7                         whom, and the email they get
 *   POST /api/v1/routes/{routeId}/ask/invitations/{id}/remind        send an invitation again
 *
 *   GET  /api/v1/me/reviews/ask                                      which applications they can ask about together
 *   GET  /api/v1/me/reviews/ask/people?routes=5,6&days=7             whom, and the one email each gets
 *   POST /api/v1/me/reviews/ask                                      ask about all of them (WHIT-2173)
 *   POST /api/v1/me/reviews/ask/take-back                            take those requests back
 *
 * Session-gated: holding a stage that asks for opinions is what allows it.
 * Everybody else gets a 404, also where the easy pages are off.
 */
final class GuidedAskingApiHandler
{
    public function __construct(
        private readonly GuidedAsking $asking,
        private readonly InvitationsApiHandler $invitations,
        private readonly RoleChecker $roles,
        private readonly GuidedReviewList $reviews,
        private readonly RouteOpinions $opinions,
    ) {
    }

    /** @param array<string, string> $params */
    public function page(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $days = self::query($request)['days'] ?? null;
            if ($days !== null && (!is_string($days) || preg_match('/^\d{1,3}$/', $days) !== 1)) {
                return Response::error("'days' must be a whole number", 422);
            }
            try {
                $page = $this->asking->page(
                    $tenantId,
                    $callerId,
                    (int) ($params['routeId'] ?? 0),
                    $days === null ? null : (int) $days,
                    McpCallerScope::permits(McpCallerScope::active(), CorePermissions::USERS_READ, true)
                        && $this->roles->hasPermissionForProfile($callerId, CorePermissions::USERS_READ, $tenantId),
                );
            } catch (InvalidArgumentException) {
                return Response::error("'days' must be from 1 to " . RouteStepOpinions::MAX_DAYS . '.', 422, ['code' => 'answer_days', 'limit' => RouteStepOpinions::MAX_DAYS]);
            }

            return $page === null ? Response::error('Not found', 404) : Response::json(['data' => $page]);
        });
    }

    /** @param array<string, string> $params */
    public function remind(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($params): Response {
            $id = (int) ($params['id'] ?? 0);

            if (!$this->asking->mayRemind($tenantId, $callerId, (int) ($params['routeId'] ?? 0), $id)) {
                return Response::error('Not found', 404);
            }
            if (!$this->invitations->canEmail()) {
                return Response::error('This workspace can\'t send emails right now, so nothing was sent. Tell an administrator.', 409, ['code' => 'email_off']);
            }

            return $this->asking->claimReminder($tenantId, $id)
                ? $this->invitations->remind($tenantId, $callerId, $id)
                : Response::error('They were already sent an email today. Try again tomorrow.', 409, ['code' => 'reminded_today']);
        });
    }

    /** @param array<string, string> $params */
    public function several(Request $request, array $params): Response
    {
        return $this->with($request, fn (int $tenantId, int $callerId): Response => Response::json([
            'data' => $this->asking->several($tenantId, $callerId, $this->reviews->forPerson($tenantId, $callerId)),
        ]));
    }

    /** @param array<string, string> $params */
    public function severalPeople(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request): Response {
            $query = self::query($request);
            $days = $query['days'] ?? null;
            if ($days !== null && (!is_string($days) || preg_match('/^\d{1,3}$/', $days) !== 1)) {
                return Response::error("'days' must be a whole number", 422);
            }
            $routes = $query['routes'] ?? null;
            if (!is_string($routes) || preg_match('/^\d{1,18}(,\d{1,18})*$/', $routes) !== 1) {
                return Response::error("'routes' must be numbers with a comma between them", 422);
            }
            $ids = array_values(array_unique(array_map(intval(...), explode(',', $routes))));
            if (count($ids) > RouteOpinions::MAX_APPLICATIONS) {
                return Response::error('Choose at most ' . RouteOpinions::MAX_APPLICATIONS . ' applications at once.', 422, ['code' => 'fewer_applications', 'limit' => RouteOpinions::MAX_APPLICATIONS]);
            }
            try {
                return Response::json(['data' => $this->asking->severalPeople($tenantId, $callerId, $ids, $days === null ? null : (int) $days)]);
            } catch (InvalidArgumentException) {
                return Response::error("'days' must be from 1 to " . RouteStepOpinions::MAX_DAYS . '.', 422, ['code' => 'answer_days', 'limit' => RouteStepOpinions::MAX_DAYS]);
            }
        });
    }

    /** @param array<string, string> $params */
    public function askSeveral(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request): Response {
            $body = JsonBody::parsed($request);
            $routes = self::numbers($body['routes'] ?? null);
            $reviewers = self::numbers($body['reviewers'] ?? null);
            if ($routes === null || $reviewers === null) {
                return Response::error("'routes' and 'reviewers' must be lists of whole numbers", 422);
            }
            $days = $body['days'] ?? null;
            $message = $body['message'] ?? null;
            if (!is_int($days) || ($message !== null && !is_string($message))) {
                return Response::error("'days' must be a whole number, and 'message' text", 422);
            }
            try {
                return Response::json(['data' => $this->opinions->askSeveral($tenantId, $callerId, $routes, $reviewers, $days, $message)]);
            } catch (RoutingRejectedException $e) {
                return RoutingPresenter::refused($e);
            }
        });
    }

    /** @param array<string, string> $params */
    public function takeBack(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request): Response {
            $ids = self::numbers(JsonBody::parsed($request)['opinions'] ?? null);
            if ($ids === null || $ids === [] || count($ids) > RouteOpinions::MAX_APPLICATIONS * RouteOpinions::MAX_AT_ONCE) {
                return Response::error("'opinions' must be a list of whole numbers", 422);
            }

            return Response::json(['data' => $this->opinions->cancelSeveral($tenantId, $callerId, $ids)]);
        });
    }

    /** @return list<int>|null */
    private static function numbers(mixed $value): ?array
    {
        if (!is_array($value) || !array_is_list($value)) {
            return null;
        }
        $out = [];
        foreach ($value as $one) {
            if (!is_int($one)) {
                return null;
            }
            $out[] = $one;
        }

        return $out;
    }

    /** @return array<mixed> */
    private static function query(Request $request): array
    {
        $query = $_GET;
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            $query = $parsed + $query;
        }

        return $query;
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
