<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Sdk\Connectors\ConnectorException;
use Whity\Sdk\Connectors\OAuth2SignIn;
use Whity\Sdk\Http\Outbound\HttpClient;
use Whity\Sdk\Http\Outbound\HttpFailure;
use Whity\Sdk\Http\Outbound\HttpResponse;

/**
 * OAuth 2.0 for connectors: the authorization code with PKCE (S256), token
 * refresh and revoking (WHIT-1583, docs/design/46-connector-framework.md §3).
 *
 * Nothing the token endpoint answers is ever put in an exception's message:
 * its body can hold a token.
 *
 * @phpstan-type Tokens array{access_token: string, refresh_token: ?string, expires_at: ?string, scopes: list<string>}
 */
final class OAuth
{
    /** A token with less than this left is refreshed before it is used. */
    public const REFRESH_BEFORE_SECONDS = 120;

    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * Where to send the person, and what to keep: `state` (its hash only) and
     * the verifier (encrypted).
     *
     * @return array{url: string, state: string, verifier: ?string}
     */
    public function start(OAuth2SignIn $signIn, string $redirectUri): array
    {
        $state = self::random(32);
        $verifier = $signIn->pkce ? self::random(48) : null;
        $query = [
            'response_type' => 'code',
            'client_id' => $signIn->clientId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
        ] + $signIn->authorizeParams;
        if ($signIn->scopes !== []) {
            $query['scope'] = implode($signIn->scopeSeparator, $signIn->scopes);
        }
        if ($verifier !== null) {
            $query['code_challenge'] = self::challenge($verifier);
            $query['code_challenge_method'] = 'S256';
        }
        $glue = str_contains($signIn->authorizeUrl, '?') ? '&' : '?';

        return ['url' => $signIn->authorizeUrl . $glue . http_build_query($query, '', '&', PHP_QUERY_RFC3986), 'state' => $state, 'verifier' => $verifier];
    }

    /** @return Tokens */
    public function exchange(OAuth2SignIn $signIn, string $code, ?string $verifier, string $redirectUri, int $now): array
    {
        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $signIn->clientId,
            'client_secret' => $signIn->clientSecret,
        ];
        if ($verifier !== null) {
            $form['code_verifier'] = $verifier;
        }

        return $this->tokens($signIn, $form, null, $now);
    }

    /** @return Tokens a refresh token the answer leaves out is kept */
    public function refresh(OAuth2SignIn $signIn, string $refreshToken, int $now): array
    {
        return $this->tokens($signIn, [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $signIn->clientId,
            'client_secret' => $signIn->clientSecret,
        ], $refreshToken, $now);
    }

    /** Best effort: a revoke that fails leaves a token that runs out by itself, and the secret is wiped anyway. */
    public function revoke(OAuth2SignIn $signIn, string $token): void
    {
        if ($signIn->revokeUrl === null) {
            return;
        }
        try {
            $this->http->send('POST', $signIn->revokeUrl, ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'], http_build_query([
                'token' => $token,
                'client_id' => $signIn->clientId,
                'client_secret' => $signIn->clientSecret,
            ]));
        } catch (HttpFailure) {
            // Nothing more to do.
        }
    }

    /** @param array{token_expires_at: ?string} $connection */
    public static function needsRefresh(array $connection, int $now): bool
    {
        $expires = $connection['token_expires_at'];

        return $expires !== null && (int) strtotime($expires . ' UTC') - self::REFRESH_BEFORE_SECONDS <= $now;
    }

    public static function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param array<string, string> $form
     * @return Tokens
     */
    private function tokens(OAuth2SignIn $signIn, array $form, ?string $keepRefresh, int $now): array
    {
        try {
            $answer = $this->http->send(
                'POST',
                $signIn->tokenUrl,
                ['Content-Type' => 'application/x-www-form-urlencoded', 'Accept' => 'application/json'],
                http_build_query($form, '', '&', PHP_QUERY_RFC3986)
            );
        } catch (HttpFailure $e) {
            throw ConnectorException::temporary('The product\'s sign-in service didn\'t answer.', $e);
        }
        self::refuse($answer);
        $body = json_decode($answer->body, true);
        $access = is_array($body) ? ($body['access_token'] ?? null) : null;
        if (!is_string($access) || $access === '') {
            throw ConnectorException::temporary('The product\'s sign-in service answered without a token.');
        }
        $refresh = $body['refresh_token'] ?? null;
        $expiresIn = $body['expires_in'] ?? null;
        $scope = $body['scope'] ?? null;

        return [
            'access_token' => $access,
            'refresh_token' => is_string($refresh) && $refresh !== '' ? $refresh : $keepRefresh,
            'expires_at' => is_numeric($expiresIn) ? gmdate('Y-m-d H:i:s', $now + (int) $expiresIn) : null,
            'scopes' => is_string($scope) && $scope !== '' ? array_values(array_filter(preg_split('/[\s,]+/', $scope) ?: [])) : $signIn->scopes,
        ];
    }

    private static function refuse(HttpResponse $answer): void
    {
        if ($answer->status >= 200 && $answer->status < 300) {
            return;
        }
        if ($answer->status === 429) {
            $after = $answer->header('Retry-After');
            throw ConnectorException::rateLimited(is_numeric($after) ? (int) $after : 60);
        }
        if ($answer->status === 400 || $answer->status === 401 || $answer->status === 403) {
            throw ConnectorException::signInNeeded('The product refused the sign-in. Sign in again.');
        }
        throw ConnectorException::temporary('The product\'s sign-in service answered ' . $answer->status . '.');
    }

    /** @param int<1, max> $bytes */
    private static function random(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
