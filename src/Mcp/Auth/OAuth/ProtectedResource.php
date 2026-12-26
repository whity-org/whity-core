<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Mcp\Auth\McpScope;

/**
 * This server as an OAuth 2.1 protected resource (MCP authorization, RFC 9728;
 * WHIT-709, ADR-0015).
 *
 * Clients such as Claude and ChatGPT connect by "paste the URL, then sign in":
 * they call /mcp, get a 401 whose WWW-Authenticate names this server's
 * Protected Resource Metadata, read the authorization server from it, and sign
 * the user in there. whity-core only says WHERE to sign in; the authorization
 * server is configuration (`MCP_OAUTH_ISSUER`), so a deployment can use
 * Whity-Auth or any OAuth 2.1 server and core holds no identity machinery.
 *
 * Off unless configured: with no issuer the metadata documents answer 404 and
 * the 401 challenge names no metadata, exactly as before.
 *
 * WHIT-1623: the issuer can be an {@see OAuthIssuer}, read on each use, so an
 * operator who connects to Whity ID from the settings turns OAuth on without a
 * restart. The environment still wins.
 */
final class ProtectedResource
{
    public const WELL_KNOWN = '/.well-known/oauth-protected-resource';

    /**
     * @param string|OAuthIssuer|null $issuer   The authorization server's issuer URL (or where to
     *                                          read it), or null when OAuth is off.
     * @param string|null             $resource This server's MCP endpoint, the resource tokens must be for.
     */
    public function __construct(
        private readonly string|OAuthIssuer|null $issuer,
        private readonly ?string $resource,
        private readonly string $resourceName = 'Whity',
        // The split's areas and access levels for consent screens ({@see ScopeCatalogue}), read when asked.
        /** @var (\Closure(): list<array{id: string, title: string, titleAr: string, levels: array{read?: string, edit?: string}}>)|null */
        private readonly ?\Closure $scopeGroups = null,
        // The operator's single sign-on client at the issuer ({@see SsoClient}), read when asked.
        /** @var (\Closure(string): ?string)|null */
        private readonly ?\Closure $ssoClient = null,
    ) {}

    /**
     * The same server as one split's own resource (WHIT-765): tokens can be
     * issued for it alone, with its own metadata under the well-known path.
     *
     * $title is the name its plugin gave the split's toolset ("Example Learning"), so
     * an app that shows `resource_name` names the product, not the platform.
     * Without one the name is the server's own plus the split ("Whity · forms").
     */
    public function forSplit(string $split, ?string $title = null, ?\Closure $scopeGroups = null): self
    {
        $title = $title === null ? '' : trim($title);
        return new self(
            $this->issuer,
            $this->resource === null ? null : $this->resource . '/' . $split,
            $title !== '' ? $title : $this->resourceName . ' · ' . $split,
            $scopeGroups,
        );
    }

    /**
     * The same server as one workspace agent's resource (WHIT-819). The name is
     * made from the slug: this document is public and names no workspace, and
     * it is what the sign-in screen shows ("act as Finance clerk").
     */
    public function forAgent(string $slug): self
    {
        return new self(
            $this->issuer,
            $this->resource === null ? null : $this->resource . '/agents/' . $slug,
            ucfirst(str_replace('-', ' ', $slug)),
        );
    }

    /**
     * From MCP_OAUTH_ISSUER (or, given a resolver, the environment else the
     * saved Whity ID connection) and the MCP endpoint (APP_URL + /mcp).
     *
     * @param (\Closure(string): ?string)|null $ssoClient The operator's sign-on client at an issuer.
     */
    public static function fromEnv(?string $resource, ?OAuthIssuer $issuer = null, ?\Closure $ssoClient = null): self
    {
        if ($issuer !== null) {
            return new self($issuer, $resource, ssoClient: $ssoClient);
        }
        $fromEnv = $_ENV['MCP_OAUTH_ISSUER'] ?? getenv('MCP_OAUTH_ISSUER');
        $fromEnv = is_string($fromEnv) ? rtrim(trim($fromEnv), '/') : '';
        return new self($fromEnv === '' ? null : $fromEnv, $resource, ssoClient: $ssoClient);
    }

