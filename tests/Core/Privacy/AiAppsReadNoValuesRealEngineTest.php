<?php

declare(strict_types=1);

namespace Tests\Core\Privacy;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AuditLogApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\OpenAPI\CoreApiSchemas;

/**
 * The activity log for a connected AI app (WHIT-1844): that something was done,
 * when and by whom, never the values. On the web every screen reads as before.
 */
final class AiAppsReadNoValuesRealEngineTest extends TestCase
{
    private const TEACHER = 10;
    private const LEARNER = 11;

    private PDO $pdo;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        TenantContext::setTenantId(1);
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES (100, 'teacher', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'admin', CURRENT_TIMESTAMP)");
        foreach ([self::TEACHER => ['Tala Teacher', 100], self::LEARNER => ['Lina Learner', 101]] as $id => [$name, $role]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary) VALUES ({$id}, 1, {$role}, 'active', TRUE)");
        }
        foreach (['teacher-key' => [self::TEACHER, 'Lesson helper'], 'learner-key' => [self::LEARNER, 'Homework of Lina']] as $jti => [$owner, $name]) {
            $this->pdo->exec("INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, principal_kind, scope, expires_at, created_at) VALUES ('{$jti}', {$owner}, 1, '{$name}', 'agent', '[]', '2030-01-01 00:00:00', CURRENT_TIMESTAMP)");
        }

        $this->seed('mcp.tools.call', 'tool', null, ['tool' => 'patch_api_users_id', 'outcome' => 'ok', 'args' => ['name' => 'Value-One', 'phone' => '+962 7 Value-One']], 'teacher-key', self::TEACHER);
        $this->seed('mcp.tools.call', 'tool', null, ['tool' => 'get_api_me', 'outcome' => 'ok', 'args' => ['credentials' => 'Old-Login', 'config' => ['host' => 'mail.example.test', 'api_key' => 'Old-Login'], 'body' => '{"client_secret":"Old-Login"}']], 'learner-key', self::LEARNER);
        $this->seed('form.published', 'form', 70, ['title' => 'Value-Two', 'note' => 'Value-Three']);
        $this->seed('role.updated', 'role', 100, ['changes' => ['description' => 'Value-Four'], '_origin' => 'api_key', '_origin_api_key' => 5]);
        // A plugin names its own entries; a key called `tool` there is a value like any other.
        $this->seed('acme:task.done', 'acme:task', 4, ['tool' => 'Value-Five', 'outcome' => 'Value-Six', '_origin' => 'Value-Seven']);
        // A list for an operation that does not exist is recorded under the name the app sent.
        $this->seed('mcp.tools.call', 'tool', null, ['tool' => 'Value-Nine', 'list_of' => 2, 'outcome' => 'refused']);
        $this->seed('settings.changed', null, null, ['value' => 'Value-Eight', '_origin' => 'cli'], actor: null);
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        ToolDeriver::clearCache();
    }

    public function testAnAiAppReadsThatItWasDoneAndNeverTheValues(): void
    {
        foreach ($this->reads() as $what => $read) {
            $web = $read();
            if ($what === 'export') {
                // WHIT-2159: a file that leaves Whity never holds them, whoever asked for it.
                self::assertStringNotContainsString('Value-', $web, $what);
            } else {
                self::assertStringContainsString('Value-One', $web, "{$what}: the web keeps the values");
            }
            self::assertStringContainsString('192.0.2.7', $web, $what);
            // WHIT-2052: an entry from before may hold login details; the log is sealed, so they are covered when shown.
            self::assertStringNotContainsString('Old-Login', $web, $what);

            $app = self::asAiApp($read);
            self::assertStringNotContainsString('Value-', $app, $what);
            self::assertStringNotContainsString('192.0.2.7', $app, $what);
            self::assertStringContainsString('Tala Teacher', $app, "{$what}: by whom");
            self::assertStringContainsString('patch_api_users_id', $app, "{$what}: which operation");
            self::assertSame($read(), $web, "{$what}: the web reads the same afterwards");
        }
    }

    public function testEveryEntryIsStillThereWithWhenAndByWhom(): void
    {
        $rows = array_column(json_decode(self::asAiApp($this->reads()['list']), true)['data'], null, 'action');
        self::assertCount(5, $rows, 'three calls share an action');

        $call = array_values(array_filter(json_decode(self::asAiApp($this->reads()['list']), true)['data'], static fn (array $r): bool => $r['actor']['forPerson'] === 'Tala Teacher'))[0];
        self::assertEquals(['tool' => 'patch_api_users_id', 'outcome' => 'ok'], $call['metadata']);
        self::assertSame('Lesson helper', $call['actor']['agent']);
        self::assertNotNull($call['createdAt']);

        self::assertSame('a record', $rows['form.published']['target']['name']);
        self::assertSame('teacher', $rows['role.updated']['target']['name']);
        self::assertSame('Through an API key', $rows['role.updated']['how']);
        self::assertSame([], $rows['acme:task.done']['metadata']);
        self::assertSame('Whity', $rows['settings.changed']['actor']['name'], 'the system, not a person');
    }

    /** Somebody may put their own name in the name of their connection. */
    public function testAPrivatePersonsConnectionIsNotNamedEither(): void
    {
        $facets = fn (): string => $this->api()->facets($this->get('/api/audit-logs/facets'))->getBody();
        foreach ([$this->reads()['list'], $facets] as $read) {
            self::assertStringContainsString('Homework of Lina', $read());
            $app = self::asAiApp($read);
            self::assertStringNotContainsString('Lina', $app);
            self::assertStringContainsString('Lesson helper', $app);
        }
        self::assertStringContainsString(PrivatePeople::NAME, self::asAiApp($this->reads()['list']));
    }

    public function testAnAiAppHasNothingToChangeTheLogWith(): void
    {
        $deriver = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), null, static fn (string $m): null => null);
        $offered = [];
        foreach (CoreApiSchemas::routes() as $route) {
            if (!str_contains($route['path'], 'audit')) {
                continue;
            }
            foreach (array_column($deriver->deriveTools(), 'name') as $name) {
                $declaration = $deriver->findDeclarationByName((string) $name);
                if (($declaration['path'] ?? null) === $route['path'] && $deriver->isExposed((string) $name)) {
                    $offered[(string) $declaration['method']] = true;
                }
            }
        }
        self::assertSame(['GET'], array_keys($offered));
    }

    /** @return array<string, \Closure(): string> */
    private function reads(): array
    {
        $api = $this->api();

        return [
            'list' => fn (): string => $api->list($this->get('/api/audit-logs?source=audit'))->getBody(),
            'the merged list' => fn (): string => $api->list($this->get('/api/audit-logs'))->getBody(),
            'own' => fn (): string => $api->listOwn($this->get('/api/me/audit-logs'))->getBody(),
            'export' => static function () use ($api): string {
                $stream = fopen('php://memory', 'w+b');
                self::assertNotFalse($stream);
                $api->writeNdjsonExport($stream, 1, ['technical' => '1']);
                rewind($stream);

                return (string) stream_get_contents($stream);
            },
        ];
    }

    private function api(): AuditLogApiHandler
    {
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);

        return new AuditLogApiHandler($this->pdo, $roles);
    }

    /** @param array<string, mixed> $metadata */
    private function seed(string $action, ?string $type, ?int $target, array $metadata, ?string $agent = null, ?int $actor = self::TEACHER): void
    {
        $this->pdo->prepare("INSERT INTO audit_log (tenant_id, actor_user_id, actor_kind, agent_principal_id, on_behalf_of_profile_id, action, target_type, target_id, metadata, ip_address, created_at) VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, '192.0.2.7', CURRENT_TIMESTAMP)")
            ->execute([$actor, $agent !== null ? 'agent' : ($actor === null ? null : 'person'), $agent, $agent !== null ? $actor : null, $action, $type, $target, json_encode($metadata)]);
    }

    private static function asAiApp(callable $call): mixed
    {
        return McpCallerScope::runAs((object) ['profile_id' => self::TEACHER], $call);
    }

    private function get(string $path): Request
    {
        $request = new Request('GET', $path);
        $request->user = (object) ['profile_id' => self::TEACHER, 'tenant_id' => 1];

        return $request;
    }
}
