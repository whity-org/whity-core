<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Request;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;
use Whity\Mcp\Auth\OAuth\ProtectedResource;
use Whity\Mcp\Auth\OAuth\SsoClient;

/**
 * WHIT-2084: the public resource metadata names the client this installation signs people in with
 * at the issuer it names, and only the operator's own provider decides it.
 */
final class SsoClientRealEngineTest extends TestCase
{
    private const ISSUER = 'https://id.whity.test';
    private const RESOURCE = 'https://bakery.example.test/mcp';

    private PDO $db;
    private IdentityProviderRepository $providers;

    protected function setUp(): void
    {
        $this->db = SchemaFromMigrations::make(true);
        $this->providers = new IdentityProviderRepository($this->db);
    }

    /** @return array<string, mixed> */
    private function document(?ProtectedResource $resource = null): array
    {
        $response = ($resource ?? $this->resource())->metadata(new Request('GET', '/'));
        self::assertSame(200, $response->getStatusCode());

        return (array) json_decode($response->getBody(), true);
    }

    private function resource(): ProtectedResource
    {
        return ProtectedResource::fromEnv(self::RESOURCE, OAuthIssuer::fixed(self::ISSUER), (new SsoClient($this->providers))->at(...));
    }

    /** @param array<string, mixed> $with */
    private function provider(string $key, string $client, array $with = [], int $tenant = 0): int
    {
        return $this->providers->insert($tenant, $with + [
            'provider_key' => $key,
            'display_name' => 'Sign in',
            'client_id' => $client,
            'client_secret_encrypted' => 'sealed',
            'issuer' => self::ISSUER,
            'scopes' => 'openid email profile',
            'enabled' => true,
        ]);
    }

    public function testTheOperatorsClientAtTheIssuerIsNamed(): void
    {
        self::assertArrayNotHasKey('sso_client_id', $this->document());

        $id = $this->provider('whity_id', 'wid_inst_bakery', ['issuer' => self::ISSUER . '/']);
        $document = $this->document();

        self::assertSame('wid_inst_bakery', $document['sso_client_id']);
        self::assertSame([self::ISSUER], $document['authorization_servers']);
        self::assertStringNotContainsString('sealed', (string) json_encode($document));

        // Read on use: a new client shows without a restart.
        $this->providers->update($id, 0, ['client_id' => 'wid_inst_second']);
        self::assertSame('wid_inst_second', $this->document()['sso_client_id']);
    }

    public function testAWorkspacesOwnProviderNeverSpeaksForTheInstallation(): void
    {
        $this->db->exec("INSERT INTO tenants (id, name, slug) VALUES (41, 'Corner shop', 'corner-shop')");
        $this->provider('whity_id', 'wid_inst_stranger', tenant: 41);

        self::assertArrayNotHasKey('sso_client_id', $this->document());

        $this->provider('whity_id', 'wid_inst_bakery');
        self::assertSame('wid_inst_bakery', $this->document()['sso_client_id']);
    }

    public function testAnotherIssuerOrAProviderSwitchedOffIsNotNamed(): void
    {
        $this->provider('google', 'google-client', ['issuer' => 'https://accounts.example.test']);
        $this->provider('whity_id', 'wid_inst_off', ['enabled' => false]);

        self::assertArrayNotHasKey('sso_client_id', $this->document());
    }

    public function testWithSeveralAtOneIssuerWhityIdsOwnIsNamedAndOtherwiseNone(): void
    {
        $this->provider('oidc', 'one');
        self::assertSame('one', $this->document()['sso_client_id'], 'A provider set up by hand counts too.');

        $this->provider('microsoft', 'two');
        self::assertArrayNotHasKey('sso_client_id', $this->document());

        $this->provider('whity_id', 'wid_inst_bakery');
        self::assertSame('wid_inst_bakery', $this->document()['sso_client_id']);
    }

    public function testASplitAndAnAgentDoNotNameIt(): void
    {
        $this->provider('whity_id', 'wid_inst_bakery');

        self::assertArrayNotHasKey('sso_client_id', $this->document($this->resource()->forSplit('forms')));
        self::assertArrayNotHasKey('sso_client_id', $this->document($this->resource()->forAgent('finance-clerk')));
    }

    public function testTheDocumentStillAnswersWhenTheDatabaseDoesNot(): void
    {
        $this->db->exec('ALTER TABLE identity_providers RENAME TO identity_providers_away');

        $document = $this->document();
        self::assertSame([self::ISSUER], $document['authorization_servers']);
        self::assertArrayNotHasKey('sso_client_id', $document);
    }
}
