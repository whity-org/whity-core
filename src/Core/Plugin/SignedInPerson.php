<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditContext;
use Whity\Sdk\Http\Request;

/**
 * The person who asks for something themself, for what a plugin may only do once
 * that person let it (their calendar, SDK 1.282; their documents, SDK 1.282).
 *
 * Who it is comes from core's own record of who is acting, and the request must
 * say the same: a job, an AI app, an API key or a name a plugin passes can't
 * stand in for them.
 */
final class SignedInPerson
{
    private function __construct()
    {
    }

    /** @return int|null their profile, or null when nobody signed in asks for themself */
    public static function of(Request $request): ?int
    {
        $actor = AuditContext::getActor();
        $profileId = (int) ($request->user->profile_id ?? 0);
        $themself = $profileId > 0 && $actor->kind === Actor::PERSON && $actor->profileId === $profileId && AuditContext::getJob() === null
            && $request->getActorKind() === Request::ACTOR_PERSON && !$request->isAgent()
            && !in_array($request->user->type ?? null, ['api_key', 'mcp'], true) && ActiveApiKey::current() === null;

        return $themself ? $profileId : null;
    }
}
