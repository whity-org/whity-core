<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\MockRequestFactory;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\UsersApiHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\ProposalTier;
use Whity\Core\ApiKeys\ApiKeyScopes;
use Whity\Core\ApiKeys\ApiKeys;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Keys\KeySecret;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Realtime\AccessEnded;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Seat\SeatService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceLeaving;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Database\Database;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsListHandler;
use Whity\OpenAPI\CoreApiSchemas;

/**
 * Suspending somebody in one workspace, and giving their access back
 * (WHIT-2091): who may, what ends, what waits, and that nothing happens in the
 * person's other workspaces.
 */
final class SuspendMemberRealEngineTest extends TestCase
{
    private const OWNER = 10;
    private const PEOPLE_MANAGER = 11;
    private const LINA = 12;
    private const SARA = 13;
    private const SECRET = 'test-secret-for-suspending-0123456789abcdef';

    private PDO $pdo;
    private JwtParser $jwt;
    private UsersApiHandler $people;
    /** @var list<array{0: list<string>, 1: string}> */
    private array $said = [];

    private HookManager $hooks;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Clinic', 'example-clinic')");
        foreach ([self::OWNER => 'Amro', self::PEOPLE_MANAGER => 'Awss', self::LINA => 'Lina', self::SARA => 'Sara'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        $this->role(101, [CorePermissions::USERS_READ, CorePermissions::USERS_WRITE, CorePermissions::CONTACTS_READ]);
        $this->role(102, [CorePermissions::CONTACTS_READ]);
        $this->role(103, [CorePermissions::CONTACTS_READ, CorePermissions::ROLES_MANAGE]);
        $this->join(self::OWNER, 1, 101);
        $this->join(self::PEOPLE_MANAGER, 1, 101);
        $this->join(self::LINA, 1, 102);
        $this->join(self::LINA, 2, 102);
        $this->join(self::SARA, 1, 103);
        $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, 10)');
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $this->jwt = new JwtParser(self::SECRET);
        $hooks = new HookManager();
        (new AuditLogger($this->pdo))->subscribe($hooks);
        $hub = new RealtimeHub(self::SECRET, function (array $topics, string $data): void {
            $this->said[] = [$topics, $data];
        });
        // As public/index.php wires it.
        (new AccessEnded($hub, static fn (): PDO => $pdo))->subscribe($hooks);
        $this->hooks = $hooks;
        $this->people = new UsersApiHandler($this->pdo, $hooks, null, new RoleGrantGuard($roles));
        MockRequestFactory::setTestTenant(1);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    public function testItEndsTheirSessionsHereAtOnceAndLeavesTheOtherWorkspaceAlone(): void
    {
        $sessions = new SessionService($this->pdo);
        $tokens = new TokenValidator($this->jwt, $this->pdo);
        $held = [];
        foreach ([1, 2] as $workspace) {
            $who = ['profile_id' => self::LINA, 'active_tenant_id' => $workspace, 'email' => 'lina@example.test', 'token_epoch' => 0];
            $held[$workspace] = [
                $this->jwt->create($who),
                $this->jwt->create($who, 3600, 'refresh'),
            ];
            [$open, $renew] = array_map(self::jti(...), $held[$workspace]);
            $sessions->start(self::LINA, $workspace, $open, $renew, gmdate('Y-m-d H:i:s', time() + 3600), 'ua', '198.51.100.7');
        }
        $works = static fn (int $workspace): array => [
            $tokens->validateAccessTokenFromBearer($held[$workspace][0]) !== null,
            $tokens->validateRefreshTokenFromString($held[$workspace][1]) !== null,
        ];
        self::assertSame([[true, true], [true, true]], [$works(1), $works(2)]);

        self::assertSame(200, $this->suspend(self::LINA)->getStatusCode());

        self::assertSame([[false, false], [true, true]], [$works(1), $works(2)]);
        self::assertSame(['2'], $this->column('SELECT tenant_id FROM sessions WHERE profile_id = 12 AND revoked_at IS NULL'));

        // Their open line hears it on their own topic, which nobody else's token opens.
        self::assertCount(1, $this->said);
        [$topics, $data] = $this->said[0];
        self::assertSame('{"access":"ended"}', $data);
        $hub = new RealtimeHub(self::SECRET, static function (): void {
        });
        self::assertContains($topics[0], $hub->subscription(1, self::LINA, false)['topics']);
        self::assertNotContains($topics[0], $hub->subscription(1, self::SARA, true)['topics']);
        self::assertNotContains($topics[0], $hub->subscription(2, self::LINA, true)['topics']);

        // A session that ended stays ended: they sign in again.
        self::assertSame(200, $this->giveBack(self::LINA)->getStatusCode());
        self::assertSame([false, false], $works(1));
    }

    /** Every other way of not being let in any more closes the line too. */
    public function testTheLineClosesHoweverTheyWereStopped(): void
    {
        $hub = new RealtimeHub(self::SECRET, function (array $topics, string $data): void {
            $this->said[] = [$topics, $data];
        });
        $line = static fn (int $workspace): string => array_slice($hub->subscription($workspace, self::LINA, false)['topics'], -1)[0];
        $ended = function (): array {
            $topics = array_merge(...array_column($this->said, 0));
            $this->said = [];
            sort($topics);

            return $topics;
        };

        $this->hooks->dispatch('user.updated', ['id' => self::LINA, 'tenant_id' => 0, 'account_status' => 'inactive']);
        self::assertSame([$line(1), $line(2)], $ended(), 'the whole account, so everywhere');
        $this->hooks->dispatch('user.updated', ['id' => self::LINA, 'tenant_id' => 1, 'role_changed' => true]);
        self::assertSame([], $this->said);

        (new WorkspaceLeaving($this->pdo, new WorkspaceOwnership($this->pdo), null, $this->hooks))->leave(2, self::LINA);
        self::assertSame([$line(2)], $ended(), 'leaving by themself');

        // Nobody else may say it, a plugin on its own topic least of all.
        $hub->toPluginTopic(1, 'exams', 'exam', ['access' => 'ended']);
        $hub->toPeople(1, [self::LINA], ['access' => 'ended']);
        self::assertSame([], $this->said);
    }

    /** An AI app waits for a person whatever it was granted, as for removing; no API key reaches either. */
    public function testAnAppAsksAPersonFirst(): void
    {
        $tools = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components());
        $agent = new McpPrincipal(self::PEOPLE_MANAGER, self::PEOPLE_MANAGER, 1, AgentScopeGrant::AGENT_KIND, ['tools:call', 'grant:users:write=allow', 'grant:users:delete=allow'], 'jti-app');
        foreach (['delete_api_users_id' => ['', 'users:delete'], 'post_api_users_id_suspend' => ['/suspend', 'users:write'], 'post_api_users_id_give_access_back' => ['/give-access-back', 'users:write']] as $name => [$path, $permission]) {
            $tool = $tools->toolFor($name);
            self::assertNotNull($tool, $name);
            self::assertSame(AgentScopeGrant::ASK, ToolsListHandler::agentModeFor($tool, ['requiredPermission' => $permission], $agent), $name);
            self::assertSame(ProposalTier::NEEDS_VERIFYING, ProposalTier::of([$permission], null), $name);
            self::assertNull(ApiKeyScopes::areaOf('/api/v1/users/12' . $path), "no key opens {$name}");
        }
    }

