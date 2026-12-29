<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Http\JsonBody;

/**
 * Asks the ordinary sign-in who somebody is, without getting a session
 * (WHIT-2175). The page where an app's person signs in
 * ({@see \Whity\Api\AppStartHandler}) sends the same password and codes to the
 * same handlers as every other client, so there is one password check, one set
 * of limits and one audit trail.
 *
 * Where {@see AuthHandler} would mint the session, or ask which workspace, it
 * calls {@see self::prove()} instead: no token exists until the person has
 * pressed Continue and the app has exchanged its code. The proof stays on this
 * object. It is never part of an answer, and no request from outside can be one
 * of these: only core's own page makes them.
 */
final class AppSignInRequest extends Request
{
    /** Never copied from the browser's request: they say who somebody already is, or how to read the body. */
    private const LEFT_OUT = ['cookie', 'authorization', 'content-type', 'content-length', 'x-auth-mode'];

    /** @var array{profile_id: int, email: string, token_epoch: int}|null */
    private ?array $proof = null;

    /**
     * @param Request $from the browser's request: its address and browser count for the limits and the audit
     * @param array<string, string> $body what the sign-in endpoint reads
     */
    public static function of(Request $from, string $path, array $body): self
    {
        $headers = [];
        foreach ($from->getHeaders() as $name => $value) {
            if (!in_array(strtolower($name), self::LEFT_OUT, true)) {
                $headers[$name] = $value;
            }
        }
        // Second steps come back in the answer, never as the browser's cookies.
        $request = new self('POST', $path, $headers + ['X-Auth-Mode' => 'token']);
        $request->setAttribute(JsonBody::ATTR_PARSED_BODY, $body);
        // The address the server itself settled on. Without it the header would be
        // believed as it was sent, and with a new one each time no limit per address holds.
        if ($from->hasAttribute(ClientIp::ATTRIBUTE)) {
            $request->setAttribute(ClientIp::ATTRIBUTE, $from->getAttribute(ClientIp::ATTRIBUTE));
        }

        return $request;
    }

    /** Every check has passed. Called by the sign-in in place of a session. */
    public function prove(int $profileId, string $email, int $tokenEpoch): Response
    {
        $this->proof = ['profile_id' => $profileId, 'email' => $email, 'token_epoch' => $tokenEpoch];

        return new Response(204, '');
    }

    /** @return array{profile_id: int, email: string, token_epoch: int}|null */
    public function proof(): ?array
    {
        return $this->proof;
    }
}
