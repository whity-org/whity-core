<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Core\Ai\FakeAiHttp;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AiSettingsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Ai\AiKeys;
use Whity\Core\Ai\AiUsageLedger;
use Whity\Core\Ai\AnthropicProvider;
use Whity\Core\Ai\GeminiProvider;
use Whity\Core\Ai\ProviderCall;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;

/**
 * Settings › AI models (WHIT-1631): keys are write-only, the operator's are
 * the system workspace's alone, and Test connection checks a key without
 * storing it. Scripted HTTP only; the keys are not keys.
 */
final class AiSettingsApiHandlerRealEngineTest extends TestCase
{
    private const KEY = 'sk-ant-test-not-a-real-key-000000004321';

    private PDO $pdo;
    private FakeAiHttp $http;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (0, 'system', 'system') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery') ON CONFLICT DO NOTHING");
        $this->http = new FakeAiHttp();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAStoredKeyIsNeverReadBack(): void
    {
        TenantContext::setTenantId(0);
        $handler = $this->handler();

        $put = $handler->setInstanceKey($this->request('PUT', ['key' => self::KEY]), ['provider' => 'anthropic']);
        $get = $handler->instanceStatus($this->request('GET'));

        $this->assertSame(200, $put->getStatusCode());
        $this->assertStringNotContainsString(self::KEY, $put->getBody());
        $this->assertStringNotContainsString(self::KEY, $get->getBody());
        $data = json_decode($get->getBody(), true)['data'];
        $this->assertSame(['id' => 'anthropic', 'has_key' => true, 'last4' => '4321', 'source' => 'instance'], array_intersect_key($data['providers'][0], array_flip(['id', 'has_key', 'last4', 'source'])));
        $this->assertFalse($data['share_with_workspaces']);
    }

    public function testTheOperatorsKeysBelongToTheSystemWorkspaceOnly(): void
    {
        TenantContext::setTenantId(1);

        $response = $this->handler()->setInstanceKey($this->request('PUT', ['key' => self::KEY]), ['provider' => 'anthropic']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertNull((new GlobalSettingsRepository($this->pdo))->get(AiKeys::keySetting('anthropic')));
    }

    public function testWithoutSettingsManageNothingIsShownOrStored(): void
    {
        TenantContext::setTenantId(1);

        $this->assertSame(403, $this->handler(false)->workspaceStatus($this->request('GET'))->getStatusCode());
        $this->assertSame(403, $this->handler(false)->setWorkspaceKey($this->request('PUT', ['key' => self::KEY]), ['provider' => 'google'])->getStatusCode());
    }

    public function testTestConnectionChecksATypedKeyWithoutStoringIt(): void
    {
        TenantContext::setTenantId(1);
        $this->http->answer(200, ['input_tokens' => 8]);

        $response = $this->handler()->testWorkspaceKey($this->request('POST', ['key' => self::KEY]), ['provider' => 'anthropic']);

        $this->assertSame(['ok' => true], array_intersect_key(json_decode($response->getBody(), true)['data'], ['ok' => 0]));
        $this->assertSame(self::KEY, $this->http->last()['headers']['x-api-key']);
        $this->assertStringEndsWith('/v1/messages/count_tokens', $this->http->last()['url']);
        $this->assertSame(['has_key' => false, 'last4' => null, 'source' => null], $this->keys()->status(1, 'anthropic'));
    }

    public function testATurnedDownKeySaysSoInPlainWords(): void
    {
        TenantContext::setTenantId(1);
        $this->keys()->set(1, 'google', 'AIzaTEST-not-a-real-key-000000000000');
        $this->http->answer(403, ['error' => ['message' => 'Permission denied', 'status' => 'PERMISSION_DENIED']]);

        $data = json_decode($this->handler()->testWorkspaceKey($this->request('POST'), ['provider' => 'google'])->getBody(), true)['data'];

        $this->assertFalse($data['ok']);
        $this->assertSame('key_rejected', $data['reason']);
    }

    public function testRefusesAnUnknownProviderAndSomethingThatIsNotAKey(): void
    {
        TenantContext::setTenantId(1);
        $handler = $this->handler();

        $this->assertSame(404, $handler->setWorkspaceKey($this->request('PUT', ['key' => self::KEY]), ['provider' => 'openai'])->getStatusCode());
        $this->assertSame(422, $handler->setWorkspaceKey($this->request('PUT', ['key' => 'short']), ['provider' => 'anthropic'])->getStatusCode());
        $this->assertSame(422, $handler->setDefaultProvider($this->request('PUT', ['provider' => 'openai']))->getStatusCode());
        $this->assertSame(200, $handler->setDefaultProvider($this->request('PUT', ['provider' => 'google']))->getStatusCode());
        $this->assertSame('google', json_decode($handler->workspaceStatus($this->request('GET'))->getBody(), true)['data']['default_provider']);
    }

    private function handler(bool $grant = true): AiSettingsApiHandler
    {
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn($grant);
        $call = new ProviderCall($this->http, 30, 0);

        return new AiSettingsApiHandler(
            $this->keys(),
            ['anthropic' => new AnthropicProvider($call), 'google' => new GeminiProvider($call)],
            new AiUsageLedger($this->pdo),
            new TenantSettingsRepository($this->pdo),
            $roles,
        );
    }

    private function keys(): AiKeys
    {
        return new AiKeys(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo),
            new EncryptedSecretStore(['t1' => str_repeat('test-key-ring-', 4)], 't1'),
            null,
            [],
        );
    }

    /** @param array<string, mixed>|null $body */
    private function request(string $method, ?array $body = null): Request
    {
        $request = new Request($method, '/api/settings/ai', ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => 1];

        return $request;
    }
}
