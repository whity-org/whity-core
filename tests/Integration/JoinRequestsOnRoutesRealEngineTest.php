<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsRecordedContent;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\RoutesApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audience\ExplicitRuleResolver;
use Whity\Core\Document\DocumentRepository;
use Whity\Core\Document\DocumentVisibilityPolicy;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\RoleBelowActorRuleResolver;
use Whity\Core\Document\Routing\RoleRuleResolver;
use Whity\Core\Document\Routing\RouteAction;
use Whity\Core\Document\Routing\RouteEdgeRepository;
use Whity\Core\Document\Routing\RouteEventRepository;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RouteStepRepository;
use Whity\Core\Document\Routing\RouteSubjectRegistry;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Group\GroupResolver;
use Whity\Core\Group\GroupRuleResolver;
use Whity\Core\Group\UserGroupRepository;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\CustomerSignupRouteSubject;
use Whity\Core\Signup\CustomerSignupRoutes;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * Join requests decided on a route (merge map A4).
 *
 * Example Bakery takes customers by approval. Amro and Awss can manage
 * sign-ups; Emad can't. Ibrahim asks to join.
 */
final class JoinRequestsOnRoutesRealEngineTest extends TestCase
{
    use ReadsRecordedContent;

    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    private const IBRAHIM = 13;

    private PDO $pdo;
    private int $tenant;
    private DocumentRouter $router;
    private CustomerSignupService $signups;
    private CustomerSignupRoutes $routes;
    private WorkspaceSignupSettings $settings;
    private RouteRecipientRepository $recipients;
    private RouteSubjectRegistry $subjects;
    private RouteSubjectVersionRepository $versions;

    protected function setUp(): void
    {
        // The permission cache is the worker's: another test's roles must not answer for these.
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();

        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();

        $this->settings = new WorkspaceSignupSettings($this->pdo);
        $this->signups = new CustomerSignupService($this->pdo, $this->settings, CustomerSafeRole::make($this->pdo));
        $this->subjects = $subjects = new RouteSubjectRegistry();
        $this->versions = new RouteSubjectVersionRepository($this->pdo);
        $subjects->register(new CustomerSignupRouteSubject($this->pdo, $this->signups));

        $rules = new RoutingRuleRegistry();
        $registry = $rules;
        $rules->registerCoreRoutingRules(
            new RoleRuleResolver($this->pdo),
            new RoleBelowActorRuleResolver($this->pdo),
            new ExplicitRuleResolver(),
            new GroupRuleResolver(new GroupResolver($this->pdo, new UserGroupRepository($this->pdo), static fn (): RoutingRuleRegistry => $registry)),
        );
        $this->recipients = new RouteRecipientRepository($this->pdo);
        $routes = new RouteRepository($this->pdo);
        $this->router = new DocumentRouter(
            $this->pdo,
            $routes,
            new RouteStepRepository($this->pdo),
            new RouteEventRepository($this->pdo),
            $this->recipients,
            new RouteEdgeRepository($this->pdo),
            $rules,
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
            null,
            $subjects,
            $this->versions,
        );
        $this->routes = new CustomerSignupRoutes(
            $this->pdo,
            $this->router,
            $routes,
            new RouteTemplateRepository($this->pdo),
            $this->settings,
            new RoleChecker($database, new PermissionRegistry()),
        );
        $this->signups->whenPending(function (int $tenantId, int $signupId): void {
            $this->routes->issue($tenantId, $signupId);
        });
    }

    public function testARequestWaitsForEveryoneWhoCanManageSignUpsAndOneApprovalLetsThemIn(): void
    {
        $signupId = $this->ask();
        $route = $this->routes->openRoute($this->tenant, $signupId);
        self::assertNotNull($route, 'the request is on its route');
        self::assertNotNull($this->recipients->findOpenForProfile($this->tenant, (int) $route['id'], self::AMRO));
        self::assertNotNull($this->recipients->findOpenForProfile($this->tenant, (int) $route['id'], self::AWSS));
        self::assertNull($this->recipients->findOpenForProfile($this->tenant, (int) $route['id'], self::EMAD), 'only people who can manage sign-ups');

        $this->router->act($this->tenant, self::AMRO, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);

        self::assertSame(['approved', (string) self::AMRO], $this->signup($signupId));
        self::assertSame('active', $this->membershipStatus(self::IBRAHIM));
        self::assertNull($this->routes->openRoute($this->tenant, $signupId), 'one approval decides it');
    }

