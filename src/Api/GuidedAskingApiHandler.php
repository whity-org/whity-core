<?php

declare(strict_types=1);

namespace Whity\Api;

use InvalidArgumentException;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\Routing\RouteStepOpinions;
use Whity\Core\Document\RouteTemplate\GuidedAsking;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * Asking reviewers on the easy review pages (WHIT-1863).
 *
 *   GET  /api/v1/routes/{routeId}/ask?days=7                         whom, and the email they get
 *   POST /api/v1/routes/{routeId}/ask/invitations/{id}/remind        send an invitation again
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
    ) {
    }

    /** @param array<string, string> $params */
    public function page(Request $request, array $params): Response
    {
        return $this->with($request, function (int $tenantId, int $callerId) use ($request, $params): Response {
            $query = $_GET;
            $qs = parse_url($request->getPath(), PHP_URL_QUERY);
            if (is_string($qs) && $qs !== '') {
                parse_str($qs, $parsed);
                $query = $parsed + $query;
            }
            $days = $query['days'] ?? null;
            if ($days !== null && (!is_string($days) || preg_match('/^\d{1,3}$/', $days) !== 1)) {
                return Response::error("'days' must be a whole number", 422);
            }
            try {
                $page = $this->asking->page(
                    $tenantId,
                    $callerId,
                    (int) ($params['routeId'] ?? 0),
                    $days === null ? null : (int) $days,
                    $this->roles->hasPermissionForProfile($callerId, CorePermissions::USERS_READ, $tenantId),
                );
            } catch (InvalidArgumentException) {
                return Response::error("'days' must be from 1 to " . RouteStepOpinions::MAX_DAYS . '.', 422);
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
                return Response::error('This workspace can\'t send emails right now, so nothing was sent. Tell an administrator.', 409);
            }

            return $this->asking->claimReminder($tenantId, $id)
                ? $this->invitations->remind($tenantId, $callerId, $id)
                : Response::error('They were already sent an email today. Try again tomorrow.', 409);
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
