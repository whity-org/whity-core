<?php

declare(strict_types=1);

namespace Tests\Integration\Identity;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\WhityIdConnectionApiHandler;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\WhityIdConnectException;
use Whity\Core\Identity\WhityIdConnector;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;

/**
 * WHIT-1623: Connect to Whity ID. The operator approves in Whity ID, the server claims the
 * one-time code with its PKCE verifier, saves the global-trust `whity_id` provider (secret
 * encrypted) and the issuer, then checks; Check again and Disconnect use the client's own
 * credentials. Real app_settings and identity_providers; Whity ID's endpoints are faked.
 */
final class WhityIdConnectorRealEngineTest extends TestCase
{
    private const KEY = 'unit-test-encryption-key-please-ignore-0123456789';
    private const WHITY_ID = 'https://id.whity.test';
    private const APP = 'https://bakery.example.test';
    private const SECRET = 'the-client-secret';
    private const CLIENT = 'inst_client_123';

    private PDO $pdo;
    private GlobalSettingsRepository $globals;
    private EncryptedSecretStore $secrets;
    private IdentityProviderRepository $providers;
    private OAuthIssuer $issuer;
    private int $now = 2_000_000_000;

    /** @var list<array{string, string, array<mixed>, array<string, string>}> */
    private array $calls = [];

    /** @var array<string, list<array<mixed>|null>> scripted replies per URL */
    private array $replies = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->globals = new GlobalSettingsRepository($this->pdo);
        $this->secrets = new EncryptedSecretStore(['v1' => self::KEY], 'v1');
        $this->providers = new IdentityProviderRepository($this->pdo);
        $this->issuer = new OAuthIssuer($this->globals, []);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function connector(string $appUrl = self::APP, string $frontend = self::APP, ?OAuthIssuer $issuer = null): WhityIdConnector
    {
        return new WhityIdConnector(
            $this->globals,
            $this->secrets,
            $this->providers,
            $issuer ?? $this->issuer,
            self::WHITY_ID . '/',
            $appUrl,
            $frontend,
            'Example Bakery',
            function (string $url, array $params): ?array {
                $this->calls[] = ['FORM', $url, $params, []];
                return $this->reply($url);
            },
            function (string $url, array $payload, array $headers = []): ?array {
                $this->calls[] = ['JSON', $url, $payload, $headers];
                return $this->reply($url);
            },
            fn (): int => $this->now,
        );
    }

    /** @return array<mixed>|null */
    private function reply(string $url): ?array
    {
        $queue = $this->replies[$url] ?? [];
        $reply = array_shift($queue);
        $this->replies[$url] = $queue;
        return $reply;
    }

    /** @return array<string, string> The query of the Whity ID connect address. */
    private function start(WhityIdConnector $connector, ?int $actor = 7): array
    {
        $url = $connector->start($actor);
        self::assertStringStartsWith(self::WHITY_ID . WhityIdConnector::CONNECT_PATH . '?', $url);
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        return $query;
    }

    /** @param array<string, mixed> $overrides */
    private function scriptClaim(array $overrides = []): void
    {
        $this->replies[self::WHITY_ID . WhityIdConnector::CLAIM_PATH][] = $overrides + [
            'issuer' => self::WHITY_ID,
            'client_id' => self::CLIENT,
            'client_secret' => self::SECRET,
            'sso_key' => 'whity_id',
            'instance_id' => 'inst_42',
        ];
    }

    private function scriptCheck(string $status = 'connected', ?string $reason = null): void
    {
        $this->replies[self::WHITY_ID . WhityIdConnector::CHECK_PATH][] = ['status' => $status, 'reason' => $reason];
    }

    /** @return array<string, mixed> */
    private function connect(?int $actor = 7): array
    {
        $connector = $this->connector();
        $query = $this->start($connector, $actor);
        $this->scriptClaim();
        $this->scriptCheck();
        return $connector->complete('code-1', $query['state'], $actor);
    }

    public function testStartSendsTheOperatorToWhityIdWithPkceAndAReturnOnThisOrigin(): void
    {
        $query = $this->start($this->connector());

        self::assertSame(self::APP, $query['app_url']);
        self::assertSame('Example Bakery', $query['name']);
        self::assertSame(self::APP . '/admin/settings/whity-id/connected', $query['return_uri']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['code_challenge']);
        self::assertNotSame('', $query['state']);
        self::assertStringNotContainsString($query['state'], (string) $this->globals->get(WhityIdConnector::PENDING_KEY), 'The pending connect is encrypted.');
    }

