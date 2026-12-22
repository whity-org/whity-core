<?php

declare(strict_types=1);

namespace Tests\Core\Privacy;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\OusApiHandler;
use Whity\Api\PersonsApiHandler;
use Whity\Api\RelationsApiHandler;
use Whity\Api\RolesApiHandler;
use Whity\Api\TwoFactorPoliciesApiHandler;
use Whity\Api\UserGroupsApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Crm\Deals;
use Whity\Core\Crm\Pipelines;
use Whity\Core\Document\Collab\DocumentCollab;
use Whity\Core\Document\Comment\DocumentCommentRepository;
use Whity\Core\Document\DocumentSourceRepository;
use Whity\Core\Document\Suggestion\DocumentSuggestionRepository;
use Whity\Core\Document\Opinion\RouteOpinionRepository;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Goals\Goals;
use Whity\Core\Goals\KpiViewer;
use Whity\Core\Goals\Kpis;
use Whity\Core\Goals\MetricRegistry;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Auth\BackupCodesService;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\PasswordResetService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Identity\TwoFactorRecoveryService;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\Privacy\PrivatePeople;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Relations\PersonRepository;
use Whity\Core\Relations\RelationRepository;
use Whity\Core\Relations\RelationResolver;
use Whity\Core\Request;
use Whity\Core\Search\PeopleSearchSource;
use Whity\Core\Search\SearchContext;
use Whity\Database\SequenceCounters;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Database\Database;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginRolesInterface;

/**
 * Private people (WHIT-1735): core's lists of people leave them out for a
 * connected AI app, and stay as they are for everybody else.
 *
 * The school is Learnco. Every list is read twice, as a browser and as an AI
 * app, and must carry the learner's name the first time and not the second.
 * {@see PrivatePeopleListsTest} keeps the set of lists complete.
 */
final class PrivatePeopleRealEngineTest extends TestCase
{
    private const SCHOOL = 1;

    /** A member of staff, a learner, and a learner who also teaches. */
    private const TEACHER = 10;
    private const LEARNER = 11;
    private const BOTH = 12;

    private const TEACHER_ROLE = 100;
    private const LEARNER_ROLE = 101;
    private const UNIT = 20;