    public function testTheFirstTurnAwayDecidesAndALaterAnswerIsPolitelyRefused(): void
    {
        $signupId = $this->ask();
        $route = $this->routes->openRoute($this->tenant, $signupId);
        self::assertNotNull($route);

        // Owner, 2026-11-16: the first answer decides, even a "no".
        $this->router->act($this->tenant, self::AWSS, $route, RouteAction::ACKNOWLEDGED, 'Not one of our customers', RouteVerdict::REJECTED);
        self::assertSame(['rejected', (string) self::AWSS], $this->signup($signupId));
        self::assertNull($this->membershipStatus(self::IBRAHIM));
        self::assertNull($this->routes->openRoute($this->tenant, $signupId), 'Amro has nothing left to answer');

        try {
            $this->router->act($this->tenant, self::AMRO, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
            self::fail('a later answer must not decide it again');
        } catch (RoutingRejectedException $e) {
            self::assertSame('This was already decided by Awss Haddad, so nothing more is needed from you.', $e->clientMessage);
        }
        self::assertSame('rejected', $this->signup($signupId)[0]);
    }

    public function testTheFirstApprovalDecidesAndALaterAnswerIsPolitelyRefused(): void
    {
        $signupId = $this->ask();
        $route = $this->routes->openRoute($this->tenant, $signupId);
        self::assertNotNull($route);

        $this->router->act($this->tenant, self::AMRO, $route, RouteAction::ACKNOWLEDGED, null, RouteVerdict::APPROVED);
        self::assertSame('approved', $this->signup($signupId)[0]);

        $this->expectException(RoutingRejectedException::class);
        $this->expectExceptionMessage('already decided by Amro Saleh');
        $this->router->act($this->tenant, self::AWSS, $route, RouteAction::ACKNOWLEDGED, 'No', RouteVerdict::REJECTED);
    }

    public function testAWorkspacesOwnRouteTemplateReplacesTheDefault(): void
    {
        $templates = new RouteTemplateRepository($this->pdo);
        $design = $templates->create($this->tenant, 'New customers', null, null);
        $templates->replaceGraph($design, $this->tenant, [[
            'position' => 1,
            'rule_kind' => 'explicit',
            'rule_config' => ['profile_ids' => [self::EMAD]],
            'label' => 'Front desk checks the customer',
            'decision' => true,
            'decision_quorum' => null,
            'satisfied_by' => 'act',
            'canvas_x' => 0,
            'canvas_y' => 0,
        ]], []);
        $this->settings->saveRouteTemplate($this->tenant, $design);

        $route = $this->routes->openRoute($this->tenant, $this->ask());
        self::assertNotNull($route);
        self::assertNotNull($this->recipients->findOpenForProfile($this->tenant, (int) $route['id'], self::EMAD));
        self::assertNull($this->recipients->findOpenForProfile($this->tenant, (int) $route['id'], self::AMRO));
    }

    public function testAFriendsCodeTravelsWithTheJoinAndIsHandedToReferrals(): void
    {
        $heard = [];
        $this->signups->whenReferred(static function (int $tenantId, int $contactId, ?int $profileId, string $code, string $source) use (&$heard): void {
            $heard[] = [$tenantId, $profileId, $code, $source, $contactId > 0];
        });
        $result = $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.com', 'Ibrahim Mansour', ' k7q2mx9d ');
        self::assertSame(CustomerSignupService::CONFIRM_PENDING, $result['result']);
        self::assertSame('k7q2mx9d', $this->q("SELECT referral_code FROM customer_signups WHERE profile_id = " . self::IBRAHIM)->fetchColumn());
        self::assertSame([[$this->tenant, self::IBRAHIM, 'k7q2mx9d', 'link', true]], $heard);

        // A listener that fails never stops the join.
        $this->signups->whenReferred(static function (): void {
            throw new \RuntimeException('referrals are down');
        });
        self::assertSame(CustomerSignupService::CONFIRM_PENDING, $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.com', 'Ibrahim Mansour', 'K7Q2MX9D')['result']);
    }

    public function testSomethingThatIsNotACodeIsDropped(): void
    {
        $heard = 0;
        $this->signups->whenReferred(static function () use (&$heard): void {
            $heard++;
        });
        $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.com', 'Ibrahim Mansour', "<script>'");
        self::assertSame([0, null], [$heard, $this->q("SELECT referral_code FROM customer_signups WHERE profile_id = " . self::IBRAHIM)->fetchColumn() ?: null]);
    }

    /**
     * WHIT-2039: the approval page carries what was sent, in the reader's
     * language, for the people on the route and nobody else.
     */
    public function testThePeopleAskedReadWhoWantsToJoinAsItWasSent(): void
    {
        $signupId = $this->ask();
        $this->pdo->exec("UPDATE customer_signups SET email = 'other@example.com' WHERE id = {$signupId}");

        self::assertSame([], self::leftOutOf(new CustomerSignupRouteSubject($this->pdo, $this->signups), $this->tenant, $signupId));

        $content = $this->page(self::AMRO, $signupId, 200)['data']['subject']['content'];
        $read = array_column($content['rows'], 'value', 'label');
        self::assertSame(['Ibrahim Mansour', 'ibrahim@example.com'], [$read['Name'] ?? null, $read['Email'] ?? null]);
        self::assertNull($content['table']);

        $arabic = $this->page(self::AWSS, $signupId, 200, 'ar')['data']['subject']['content'];
        self::assertSame('البريد الإلكتروني', array_column($arabic['rows'], 'label', 'value')['ibrahim@example.com'] ?? null);

        self::assertArrayNotHasKey('data', $this->page(self::EMAD, $signupId, 404));
    }

    /** @return array<string, mixed> */
    private function page(int $caller, int $signupId, int $status, string $language = 'en'): array
    {
        $labels = new ServerLabels(new LanguageRegistry(new LanguageRepository($this->pdo), new TranslationRepository($this->pdo), new StaticTenantContextAdapter()), $language);
        $noRights = $this->createMock(RoleChecker::class);
        $noRights->method('hasPermissionForProfile')->willReturn(false);
        $api = new RoutesApiHandler(
            $this->pdo,
            new RouteRepository($this->pdo),
            new RouteStepRepository($this->pdo),
            new RouteEventRepository($this->pdo),
            $this->recipients,
            new RouteEdgeRepository($this->pdo),
            $this->router,
            $this->subjects,
            $this->versions,
            new DocumentRepository($this->pdo),
            // Only document subjects ask it.
            (new \ReflectionClass(DocumentVisibilityPolicy::class))->newInstanceWithoutConstructor(),
            $noRights,
            labels: $labels,
        );
        $request = new Request('GET', '/api/v1/routes?subject_type=' . CustomerSignupRouteSubject::TYPE . '&subject_id=' . $signupId, [], '');
        $request->user = (object) ['profile_id' => $caller];
        TenantContext::setTenantId($this->tenant);
        try {
            $response = $api->bySubject($request);
        } finally {
            TenantContext::reset();
        }
        self::assertSame($status, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);

        return $body;
    }

    private function ask(): int
    {
        $result = $this->signups->joinVerified($this->tenant, self::IBRAHIM, 'ibrahim@example.com', 'Ibrahim Mansour');
        self::assertSame(CustomerSignupService::CONFIRM_PENDING, $result['result']);

        return (int) $this->q("SELECT MAX(id) FROM customer_signups WHERE status = 'pending'")->fetchColumn();
    }

    /** @return array{string, string} status and who decided */
    private function signup(int $id): array
    {
        $row = $this->q("SELECT status, decided_by FROM customer_signups WHERE id = {$id}")->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return [(string) $row['status'], (string) $row['decided_by']];
    }

    private function membershipStatus(int $profileId): ?string
    {
        $status = $this->q("SELECT status FROM memberships WHERE profile_id = {$profileId} AND tenant_id = {$this->tenant}")->fetchColumn();

        return $status === false ? null : (string) $status;
    }

    private function q(string $sql): \PDOStatement
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt;
    }

    private function seed(): void
    {
        $this->pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Example Bakery', 'bakery', CURRENT_TIMESTAMP)");
        $this->tenant = (int) $this->q("SELECT id FROM tenants WHERE slug = 'bakery'")->fetchColumn();

        $role = function (string $name, string $permission): int {
            $this->pdo->prepare('INSERT INTO roles (name, description, tenant_id, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)')->execute([$name, '', $this->tenant]);
            $id = (int) $this->q("SELECT id FROM roles WHERE name = '{$name}' AND tenant_id = {$this->tenant}")->fetchColumn();
            $perm = (int) $this->q("SELECT id FROM permissions WHERE name = '{$permission}'")->fetchColumn();
            $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES ({$id}, {$perm}, CURRENT_TIMESTAMP)");

            return $id;
        };
        $customers = $role('customers', 'forms:submit');
        $managers = $role('front-office', 'signup:manage');
        $staff = $role('bakers', 'forms:submit');

        foreach ([self::AMRO => ['Amro Saleh', $managers], self::AWSS => ['Awss Haddad', $managers], self::EMAD => ['Emad Nasser', $staff], self::IBRAHIM => ['Ibrahim Mansour', null]] as $id => [$name, $roleId]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            if ($roleId !== null) {
                $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$this->tenant}, {$roleId}, 'active', 'member', CURRENT_TIMESTAMP)");
            }
        }
        (new WorkspaceSignupSettings($this->pdo))->save($this->tenant, WorkspaceSignupSettings::MODE_APPROVAL, $customers, [], self::AMRO);
        SchemaFromMigrations::syncSequences($this->pdo);
    }
}
