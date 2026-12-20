<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Core\Http\HttpClient;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Mcp\Auth\OAuth\IssuerJwtVerifier;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;
use Whity\Mcp\Auth\OAuth\OAuthWorkspacesHandler;
use Whity\Mcp\Auth\OAuth\ProtectedResource;

/**
 * WHIT-1623: the OAuth issuer is the environment's (MCP_OAUTH_ISSUER) when set, else the one
 * Connect to Whity ID saved. Read on use, so a connect turns OAuth on without a restart.
 */
final class OAuthIssuerRealEngineTest extends TestCase
{
    private const SAVED = 'https://id.whity.test';
    private const ENV = 'https://auth.example.test';
    private const RESOURCE = 'https://bakery.example.test/mcp';

    private GlobalSettingsRepository $globals;
    private int $now = 2_000_000_000;

    protected function setUp(): void
    {
        $this->globals = new GlobalSettingsRepository(SchemaFromMigrations::make(true));
    }

    /** @param array<string, string> $env */
    private function issuer(array $env = []): OAuthIssuer
    {
        return new OAuthIssuer($this->globals, $env, fn (): int => $this->now);
    }

    public function testOffWithNeitherTheEnvironmentNorASavedIssuer(): void
    {
        $issuer = $this->issuer();

        self::assertNull($issuer->current());
        self::assertFalse($issuer->setByEnvironment());
        self::assertFalse((new ProtectedResource($issuer, self::RESOURCE))->enabled());
    }

    public function testTheSavedIssuerIsUsedWhenTheEnvironmentNamesNone(): void
    {
        $issuer = $this->issuer();
        $issuer->save(self::SAVED . '/');

        self::assertSame(self::SAVED, $issuer->current());
        self::assertSame(self::SAVED, $this->globals->get(OAuthIssuer::SETTING));
        self::assertNull($issuer->jwksUri(), 'A saved issuer\'s keys are discovered, never the environment\'s JWKS address.');
    }

    public function testTheEnvironmentAlwaysWins(): void
    {
        $this->globals->set(OAuthIssuer::SETTING, self::SAVED);
        $issuer = $this->issuer(['MCP_OAUTH_ISSUER' => ' ' . self::ENV . '/ ', 'MCP_OAUTH_JWKS_URI' => self::ENV . '/jwks']);

        self::assertSame(self::ENV, $issuer->current());
        self::assertTrue($issuer->setByEnvironment());
        self::assertSame(self::ENV . '/jwks', $issuer->jwksUri());
    }

    public function testAnotherWorkersSaveIsSeenAfterAShortWhileAndOwnSaveAtOnce(): void
    {
        $worker = $this->issuer();
        self::assertNull($worker->current());

        // Another worker connects: this one remembers "none" for a short while.
        $this->issuer()->save(self::SAVED);
        self::assertNull($worker->current());
        $this->now += OAuthIssuer::REMEMBER_SECONDS;
        self::assertSame(self::SAVED, $worker->current());

        $worker->clear();
        self::assertNull($worker->current(), 'This worker\'s own disconnect takes effect at once.');
        self::assertNull($this->globals->get(OAuthIssuer::SETTING));
    }

    public function testProtectedResourceMetadataFollowsTheSavedIssuer(): void
    {
        $issuer = $this->issuer();
        $resource = new ProtectedResource($issuer, self::RESOURCE);
        self::assertSame(404, $resource->metadata(new Request('GET', '/'))->getStatusCode());
        self::assertSame('Bearer', $resource->challenge());

        $issuer->save(self::SAVED);

        $response = $resource->metadata(new Request('GET', '/'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame([self::SAVED], json_decode($response->getBody(), true)['authorization_servers']);
        self::assertStringContainsString('resource_metadata=', $resource->challenge());
        self::assertSame(self::SAVED, $resource->forSplit('finance')->issuer(), 'A split follows the same issuer.');
    }

    public function testTheVerifiersFollowTheIssuerAndRefuseEverythingWhileOff(): void
    {
        $issuer = $this->issuer();
        $http = $this->createMock(HttpClient::class);
        $http->expects(self::never())->method('getJson');
        $jwks = new JwksProvider(static fn (string $uri): array => []);

        $verifier = IssuerJwtVerifier::fromEnv(new ProtectedResource($issuer, self::RESOURCE), $http, $jwks, $issuer);
        self::assertNotNull($verifier, 'Built while off, so a later connect needs no restart.');
        self::assertNull($verifier->issuer());
        self::assertNull($verifier->verify('a.b.c', self::RESOURCE));

        $issuer->save(self::SAVED);
        self::assertSame(self::SAVED, $verifier->issuer());

        self::assertNull(
            IssuerJwtVerifier::fromEnv(new ProtectedResource($issuer, null), $http, $jwks, $issuer),
            'With no APP_URL there is no resource, so nothing is built.',
        );
    }

    public function testTheWorkspaceListIsNotFoundWhileOffAndAsksForAnAssertionOnceOn(): void
    {
        $issuer = $this->issuer();
        $pdo = SchemaFromMigrations::make(true);
        $handler = OAuthWorkspacesHandler::fromEnv(
            new ProtectedResource($issuer, self::RESOURCE),
            'https://bakery.example.test',
            $this->createStub(HttpClient::class),
            new JwksProvider(static fn (string $uri): array => []),
            $pdo,
            $issuer,
        );

        self::assertSame(404, $handler->list(new Request('GET', '/api/v1/oauth/workspaces'))->getStatusCode());

        $issuer->save(self::SAVED);

        self::assertSame(401, $handler->list(new Request('GET', '/api/v1/oauth/workspaces'))->getStatusCode());
    }
}
