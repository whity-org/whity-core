<?php

declare(strict_types=1);

namespace Whity\Core\ApiKeys;

use Whity\Auth\RoleChecker;
use Whity\Core\Keys\KeyLockout;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimited;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Http\CredentialRefusal;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * Checks the API key a call came with (WHIT-1497, design section 46 §3).
 *
 * {@see \Whity\Http\Middleware\EnforceTenantIsolation} asks it for the claims
 * of a `Bearer wak_…` header in place of decoding a session token. The answer
 * is either a refusal, or claims that go through every later step a session's
 * do: the live membership, the workspace, a declared other workspace, the
 * route's permission.
 *
 * Refused here: plain HTTP, a key in the address, an address locked out after
 * wrong keys, a key that is unknown, expired or revoked, a personal key whose
 * person lost `api_keys:use`, and an address or method the key's scopes do not
 * open. The claims exist only in process; no token is ever signed as one.
 */
final class ApiKeyGate
{
    public const CLAIM_TYPE = 'api_key';

    public function __construct(
        private readonly ApiKeys $keys,
        private readonly KeyLockout $lockout,
        private readonly RoleChecker $roles,
        private readonly bool $allowLocalHttp = false,
    ) {
    }

    /** Whether a bearer token is meant as an API key, well-formed or not. */
    public static function isKey(?string $bearer): bool
    {
        return $bearer !== null && str_starts_with($bearer, ApiKeys::PREFIX);
    }

    /**
     * Whether the address carries an API key. Addresses end up in logs and in
     * browser history, so a key found there is refused and never used.
     *
     * @param array<array-key, mixed> $query
     */
    public static function inAddress(string $path, array $query): bool
    {
        $needle = '/' . ApiKeys::PREFIX . '[a-z2-7]{40}/';
        if (preg_match($needle, rawurldecode($path)) === 1) {
            return true;
        }
        foreach ($query as $value) {
            if (is_string($value) && preg_match($needle, $value) === 1) {
                return true;
            }
        }

        return false;
    }

    public static function addressRefusal(): Response
    {
        return Response::error(
            'Never put an API key in the address. Send it in the Authorization header, as "Bearer" and the key, and revoke this one.',
            400,
            ['code' => 'key_in_address']
        );
    }

    /**
     * The claims of the key's caller, or the refusal.
     *
     * @return array<string, mixed>|Response
     */
    public function admit(Request $request, string $secret): array|Response
    {
        if (!FeedAccess::isHttps($request, $this->allowLocalHttp)) {
            return Response::error('API keys work over HTTPS only. Use the https:// address shown under Settings, Connections.', 403, ['code' => 'https_required']);
        }
        $ipHash = $this->lockout->ipHash(ClientIp::fromRequest($request));
        $locked = $this->lockout->lockedFor($ipHash);
        if ($locked !== null) {
            return Response::error(
                'Too many wrong keys from this address. Try again in 15 minutes.',
                429,
                ['code' => RateLimited::CODE, 'retry_after' => $locked]
            )->withHeaders(['Retry-After' => (string) $locked]);
        }
        $key = $this->keys->findBySecret($secret);
        if ($key === null) {
            $this->lockout->failed($ipHash);

            return CredentialRefusal::error(
                'This API key is not valid. It may have expired or been revoked. Make a new one under Settings, Connections.',
                ['code' => 'invalid_key']
            )->withHeaders(['WWW-Authenticate' => 'Bearer error="invalid_token"']);
        }
        $tenantId = (int) $key['tenant_id'];
        $profileId = (int) $key['profile_id'];
        if ($tenantId <= 0
            || ($key['kind'] === ApiKeys::PERSONAL
                && !$this->roles->hasPermissionForProfile($profileId, CorePermissions::API_KEYS_USE, $tenantId))
        ) {
            return Response::error(
                'The person this key belongs to can no longer use API keys in this workspace, so the key has stopped working.',
                403,
                ['code' => 'key_owner_lost_access']
            );
        }
        /** @var array<string, string> $scopes */
        $scopes = $key['scopes'];
        $path = $request->getPath();
        if (!ApiKeyScopes::allows($scopes, $request->getMethod(), $path)) {
            $area = ApiKeyScopes::areaOf($path);

            return $area === null
                ? Response::error('API keys cannot reach this address.', 403, ['code' => 'not_for_keys'])
                : Response::error(
                    isset($scopes[$area])
                        ? sprintf('This key can only read %s.', ApiKeyScopes::title($area)['en'])
                        : sprintf('This key is not for %s.', ApiKeyScopes::title($area)['en']),
                    403,
                    ['code' => 'scope_missing', 'scope' => $area, 'needs' => ApiKeyScopes::isRead($request->getMethod()) ? ApiKeyScopes::READ : ApiKeyScopes::WRITE]
                );
        }

        ActiveApiKey::set(new ActiveApiKey(
            (int) $key['id'],
            $tenantId,
            $profileId,
            (string) $key['kind'],
            (string) $key['name'],
            $scopes,
            is_string($key['expires_at']) ? $key['expires_at'] : null,
        ));

        return [
            'type' => self::CLAIM_TYPE,
            'profile_id' => $profileId,
            'user_id' => $profileId,
            'active_tenant_id' => $tenantId,
            'tenant_id' => $tenantId,
            'api_key_id' => (int) $key['id'],
        ];
    }
}
