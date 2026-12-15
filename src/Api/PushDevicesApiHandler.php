<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\TokenValidator;
use Whity\Core\Notification\Push\Native\PushDeviceRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;

/**
 * The phone app's push tokens (design 45 §9.2, MK10, WHIT-1594):
 * `/api/me/push-devices`.
 *
 * Self-scoped, session-gated, no permission, like web push's
 * `/api/me/push-subscriptions`. A token belongs to the person, not to a
 * workspace: the phone gets what happens in every workspace they work in or
 * are a guest of. It is tied to the session that registered it, so signing
 * out of the app removes it.
 */
final class PushDevicesApiHandler
{
    public function __construct(
        private readonly TokenValidator $tokenValidator,
        private readonly PushDeviceRepository $devices,
    ) {
    }

    /** @param array<string, string> $params */
    public function list(Request $request, array $params = []): Response
    {
        $me = $this->claims($request);
        if ($me === null) {
            return Response::error('Unauthenticated', 401);
        }

        return Response::json(['data' => $this->present($me[0])]);
    }

    /**
     * Register this phone's token, or bring it up to date.
     *
     * @param array<string, string> $params
     */
    public function register(Request $request, array $params = []): Response
    {
        $me = $this->claims($request);
        if ($me === null) {
            return Response::error('Unauthenticated', 401);
        }
        [$profileId, $jti] = $me;
        $body = JsonBody::parsed($request);
        $provider = is_string($body['provider'] ?? null) ? $body['provider'] : '';
        $platform = is_string($body['platform'] ?? null) ? $body['platform'] : '';
        $token = is_string($body['token'] ?? null) ? trim($body['token']) : '';
        if (!in_array($platform, PushDeviceRepository::PLATFORMS, true)) {
            return Response::error('Say which kind of phone it is: android or ios.', 422);
        }
        if ($provider === '') {
            $provider = $platform === 'ios' ? 'apns' : 'fcm';
        }
        if (!in_array($provider, PushDeviceRepository::PROVIDERS, true) || ($provider === 'apns' && $platform !== 'ios')) {
            return Response::error('Push goes through fcm, or apns for an iPhone.', 422);
        }
        if ($token === '' || strlen($token) > 4096 || preg_match('/^[A-Za-z0-9_:.\-]+$/', $token) !== 1) {
            return Response::error('That push token does not look right.', 422);
        }
        $appId = self::text($body['app_id'] ?? '', 160);
        if ($appId !== '' && preg_match('/^[A-Za-z0-9._-]+$/', $appId) !== 1) {
            return Response::error('That app id does not look right.', 422);
        }

        $id = $this->devices->register(
            $profileId,
            $jti !== null ? $this->devices->sessionFor($profileId, $jti) : null,
            $provider,
            $platform,
            $token,
            $appId,
            self::text($body['device_name'] ?? '', 120),
            self::text($body['app_version'] ?? '', 40),
        );

        return Response::json(['id' => $id, 'data' => $this->present($profileId)], 201);
    }

    /**
     * Forget one of the person's phones: by id from the list, or this phone's
     * own token when the app signs out (`DELETE /api/me/push-devices` with
     * `provider` and `token`).
     *
     * @param array<string, string> $params
     */
    public function remove(Request $request, array $params = []): Response
    {
        $me = $this->claims($request);
        if ($me === null) {
            return Response::error('Unauthenticated', 401);
        }
        $profileId = $me[0];
        if (isset($params['id'])) {
            $done = $this->devices->remove($profileId, (int) $params['id']);
        } else {
            $body = JsonBody::parsed($request);
            $done = is_string($body['provider'] ?? null) && is_string($body['token'] ?? null)
                && $this->devices->removeToken($profileId, $body['provider'], trim($body['token']));
        }
        if (!$done) {
            return Response::error('Not found', 404);
        }

        return Response::json(['data' => $this->present($profileId)]);
    }

    /** @return list<array<string, mixed>> the person's phones, without their tokens */
    private function present(int $profileId): array
    {
        return array_map(static fn (array $d): array => [
            'id' => $d['id'],
            'platform' => $d['platform'],
            'device_name' => $d['device_name'],
            'app_version' => $d['app_version'],
            'created_at' => $d['created_at'],
            'last_success_at' => $d['last_success_at'],
            'failing' => $d['failures'] > 0,
        ], $this->devices->forPerson($profileId));
    }

    private static function text(mixed $value, int $max): string
    {
        return is_string($value) ? mb_substr(trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value)), 0, $max) : '';
    }

    /** @return array{0: int, 1: string|null}|null the person and the session's access jti */
    private function claims(Request $request): ?array
    {
        $claims = $this->tokenValidator->validateAccessToken();
        if ($claims === null) {
            $header = $request->getHeader('Authorization') ?? '';
            if (stripos($header, 'Bearer ') === 0 && trim(substr($header, 7)) !== '') {
                $claims = $this->tokenValidator->validateAccessTokenFromBearer(trim(substr($header, 7)));
            }
        }
        $profileId = is_array($claims) ? ($claims['profile_id'] ?? null) : null;
        if (!is_int($profileId) || $profileId <= 0) {
            return null;
        }
        $jti = $claims['jti'] ?? null;

        return [$profileId, is_string($jti) ? $jti : null];
    }
}
