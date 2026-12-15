<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/**
 * Sign in with OAuth 2.0's authorization code, with PKCE (S256) unless the
 * product can't take it (SDK 1.214).
 *
 * The OAuth app is the plugin's: give the client id and secret from the
 * plugin's own secrets when {@see Connector::signIn()} is asked. Core sends the
 * person to {@see $authorizeUrl}, comes back to
 * `{FRONTEND_URL}/admin/settings/connections/oauth`, exchanges the code at
 * {@see $tokenUrl}, keeps the tokens encrypted and refreshes them.
 */
final class OAuth2SignIn
{
    /**
     * @param list<string>          $scopes
     * @param array<string, string> $authorizeParams extra query parameters for the authorize address (e.g. `access_type=offline`)
     */
    public function __construct(
        public readonly string $authorizeUrl,
        public readonly string $tokenUrl,
        public readonly string $clientId,
        #[\SensitiveParameter]
        public readonly string $clientSecret,
        public readonly array $scopes = [],
        public readonly bool $pkce = true,
        public readonly ?string $revokeUrl = null,
        public readonly string $scopeSeparator = ' ',
        public readonly array $authorizeParams = [],
    ) {
        foreach ([$authorizeUrl, $tokenUrl, $revokeUrl ?? 'https://x'] as $url) {
            if (!str_starts_with($url, 'https://')) {
                throw new \InvalidArgumentException('OAuth2SignIn: every address must be https.');
            }
        }
    }
}