    /** The issuer as configured now, whether or not the resource is known. */
    private function currentIssuer(): ?string
    {
        return $this->issuer instanceof OAuthIssuer ? $this->issuer->current() : $this->issuer;
    }

    /**
     * Whether clients are told where to sign in. Both halves are needed: the
     * metadata's `resource` must be the exact URL clients connect to, and an
     * unknown APP_URL would make it a guess.
     */
    public function enabled(): bool
    {
        return $this->resource !== null && $this->currentIssuer() !== null;
    }

    /**
     * Whether this server knows its own MCP endpoint (APP_URL is set), so
     * OAuth can be on whenever an issuer is configured.
     */
    public function knowsResource(): bool
    {
        return $this->resource !== null;
    }

    /** This server's MCP endpoint whether or not OAuth is on, or null with no APP_URL. */
    public function endpoint(): ?string
    {
        return $this->resource;
    }

    /** The authorization server's issuer, or null when OAuth is off. */
    public function issuer(): ?string
    {
        return $this->resource !== null ? $this->currentIssuer() : null;
    }

    /** The MCP endpoint tokens must be issued for (their `aud`), or null when OAuth is off. */
    public function resource(): ?string
    {
        return $this->enabled() ? $this->resource : null;
    }

    /**
     * Where the metadata for this resource lives: the well-known path with the
     * resource's own path appended (RFC 9728 §3.1), which clients try first.
     */
    public function metadataUrl(): ?string
    {
        if (!$this->enabled()) {
            return null;
        }
        $parts = parse_url((string) $this->resource);
        $origin = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return $origin . self::WELL_KNOWN . rtrim((string) ($parts['path'] ?? ''), '/');
    }

    /** The WWW-Authenticate value for a 401 from /mcp. */
    public function challenge(): string
    {
        $url = $this->metadataUrl();
        if ($url === null) {
            return 'Bearer';
        }
        return sprintf(
            'Bearer resource_metadata="%s", scope="%s"',
            $url,
            implode(' ', McpScope::CAPABILITIES),
        );
    }

    /**
     * GET /.well-known/oauth-protected-resource[/mcp]
     *
     * @param array<string, mixed> $params
     */
    public function metadata(Request $request, array $params = []): Response
    {
        $issuer = $this->issuer();
        if ($issuer === null) {
            return Response::error('Not found', 404);
        }
        $document = [
            'resource'                 => $this->resource,
            'authorization_servers'    => [$issuer],
            'scopes_supported'         => McpScope::CAPABILITIES,
            'bearer_methods_supported' => ['header'],
            'resource_name'            => $this->resourceName,
        ];
        // Which client of the issuer this installation signs people in with, so the issuer can tell
        // whose entry it is. On the server's own document only: a split or an agent is not an installation.
        $client = $this->ssoClient !== null ? ($this->ssoClient)($issuer) : null;
        if ($client !== null) {
            $document['sso_client_id'] = $client;
        }
        // A consent screen's per-area choices, and the scopes it may put in
        // `scope` (each narrows the caller's RBAC, never widens it).
        $groups = $this->scopeGroups !== null ? ($this->scopeGroups)() : [];
        if ($groups !== []) {
            $scopes = [];
            foreach ($groups as $group) {
                foreach ($group['levels'] as $scope) {
                    $scopes[$scope] = true;
                }
            }
            $document['scopes_supported'] = [...McpScope::CAPABILITIES, ...array_keys($scopes)];
            $document['scope_groups']     = $groups;
        }
        return new Response(200, (string) json_encode($document, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), [
            'Content-Type'  => 'application/json',
            // Public, and the same for everyone: the whole point is that a
            // client with no credentials can read it.
            'Cache-Control' => 'public, max-age=3600',
        ]);
    }
}