    private PDO $pdo;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        McpCallerScope::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco'), (2, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES (20, 1, NULL, 'Year one', 'year-one', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES
            (100, 'teacher', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'admin', CURRENT_TIMESTAMP), (102, 'baker', '', 2, NULL, CURRENT_TIMESTAMP)");
        foreach ([self::TEACHER => 'Tala Teacher', self::LEARNER => 'Lina Learner', self::BOTH => 'Basel Both'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, is_primary, verified) VALUES ({$id}, 'person{$id}@learnco.example', TRUE, TRUE)");
            $this->pdo->exec("INSERT INTO persons (id, tenant_id, profile_id, display_name, created_at) VALUES ({$id}, 1, {$id}, '{$name}', CURRENT_TIMESTAMP)");
        }
        $this->member(self::TEACHER, self::TEACHER_ROLE);
        $this->member(self::LEARNER, self::LEARNER_ROLE);
        $this->member(self::BOTH, self::LEARNER_ROLE);
        $this->member(self::BOTH, self::TEACHER_ROLE, primary: false);
        SchemaFromMigrations::syncSequences($this->pdo);
        TenantContext::reset();
        TenantContext::setTenantId(self::SCHOOL);
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    /** @return array<string, array{\Closure(self): mixed}> */
    public static function lists(): array
    {
        return [
            'users' => [static fn (self $t): mixed => $t->read($t->users()->list($t->get('/api/users')))],
            'users of the whole system' => [static function (self $t): mixed {
                TenantContext::reset();
                TenantContext::setTenantId(0);

                return $t->read($t->users()->list($t->get('/api/users')));
            }],
            'search' => [static fn (self $t): mixed => array_map(
                static fn (object $hit): array => (array) $hit,
                (new PeopleSearchSource($t->pdo))->search(new SearchContext(1, 10, static fn (): bool => true), '%lina%', 10)
            )],
            'who holds a role' => [static fn (self $t): mixed => $t->read($t->roles()->assignments($t->get('/api/roles/101/assignments'), ['id' => '101']))],
            'who is in a unit' => [static fn (self $t): mixed => $t->read((new OusApiHandler($t->pdo, new HookManager()))->members($t->get('/api/ous/20/members'), ['id' => '20']))],
            'persons' => [static fn (self $t): mixed => $t->read($t->persons()->list($t->get('/api/persons')))],
            'relations of a person' => [static function (self $t): mixed {
                $t->relate();

                return $t->read($t->persons()->relations($t->get('/api/persons/10/relations'), ['id' => '10']));
            }],
            'relations of a user' => [static function (self $t): mixed {
                $t->relate();

                return $t->read($t->relations()->profileRelations($t->get('/api/users/10/relations'), ['id' => '10']));
            }],
            'the graph of relations' => [static function (self $t): mixed {
                $t->relate();
                $edges = $t->read($t->relations()->listEdges($t->get('/api/relations')));
                self::assertSame(count($edges['data']), $edges['pagination']['total']);

                return array_map(static fn (array $edge): string => in_array(11, $edge, true) ? 'Lina Learner' : '', $edges['data']);
            }],
            'invitations' => [static function (self $t): mixed {
                $t->pdo->exec("INSERT INTO invitations (tenant_id, email, role_id, token_hash, status, expires_at) VALUES (1, 'Lina Learner', 101, 'h', 'pending', '2999-01-01 00:00:00')");

                return (new InvitationService($t->pdo, new ProfileProvisioner($t->pdo)))->listForTenant(1);
            }],
            'team chat, for an AI app' => [static fn (self $t): mixed => (new ChatRepository($t->pdo))->staff(1, '', 50)],
            'deal owners' => [static function (self $t): mixed {
                $db = new InventoryDb($t->pdo);

                return (new Deals($db, new Pipelines($db), new SequenceCounters($t->pdo), static fn (): string => 'USD'))->owners(1);
            }],
            'goal owners' => [static fn (self $t): mixed => (new Goals(new InventoryDb($t->pdo), static fn (): array => [], $t->now()))->choices(1, $t->viewer())['people']],
            'KPI owners' => [static fn (self $t): mixed => (new Kpis(new InventoryDb($t->pdo), new MetricRegistry([]), static fn (): array => [], $t->now()))->choices(1, $t->viewer())['people']],
            'two-step sign-in status' => [static function (self $t): mixed {
                $t->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at, updated_at) VALUES (1, 'tenant', NULL, 7, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

                return $t->read($t->twoFactor()->status($t->get('/api/two-factor-policies/status')));
            }],
            'two-step rules' => [static function (self $t): mixed {
                $t->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at, updated_at) VALUES (1, 'user', 11, 7, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");

                return $t->read($t->twoFactor()->list($t->get('/api/two-factor-policies')));
            }],
            'password resets' => [static function (self $t): mixed {
                $t->pdo->exec("INSERT INTO password_resets (profile_id, token_hash, status, expires_at) VALUES (11, 'h', 'awaiting_approval', '2999-01-01 00:00:00')");
                $resets = new PasswordResetService($t->pdo);
                $rows = $resets->listPendingForTenant(1);
                self::assertSame($resets->countPendingForTenant(1), count($rows));

                return [$rows, $resets->listPendingForTenant(0)];
            }],
            'two-step recoveries' => [static function (self $t): mixed {
                $t->pdo->exec("INSERT INTO two_factor_recovery_requests (profile_id, token_hash, status, expires_at) VALUES (11, 'h', 'pending', '2999-01-01 00:00:00')");
                $recoveries = new TwoFactorRecoveryService($t->pdo, new PasswordResetService($t->pdo), new BackupCodesService($t->pdo));
                $rows = $recoveries->listPendingForTenant(1);
                self::assertSame($recoveries->countPendingForTenant(1), count($rows));

                return $rows;
            }],
            'who a document comment can mention' => [static fn (self $t): mixed => (new DocumentCollab(
                $t->pdo,
                new DocumentSourceRepository($t->pdo),
                new DocumentSuggestionRepository($t->pdo),
                new DocumentCommentRepository($t->pdo)
            ))->searchMembers(1, 'lina', 10)],
            'who can be asked for an opinion' => [static fn (self $t): mixed => (new RouteOpinionRepository($t->pdo))->holdersOfRole(1, 101)],
            'who can become an owner' => [static fn (self $t): mixed => (new WorkspaceOwnership($t->pdo))->candidates(1)],
            'a group preview' => [static fn (self $t): mixed => $t->groupPreview()['sample']],
        ];
    }

