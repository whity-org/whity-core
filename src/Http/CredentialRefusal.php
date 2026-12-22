<?php

declare(strict_types=1);

namespace Whity\Http;

use Whity\Core\Response;

/**
 * A 401 about what was sent (a wrong password, code or key), not about the
 * session (WHIT-1759).
 *
 * The API clients answer a plain 401 by renewing the session and sending the
 * request again. For a wrong code that is a second try the person never made,
 * and it counts against them. The header tells the client to hand the answer
 * over as it is.
 *
 * CredentialRefusalGuardTest fails when a 401 in src/ is neither built here nor
 * one of the known "your session is over" answers.
 */
final class CredentialRefusal
{
    public const HEADER = 'X-Auth-Refusal';
    public const VALUE = 'credentials';

    /** @param array<string, mixed> $details As for Response::error(). */
    public static function error(string $message, array $details = []): Response
    {
        return self::mark(Response::error($message, 401, $details));
    }

    /** For a 401 built by something else, such as a field refusal. */
    public static function mark(Response $response): Response
    {
        return $response->withHeaders([self::HEADER => self::VALUE]);
    }
}