    public function testTheirKeysWaitAndTheirExtraRolesComeBack(): void
    {
        $this->join(self::LINA, 1, 101, primary: false);
        (new ApiKeys($this->pdo))->create(1, self::LINA, ApiKeys::PERSONAL, self::LINA, 'Website', ['contacts' => 'read'], KeySecret::EXPIRY_1_YEAR);

        $this->suspend(self::LINA);
        self::assertSame(['suspended', 'suspended'], $this->statuses(self::LINA, 1));
        self::assertSame(['active'], $this->statuses(self::LINA, 2));
        self::assertSame([null], $this->column('SELECT revoked_at FROM api_keys WHERE profile_id = 12'), 'paused, not ended');

        $this->giveBack(self::LINA);
        self::assertSame(['active', 'active'], $this->statuses(self::LINA, 1));
    }

    public function testBothAreInTheActivityLogWithWhoItWasAbout(): void
    {
        $this->suspend(self::LINA);
        $this->giveBack(self::LINA);

        self::assertSame(
            ['user.suspended:12', 'user.access_given_back:12'],
            $this->column("SELECT action || ':' || target_id FROM audit_log WHERE tenant_id = 1 AND action IN ('user.suspended', 'user.access_given_back') ORDER BY id")
        );
    }

    public function testWhoCanNotBeSuspended(): void
    {
        self::assertSame([409, 'is_owner'], $this->answer($this->suspend(self::OWNER)));
        self::assertSame([409, 'self'], $this->answer($this->suspend(self::PEOPLE_MANAGER)));
        // Somebody with access the caller does not have.
        self::assertSame([403, 'exceeds_your_access'], $this->answer($this->suspend(self::SARA)));
        self::assertSame(404, $this->suspend(999)->getStatusCode());
        $this->suspend(self::LINA);
        self::assertSame([409, 'not_active'], $this->answer($this->suspend(self::LINA)));
        self::assertSame(['active'], $this->statuses(self::SARA, 1));
    }

