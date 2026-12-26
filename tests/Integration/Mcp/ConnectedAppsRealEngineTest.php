<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ConnectedAppsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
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
    private array $logged = [];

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
        $log = function (string $action, array $options): void {
            $this->logged[] = [$action, $options];
        };
        $this->apps = new ConnectedApps($this->pdo, $hooks, new class ($log) implements AuditLoggerInterface {
            public function __construct(private readonly \Closure $log)
            {
            }

            public function record(string $action, array $options = []): void
            {
                ($this->log)($action, $options);
            }
        });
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

    public function testARemovedAppIsRefusedUntilItsPersonConnectsItAnew(): void
    {
        $id = $this->connected($this->claude(connectedAt: time() - 60));

        self::assertTrue($this->apps->revoke($id, self::TENANT, self::RANA, self::RANA));
        self::assertFalse($this->apps->revoke($id, self::TENANT, self::RANA, self::RANA), 'already removed');
        self::assertFalse($this->apps->admit($this->claude(connectedAt: time() - 60), null, null), 'a renewed token says the same time');

        self::assertTrue($this->apps->admit($this->claude(connectedAt: time() + 5), null, null), 'allowed since');
        self::assertNull($this->apps->list(self::TENANT, self::RANA)[0]['revokedAt']);
        self::assertSame([Events::MCP_APP_CONNECTED, Events::MCP_APP_REVOKED, Events::MCP_APP_CONNECTED], array_column($this->heard, 0));
        self::assertSame('owner', $this->heard[1][1]['by']);
        self::assertSame(['mcp.app.revoked', 'mcp.app.refused', 'mcp.app.allowed'], array_column($this->logged, 0));
    }

    public function testWithoutThatTimeSigningInAgainIsNotEnough(): void
    {
        $silent = $this->silent('token-1');
        $id     = $this->connected($silent);
        $this->apps->revoke($id, self::TENANT, self::RANA, self::RANA);

        self::assertFalse($this->apps->admit($this->silent('token-2'), 'Claude', null), 'a new token may be a renewed one');
        self::assertSame(ConnectedApps::ALLOWED, $this->apps->allow($id, self::TENANT, self::RANA, false));
        self::assertTrue($this->apps->admit($this->silent('token-3'), null, null));
        self::assertSame(ConnectedApps::NOT_FOUND, $this->apps->allow($id, self::TENANT, self::RANA, false), 'it has access already');
    }

    public function testOnlyAnAdministratorAllowsWhatOneRemoved(): void
    {
        $id = $this->connected($this->claude(connectedAt: time() - 60));
        $this->apps->revoke($id, self::TENANT, null, self::OMAR);

        self::assertFalse($this->apps->admit($this->claude(connectedAt: time() + 5), null, null), 'connecting it anew does not undo it');
        self::assertSame(ConnectedApps::NOT_YOURS, $this->apps->allow($id, self::TENANT, self::RANA, false));
        self::assertSame(ConnectedApps::ALLOWED, $this->apps->allow($id, self::TENANT, self::OMAR, true));
        self::assertTrue($this->apps->admit($this->claude(connectedAt: time() - 60), null, null));
    }

    public function testAnAdministratorDoesNotAllowWhatThePersonRemoved(): void
    {
        $id = $this->connected($this->claude());
        $this->apps->revoke($id, self::TENANT, self::RANA, self::RANA);

        self::assertSame(ConnectedApps::NOT_YOURS, $this->apps->allow($id, self::TENANT, self::OMAR, true));
        self::assertSame(ConnectedApps::NOT_FOUND, $this->apps->allow($id, self::TENANT, self::OMAR, false), 'nor anybody else');
        self::assertSame(ConnectedApps::NOT_FOUND, $this->apps->allow($id, 0, self::RANA, false), 'nor from another workspace');
        self::assertNotNull($this->apps->list(self::TENANT, self::RANA)[0]['revokedAt']);
    }

    public function testAnAppNobodyChoseToRemoveIsAllowedByItsPerson(): void
    {
        $id = $this->connected($this->claude(connectedAt: time() - 60));
        // As leaving the workspace writes it: no name of who removed it.
        $this->pdo->exec('UPDATE mcp_connected_apps SET revoked_at = CURRENT_TIMESTAMP WHERE tenant_id = ' . self::TENANT);

        self::assertFalse($this->apps->admit($this->claude(connectedAt: time() - 60), null, null));
        self::assertSame(ConnectedApps::NOT_YOURS, $this->apps->allow($id, self::TENANT, self::OMAR, true));
        self::assertSame(ConnectedApps::ALLOWED, $this->apps->allow($id, self::TENANT, self::RANA, false));
    }

    public function testTheLogSaysWhoRemovedItAndATryOnceADay(): void
    {
        $id = $this->connected($this->claude());
        $this->apps->revoke($id, self::TENANT, null, self::OMAR);
        $this->apps->admit($this->claude(), null, null);
        $this->apps->admit($this->claude(), null, null);
        self::assertSame(['mcp.app.revoked', 'mcp.app.refused'], array_column($this->logged, 0));
        self::assertSame([self::OMAR, self::RANA], array_column(array_column($this->logged, 1), 'actor_user_id'));
        self::assertSame(['name' => 'Claude', 'kind' => 'oauth', 'profile_id' => self::RANA, 'by' => 'admin'], $this->logged[0][1]['metadata']);

        $this->pdo->prepare('UPDATE mcp_connected_apps SET refused_at = ? WHERE tenant_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 90000), self::TENANT]);
        $this->apps->admit($this->claude(), null, null);
        $this->apps->allow($id, self::TENANT, self::OMAR, true);
        self::assertSame(['mcp.app.revoked', 'mcp.app.refused', 'mcp.app.refused', 'mcp.app.allowed'], array_column($this->logged, 0));
    }

    public function testOnlyAPersonAllowsAnAppAgain(): void
    {
        $id  = $this->connected($this->claude());
        $api = new ConnectedAppsApiHandler($this->apps, $this->createMock(RoleChecker::class));
        $this->apps->revoke($id, self::TENANT, self::RANA, self::RANA);

        $app = $this->as(self::RANA);
        $app->user = (object) ['profile_id' => self::RANA, 'type' => 'mcp'];
        self::assertSame(403, $api->allowMine($app, ['id' => (string) $id])->getStatusCode());
        self::assertSame(403, $api->allowAny($this->as(self::RANA), ['id' => (string) $id])->getStatusCode(), 'without the right');
        self::assertTrue(json_decode($api->listMine($this->as(self::RANA), [])->getBody(), true)['apps'][0]['canAllow']);
        self::assertSame(200, $api->allowMine($this->as(self::RANA), ['id' => (string) $id])->getStatusCode());
        self::assertSame(404, $api->allowMine($this->as(self::RANA), ['id' => (string) $id])->getStatusCode());
    }

    public function testARemovedPersonalKeyStaysRefused(): void
    {
        $key = new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'user', ['tools:call'], 'jti-key-1');
        $this->apps->admit($key, 'Claude Code', null);
        $this->apps->revoke($this->apps->list(self::TENANT, self::RANA)[0]['id'], self::TENANT, null, self::OMAR);

        self::assertFalse($this->apps->admit($key, null, null));
        self::assertSame(ConnectedApps::IS_A_KEY, $this->apps->allow($this->apps->list(self::TENANT, self::RANA)[0]['id'], self::TENANT, self::OMAR, true));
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
        $validator->method('validateBearerForMcp')->willReturn($this->claude(connectedAt: time() - 60));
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
        self::assertSame(ConnectedApps::REFUSED, $refused['error']['message']);

        $told = new Dispatcher(['ping' => new PingHandler()], $validator, connectedApp: static fn (): string => 'In your language');
        self::assertSame('In your language', json_decode($told->handle('{"jsonrpc":"2.0","method":"ping","id":3}', 'bearer'), true)['error']['message']);
    }

    public function testAFailedRecordDoesNotFailTheCall(): void
    {
        TenantContext::reset(); // the transport sets the workspace from the token
        $validator = $this->createMock(TokenValidator::class);
        $validator->method('validateBearerForMcp')->willReturn($this->claude());
        $dispatcher = new Dispatcher(['ping' => new PingHandler()], $validator, connectedApp: static fn (): bool => throw new \RuntimeException('database is down'));

        self::assertArrayHasKey('result', json_decode($dispatcher->handle('{"jsonrpc":"2.0","method":"ping","id":1}', 'bearer'), true));
    }

    private function connected(McpPrincipal $app): int
    {
        self::assertTrue($this->apps->admit($app, 'Claude', null));

        return $this->apps->list(self::TENANT, self::RANA)[0]['id'];
    }

    /** An app whose sign-in server does not say when the person allowed it. */
    private function silent(string $token): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:' . $token, clientId: 'client-claude');
    }

    private function claude(?int $connectedAt = null): McpPrincipal
    {
        return new McpPrincipal(self::RANA, self::RANA, self::TENANT, 'oauth', ['tools:call'], 'oauth:token-' . ($connectedAt ?? 0), clientId: 'client-claude', connectedAt: $connectedAt ?? time());
    }

    private function as(int $profileId): Request
    {
        $request       = new Request('GET', '/api/mcp/apps', [], '');
        $request->user = (object) ['profile_id' => $profileId];
        return $request;
    }
}
