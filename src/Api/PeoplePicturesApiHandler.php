<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\TenantConfinement;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\PersonPicture;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * The picture a person chose, and the ones their colleagues chose (WHIT-2301).
 *
 *   GET /api/v1/me/picture                what I chose
 *   PUT /api/v1/me/picture                {seed: "own-…"} a pattern, {seed: null} the one of my id,
 *                                         {photo: "<base64 JPEG>"} a photo, {photo: null} no photo
 *   GET /api/v1/people/pictures?ids=1,2   who of these people chose one
 *   GET /api/v1/people/{id}/picture       somebody's photo
 *
 * The person comes from the validated token, never the body. A session that a
 * workspace's own sign-in provider opened may not change it, because the
 * picture is the person's in every workspace (#2249).
 */
final class PeoplePicturesApiHandler
{
    private const PRIVATE = ['Cache-Control' => 'private, no-store'];

    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly PersonPicture $pictures,
    ) {
    }

    /** @param array<string, mixed> $params */
    public function mine(Request $request, array $params = []): Response
    {
        $claims = $this->claims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }

        return Response::json(['data' => $this->pictures->of($claims['profile_id'])])->withHeaders(self::PRIVATE);
    }

    /** @param array<string, mixed> $params */
    public function update(Request $request, array $params = []): Response
    {
        $claims = $this->claims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }
        if (TenantConfinement::of($claims) !== null) {
            return Response::error(TenantConfinement::REFUSAL, 403);
        }
        $me = $claims['profile_id'];
        $body = json_decode($request->getBody(), true);
        $body = is_array($body) ? $body : [];

        if (array_key_exists('photo', $body)) {
            if ($body['photo'] === null) {
                $this->pictures->removePhoto($me);
            } else {
                $bytes = is_string($body['photo']) ? base64_decode($body['photo'], true) : false;
                $photo = $bytes === false ? null : PersonPicture::photo($bytes);
                if ($photo === null) {
                    return Response::error(
                        'Send a square JPEG of up to ' . PersonPicture::PHOTO_SIDE . ' pixels and ' . intdiv(PersonPicture::PHOTO_MAX_BYTES, 1000)
                            . ' KB, without the notes a camera adds',
                        422,
                        ['field' => 'photo']
                    );
                }
                $this->pictures->usePhoto($me, $photo);
            }
        } elseif (array_key_exists('seed', $body) && ($body['seed'] === null || (is_string($body['seed']) && PersonPicture::isSeed($body['seed'])))) {
            $this->pictures->usePattern($me, $body['seed']);
        } else {
            return Response::error('Send a pattern or a photo', 422, ['field' => 'seed']);
        }

        return Response::json(['data' => $this->pictures->of($me)])->withHeaders(self::PRIVATE);
    }

    /** @param array<string, mixed> $params */
    public function people(Request $request, array $params = []): Response
    {
        $claims = $this->claims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }
        parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
        $asked = $_GET['ids'] ?? $query['ids'] ?? null;
        if (!is_string($asked) || preg_match('/\A\d{1,9}(,\d{1,9})*\z/', $asked) !== 1 || substr_count($asked, ',') >= PersonPicture::MAX_ASKED) {
            return Response::error('Send up to ' . PersonPicture::MAX_ASKED . ' numbers of people, with commas', 422, ['field' => 'ids']);
        }
        $ids = array_map(intval(...), explode(',', $asked));

        return Response::json(['data' => $this->pictures->chosenBy($ids, $claims['profile_id'], (int) TenantContext::getTenantId())])
            ->withHeaders(self::PRIVATE);
    }

    /** @param array<string, mixed> $params */
    public function photo(Request $request, array $params = []): Response
    {
        $claims = $this->claims($request);
        if ($claims === null) {
            return Response::error('Unauthenticated', 401);
        }
        $photo = $this->pictures->photoFor((int) ($params['id'] ?? 0), $claims['profile_id'], (int) TenantContext::getTenantId());
        if ($photo === null) {
            return Response::error('Not found', 404);
        }

        // An hour in the viewer's own browser: a list shows the same faces again and again.
        // The address changes with the photo, so a new one is seen at once.
        return new Response(200, $photo, [
            'Content-Type' => 'image/jpeg',
            'Content-Length' => (string) strlen($photo),
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** @return array{profile_id: int, ...<string, mixed>}|null */
    private function claims(Request $request): ?array
    {
        $claims = $this->tokenValidator->validateAccessToken();
        $header = $request->getHeader('Authorization') ?? '';
        if ($claims === null && stripos($header, 'Bearer ') === 0 && ($token = trim(substr($header, 7))) !== '') {
            $claims = $this->tokenValidator->validateAccessTokenFromBearer($token);
        }
        $profileId = $claims['profile_id'] ?? null;
        if ($claims === null || !is_int($profileId) || $profileId <= 0) {
            return null;
        }

        return ['profile_id' => $profileId] + $claims;
    }
}
