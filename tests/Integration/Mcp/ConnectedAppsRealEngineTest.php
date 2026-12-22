<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ConnectedAppsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\Lifecycle\InitializeHandler;
use Whity\Mcp\Lifecycle\PingHandler;
use Whity\Sdk\Hooks\Events;

/**
 * WHIT-1670: an AI app is recorded the first time it uses a token, people see
 * their apps and remove one, and a removed app is refused until it signs in
 * again.
 */
final class ConnectedAppsRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const RANA   = 101;
    private const OMAR   = 202;

    private PDO $pdo;
    private ConnectedApps $apps;

    /** @var list<array{string, array<string, mixed>}> */
    private array $heard = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        foreach ([self::RANA => 'Rana', self::OMAR => 'Omar'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $hooks = new HookManager();
        foreach ([Events::MCP_APP_CONNECTED, Events::MCP_APP_REVOKED] as $event) {
            $hooks->listen($event, function (array $payload) use ($event): array {
                $this->heard[] = [$event, $payload];
                return $payload;
            });
        }
        $this->apps = new ConnectedApps($this->pdo, $hooks);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAnAppIsRecordedOnceAndAnnouncedWithoutItsToken(): void
    {
        self::assertTrue($this->apps->admit($this->claude(), 'Claude', 'exams'));
        self::assertTrue($this->apps->admit($this->claude(), null, 'exams'));

        $apps = $this->apps->list(self::TENANT, self::RANA);
        self::assertCount(1, $apps);
        self::assertSame('Claude', $apps[0]['name']);
        self::assertSame('oauth', $apps[0]['kind']);
        self::assertSame('exams', $apps[0]['address']);
        self::assertNull($apps[0]['revokedAt']);

        self::assertCount(1, $this->heard);
        [$event, $payload] = $this->heard[0];
        self::assertSame(Events::MCP_APP_CONNECTED, $event);
        self::assertSame(['tenant_id', 'app_id', 'profile_id', 'name', 'kind'], array_keys($payload));
        $rows = $this->pdo->query('SELECT * FROM mcp_connected_apps');
        self::assertNotFalse($rows);
        self::assertStringNotContainsString('client-claude', (string) json_encode($rows->fetchAll()), 'the client id is stored hashed');
    }

    public function testAnAppNeverRecordedIsNotNamed(): void
    {
        self::assertNull($this->apps->callingApp($this->claude()));
    }

    public function testACallSaysWhichAppMadeIt(): void
    {
        $this->apps->admit($this->claude(), 'Claude', null);
        $key = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'user', ['tools:call'], 'jti-key-1');
        $this->apps->admit($key, 'Other app', null);

        $app = $this->apps->callingApp($this->claude());
        self::assertNotNull($app);
        self::assertSame(['Claude', 'oauth'], [$app->name, $app->kind]);
        self::assertContains($app->id, array_column($this->apps->list(self::TENANT, self::RANA), 'id'));
        self::assertSame('Other app', $this->apps->callingApp($key)?->name, 'the app that calls, not the last one used');

        // Another person's or a browser session's call names none of them.
        self::assertNull($this->apps->callingApp(new McpPrincipal(self::OMAR, self::OMAR, self::TENANT, 'user', ['tools:call'], 'jti-key-1')));
        self::assertNull($this->apps->callingApp(new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'session', ['tools:call'], 'jti-web')));
    }

    public function testARemovedAppIsNotNamed(): void
    {
        $this->apps->admit($this->claude(), 'Claude', null);
        $this->apps->revoke($this->apps->list(self::TENANT, self::RANA)[0]['id'], self::TENANT, self::RANA, self::RANA);

        self::assertNull($this->apps->callingApp($this->claude()));
    }

    public function testARemovedAppIsRefusedUntilItSignsInAgain(): void
    {
        $this->apps->admit($this->claude(issuedAt: time() - 60), 'Claude', null);
        $id = $this->apps->list(self::TENANT, self::RANA)[0]['id'];

        self::assertTrue($this->apps->revoke($id, self::TENANT, self::RANA, self::RANA));
        self::assertFalse($this->apps->revoke($id, self::TENANT, self::RANA, self::RANA), 'already removed');
        self::assertFalse($this->apps->admit($this->claude(issuedAt: time() - 60), null, null), 'its old token is refused');

        self::assertTrue($this->apps->admit($this->claude(issuedAt: time() + 5), null, null), 'a token issued since works');
        self::assertNull($this->apps->list(self::TENANT, self::RANA)[0]['revokedAt']);
        self::assertSame([Events::MCP_APP_CONNECTED, Events::MCP_APP_REVOKED, Events::MCP_APP_CONNECTED], array_column($this->heard, 0));
        self::assertSame('owner', $this->heard[1][1]['by']);
    }

    public function testARemovedPersonalKeyStaysRefused(): void
    {
        $key = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'user', ['tools:call'], 'jti-key-1');
        $this->apps->admit($key, 'Claude Code', null);
        $this->apps->revoke($this->apps->list(self::TENANT, self::RANA)[0]['id'], self::TENANT, null, self::OMAR);

        self::assertFalse($this->apps->admit($key, null, null));
        self::assertSame('admin', $this->heard[1][1]['by']);
    }

    public function testPeopleSeeTheirOwnAppsAndManagersSeeAll(): void
    {
        $this->apps->admit($this->claude(), 'Claude', null);
        $this->apps->admit(new McpPrincipal(self::OMAR, self::OMAR, self::TENANT, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-agent', agentName: 'Billing assistant'), null, null);

        $roles = $this->createMock(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(static fn (int $profile): bool => $profile === self::OMAR);
        $api = new ConnectedAppsApiHandler($this->apps, $roles);

        $mine = json_decode($api->listMine($this->as(self::RANA), [])->getBody(), true)['apps'];
        self::assertSame(['Claude'], array_column($mine, 'name'));
        self::assertSame(403, $api->listAll($this->as(self::RANA), [])->getStatusCode());
        self::assertCount(2, json_decode($api->listAll($this->as(self::OMAR), [])->getBody(), true)['apps']);

        $claude = (string) $mine[0]['id'];
        self::assertSame(404, $api->revokeMine($this->as(self::OMAR), ['id' => $claude])->getStatusCode(), "not Omar's own app");
        self::assertSame(200, $api->revokeAny($this->as(self::OMAR), ['id' => $claude])->getStatusCode());
    }

    public function testABrowserSessionIsNoApp(): void
    {
        self::assertTrue($this->apps->admit(new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'session', [], 'session-1'), null, null));
        self::assertSame([], $this->apps->list(self::TENANT, null));
    }

    public function testTheTransportRecordsTheHandshakeNameAndRefusesARemovedApp(): void
    {
        TenantContext::reset(); // the transport sets the workspace from the token
        $validator = $this->createMock(TokenValidator::class);
        $validator->method('validateBearerForMcp')->willReturn($this->claude(issuedAt: time() - 60));
        $dispatcher = new Dispatcher(
            ['initialize' => new InitializeHandler(listChanged: false), 'ping' => new PingHandler()],
            $validator,
            connectedApp: $this->apps->admit(...),
        );
        $hello = '{"jsonrpc":"2.0","method":"initialize","id":1,"params":{"protocolVersion":"2025-06-18","capabilities":{},"clientInfo":{"name":"Claude","version":"1"}}}';

        self::assertArrayHasKey('result', json_decode($dispatcher->handle($hello, 'bearer'), true));
        $apps = $this->apps->list(self::TENANT, self::RANA);
        self::assertSame('Claude', $apps[0]['name']);

        $this->apps->revoke($apps[0]['id'], self::TENANT, self::RANA, self::RANA);
        $refused = json_decode($dispatcher->handle('{"jsonrpc":"2.0","method":"ping","id":2}', 'bearer'), true);
        self::assertStringContainsString('access to the workspace was removed', $refused['error']['message']);
    }

    public function testAFailedRecordDoesNotFailTheCall(): void
    {
        TenantContext::reset(); // the transport sets the workspace from the token
        $validator = $this->createMock(TokenValidator::class);
        $validator->method('validateBearerForMcp')->willReturn($this->claude());
        $dispatcher = new Dispatcher(['ping' => new PingHandler()], $validator, connectedApp: static fn (): bool => throw new \RuntimeException('database is down'));

        self::assertArrayHasKey('result', json_decode($dispatcher->handle('{"jsonrpc":"2.0","method":"ping","id":1}', 'bearer'), true));
    }

    private function claude(?int $issuedAt = null): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:token-' . ($issuedAt ?? 0), clientId: 'client-claude', issuedAt: $issuedAt ?? time());
    }

    private function as(int $profileId): Request
    {
        $request       = new Request('GET', '/api/mcp/apps', [], '');
        $request->user = (object) ['profile_id' => $profileId];
        return $request;
    }
}
