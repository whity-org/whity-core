<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * The applications waiting for the caller on the easy review pages (WHIT-1858).
 *
 *   GET /api/v1/me/reviews
 *   GET /api/v1/routes/{routeId}/pass-on    who gets it next, and the email they get (WHIT-1859)
 *   GET /api/v1/routes/{routeId}/send-back  the email the applicant gets (WHIT-1865)
 *
 * Session-gated: a person reads only what they hold, or hold for somebody away.
 * Empty until an admin turns the pages on for a route template.
 */
final class GuidedReviewsApiHandler
{
    public function __construct(
        private readonly GuidedReviewList $list,
        private readonly GuidedReviewEmail $email,
        private readonly DocumentRouter $router,
        private readonly GuidedSendBack $sendBack,
    ) {
    }

    public function mine(Request $request): Response
    {
        $caller = self::caller($request);

        return $caller === null
            ? Response::error('Authentication required', 401)
            : Response::json(['data' => $this->list->forPerson(...$caller)]);
    }

    /**
     * For whoever holds a stage of it that is passed on. A 404 for everybody
     * else, and wherever the easy pages are off.
     *
     * @param array<string, string> $params
     */
    public function passOn(Request $request, array $params): Response
    {
        $caller = self::caller($request);
        if ($caller === null) {
            return Response::error('Authentication required', 401);
        }
        $preview = $this->email->preview($this->router, $caller[0], $caller[1], (int) ($params['routeId'] ?? 0));

        return $preview === null ? Response::error('Route not found', 404) : Response::json(['data' => $preview]);
    }

    /**
     * For whoever holds a stage of it that may send it back. A 404 for
     * everybody else, and wherever the easy pages are off.
     *
     * @param array<string, string> $params
     */
    public function sendBack(Request $request, array $params): Response
    {
        $caller = self::caller($request);
        if ($caller === null) {
            return Response::error('Authentication required', 401);
        }
        $preview = $this->sendBack->preview($caller[0], $caller[1], (int) ($params['routeId'] ?? 0));

        return $preview === null ? Response::error('Route not found', 404) : Response::json(['data' => $preview]);
    }

    /** @return array{int, int}|null the workspace and the person */
    private static function caller(Request $request): ?array
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $callerId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;

        return $tenantId === null || $callerId === null ? null : [$tenantId, $callerId];
    }
}
