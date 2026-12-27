<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\RouteTemplate\GuidedDecision;
use Whity\Core\Document\RouteTemplate\GuidedReviewEmail;
use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Document\RouteTemplate\GuidedSendBack;
use Whity\Core\Document\RouteTemplate\ReviewSettled;
use Whity\Core\Document\RouteTemplate\RouteCertificates;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RoutingPresenter;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\JsonBody;

/**
 * The applications waiting for the caller on the easy review pages (WHIT-1858).
 *
 *   GET /api/v1/me/reviews
 *   GET /api/v1/me/reviews/all              every application that reached them, and who has it now (WHIT-2156)
 *   GET /api/v1/routes/{routeId}/settled    how many notes it has, and what became of each (WHIT-2156)
 *   GET /api/v1/routes/{routeId}/pass-on    who gets it next, and the email they get (WHIT-1859)
 *   GET /api/v1/routes/{routeId}/send-back  the email the applicant gets (WHIT-1865)
 *   GET /api/v1/routes/{routeId}/decide     what approving and refusing send (WHIT-1866)
 *   GET /api/v1/routes/{routeId}/certificate   the certificate somebody signs by hand
 *   POST /api/v1/routes/{routeId}/certificate  it is signed: tell the applicant where to collect it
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
        private readonly GuidedDecision $decision,
        private readonly RouteCertificates $certificates,
        private readonly ?ReviewSettled $settled = null,
        private readonly ?RouteRecipientRepository $recipients = null,
    ) {
    }

    public function mine(Request $request): Response
    {
        $caller = self::caller($request);

        return $caller === null
            ? Response::error('Authentication required', 401)
            : Response::json(['data' => $this->list->forPerson(...$caller)]);
    }

    public function all(Request $request): Response
    {
        $caller = self::caller($request);

        return $caller === null
            ? Response::error('Authentication required', 401)
            : Response::json(['data' => $this->list->all(...$caller)]);
    }

    /**
     * For whoever holds or held a stage of it, themselves or for somebody away.
     * A reviewer who was asked for an opinion, and the applicant, get a 404.
     *
     * @param array<string, string> $params
     */
    public function settled(Request $request, array $params): Response
    {
        $caller = self::caller($request);
        if ($caller === null) {
            return Response::error('Authentication required', 401);
        }
        [$tenantId, $callerId] = $caller;
        $routeId = (int) ($params['routeId'] ?? 0);
        $route = $this->email->route($tenantId, $routeId);
        if ($route === null || $this->settled === null || $this->recipients === null
            || (!$this->recipients->hasStepItemOnRoute($tenantId, $routeId, $callerId) && $this->recipients->coveredItems($tenantId, $routeId, $callerId) === [])) {
            return Response::error('Route not found', 404);
        }

        return Response::json(['data' => $this->settled->of($tenantId, $routeId, (int) $route['subject_id'], $callerId)]);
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

    /**
     * For whoever decides on it. A 404 for everybody else, and wherever the
     * easy pages are off.
     *
     * @param array<string, string> $params
     */
    public function decide(Request $request, array $params): Response
    {
        $caller = self::caller($request);
        if ($caller === null) {
            return Response::error('Authentication required', 401);
        }
        $preview = $this->decision->preview($this->router, $caller[0], $caller[1], (int) ($params['routeId'] ?? 0));

        return $preview === null ? Response::error('Route not found', 404) : Response::json(['data' => $preview]);
    }

    /** @param array<string, string> $params */
    public function certificate(Request $request, array $params): Response
    {
        $caller = self::caller($request);
        if ($caller === null) {
            return Response::error('Authentication required', 401);
        }
        $page = $this->certificates->page($caller[0], $caller[1], (int) ($params['routeId'] ?? 0));

        return $page === null ? Response::error('Route not found', 404) : Response::json(['data' => $page]);
    }

    /** @param array<string, string> $params */
    public function certificateReady(Request $request, array $params): Response
    {
        $caller = self::caller($request);
        if ($caller === null) {
            return Response::error('Authentication required', 401);
        }
        [$tenantId, $callerId] = $caller;
        $routeId = (int) ($params['routeId'] ?? 0);
        $body = JsonBody::parsed($request);
        $place = is_string($body['place'] ?? null) ? trim($body['place']) : '';
        if ($place === '' || mb_strlen($place) > RouteCertificates::MAX_PLACE) {
            return Response::error('Say where the certificate can be collected, in ' . RouteCertificates::MAX_PLACE . ' characters or fewer.', 422);
        }
        $seen = $body['seen'] ?? null;
        if ($seen !== null && !is_int($seen)) {
            return Response::error("'seen' must be a whole number", 422);
        }
        try {
            $done = $this->certificates->tell($tenantId, $callerId, $routeId, $place, $seen);
        } catch (RoutingRejectedException $e) {
            return RoutingPresenter::refused($e);
        }
        if ($done === null) {
            return Response::error('Route not found', 404);
        }
        if (!$done['told']) {
            $by = $this->certificates->page($tenantId, $callerId, $routeId)['told']['by'] ?? null;

            return Response::error($by === null ? 'The applicant was already told.' : "The applicant was already told by {$by}.", 409);
        }

        return Response::json(['data' => ['emailed' => $done['emailed']]]);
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
