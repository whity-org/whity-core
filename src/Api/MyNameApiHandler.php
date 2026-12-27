<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\TenantConfinement;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\ChosenName;
use Whity\Core\Request;
use Whity\Core\Response;

/**
 * What I want to be called (WHIT-1980).
 *
 *   PUT /api/v1/me/name  {name: "…"} sets it; {skip: true} leaves it and is not asked again
 *
 * Strictly the caller's own: the person comes from the validated token, never
 * the body. No current password, like the phone number: a name is not a way in.
 * A session that a workspace's own sign-in provider opened may not change it,
 * because the name is the person's in every workspace (#2249).
 */
final class MyNameApiHandler
{
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly ChosenName $names,
    ) {
    }

    /** @param array<string, mixed> $params */
    public function update(Request $request, array $params = []): Response
    {
        $claims = $this->claims($request);
        $profileId = $claims['profile_id'] ?? null;
        if ($claims === null || !is_int($profileId) || $profileId <= 0) {
            return Response::error('Unauthenticated', 401);
        }
        if (TenantConfinement::of($claims) !== null) {
            return Response::error(TenantConfinement::REFUSAL, 403);
        }

        $body = json_decode($request->getBody(), true);
        if (is_array($body) && ($body['skip'] ?? null) === true) {
            $this->names->skip($profileId);
        } else {
            $name = ChosenName::clean(is_array($body) ? ($body['name'] ?? null) : null);
            if ($name === null) {
                return Response::error('Enter a name of up to ' . ChosenName::MAX_LENGTH . ' characters', 422, ['field' => 'name']);
            }
            $this->names->set($profileId, $name, ChosenName::BY_PERSON);
        }

        return Response::json(['data' => ['name' => $this->names->of($profileId)]])
            ->withHeaders(['Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, mixed>|null */
    private function claims(Request $request): ?array
    {
        $claims = $this->tokenValidator->validateAccessToken();
        $header = $request->getHeader('Authorization') ?? '';
        if ($claims === null && stripos($header, 'Bearer ') === 0 && ($token = trim(substr($header, 7))) !== '') {
            $claims = $this->tokenValidator->validateAccessTokenFromBearer($token);
        }

        return $claims;
    }
}