    /** Another workspace's administrator reaches nobody here, and the System workspace never guesses which one is meant. */
    public function testOnlyInTheWorkspaceTheCallerIsIn(): void
    {
        foreach ([2, 0] as $workspace) {
            MockRequestFactory::setTestTenant($workspace);
            self::assertSame(404, $this->suspend(self::SARA)->getStatusCode());
        }
        self::assertSame(['active'], $this->statuses(self::SARA, 1));
    }

    /** Otherwise suspending and giving back would be a way to hand out what the caller does not have. */
    public function testGivingBackNeedsWhatTheirRolesGive(): void
    {
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = 13");
        self::assertSame([403, 'exceeds_your_access'], $this->answer($this->giveBack(self::SARA)));
        self::assertSame(['suspended'], $this->statuses(self::SARA, 1));
        self::assertSame([409, 'not_suspended'], $this->answer($this->giveBack(self::LINA)));
    }

    /** That one is answered under Approvals. */
    public function testARegistrationThatWasTurnedDownIsNotASuspension(): void
    {
        $this->pdo->exec("UPDATE memberships SET status = 'suspended', rejected_at = CURRENT_TIMESTAMP WHERE profile_id = 12 AND tenant_id = 1");
        self::assertSame([409, 'not_suspended'], $this->answer($this->giveBack(self::LINA)));
        self::assertSame([], $this->listed('?membership_status=suspended'));
    }

    public function testTheListShowsOneOrTheOther(): void
    {
        $this->suspend(self::LINA);
        self::assertSame([12], $this->listed('?membership_status=suspended'));
        self::assertSame([10, 11, 13], $this->listed(''));
        self::assertSame(422, $this->people->list($this->ask('GET', '/api/users?membership_status=gone'))->getStatusCode());
    }

    public function testGivingBackNeedsAFreePlace(): void
    {
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setGlobal(SettingsRegistry::SEATS_ENFORCEMENT, 'block');
        $plan = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $plan->set(1, 'members.max', '3');
        $this->people->useSeats(new SeatService($this->pdo, $plan, $settings));

        $this->suspend(self::LINA);
        self::assertSame([409, 'seat_limit'], $this->answer($this->giveBack(self::LINA)));
        self::assertSame(['suspended'], $this->statuses(self::LINA, 1));

        $plan->set(1, 'members.max', '4');
        self::assertSame(200, $this->giveBack(self::LINA)->getStatusCode());
    }

    private static function jti(string $token): string
    {
        $claims = json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/'), true), true);

        return is_array($claims) ? (string) ($claims['jti'] ?? '') : '';
    }

    private function suspend(int $id): Response
    {
        return $this->people->suspend($this->ask('POST', "/api/users/{$id}/suspend"), ['id' => (string) $id]);
    }

    private function giveBack(int $id): Response
    {
        return $this->people->giveAccessBack($this->ask('POST', "/api/users/{$id}/give-access-back"), ['id' => (string) $id]);
    }

    private function ask(string $method, string $path): Request
    {
        $request = new Request($method, $path, []);
        $request->user = (object) ['profile_id' => self::PEOPLE_MANAGER, 'email' => 'awss@example.test'];

        return $request;
    }

    /** @return array{0: int, 1: string} */
    private function answer(Response $response): array
    {
        $details = json_decode($response->getBody(), true)['details'] ?? [];

        return [$response->getStatusCode(), (string) ($details['code'] ?? $details['reason'] ?? '')];
    }

    /** @return list<int> */
    private function listed(string $query): array
    {
        $ids = array_map(static fn (array $row): int => (int) $row['id'], json_decode($this->people->list($this->ask('GET', '/api/users' . $query))->getBody(), true)['data']);
        sort($ids);

        return $ids;
    }

    /** @return list<string|null> */
    private function statuses(int $profileId, int $tenantId): array
    {
        return $this->column("SELECT status FROM memberships WHERE profile_id = {$profileId} AND tenant_id = {$tenantId}");
    }

    /** @return list<string|null> */
    private function column(string $sql): array
    {
        $rows = $this->pdo->query($sql);
        self::assertNotFalse($rows);

        return array_values(array_map(static fn (mixed $v): ?string => $v === null ? null : (string) $v, $rows->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function join(int $profileId, int $tenantId, int $roleId, bool $primary = true): void
    {
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at)
             VALUES ({$profileId}, {$tenantId}, {$roleId}, 'active', 'member', " . ($primary ? 'true' : 'false') . ', CURRENT_TIMESTAMP)'
        );
    }

    /** @param list<string> $permissions */
    private function role(int $id, array $permissions): void
    {
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES ({$id}, 'Role {$id}', '', 1, CURRENT_TIMESTAMP)");
        foreach ($permissions as $permission) {
            $this->pdo->prepare("INSERT INTO permissions (name, description, created_at) VALUES (?, '', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING")->execute([$permission]);
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ?, id, CURRENT_TIMESTAMP FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }
    }
}
