<?php

declare(strict_types=1);

namespace Whity\Mcp\Auth\OAuth;

use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\WhityIdConnector;
use Whity\Core\Settings\SettingsService;

/**
 * The single sign-on client this installation uses at an issuer (WHIT-2084), for the public
 * Protected Resource Metadata.
 *
 * Only the operator's own providers count. A workspace's administrator can configure a provider
 * for their workspace, and must not be able to speak for the whole installation.
 *
 * A client id is not a secret: it is in the address of every sign-in.
 */
final class SsoClient
{
    public function __construct(private readonly IdentityProviderRepository $providers) {}

    /**
     * Its client id, or null when there is none, or when several providers name this issuer and
     * none of them is Whity ID's own (then it would be a guess).
     */
    public function at(string $issuer): ?string
    {
        try {
            $providers = $this->providers->listForTenant(SettingsService::SYSTEM_TENANT_ID);
        } catch (\Throwable) {
            // The database is away: the document still says where to sign in.
            return null;
        }

        $clients = [];
        foreach ($providers as $provider) {
            $client = trim((string) $provider['client_id']);
            if ($provider['enabled'] !== true || $client === '' || rtrim(trim((string) $provider['issuer']), '/') !== $issuer) {
                continue;
            }
            if ($provider['provider_key'] === WhityIdConnector::SSO_KEY) {
                return $client;
            }
            $clients[$client] = $client;
        }

        return count($clients) === 1 ? (string) reset($clients) : null;
    }
}
