<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Document\RouteTemplate\GuidedReviewList;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * The applications waiting for the caller on the easy review pages (WHIT-1858).
 *
 *   GET /api/v1/me/reviews
 *
 * Session-gated: a person reads only what they hold, or hold for somebody away.
 * Empty until an admin turns the pages on for a route template.
 */
final class GuidedReviewsApiHandler
{
    public function __construct(private readonly GuidedReviewList $list)
    {
    }

    public function mine(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $callerId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $callerId === null) {
            return Response::error('Authentication required', 401);
        }

        return Response::json(['data' => $this->list->forPerson($tenantId, $callerId)]);
    }
}