    public function testCompleteClaimsWithTheVerifierSavesAGlobalTrustProviderAndTheIssuerThenChecks(): void
    {
        $connector = $this->connector();
        $query = $this->start($connector);
        $this->scriptClaim();
        $this->scriptCheck();

        $status = $connector->complete('code-1', $query['state'], 7);

        // The claim: the code, the verifier that hashes to the challenge sent, and this address.
        [$kind, $url, $claim] = $this->calls[0];
        self::assertSame(['FORM', self::WHITY_ID . '/api/instances/claim'], [$kind, $url]);
        self::assertSame('code-1', $claim['code']);
        self::assertSame(self::APP, $claim['app_url']);
        self::assertSame(
            $query['code_challenge'],
            rtrim(strtr(base64_encode(hash('sha256', (string) $claim['code_verifier'], true)), '+/', '-_'), '='),
        );

        // The provider: system tenant (global trust), key whity_id, secret encrypted at rest.
        $provider = $this->providers->findByProviderKey(0, 'whity_id');
        self::assertNotNull($provider);
        self::assertSame(self::CLIENT, $provider['client_id']);
        self::assertSame(self::WHITY_ID, $provider['issuer']);
        self::assertTrue($provider['enabled']);
        $ciphertext = (string) $this->providers->findClientSecretCiphertext((int) $provider['id'], 0);
        self::assertNotSame(self::SECRET, $ciphertext);
        self::assertSame(self::SECRET, $this->secrets->decrypt($ciphertext));

        // The issuer, so /mcp starts accepting Whity ID's tokens.
        self::assertSame(self::WHITY_ID, $this->issuer->current());

        // The check, with the client's own credentials.
        [$kind, $url, , $headers] = $this->calls[1];
        self::assertSame(['JSON', self::WHITY_ID . '/api/instances/check'], [$kind, $url]);
        self::assertSame('Basic ' . base64_encode(self::CLIENT . ':' . self::SECRET), $headers['Authorization']);

        self::assertTrue($status['connected']);
        self::assertSame('connected', $status['status']);
        self::assertSame('inst_42', $status['instance_id']);
        self::assertSame((int) $provider['id'], $status['provider_id']);
        self::assertStringNotContainsString(self::SECRET, (string) json_encode($status));
        self::assertStringNotContainsString(self::SECRET, (string) $this->globals->get(WhityIdConnector::CONNECTION_KEY));
    }

    public function testTheCodeIsSingleUseAndAForgedStateCancelsNothing(): void
    {
        $connector = $this->connector();
        $query = $this->start($connector);

        try {
            $connector->complete('code-1', 'forged', 7);
            self::fail('A forged state must be refused.');
        } catch (WhityIdConnectException $e) {
            self::assertSame(422, $e->status);
        }
        self::assertSame([], $this->calls, 'Nothing is claimed for a forged state.');

        $this->scriptClaim();
        $this->scriptCheck();
        $connector->complete('code-1', $query['state'], 7);

        $this->expectExceptionObject(new WhityIdConnectException('This connection has expired or was not started here. Connect again.', 422));
        $connector->complete('code-1', $query['state'], 7);
    }

    public function testAnExpiredConnectIsRefused(): void
    {
        $connector = $this->connector();
        $query = $this->start($connector);
        $this->now += 601;

        $this->expectException(WhityIdConnectException::class);
        $connector->complete('code-1', $query['state'], 7);
    }

    public function testOnlyThePersonWhoStartedItFinishesIt(): void
    {
        $connector = $this->connector();
        $query = $this->start($connector, 7);

        try {
            $connector->complete('code-1', $query['state'], 8);
            self::fail('Another person must not finish it.');
        } catch (WhityIdConnectException $e) {
            self::assertSame(403, $e->status);
        }
        self::assertSame([], $this->calls);
    }

    public function testAClaimNamingAnotherIssuerIsRefusedAndNothingIsSaved(): void
    {
        $connector = $this->connector();
        $query = $this->start($connector);
        $this->scriptClaim(['issuer' => 'https://evil.example.test']);

        try {
            $connector->complete('code-1', $query['state'], 7);
            self::fail('Another issuer must be refused.');
        } catch (WhityIdConnectException $e) {
            self::assertSame(502, $e->status);
        }
        self::assertNull($this->providers->findByProviderKey(0, 'whity_id'));
        self::assertNull($this->issuer->current());
    }

    public function testARefusedClaimSavesNothing(): void
    {
        $connector = $this->connector();
        $query = $this->start($connector);
        $this->replies[self::WHITY_ID . WhityIdConnector::CLAIM_PATH][] = ['error' => 'invalid_grant'];

        $this->expectException(WhityIdConnectException::class);
        try {
            $connector->complete('code-1', $query['state'], 7);
        } finally {
            self::assertNull($this->providers->findByProviderKey(0, 'whity_id'));
            self::assertFalse($connector->status()['connected']);
        }
    }

