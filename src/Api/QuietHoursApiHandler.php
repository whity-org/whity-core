<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Notification\QuietHours;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;

/**
 * When the caller's devices stay quiet (WHIT-1499), in every workspace:
 *
 *   GET /api/me/quiet-hours
 *   PUT /api/me/quiet-hours
 *
 * Session-gated and self-scoped: a person sets only their own.
 */
final class QuietHoursApiHandler
{
    public function __construct(private readonly QuietHours $hours)
    {
    }

    public function show(Request $request): Response
    {
        $profileId = self::caller($request);

        return $profileId === null ? Response::error('Unauthenticated', 401) : Response::json(['data' => $this->hours->of($profileId)]);
    }

    public function save(Request $request): Response
    {
        $profileId = self::caller($request);
        if ($profileId === null) {
            return Response::error('Unauthenticated', 401);
        }
        $saved = $this->hours->save($profileId, JsonBody::parsed($request));

        return $saved === null
            ? Response::error('Choose a start and an end time, your days off and your time zone.', 422)
            : Response::json(['data' => $saved]);
    }

    private static function caller(Request $request): ?int
    {
        $user = $request->user;

        return is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;
    }
}