    /** @param \Closure(self): mixed $list */
    #[DataProvider('lists')]
    public function testABrowserSeesALearnerInTheList(\Closure $list): void
    {
        self::assertStringContainsString('Lina Learner', self::text($list($this)));
    }

    /** @param \Closure(self): mixed $list */
    #[DataProvider('lists')]
    public function testAnAiAppGetsTheListWithoutTheLearner(\Closure $list): void
    {
        $text = self::text($this->asAiApp(fn (): mixed => $list($this)));

        self::assertStringNotContainsString('Lina Learner', $text);
        self::assertStringNotContainsString('person11@', $text);
    }

    public function testAnAiAppStillSeesStaffAndSomebodyWhoIsBoth(): void
    {
        $users = $this->asAiApp(fn (): array => $this->read($this->users()->list($this->get('/api/users'))));

        self::assertStringContainsString('Tala Teacher', self::text($users));
        self::assertStringContainsString('Basel Both', self::text($users));
        self::assertSame(count(array_unique(array_column($users['data'], 'id'))), 2);
    }

    public function testAnAiAppCanNotOpenOrChangeALearner(): void
    {
        $users = $this->users();
        self::assertSame(200, $users->get($this->get('/api/users/11'), ['id' => '11'])->getStatusCode());

        foreach ([self::SCHOOL, 0] as $workspace) {
            TenantContext::reset();
            TenantContext::setTenantId($workspace);
            $this->asAiApp(function () use ($users): void {
                self::assertSame(404, $users->get($this->get('/api/users/11'), ['id' => '11'])->getStatusCode());
                self::assertSame(404, $users->listMemberships($this->get('/api/users/11/memberships'), ['id' => '11'])->getStatusCode());
                self::assertSame(404, $users->delete(new Request('DELETE', '/api/users/11'), ['id' => '11'])->getStatusCode());
            });
        }
        TenantContext::reset();
        TenantContext::setTenantId(self::SCHOOL);
        $this->asAiApp(function (): void {
            self::assertSame(404, $this->persons()->get($this->get('/api/persons/11'), ['id' => '11'])->getStatusCode());
            self::assertSame(404, $this->relations()->profileRelations($this->get('/api/users/11/relations'), ['id' => '11'])->getStatusCode());
        });
    }

    /** A number is not about one person: it stays, and the sample leaves the learner out. */
    public function testNumbersStillCountEverybody(): void
    {
        $preview = $this->asAiApp(fn (): array => $this->groupPreview());

        self::assertSame(2, $preview['total']);
        self::assertSame([self::BOTH], array_column($preview['sample'], 'profile_id'));
    }

    public function testASuspendedLearnerStaysPrivateAndASuspendedTeacherWhoLearnsBecomesPrivate(): void
    {
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = 11");
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = 12 AND role_id = 100");

        $this->asAiApp(function (): void {
            self::assertSame([11, 12], PrivatePeople::hiddenAmong($this->pdo, [10, 11, 12], self::SCHOOL));
        });
        self::assertSame([], PrivatePeople::hiddenAmong($this->pdo, [10, 11, 12], self::SCHOOL), 'nobody is hidden from a browser');
    }

    public function testBeingALearnerSomewhereElseChangesNothingHere(): void
    {
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary) VALUES (11, 2, 102, 'active', TRUE)");