    public function testConnectingAgainUpdatesTheExistingProvider(): void
    {
        $this->providers->insert(0, [
            'provider_key' => 'whity_id',
            'display_name' => 'Whity ID (ours)',
            'client_id' => 'old-client',
            'issuer' => self::WHITY_ID,
            'enabled' => false,
        ]);

        $this->connect();

        $rows = $this->pdo->query("SELECT COUNT(*) FROM identity_providers WHERE provider_key = 'whity_id'");
        self::assertNotFalse($rows);
        self::assertSame(1, (int) $rows->fetchColumn());
        $provider = $this->providers->findByProviderKey(0, 'whity_id');
        self::assertNotNull($provider);
        self::assertSame(self::CLIENT, $provider['client_id']);
        self::assertSame('Whity ID (ours)', $provider['display_name'], 'The operator\'s own name is kept.');
        self::assertTrue($provider['enabled']);
    }

    public function testCheckAgainRecordsWhityIdsAnswerInPlainWords(): void
    {
        $this->connect();
        $this->scriptCheck('check_failed', "Your instance doesn't name Whity ID yet.");

        $status = $this->connector()->check();

        self::assertSame('check_failed', $status['status']);
        self::assertSame("Your instance doesn't name Whity ID yet.", $status['reason']);
        self::assertNotNull($status['checked_at']);
    }

    public function testCheckWhenWhityIdCannotBeReachedSaysSo(): void
    {
        $this->connect();
        $this->replies[self::WHITY_ID . WhityIdConnector::CHECK_PATH][] = null;

        $status = $this->connector()->check();

        self::assertSame('unreachable', $status['status']);
        self::assertTrue($status['connected']);
    }

    public function testCheckWhenNotConnectedIsAConflict(): void
    {
        $this->expectExceptionObject(new WhityIdConnectException('This installation is not connected to Whity ID.', 409));
        $this->connector()->check();
    }

    public function testDisconnectRemovesTheProviderAndTheIssuerThenSwitchesTheInstanceOff(): void
    {
        $this->connect();
        $this->replies[self::WHITY_ID . WhityIdConnector::DISCONNECT_PATH][] = ['status' => 'switched_off'];

        self::assertTrue($this->connector()->disconnect());

        self::assertNull($this->providers->findByProviderKey(0, 'whity_id'));
        self::assertNull($this->issuer->current());
        self::assertFalse($this->connector()->status()['connected']);
        $last = end($this->calls);
        self::assertNotFalse($last);
        self::assertSame(['JSON', self::WHITY_ID . '/api/instances/disconnect'], [$last[0], $last[1]]);
        self::assertSame('Basic ' . base64_encode(self::CLIENT . ':' . self::SECRET), $last[3]['Authorization']);
    }

    public function testDisconnectHereStillWorksWhenWhityIdCannotBeReached(): void
    {
        $this->connect();

        self::assertFalse($this->connector()->disconnect());
        self::assertNull($this->providers->findByProviderKey(0, 'whity_id'));
        self::assertNull($this->issuer->current());
    }

    public function testAnAddressWithAPathOrPlainHttpCannotConnect(): void
    {
        foreach (['https://bakery.example.test/app', 'http://bakery.example.test', ''] as $appUrl) {
            try {
                $this->connector($appUrl, $appUrl)->start(7);
                self::fail("{$appUrl} must be refused.");
            } catch (WhityIdConnectException $e) {
                self::assertSame(422, $e->status);
            }
        }
        self::assertStringStartsWith(self::WHITY_ID, $this->connector('http://localhost:8080', 'http://localhost:8080')->start(7));
    }

    public function testTheWebAppMustShareTheApisAddress(): void
    {
        $this->expectExceptionObject(new WhityIdConnectException(
            'Connecting needs the web app and the API on one address (FRONTEND_URL and APP_URL).',
            422,
        ));
        $this->connector(self::APP, 'https://app.example.test')->start(7);
    }

    public function testAServerConfiguredForAnotherIssuerCannotConnectAndSaysSo(): void
    {
        $env = new OAuthIssuer($this->globals, ['MCP_OAUTH_ISSUER' => 'https://auth.example.test']);

        $status = $this->connector(issuer: $env)->status();
        self::assertTrue($status['set_by_environment']);
        self::assertSame('https://auth.example.test', $status['environment_issuer']);

        $this->expectException(WhityIdConnectException::class);
        $this->connector(issuer: $env)->start(7);
    }

    public function testOnlyTheOperatorUsesTheApi(): void
    {
        $handler = new WhityIdConnectionApiHandler($this->connector());

        TenantContext::setTenantId(5);
        foreach (['status', 'connect', 'complete', 'check', 'disconnect'] as $method) {
            self::assertSame(403, $handler->{$method}(new Request('POST', '/'))->getStatusCode(), $method);
        }

        TenantContext::reset();
        TenantContext::setTenantId(0);
        $response = $handler->connect(new Request('POST', '/'));
        self::assertSame(200, $response->getStatusCode());
        self::assertStringStartsWith(self::WHITY_ID, json_decode($response->getBody(), true)['data']['url']);
        self::assertSame(422, $handler->complete(new Request('POST', '/', [], '{}'))->getStatusCode());
    }
}
