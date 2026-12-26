<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use Whity\Auth\Oidc\JwksProvider;
use Whity\Core\Http\HttpClient;
use Whity\Sdk\Auth\Jwt\IssuerTokenVerifier;

/**
 * Verifies a JWT signed by the configured OAuth authorization server
 * (`MCP_OAUTH_ISSUER`, ADR-0015) and returns its claims.
 *
 * Shared by the two places that trust that server's key: access tokens at /mcp
 * ({@see OAuthAccessTokenVerifier}) and the workspace-list assertion
 * ({@see OAuthWorkspacesHandler}). What each JWT is FOR is told apart by its
 * `aud` (and, for the assertion, its `typ`), never by which code verified it.
 *
 * The checks are the plugin SDK's {@see IssuerTokenVerifier} (WHIT-1026), the
 * one Whity ID token verifier plugins and services use too: issuer first, `typ`
 * when asked, signature against the issuer's discovered and cached key set
 * (asymmetric keys only), then `exp`, `nbf`, `iat`, `iss` and `aud`. Metadata
 * is fetched through the host's {@see HttpClient}.
 */
final class IssuerJwtVerifier
{
    private ?IssuerTokenVerifier $verifier = null;

    /** The issuer and JWKS address {@see $verifier} was built for. */
    private ?string $builtFor = null;

    /**
     * @param string|OAuthIssuer $issuer A fixed issuer, or where to read it on each use (WHIT-1623).
     * @param string|null        $jwksUri With a fixed issuer, its key set's address; with an
     *                                    {@see OAuthIssuer}, ignored in favour of its own.
     * @param int                $leewaySeconds How far the two clocks may be apart.
     */
    public function __construct(
        private readonly string|OAuthIssuer $issuer,
        private readonly HttpClient $http,
        private readonly JwksProvider $jwks,
        private readonly ?string $jwksUri = null,
        private readonly int $leewaySeconds = IssuerTokenVerifier::DEFAULT_LEEWAY_SECONDS,
    ) {}

    /**
     * Built when {@see ProtectedResource} is on, with MCP_OAUTH_JWKS_URI
     * (optional; discovered otherwise). Given a resolver, built whenever the
     * resource is known, and off for as long as no issuer is configured.
     */
    public static function fromEnv(
        ProtectedResource $resource,
        HttpClient $http,
        JwksProvider $jwks,
        ?OAuthIssuer $issuer = null,
        int $leewaySeconds = IssuerTokenVerifier::DEFAULT_LEEWAY_SECONDS,
    ): ?self {
        if ($issuer !== null) {
            return $resource->knowsResource() ? new self($issuer, $http, $jwks, null, $leewaySeconds) : null;
        }
        $fixed = $resource->issuer();
        if ($fixed === null) {
            return null;
        }
        return new self($fixed, $http, $jwks, self::env('MCP_OAUTH_JWKS_URI'), $leewaySeconds);
    }

    /** The issuer every verified JWT comes from, or null while none is configured. */
    public function issuer(): ?string
    {
        return $this->issuer instanceof OAuthIssuer ? $this->issuer->current() : $this->issuer;
    }

    /**
     * The verified claims, or null when the JWT is not valid for `$audience`
     * (and, when given, of type `$type`), or no issuer is configured.
     *
     * @param string|\Closure(list<mixed>): bool $audience
     * @return array<string, mixed>|null
     */
    public function verify(string $token, string|\Closure $audience, ?string $type = null): ?array
    {
        $verifier = $this->verifier();
        return $verifier?->verify($token, $audience, $type);
    }

    private function verifier(): ?IssuerTokenVerifier
    {
        $issuer = $this->issuer();
        if ($issuer === null) {
            return null;
        }
        $jwksUri = $this->issuer instanceof OAuthIssuer ? $this->issuer->jwksUri() : $this->jwksUri;
        $key = $issuer . ' ' . ($jwksUri ?? '');
        if ($this->verifier === null || $this->builtFor !== $key) {
            $http = $this->http;
            $this->verifier = new IssuerTokenVerifier(
                $issuer,
                $this->jwks,
                static fn (string $url): ?array => $http->getJson($url),
                $jwksUri,
                $this->leewaySeconds,
            );
            $this->builtFor = $key;
        }
        return $this->verifier;
    }

    private static function env(string $name): ?string
    {
        $value = $_ENV[$name] ?? getenv($name);
        $value = is_string($value) ? trim($value) : '';
        return $value === '' ? null : $value;
    }
}