        $this->asAiApp(function (): void {
            self::assertSame([], PrivatePeople::hiddenAmong($this->pdo, [11], 2), 'staff at the bakery');
            self::assertSame([11], PrivatePeople::hiddenAmong($this->pdo, [11], self::SCHOOL));
        });
    }

    public function testAnAdministratorMarksARoleAndTakesTheMarkOffAgain(): void
    {
        $created = $this->read($this->roles()->create($this->send('POST', '/api/roles', ['name' => 'visitor', 'description' => 'x', 'private' => true])));
        $id = (string) $created['data']['id'];
        $role = $this->role($id);
        self::assertTrue($role['private']);
        self::assertFalse($role['privateLocked']);
        self::assertArrayNotHasKey('private_set_by', $role);

        self::assertSame(200, $this->patch($id, ['private' => false]));
        self::assertFalse($this->role($id)['private']);
        self::assertSame(422, $this->patch($id, ['private' => 'yes']));
        self::assertSame(200, $this->patch($id, ['private' => true]));
        self::assertTrue($this->role($id)['private']);
    }

    public function testAnAiAppMayMarkARoleButNotTakeTheMarkOff(): void
    {
        $this->asAiApp(function (): void {
            self::assertSame(200, $this->patch('100', ['private' => true]));
            self::assertSame(403, $this->patch('100', ['private' => false]));
            self::assertSame(200, $this->patch('100', ['description' => 'Teaches']));
        });
        self::assertTrue($this->role('100')['private']);
    }

    public function testAPluginsMarkFollowsItsDeclarationAndAnAdministratorCanNotRemoveIt(): void
    {
        $seeder = new PluginRoleSeeder($this->pdo);
        $seeder->seed($this->plugin(['student' => []]), self::SCHOOL);
        $id = (string) $this->value("SELECT id FROM roles WHERE name = 'student'");
        self::assertFalse($this->role($id)['private']);

        $seeder->seed($this->plugin(['student' => ['private' => true]]), self::SCHOOL);
        self::assertTrue($this->role($id)['privateLocked']);
        self::assertSame(409, $this->patch($id, ['private' => false]));
        self::assertSame(200, $this->patch($id, ['private' => true, 'description' => 'Studies here']));
        self::assertTrue($this->role($id)['privateLocked'], 'still the plugin\'s mark');

        $seeder->seed($this->plugin(['student' => []]), self::SCHOOL);
        self::assertFalse($this->role($id)['private']);
    }

    public function testAPluginCanNotMarkARoleItDidNotMake(): void
    {
        (new PluginRoleSeeder($this->pdo))->seed($this->plugin(['teacher' => ['private' => true]]), self::SCHOOL);

        self::assertFalse($this->role('100')['private']);
    }

    public function testAPluginDoesNotRemoveAnAdministratorsMark(): void
    {
        $seeder = new PluginRoleSeeder($this->pdo);
        $seeder->seed($this->plugin(['student' => []]), self::SCHOOL);
        $id = (string) $this->value("SELECT id FROM roles WHERE name = 'student'");
        self::assertSame(200, $this->patch($id, ['private' => true]));

        $seeder->seed($this->plugin(['student' => []]), self::SCHOOL);

        self::assertTrue($this->role($id)['private']);
        self::assertFalse($this->role($id)['privateLocked']);
    }

    // ── the school ───────────────────────────────────────────────────────────

    private function member(int $profile, int $role, bool $primary = true): void
    {
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, is_primary) VALUES ({$profile}, 1, {$role}, " . self::UNIT . ", 'active', " . ($primary ? 'TRUE' : 'FALSE') . ')');
    }

    private function value(string $sql): int
    {
        $found = $this->pdo->query($sql);
        self::assertNotFalse($found);

        return (int) $found->fetchColumn();
    }

    private function relate(): void
    {
        $type = $this->value('SELECT MIN(id) FROM relationship_types');
        $this->pdo->exec("INSERT INTO relations (tenant_id, from_person_id, to_person_id, relationship_type_id) VALUES (1, 10, 11, {$type})");
    }

    private function asAiApp(callable $call): mixed
    {
        return McpCallerScope::runAs((object) ['profile_id' => self::TEACHER], $call);
    }

    private function users(): UsersApiHandler
    {
        return new UsersApiHandler($this->pdo, new HookManager());
    }

    private function roles(): RolesApiHandler
    {
        return new RolesApiHandler($this->pdo, new HookManager());
    }

    private function persons(): PersonsApiHandler
    {
        return new PersonsApiHandler(new PersonRepository($this->pdo), new RelationRepository($this->pdo));
    }

    private function relations(): RelationsApiHandler
    {
        $persons = new PersonRepository($this->pdo);
        $relations = new RelationRepository($this->pdo);

        return new RelationsApiHandler($persons, $relations, new RelationResolver($this->pdo, $persons, $relations));
    }

    private function twoFactor(): TwoFactorPoliciesApiHandler
    {
        return new TwoFactorPoliciesApiHandler($this->pdo, new TwoFactorPolicyResolver($this->database()));
    }

    /** @return array<string, mixed> everybody with the learner role, with names */
    private function groupPreview(): array
    {
        $this->pdo->exec("INSERT INTO permissions (name, description) VALUES ('users:read', 'x') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT 100, id FROM permissions WHERE name IN ('users:read', 'groups:read') ON CONFLICT DO NOTHING");
        RoleChecker::clearCache();
        $groups = new UserGroupRepository($this->pdo);
        $rules = new RoutingRuleRegistry();
        $resolver = new GroupResolver($this->pdo, $groups, static fn (): RoutingRuleRegistry => $rules);
        $rules->registerCoreRoutingRules(new RoleRuleResolver($this->pdo), new RoleBelowActorRuleResolver($this->pdo), new ExplicitRuleResolver(), new GroupRuleResolver($resolver));
        $handler = new UserGroupsApiHandler(
            $this->pdo,
            $groups,
            $resolver,
            $rules,
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
            new RoleChecker($this->database(), new PermissionRegistry()),
            new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter()))
        );
        $request = $this->send('POST', '/api/groups/preview', ['rule_kind' => 'role', 'rule_config' => ['role_id' => self::LEARNER_ROLE]]);

        return $this->read($handler->previewDraft($request))['data'];
    }

    private function viewer(): KpiViewer
    {
        return new KpiViewer(self::TEACHER, static fn (): bool => true, static fn (): bool => true);
    }

    private function now(): \Closure
    {
        return static fn (): \DateTimeImmutable => new \DateTimeImmutable('2026-12-22 09:00:00', new \DateTimeZone('UTC'));
    }

    private function database(): Database
    {
        $pdo = $this->pdo;

        return Database::withFactory(static fn (): PDO => $pdo);
    }

    /** @param array<string, array<string, mixed>> $roles */
    private function plugin(array $roles): PluginInterface
    {
        $plugin = $this->createStubForIntersectionOfInterfaces([PluginInterface::class, PluginRolesInterface::class]);
        $plugin->method('getName')->willReturn('Learnco');
        $plugin->method('getPermissions')->willReturn([]);
        $plugin->method('getRoles')->willReturn($roles);
        $plugin->method('getRolePermissions')->willReturn([]);
        self::assertInstanceOf(PluginInterface::class, $plugin);

        return $plugin;
    }

    /** @return array<string, mixed> */
    private function role(string $id): array
    {
        return $this->read($this->roles()->get($this->get("/api/roles/{$id}"), ['id' => $id]))['data'];
    }

    /** @param array<string, mixed> $body */
    private function patch(string $id, array $body): int
    {
        return $this->roles()->update($this->send('PATCH', "/api/roles/{$id}", $body), ['id' => $id])->getStatusCode();
    }

    private function get(string $path): Request
    {
        $request = new Request('GET', $path);
        $request->user = (object) ['profile_id' => self::TEACHER, 'tenant_id' => self::SCHOOL, 'role' => 'teacher'];

        return $request;
    }

    /** @param array<string, mixed> $body */
    private function send(string $method, string $path, array $body): Request
    {
        $request = new Request($method, $path, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::TEACHER, 'tenant_id' => self::SCHOOL, 'role' => 'teacher'];

        return $request;
    }

    /** @return array<string, mixed> */
    private function read(object $response): array
    {
        /** @var \Whity\Sdk\Http\Response $response */
        self::assertLessThan(300, $response->getStatusCode(), $response->getBody());

        return (array) json_decode($response->getBody(), true);
    }

    private static function text(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
