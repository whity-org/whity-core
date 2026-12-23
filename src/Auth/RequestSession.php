<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\Request;

/**
 * Who is signed in on a request the gate lets through without a session, such
 * as the customer area (WHIT-1834): the web's cookie first, then a session
 * token in `Authorization: Bearer`, as a phone app sends it.
 *
 * A cookie that stands wins, so a request that carries one is treated as a
 * browser's here as it is in {@see \Whity\Http\Middleware\CsrfGuard}. Both ways
 * go through the same checks: an `access` token, signed, not expired, not
 * revoked, of the current epoch, with a live membership. Refresh, plugin
 * screen, connector and step tokens and API keys are nobody here.
 */
final class RequestSession
{
    public function __construct(private readonly TokenValidator $tokens)
    {
    }

    /** @return array<string, mixed>|null the session's claims, or null when signed out */
    public function claims(Request $request): ?array
    {
        $claims = $this->tokens->validateAccessToken();
        if ($claims !== null) {
            return $claims;
        }
        $header = $request->getHeader('Authorization') ?? '';
        $token = stripos($header, 'Bearer ') === 0 ? trim(substr($header, 7)) : '';

        return $token === '' ? null : $this->tokens->validateAccessTokenFromBearer($token);
    }
}
