<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PublicSignupApiHandler;
use Whity\Api\WorkspaceSignupApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Identity\CustomerGradePermissions;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\CustomerSignupMailer;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Sdk\Http\Response;

/**
 * Workspace-controlled customer sign-up (WHIT-915) end to end, against the
 * migration-built schema: in-memory SQLite locally, real PostgreSQL on the
 * postgres jobs.
 *
 * Covers each mode, the customer-safe role rule on save and at sign-up, that no
 * tenant is ever created, that workspace A's sign-up cannot reach workspace B,
 * that the public endpoint cannot be used to enumerate addresses, the domain
 * restriction, approval by the workspace's own admin, and the RBAC ceiling on a
 * customer membership.
 */
final class CustomerSignupRealEngineTest extends TestCase
{
    private const TENANT_A = 1;
    private const TENANT_B = 2;

    private const ADMIN_A = 10;
    private const ADMIN_B = 11;
    private const STAFF_A = 12;

    private PDO $pdo;
    private PublicSignupApiHandler $public;
    private SettingsService $settingsService;
    private WorkspaceSignupApiHandler $admin;
    private RoleChecker $roleChecker;
    private HookManager $hooks;

    /** @var list<array{event: string, data: array<string, mixed>}> */
    private array $events = [];

    /** @var list<array{to: string, subject: string, body: string, html: string}> */
    private array $sent = [];

    private int $adminRole;
    private int $userRole;
    private int $customerRole;
    private int $existingProfileId;

    protected function setUp(): void
    {
        CustomerGradePermissions::reset();
        RoleChecker::clearCache();
        TenantContext::reset();

        $this->pdo = $this->makeSchema();

        $mailer = new class (function (string $to, string $subject, string $body, string $html): void {
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'html' => $html];
        }) implements Mailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)($toEmail, $subject, $textBody, (string) $htmlBody);
            }
        };

        $this->hooks = new HookManager();
        foreach (['membership.customer_joined', 'user.membership.added'] as $event) {
            $this->hooks->listen($event, function (array $data) use ($event): array {
                $this->events[] = ['event' => $event, 'data' => $data];

                return $data;
            });
        }

        $globals = new GlobalSettingsRepository($this->pdo);
        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $bot = new BotCheck($globals, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher());

        $settingsService = new SettingsService($globals, new TenantSettingsRepository($this->pdo));
        $signupSettings = new WorkspaceSignupSettings($this->pdo);
        $safe = CustomerSafeRole::make($this->pdo);
        $service = new CustomerSignupService($this->pdo, $signupSettings, $safe, $this->hooks);
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $hostRepo = new TenantHostRepository($this->pdo);

        $this->public = new PublicSignupApiHandler(
            $service,
            $signupSettings,
            $hostRepo,
            new HostResolver($hostRepo, 'whity.test'),
            $bot,
            new CustomerSignupMailer(new \Whity\Core\Mail\BrandedEmailSender($mailer, new EmailLayout(), $settingsService), 'https://app.test/join/confirm', $this->pdo),
            new DatabaseSharedStore($this->pdo),
            $audit,
            null,
            new BrandingService($settingsService),
        );
        $this->settingsService = $settingsService;

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $this->roleChecker = new RoleChecker($this->databaseFor($this->pdo), $registry);

        $this->admin = new WorkspaceSignupApiHandler(
            $this->pdo,
            $this->roleChecker,
            $signupSettings,
            $safe,
            $service,
            $audit,
            $bot,
            null,
            new \Whity\Core\Signup\JoinDecisionMailer(new \Whity\Core\Mail\BrandedEmailSender($mailer, new EmailLayout(), $settingsService), 'https://app.test/login'),
        );
    }

    protected function tearDown(): void
    {
        CustomerGradePermissions::reset();
        RoleChecker::clearCache();
        TenantContext::reset();
        unset($_GET['token'], $_GET['status']);
    }

    // ==================== modes ====================

    public function testSignupIsOffByDefaultAndAnswersLikeAnUnknownWorkspace(): void
    {
        $off = $this->info('tenant-a');
        $unknown = $this->info('no-such-workspace');

        self::assertSame(404, $off->getStatusCode());
        self::assertSame($unknown->getStatusCode(), $off->getStatusCode());
        self::assertSame($unknown->getBody(), $off->getBody());

        self::assertSame(404, $this->request('tenant-a', 'someone@example.test')->getStatusCode());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM customer_signups'));
        self::assertSame([], $this->sent);
    }

    /** WHIT-1044: both join pages wear the workspace's logo and colour, as the booking pages do. */
    public function testTheJoinPagesSendTheWorkspaceBrand(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->settingsService->setTenant(self::TENANT_A, 'branding_main_color', '#b74c05');

        $brand = $this->decode($this->info('tenant-a'))['data']['brand'];
        self::assertSame(['name', 'logo_wide_url', 'logo_square_url', 'main_color', 'theme', 'built_on_whity', 'country', 'arabic_months', 'theme_high'], array_keys($brand), 'only public brand fields');
        self::assertSame('tenant-a', $brand['name']);
        self::assertSame('#b74c05', $brand['main_color']);
        self::assertSame('#b74c05', $brand['theme']['light']['primary']);

        self::assertSame(202, $this->request('tenant-a', 'branded@example.test', 'Branded Customer')->getStatusCode());
        $preview = $this->decode($this->preview($this->tokenFromMail(0)))['data'];
        self::assertSame('#b74c05', $preview['brand']['main_color'], 'the emailed link opens in the same brand');
    }

    public function testOpenModeJoinsAsACustomerOnceTheEmailIsConfirmed(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $tenantsBefore = $this->tenantCount();

        $info = $this->decode($this->info('tenant-a'))['data'];
        self::assertSame('tenant-a', $info['workspace_slug']);
        self::assertFalse($info['approval_required']);

        self::assertSame(202, $this->request('tenant-a', 'new.customer@example.test', 'Nadia Customer')->getStatusCode());
        // Nothing is granted before the mailbox is proven.
        self::assertSame(0, $this->membershipCount(self::TENANT_A, 'new.customer@example.test'));

        $token = $this->tokenFromMail(0);
        $preview = $this->decode($this->preview($token))['data'];
        self::assertTrue($preview['requires_password']);
        self::assertSame('tenant-a', $preview['workspace_name']);

        // A new address must choose a password; the link survives the miss.
        self::assertSame(422, $this->confirm($token, null)->getStatusCode());

        $res = $this->confirm($token, 'a-long-enough-password');
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertSame('joined', $this->decode($res)['data']['status']);

        $row = $this->membership(self::TENANT_A, 'new.customer@example.test');
        self::assertSame('active', $row['status']);
        self::assertSame('customer', $row['kind']);
        self::assertSame($this->customerRole, (int) $row['role_id']);
        self::assertSame('local', $this->scalar(
            "SELECT p.auth_method FROM profiles p JOIN profile_emails pe ON pe.profile_id = p.id WHERE pe.email = 'new.customer@example.test'"
        ));
        self::assertSame('Nadia Customer', $this->scalar(
            "SELECT p.display_name FROM profiles p JOIN profile_emails pe ON pe.profile_id = p.id WHERE pe.email = 'new.customer@example.test'"
        ));

        $joined = $this->eventsNamed('membership.customer_joined');
        self::assertCount(1, $joined);
        self::assertSame(self::TENANT_A, $joined[0]['tenant_id']);
        self::assertSame('open', $joined[0]['via']);
        self::assertSame((int) $row['id'], $joined[0]['membership_id']);

        // Single use.
        self::assertSame(400, $this->confirm($token, 'a-long-enough-password')->getStatusCode());
        self::assertSame($tenantsBefore, $this->tenantCount(), 'customer sign-up must never create a workspace');
    }

    /** WHIT-1616: the emailed link leads back to the form somebody came from. */
    public function testTheConfirmationLinkCarriesTheFormTheyCameFrom(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);

        self::assertSame(202, $this->request('tenant-a', 'one@example.test', extra: ['form_id' => 5])->getStatusCode());
        self::assertMatchesRegularExpression('/token=[0-9a-f]{64}&form_id=5\b/', $this->sent[0]['body']);

        // Anything but a form's number is left out; the sign-up still works.
        self::assertSame(202, $this->request('tenant-a', 'two@example.test', extra: ['form_id' => '5&next=//evil.test'])->getStatusCode());
        self::assertStringNotContainsString('form_id', $this->sent[1]['body']);
        self::assertStringNotContainsString('evil', $this->sent[1]['body']);
    }

    public function testApprovalModeWaitsForTheWorkspaceAdmin(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'approval', $this->customerRole);
        $tenantsBefore = $this->tenantCount();

        $this->request('tenant-a', 'waiting@example.test', 'Waiting Person');
        $res = $this->confirm($this->tokenFromMail(0), 'a-long-enough-password');
        self::assertSame('pending_approval', $this->decode($res)['data']['status']);
        self::assertSame(0, $this->membershipCount(self::TENANT_A, 'waiting@example.test'));
        self::assertSame([], $this->eventsNamed('membership.customer_joined'));

        // Somebody without signup:manage cannot see or decide the queue.
        self::assertSame(403, $this->listRequests(self::TENANT_A, self::STAFF_A)->getStatusCode());

        $queue = $this->decode($this->listRequests(self::TENANT_A, self::ADMIN_A));
        self::assertCount(1, $queue['data']);
        self::assertSame('waiting@example.test', $queue['data'][0]['email']);
        self::assertSame('Waiting Person', $queue['data'][0]['display_name']);
        $requestId = (int) $queue['data'][0]['id'];

        self::assertSame(403, $this->decide(self::TENANT_A, self::STAFF_A, $requestId, true)->getStatusCode());

        $mailsBefore = count($this->sent);
        $approved = $this->decide(self::TENANT_A, self::ADMIN_A, $requestId, true);
        self::assertSame(200, $approved->getStatusCode(), $approved->getBody());

        // E2 `join-approved`: the person hears it, from the workspace.
        self::assertCount($mailsBefore + 1, $this->sent);
        $mail = $this->sent[$mailsBefore];
        self::assertSame('waiting@example.test', $mail['to']);
        self::assertStringStartsWith("You're in: welcome to ", $mail['subject']);
        self::assertStringContainsString('Hello Waiting Person, your request to join was approved.', $mail['body']);
        self::assertStringContainsString('https://app.test/login', $mail['body']);

        $row = $this->membership(self::TENANT_A, 'waiting@example.test');
        self::assertSame('active', $row['status']);
        self::assertSame('customer', $row['kind']);

        $joined = $this->eventsNamed('membership.customer_joined');
        self::assertCount(1, $joined);
        self::assertSame('approval', $joined[0]['via']);
        self::assertSame(self::ADMIN_A, $joined[0]['approved_by']);

        self::assertSame([], $this->decode($this->listRequests(self::TENANT_A, self::ADMIN_A))['data']);
        self::assertSame($tenantsBefore, $this->tenantCount());
    }

    public function testARejectedPersonCannotQueueAgainThroughSignup(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'approval', $this->customerRole);

        $this->request('tenant-a', 'turned.away@example.test', 'Turned Away');
        $this->confirm($this->tokenFromMail(0), 'a-long-enough-password');
        $id = (int) $this->decode($this->listRequests(self::TENANT_A, self::ADMIN_A))['data'][0]['id'];

        self::assertSame(200, $this->decide(self::TENANT_A, self::ADMIN_A, $id, false)->getStatusCode());
        self::assertSame(0, $this->membershipCount(self::TENANT_A, 'turned.away@example.test'));

        // The same address asks again: the request looks like any other, the
        // link says no, and the queue stays empty.
        self::assertSame(202, $this->request('tenant-a', 'turned.away@example.test', 'Turned Away')->getStatusCode());
        // Mail 1 is the decline (E2); the new link is the latest one.
        $again = $this->confirm($this->tokenFromMail(count($this->sent) - 1), null);
        self::assertSame(409, $again->getStatusCode());
        self::assertSame('refused', $this->decode($again)['details']['reason']);
        self::assertSame([], $this->decode($this->listRequests(self::TENANT_A, self::ADMIN_A))['data']);
    }

    // ==================== customer-safe roles ====================

    public function testARoleThatIsNotCustomerSafeIsRefusedOnSave(): void
    {
        $res = $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open', 'role_id' => $this->adminRole]);
        self::assertSame(422, $res->getStatusCode());
        self::assertArrayHasKey('role_id', $this->decode($res)['details']);

        // A workspace role holding one privileged permission is refused too.
        $risky = $this->makeTenantRole(self::TENANT_A, 'helpdesk', [CorePermissions::USERS_READ]);
        self::assertSame(422, $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open', 'role_id' => $risky])->getStatusCode());

        // ... including through its parent.
        $child = $this->makeTenantRole(self::TENANT_A, 'helpdesk-junior', [], $risky);
        self::assertSame(422, $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open', 'role_id' => $child])->getStatusCode());

        // Another workspace's role is not assignable at all.
        $foreign = $this->makeTenantRole(self::TENANT_B, 'b-customers', []);
        self::assertSame(422, $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open', 'role_id' => $foreign])->getStatusCode());

        // A mode other than Off needs a role.
        self::assertSame(422, $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open'])->getStatusCode());

        $settings = $this->decode($this->getSettings(self::TENANT_A, self::ADMIN_A))['data'];
        self::assertSame('off', $settings['mode']);
        $eligible = array_column($settings['eligible_roles'], 'id');
        self::assertContains($this->customerRole, $eligible);
        self::assertNotContains($this->adminRole, $eligible);
        self::assertNotContains($risky, $eligible);
        self::assertNotContains($foreign, $eligible);
    }

    public function testTheRoleIsCheckedAgainWhenSomeoneSignsUp(): void
    {
        $role = $this->makeTenantRole(self::TENANT_A, 'shoppers', [CorePermissions::FORMS_SUBMIT]);
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $role);
        $this->request('tenant-a', 'late@example.test', 'Late Arrival');

        // After saving, somebody gives the role an admin permission.
        $this->grant($role, CorePermissions::ROLES_WRITE);

        $res = $this->confirm($this->tokenFromMail(0), 'a-long-enough-password');
        self::assertSame(409, $res->getStatusCode());
        self::assertSame('closed', $this->decode($res)['details']['reason']);
        self::assertSame(0, $this->membershipCount(self::TENANT_A, 'late@example.test'));
        self::assertFalse($this->decode($this->getSettings(self::TENANT_A, self::ADMIN_A))['data']['role_customer_safe']);
    }

    public function testACustomerNeverHoldsPrivilegedPermissionsWhateverTheirRole(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->request('tenant-a', 'promoted@example.test', 'Promoted');
        $this->confirm($this->tokenFromMail(0), 'a-long-enough-password');
        $row = $this->membership(self::TENANT_A, 'promoted@example.test');
        $profileId = (int) $row['profile_id'];

        // Somebody puts the customer straight into the admin role.
        $this->pdo->exec('UPDATE memberships SET role_id = ' . $this->adminRole . ' WHERE id = ' . (int) $row['id']);
        RoleChecker::clearCache();

        self::assertTrue($this->roleChecker->isCustomerOnly($profileId, self::TENANT_A));
        self::assertFalse($this->roleChecker->hasPermissionForProfile($profileId, CorePermissions::ROLES_WRITE, self::TENANT_A));
        self::assertFalse($this->roleChecker->hasPermissionForProfile($profileId, CorePermissions::SIGNUP_MANAGE, self::TENANT_A));
        foreach ($this->roleChecker->getEffectivePermissionsForProfile($profileId, self::TENANT_A) as $permission) {
            self::assertFalse(CustomerSafeRole::isPrivilegedPermission($permission), $permission);
        }

        // Staff in the same role keep it.
        self::assertFalse($this->roleChecker->isCustomerOnly(self::ADMIN_A, self::TENANT_A));
        self::assertTrue($this->roleChecker->hasPermissionForProfile(self::ADMIN_A, CorePermissions::ROLES_WRITE, self::TENANT_A));
    }

    // ==================== customer-grade plugin permissions (#1872) ====================

    public function testACustomerKeepsPluginPermissionsThePluginDeclaresCustomerGrade(): void
    {
        CustomerGradePermissions::declare(
            'Clinic\Plugin',
            'clinic',
            ['clinic_patient:read', 'clinic_patient:manage', 'clinic_scan:upload'],
            ['clinic_patient:manage', 'clinic_scan:upload'],
        );
        $role = $this->makeTenantRole(self::TENANT_A, 'clinic owners', [
            CorePermissions::FORMS_SUBMIT, 'clinic_patient:read', 'clinic_patient:manage', 'clinic_scan:upload',
        ]);

        // Settings > Sign-up offers it and accepts it.
        $offered = array_column(CustomerSafeRole::make($this->pdo)->listForTenant(self::TENANT_A), 'id');
        self::assertContains($role, $offered);
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $role);

        $this->request('tenant-a', 'clinic@example.test', 'Example Clinic');
        $this->confirm($this->tokenFromMail(0), 'a-long-enough-password');
        $profileId = (int) $this->membership(self::TENANT_A, 'clinic@example.test')['profile_id'];

        self::assertTrue($this->roleChecker->isCustomerOnly($profileId, self::TENANT_A));
        $held = $this->roleChecker->getEffectivePermissionsForProfile($profileId, self::TENANT_A);
        self::assertContains('clinic_patient:manage', $held);
        self::assertContains('clinic_scan:upload', $held);

        // The plugin is disabled or uninstalled: the permissions stop working
        // for the customer, and the role is no longer offered or accepted.
        CustomerGradePermissions::remove('Clinic\Plugin');
        RoleChecker::clearCache();
        $held = $this->roleChecker->getEffectivePermissionsForProfile($profileId, self::TENANT_A);
        self::assertNotContains('clinic_patient:manage', $held);
        self::assertNotContains('clinic_scan:upload', $held);
        self::assertContains('clinic_patient:read', $held);
        self::assertNotContains($role, array_column(CustomerSafeRole::make($this->pdo)->listForTenant(self::TENANT_A), 'id'));
        self::assertFalse($this->decode($this->getSettings(self::TENANT_A, self::ADMIN_A))['data']['role_customer_safe']);
    }

    public function testCustomerGradeNeverCoversCoreOrAdminResourcesOrUndeclaredPermissions(): void
    {
        $refused = CustomerGradePermissions::declare(
            'Shop\Plugin',
            'shop',
            ['users:write', 'settings:manage', 'roles:assign', 'documents:approve', 'mcp:manage', 'shop_order:manage', 'bakery_order:manage'],
            ['users:write', 'settings:manage', 'roles:assign', 'documents:approve', 'mcp:manage', 'shop_order:manage', 'shop_item:delete', 'bakery_order:manage', 'bad slug', 'shop_order:*'],
        );
        self::assertSame(
            ['users:write', 'settings:manage', 'roles:assign', 'documents:approve', 'mcp:manage', 'shop_item:delete', 'bakery_order:manage', 'bad slug', 'shop_order:*'],
            $refused
        );
        foreach (['users:write', 'settings:manage', 'roles:assign', 'documents:approve', 'mcp:manage', 'shop_item:delete', 'bakery_order:manage'] as $p) {
            self::assertTrue(CustomerSafeRole::isPrivilegedPermission($p), $p);
        }
        self::assertFalse(CustomerSafeRole::isPrivilegedPermission('shop_order:manage'));

        // A customer given the admin role still gains nothing core from it.
        $role = $this->makeTenantRole(self::TENANT_A, 'shoppers with users', [CorePermissions::USERS_WRITE, 'shop_order:manage']);
        self::assertFalse(CustomerSafeRole::make($this->pdo)->isCustomerSafe($role, self::TENANT_A));
    }

    public function testAPluginCannotVouchForAResourceAnotherPluginAlsoDeclares(): void
    {
        CustomerGradePermissions::declare('Clinic\Plugin', 'clinic', ['clinic_case:review'], ['clinic_case:review']);
        self::assertFalse(CustomerSafeRole::isPrivilegedPermission('clinic_case:review'));

        // Another plugin declares a permission under the same resource: neither
        // of them owns it alone, so the vouch no longer counts, whichever loaded first.
        CustomerGradePermissions::declare('Other\Plugin', 'other', ['clinic_case:delete'], ['clinic_case:review']);
        self::assertTrue(CustomerSafeRole::isPrivilegedPermission('clinic_case:review'));
        self::assertTrue(CustomerSafeRole::isPrivilegedPermission('clinic_case:delete'));

        CustomerGradePermissions::remove('Other\Plugin');
        self::assertFalse(CustomerSafeRole::isPrivilegedPermission('clinic_case:review'));
    }

    // ==================== isolation ====================

    public function testWorkspaceASignupCannotCreateAMembershipInWorkspaceB(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'approval', $this->customerRole);
        $this->configure(self::TENANT_B, self::ADMIN_B, 'open', $this->makeTenantRole(self::TENANT_B, 'b-customers', [CorePermissions::FORMS_SUBMIT]));

        // A's slug on B's host is refused like an unknown workspace.
        self::assertSame(404, $this->request('tenant-a', 'mixed@example.test', 'Mixed', 'tenant-b.whity.test')->getStatusCode());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM customer_signups'));

        // On A's own host it is accepted, and the link only ever reaches A.
        self::assertSame(202, $this->request('tenant-a', 'mixed@example.test', 'Mixed', 'tenant-a.whity.test')->getStatusCode());
        self::assertSame('pending_approval', $this->decode($this->confirm($this->tokenFromMail(0), 'a-long-enough-password'))['data']['status']);
        self::assertSame(0, $this->membershipCount(self::TENANT_B, 'mixed@example.test'));

        // B's admin cannot see or decide A's queue.
        $aId = (int) $this->scalar("SELECT id FROM customer_signups WHERE email = 'mixed@example.test' AND status = 'pending'");
        self::assertSame([], $this->decode($this->listRequests(self::TENANT_B, self::ADMIN_B))['data']);
        self::assertSame(404, $this->decide(self::TENANT_B, self::ADMIN_B, $aId, true)->getStatusCode());
        self::assertSame(0, $this->membershipCount(self::TENANT_B, 'mixed@example.test'));
        self::assertSame(0, $this->membershipCount(self::TENANT_A, 'mixed@example.test'));

        // A's admin approving it lands in A only.
        self::assertSame(200, $this->decide(self::TENANT_A, self::ADMIN_A, $aId, true)->getStatusCode());
        self::assertSame(1, $this->membershipCount(self::TENANT_A, 'mixed@example.test'));
        self::assertSame(0, $this->membershipCount(self::TENANT_B, 'mixed@example.test'));
    }

    // ==================== enumeration ====================

    public function testTheRequestNeverRevealsWhetherAnAddressHasAnAccount(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $existingStaffEmail = (string) $this->scalar('SELECT email FROM profile_emails WHERE profile_id = ' . self::STAFF_A);

        $unknown = $this->request('tenant-a', 'nobody@example.test', 'Someone');
        $known = $this->request('tenant-a', 'bob@elsewhere.example', 'Someone');
        $member = $this->request('tenant-a', $existingStaffEmail, 'Someone');

        foreach ([$known, $member] as $res) {
            self::assertSame($unknown->getStatusCode(), $res->getStatusCode());
            self::assertSame($unknown->getBody(), $res->getBody());
        }
        self::assertSame(202, $unknown->getStatusCode());

        // The three mails read the same apart from the token.
        self::assertCount(3, $this->sent);
        self::assertSame($this->stripToken($this->sent[0]['body']), $this->stripToken($this->sent[1]['body']));
        self::assertSame($this->stripToken($this->sent[0]['body']), $this->stripToken($this->sent[2]['body']));
        self::assertSame($this->sent[0]['subject'], $this->sent[1]['subject']);

        // Over the per-address limit the answer is unchanged and nothing is sent.
        $this->request('tenant-a', 'nobody@example.test', 'Someone');
        $this->request('tenant-a', 'nobody@example.test', 'Someone');
        $over = $this->request('tenant-a', 'nobody@example.test', 'Someone');
        self::assertSame($unknown->getBody(), $over->getBody());
        self::assertCount(5, $this->sent);
    }

    // ==================== the person's language (WHIT-1984) ====================

    public function testTheEmailIsInTheLanguageOfThePageTheyJoinedFrom(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);

        $this->request('tenant-a', 'nadia@example.test', extra: ['language' => 'ar', 'form_id' => 7]);
        $this->request('tenant-a', 'nora@example.test', extra: ['language' => 'en']);

        [$arabic, $english] = $this->sent;
        self::assertSame('أكّد بريدك للانضمام إلى tenant-a', $arabic['subject']);
        self::assertStringContainsString('dir="rtl"', $arabic['html']);
        self::assertStringContainsString('أكّد وانضم', $arabic['html']);
        self::assertStringNotContainsString('Confirm', $arabic['html'] . $arabic['body']);
        self::assertMatchesRegularExpression('/token=[0-9a-f]{64}&form_id=7&lang=ar/', $arabic['body']);

        self::assertSame('Confirm your email to join tenant-a', $english['subject']);
        self::assertStringNotContainsString('dir="rtl"', $english['html']);
        self::assertStringContainsString('&lang=en', $english['body']);
    }

    /** @return array<string, array{0: mixed}> */
    public static function languagesNotOffered(): array
    {
        return ['none' => [null], 'unknown' => ['xx'], 'a number' => [7], 'a list' => [['ar']], 'markup' => ['ar"><b>']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('languagesNotOffered')]
    public function testAnythingElseFallsBackToTheWorkspacesLanguageThenEnglish(mixed $language): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);

        self::assertSame(202, $this->request('tenant-a', 'one@example.test', extra: ['language' => $language])->getStatusCode());
        self::assertStringStartsWith('Confirm your email', $this->sent[0]['subject']);

        $this->settingsService->setTenant(self::TENANT_A, 'locale', 'ar');
        self::assertSame(202, $this->request('tenant-a', 'two@example.test', extra: ['language' => $language])->getStatusCode());
        self::assertStringStartsWith('أكّد بريدك', $this->sent[1]['subject']);
    }

    public function testALanguageThatIsSwitchedOffIsNotUsed(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->pdo->exec("UPDATE languages SET enabled = false WHERE code = 'ar'");

        self::assertSame(202, $this->request('tenant-a', 'one@example.test', extra: ['language' => 'ar'])->getStatusCode());
        self::assertStringStartsWith('Confirm your email', $this->sent[0]['subject']);
    }

    /** The language somebody chose on their account would tell a stranger that there is one. */
    public function testTheEmailNeverFollowsTheLanguageOfAnAccountWithThatAddress(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = " . $this->existingProfileId);

        foreach (['', 'ar'] as $i => $language) {
            $nobody = $this->request('tenant-a', "nobody{$i}@example.test", extra: ['language' => $language]);
            $known = $this->request('tenant-a', 'bob@elsewhere.example', extra: ['language' => $language]);

            [$first, $second] = array_slice($this->sent, -2);
            self::assertSame([$nobody->getStatusCode(), $nobody->getBody()], [$known->getStatusCode(), $known->getBody()]);
            self::assertSame(["nobody{$i}@example.test", 'bob@elsewhere.example'], [$first['to'], $second['to']]);
            self::assertStringStartsWith($language === 'ar' ? 'أكّد' : 'Confirm', $second['subject']);
            self::assertSame($first['subject'], $second['subject']);
            self::assertSame($this->stripToken($first['body']), $this->stripToken($second['body']));
            self::assertSame($this->stripToken($first['html']), $this->stripToken($second['html']));
        }
    }

    public function testANewAccountStartsInTheLanguageItWasConfirmedIn(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $languageOf = fn (string $email): mixed => $this->scalar("SELECT p.language_code FROM profiles p JOIN profile_emails pe ON pe.profile_id = p.id WHERE pe.email = '{$email}'") ?: null;

        $this->request('tenant-a', 'nadia@example.test');
        self::assertSame(200, $this->confirm($this->tokenFromMail(0), 'a-long-enough-password', ['language' => 'ar'])->getStatusCode());
        self::assertSame('ar', $languageOf('nadia@example.test'));

        $this->request('tenant-a', 'nora@example.test');
        self::assertSame(200, $this->confirm($this->tokenFromMail(1), 'a-long-enough-password', ['language' => ['ar']])->getStatusCode());
        self::assertNull($languageOf('nora@example.test'));

        // An account that is there already stays as it is, also when nobody chose a language on it.
        $this->request('tenant-a', 'bob@elsewhere.example');
        self::assertSame(200, $this->confirm($this->tokenFromMail(2), null, ['language' => 'ar'])->getStatusCode());
        self::assertNull($languageOf('bob@elsewhere.example'));
    }

    public function testAnExistingProfileJoinsWithItsOwnPasswordUnchanged(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->request('tenant-a', 'bob@elsewhere.example', 'Not Bob');
        $token = $this->tokenFromMail(0);

        self::assertFalse($this->decode($this->preview($token))['data']['requires_password']);
        $res = $this->confirm($token, 'an-attempt-to-reset-it');
        self::assertSame('joined', $this->decode($res)['data']['status']);

        self::assertSame('$2y$10$original', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->existingProfileId));
        self::assertSame('Bob', $this->scalar('SELECT display_name FROM profiles WHERE id = ' . $this->existingProfileId));
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'bob@elsewhere.example'"));

        // Staff in B, customer in A: one profile, two kinds.
        $kinds = $this->statement(
            'SELECT tenant_id, kind FROM memberships WHERE profile_id = ' . $this->existingProfileId . ' ORDER BY tenant_id'
        )->fetchAll(PDO::FETCH_KEY_PAIR);
        self::assertSame([self::TENANT_A => 'customer', self::TENANT_B => 'member'], array_map('strval', $kinds));
    }

    /**
     * WHIT-1590 (reported by a self-hosted install): an account whose address
     * is stored in another case (added by an administrator as typed, or by an
     * older release) signed up again as a customer and got a SECOND account,
     * because the lookup compared the exact spelling. The sign-up must find
     * the existing profile instead.
     */
    /** WHIT-1616: an account left with no password and no provider gets one here. */
    public function testAnAccountWithNoWayToSignInChoosesAPassword(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $hash = 'SELECT password_hash FROM profiles WHERE id = ' . $this->existingProfileId;
        $this->pdo->exec("UPDATE profiles SET password_hash = '', auth_method = 'local' WHERE id = " . $this->existingProfileId);
        $this->request('tenant-a', 'bob@elsewhere.example', 'Bob');
        $token = $this->tokenFromMail(0);

        self::assertTrue($this->decode($this->preview($token))['data']['requires_password']);
        self::assertSame(422, $this->confirm($token, null)->getStatusCode());
        self::assertSame('joined', $this->decode($this->confirm($token, 'a-long-enough-password'))['data']['status']);
        self::assertTrue(password_verify('a-long-enough-password', (string) $this->scalar($hash)));

        // An account its provider governs is left alone.
        $this->pdo->exec("UPDATE profiles SET password_hash = '', auth_method = 'idp' WHERE id = " . $this->existingProfileId);
        $this->request('tenant-a', 'bob@elsewhere.example', 'Bob');
        $token = $this->tokenFromMail(1);
        self::assertFalse($this->decode($this->preview($token))['data']['requires_password']);
        self::assertSame('already_member', $this->decode($this->confirm($token, 'another-long-password'))['data']['status']);
        self::assertSame('', $this->scalar($hash));
    }

    public function testAnAccountStoredInAnotherCaseJoinsInsteadOfGettingASecondAccount(): void
    {
        $this->statement(
            "UPDATE profile_emails SET email = 'Bob@Elsewhere.Example' WHERE profile_id = " . $this->existingProfileId
        );
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->request('tenant-a', 'BOB@elsewhere.example', 'Bob Again');
        $token = $this->tokenFromMail(0);

        self::assertFalse($this->decode($this->preview($token))['data']['requires_password']);
        $res = $this->confirm($token, 'a-long-enough-password');
        self::assertSame('joined', $this->decode($res)['data']['status']);

        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE LOWER(email) = 'bob@elsewhere.example'"));
        self::assertSame(1, (int) $this->scalar(
            'SELECT COUNT(*) FROM memberships WHERE tenant_id = ' . self::TENANT_A . ' AND profile_id = ' . $this->existingProfileId
        ));
        self::assertSame('$2y$10$original', $this->scalar('SELECT password_hash FROM profiles WHERE id = ' . $this->existingProfileId));
    }

    /**
     * #2245: somebody who only CLAIMED an address (an unconfirmed secondary
     * email on their own account) must not receive the membership when the
     * real owner confirms a sign-up for it.
     */
    public function testAnUnconfirmedClaimOnTheAddressNeverReceivesTheMembership(): void
    {
        $this->statement(
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES ({$this->existingProfileId}, 'victim@example.test', false, false, NOW())"
        );
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $this->request('tenant-a', 'victim@example.test', 'Victim');
        $token = $this->tokenFromMail(0);

        self::assertTrue($this->decode($this->preview($token))['data']['requires_password']);
        $res = $this->confirm($token, 'a-long-enough-password');
        self::assertSame('joined', $this->decode($res)['data']['status']);

        $joined = $this->membership(self::TENANT_A, 'victim@example.test');
        self::assertNotSame($this->existingProfileId, (int) $joined['profile_id']);
        self::assertSame(0, (int) $this->scalar(
            'SELECT COUNT(*) FROM memberships WHERE tenant_id = ' . self::TENANT_A . ' AND profile_id = ' . $this->existingProfileId
        ));
    }

    public function testStaffWhoSignUpStayStaff(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);
        $email = (string) $this->scalar('SELECT email FROM profile_emails WHERE profile_id = ' . self::STAFF_A);

        $this->request('tenant-a', $email, 'Staff');
        $res = $this->confirm($this->tokenFromMail(0), null);
        self::assertSame('already_member', $this->decode($res)['data']['status']);
        self::assertSame(['member'], array_map('strval', $this->statement(
            'SELECT kind FROM memberships WHERE tenant_id = ' . self::TENANT_A . ' AND profile_id = ' . self::STAFF_A
        )->fetchAll(PDO::FETCH_COLUMN)));
        self::assertSame([], $this->eventsNamed('membership.customer_joined'));
    }

    // ==================== domains ====================

    public function testTheDomainRestrictionIsEnforced(): void
    {
        $save = $this->saveSettings(self::TENANT_A, self::ADMIN_A, [
            'mode' => 'open',
            'role_id' => $this->customerRole,
            'allowed_domains' => ['@Uni.Example', 'partner.example'],
        ]);
        self::assertSame(200, $save->getStatusCode(), $save->getBody());
        self::assertSame(['uni.example', 'partner.example'], $this->decode($save)['data']['allowed_domains']);
        self::assertSame(['uni.example', 'partner.example'], $this->decode($this->info('tenant-a'))['data']['allowed_domains']);

        self::assertSame(422, $this->request('tenant-a', 'outsider@gmail.example', 'Outsider')->getStatusCode());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM customer_signups'));

        self::assertSame(202, $this->request('tenant-a', 'student@uni.example', 'Student')->getStatusCode());

        // Narrowed after the request: the link no longer gets in.
        $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['allowed_domains' => ['partner.example']]);
        self::assertSame(409, $this->confirm($this->tokenFromMail(0), 'a-long-enough-password')->getStatusCode());
        self::assertSame(0, $this->membershipCount(self::TENANT_A, 'student@uni.example'));

        $bad = $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['allowed_domains' => ['partner.example', 'not a domain']]);
        self::assertSame(422, $bad->getStatusCode());
        // A stable code and the line at fault, so the page can say it in Arabic too (WHIT-916).
        self::assertSame('domain_invalid', $this->decode($bad)['details']['code']);
        self::assertSame('not a domain', $this->decode($bad)['details']['value']);
        self::assertSame(422, $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['allowed_domains' => ['10.0.0.1']])->getStatusCode());
    }

    /** WHIT-1611: an unlisted domain gets in, and no public answer or email names it. */
    public function testAnUnlistedDomainMaySignUpAndIsNeverNamed(): void
    {
        $save = $this->saveSettings(self::TENANT_A, self::ADMIN_A, [
            'mode' => 'open',
            'role_id' => $this->customerRole,
            'allowed_domains' => ['uni.example'],
            'unlisted_domains' => ['@Operator.Example'],
        ]);
        self::assertSame(200, $save->getStatusCode(), $save->getBody());
        self::assertSame(['operator.example'], $this->decode($save)['data']['unlisted_domains']);
        self::assertSame(['operator.example'], $this->decode($this->getSettings(self::TENANT_A, self::ADMIN_A))['data']['unlisted_domains']);

        $info = $this->info('tenant-a');
        self::assertSame(['uni.example'], $this->decode($info)['data']['allowed_domains']);
        $refused = $this->request('tenant-a', 'outsider@gmail.example', 'Outsider');
        self::assertSame(422, $refused->getStatusCode());
        $accepted = $this->request('tenant-a', 'amro@operator.example', 'Amro Saleh');
        self::assertSame(202, $accepted->getStatusCode());
        $token = $this->tokenFromMail(0);
        $joined = $this->confirm($token, 'a-long-enough-password');
        self::assertSame('joined', $this->decode($joined)['data']['status']);
        self::assertSame(1, $this->membershipCount(self::TENANT_A, 'amro@operator.example'));

        // A student's answers and email never name the other domain.
        $this->request('tenant-a', 'student@uni.example', 'Student');
        foreach ([$info->getBody(), $refused->getBody(), $accepted->getBody(), $joined->getBody(), (string) json_encode($this->sent[1])] as $public) {
            self::assertStringNotContainsStringIgnoringCase('operator.example', $public);
            self::assertStringNotContainsString('unlisted', $public);
        }

        // Left out of a save: kept. Taken off before the link is used: the link no longer gets in.
        $this->request('tenant-a', 'awss@operator.example', 'Awss Haddad');
        $kept = $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['allowed_domains' => ['uni.example']]);
        self::assertSame(['operator.example'], $this->decode($kept)['data']['unlisted_domains']);
        $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['unlisted_domains' => []]);
        $closed = $this->confirm($this->tokenFromMail(2), 'a-long-enough-password');
        self::assertSame(409, $closed->getStatusCode());
        self::assertStringNotContainsString('operator.example', $closed->getBody());
    }

    /** WHIT-1611: with no public list any address may sign up, whatever is unlisted. */
    public function testUnlistedDomainsMeanNothingWithoutAPublicList(): void
    {
        $this->saveSettings(self::TENANT_A, self::ADMIN_A, [
            'mode' => 'open',
            'role_id' => $this->customerRole,
            'allowed_domains' => [],
            'unlisted_domains' => ['operator.example'],
        ]);

        self::assertSame([], $this->decode($this->info('tenant-a'))['data']['allowed_domains']);
        self::assertSame(202, $this->request('tenant-a', 'someone@gmail.example')->getStatusCode());
    }

    public function testABadUnlistedDomainIsRefusedUnderItsOwnField(): void
    {
        $bad = $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['unlisted_domains' => ['not a domain']]);
        self::assertSame(422, $bad->getStatusCode());
        $details = $this->decode($bad)['details'];
        self::assertSame('domain_invalid', $details['code']);
        self::assertSame('not a domain', $details['value']);
        self::assertArrayHasKey('unlisted_domains', $details);
        self::assertArrayNotHasKey('allowed_domains', $details);

        $many = array_map(static fn (int $i): string => "d{$i}.example", range(1, 51));
        $tooMany = $this->decode($this->saveSettings(self::TENANT_A, self::ADMIN_A, ['unlisted_domains' => $many]))['details'];
        self::assertSame('domains_too_many', $tooMany['code']);
        self::assertArrayHasKey('unlisted_domains', $tooMany);
    }

    public function testAWorkspaceWithNoSlugCannotTurnSignupOn(): void
    {
        // Its sign-up page lives at /join/<slug>; with no slug nobody could reach it (WHIT-916).
        $this->pdo->exec("UPDATE tenants SET slug = '' WHERE id = " . self::TENANT_A);

        $res = $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open', 'role_id' => $this->customerRole]);
        self::assertSame(422, $res->getStatusCode());
        self::assertSame('workspace_slug_missing', $this->decode($res)['details']['code']);

        // Off, and the other settings, can still be saved.
        self::assertSame(200, $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'off', 'role_id' => $this->customerRole])->getStatusCode());
        self::assertNull($this->decode($this->getSettings(self::TENANT_A, self::ADMIN_A))['data']['workspace_slug']);
    }

    public function testARejectedRequestIsListedAndCanStillBeApproved(): void
    {
        $this->configure(self::TENANT_A, self::ADMIN_A, 'approval', $this->customerRole);
        $this->request('tenant-a', 'second.chance@example.test', 'Second Chance');
        $this->confirm($this->tokenFromMail(0), 'a-long-enough-password');
        $id = (int) $this->decode($this->listRequests(self::TENANT_A, self::ADMIN_A))['data'][0]['id'];
        $mailsBefore = count($this->sent);
        $this->decide(self::TENANT_A, self::ADMIN_A, $id, false);

        // E2 `join-declined`: told, without an invitation to reply (no workspace address set).
        $mail = $this->sent[$mailsBefore];
        self::assertSame('second.chance@example.test', $mail['to']);
        self::assertStringStartsWith('About your request to join ', $mail['subject']);
        self::assertStringContainsString("couldn't accept your request to join.", $mail['body']);
        self::assertStringNotContainsString('reply to this email', $mail['body']);

        $rejected = $this->decode($this->admin->listRequests(
            $this->authed(self::TENANT_A, self::ADMIN_A, 'GET', '/api/signup/requests?status=rejected')
        ))['data'];
        self::assertSame([$id], array_column($rejected, 'id'));
        self::assertSame('admin-a', $rejected[0]['decided_by_name']);

        self::assertSame(200, $this->decide(self::TENANT_A, self::ADMIN_A, $id, true)->getStatusCode());
        self::assertSame(1, $this->membershipCount(self::TENANT_A, 'second.chance@example.test'));
    }

    public function testWithNoBotCheckTheFormSaysSoUpFrontAndRefusesWithACode(): void
    {
        // WHIT-917: the instance has no bot check and the operator has not allowed
        // going without. That is a setting, not an outage.
        (new GlobalSettingsRepository($this->pdo))->delete(BotCheck::SETTING_ALLOW_NONE);
        $this->configure(self::TENANT_A, self::ADMIN_A, 'open', $this->customerRole);

        $info = $this->decode($this->info('tenant-a'))['data'];
        self::assertFalse($info['email_signup']);
        self::assertSame('bot_check_unavailable', $info['email_signup_reason']);
        self::assertSame([], $info['providers']);

        $res = $this->request('tenant-a', 'someone@example.test');
        self::assertSame(409, $res->getStatusCode());
        self::assertSame('email_signup_unavailable', $this->decode($res)['details']['code']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM customer_signups'));
        self::assertSame([], $this->sent);

        // The admin's settings say so too, before anyone tries.
        self::assertFalse($this->decode($this->getSettings(self::TENANT_A, self::ADMIN_A))['data']['email_signup_ready']);

        // Allowed again: the form works and says so.
        (new GlobalSettingsRepository($this->pdo))->set(BotCheck::SETTING_ALLOW_NONE, '1');
        self::assertTrue($this->decode($this->info('tenant-a'))['data']['email_signup']);
        self::assertNull($this->decode($this->info('tenant-a'))['data']['email_signup_reason']);
    }

    public function testPrivilegedPermissionClassification(): void
    {
        foreach (['roles:write', 'users:read', 'settings:read', 'forms:manage', 'documents:approve', 'shop:manage', '*', 'nonsense'] as $p) {
            self::assertTrue(CustomerSafeRole::isPrivilegedPermission($p), $p);
        }
        foreach (['forms:submit', 'documents:read', 'documents:comment', 'shop:order'] as $p) {
            self::assertFalse(CustomerSafeRole::isPrivilegedPermission($p), $p);
        }
    }

    // ==================== helpers ====================

    private function configure(int $tenantId, int $actorId, string $mode, int $roleId): void
    {
        $res = $this->saveSettings($tenantId, $actorId, ['mode' => $mode, 'role_id' => $roleId]);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
    }

    /** @param array<string, mixed> $body */
    private function saveSettings(int $tenantId, int $actorId, array $body): Response
    {
        return $this->admin->updateSettings($this->authed($tenantId, $actorId, 'PUT', '/api/signup/settings', $body));
    }

    private function getSettings(int $tenantId, int $actorId): Response
    {
        return $this->admin->getSettings($this->authed($tenantId, $actorId, 'GET', '/api/signup/settings'));
    }

    private function listRequests(int $tenantId, int $actorId): Response
    {
        return $this->admin->listRequests($this->authed($tenantId, $actorId, 'GET', '/api/signup/requests?status=pending'));
    }

    private function decide(int $tenantId, int $actorId, int $id, bool $approve): Response
    {
        $request = $this->authed($tenantId, $actorId, 'POST', '/api/signup/requests/' . $id . ($approve ? '/approve' : '/reject'));

        return $approve
            ? $this->admin->approve($request, ['id' => $id])
            : $this->admin->reject($request, ['id' => $id]);
    }

    private function info(string $slug, string $host = 'app.test'): Response
    {
        TenantContext::reset();

        return $this->public->info(
            new Request('GET', '/api/public/signup/workspaces/' . $slug, ['Host' => $host, ClientIp::HEADER => '203.0.113.7'], ''),
            ['workspace' => $slug]
        );
    }

    /**
     * #2174: the join page chooses its words from the FIRST key of `details`,
     * so that key is still `email` or `display_name`; the per-field problems
     * come after it.
     */
    public function testFieldProblemsKeepTheKeyTheJoinPageReadsFirst(): void
    {
        $this->saveSettings(self::TENANT_A, self::ADMIN_A, ['mode' => 'open', 'role_id' => $this->customerRole, 'allowed_domains' => ['uni.example']]);

        $bad = json_decode((string) $this->request('tenant-a', 'not-an-email', '')->getBody(), true);
        self::assertSame('Enter a valid email address', $bad['error']);
        self::assertSame('email', array_key_first($bad['details']));
        self::assertSame(['email' => 'invalid_email', 'display_name' => 'required'], $bad['details']['field_codes']);

        $domain = json_decode((string) $this->request('tenant-a', 'outsider@gmail.example', 'Outsider')->getBody(), true);
        self::assertSame('domain', $domain['details']['email']);
        self::assertSame('email', array_key_first($domain['details']));
        self::assertSame(['email' => 'not_allowed'], $domain['details']['field_codes']);
        self::assertNotSame('', $domain['details']['fields_ar']['email']);
    }

    /** @param array<string, mixed> $extra */
    private function request(string $slug, string $email, string $name = 'Someone', string $host = 'app.test', array $extra = []): Response
    {
        TenantContext::reset();

        return $this->public->request(
            new Request(
                'POST',
                '/api/public/signup/workspaces/' . $slug,
                ['Content-Type' => 'application/json', 'Host' => $host, ClientIp::HEADER => '203.0.113.7'],
                (string) json_encode(['email' => $email, 'display_name' => $name] + $extra)
            ),
            ['workspace' => $slug]
        );
    }

    private function preview(string $token): Response
    {
        TenantContext::reset();

        return $this->public->preview(new Request(
            'GET',
            '/api/public/signup/confirm?token=' . urlencode($token),
            [ClientIp::HEADER => '203.0.113.8'],
            ''
        ));
    }

    /** @param array<string, mixed> $extra */
    private function confirm(string $token, ?string $password, array $extra = []): Response
    {
        TenantContext::reset();
        $body = ['token' => $token] + $extra;
        if ($password !== null) {
            $body['password'] = $password;
        }

        return $this->public->confirm(new Request(
            'POST',
            '/api/public/signup/confirm',
            ['Content-Type' => 'application/json', ClientIp::HEADER => '203.0.113.8'],
            (string) json_encode($body)
        ));
    }

    /** @param array<string, mixed>|null $body */
    private function authed(int $tenantId, int $actorId, string $method, string $path, ?array $body = null): Request
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
        RoleChecker::clearCache();

        $request = new Request(
            $method,
            $path,
            ['Content-Type' => 'application/json'],
            $body !== null ? (string) json_encode($body) : ''
        );
        $request->user = (object) ['profile_id' => $actorId, 'active_tenant_id' => $tenantId];

        return $request;
    }

    private function tokenFromMail(int $index): string
    {
        self::assertArrayHasKey($index, $this->sent);
        $matches = [];
        self::assertSame(1, preg_match('/token=([0-9a-f]{64})/', $this->sent[$index]['body'], $matches));

        return (string) ($matches[1] ?? '');
    }

    private function stripToken(string $body): string
    {
        return (string) preg_replace('/[0-9a-f]{64}/', 'TOKEN', $body);
    }

    /** @return list<array<string, mixed>> */
    private function eventsNamed(string $event): array
    {
        return array_values(array_map(
            static fn (array $e): array => $e['data'],
            array_filter($this->events, static fn (array $e): bool => $e['event'] === $event)
        ));
    }

    /** @return array<string, mixed> */
    private function membership(int $tenantId, string $email): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.* FROM memberships m JOIN profile_emails pe ON pe.profile_id = m.profile_id
              WHERE m.tenant_id = ? AND pe.email = ?'
        );
        $stmt->execute([$tenantId, $email]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, 'no membership for ' . $email);

        return $row;
    }

    private function membershipCount(int $tenantId, string $email): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) FROM memberships m JOIN profile_emails pe ON pe.profile_id = m.profile_id
              WHERE m.tenant_id = ? AND pe.email = ?'
        );
        $stmt->execute([$tenantId, $email]);

        return (int) $stmt->fetchColumn();
    }

    private function tenantCount(): int
    {
        return (int) $this->scalar('SELECT COUNT(*) FROM tenants');
    }

    /** @param list<string> $permissions */
    private function makeTenantRole(int $tenantId, string $name, array $permissions, ?int $parentId = null): int
    {
        $this->pdo->prepare(
            'INSERT INTO roles (name, description, tenant_id, parent_id, created_at) VALUES (?, ?, ?, ?, NOW())'
        )->execute([$name, '', $tenantId, $parentId]);
        $id = (int) $this->scalar("SELECT id FROM roles WHERE name = '" . $name . "' AND tenant_id = " . $tenantId);
        foreach ($permissions as $permission) {
            $this->grant($id, $permission);
        }

        return $id;
    }

    private function grant(int $roleId, string $permission): void
    {
        $this->pdo->prepare('INSERT INTO permissions (name, description, created_at) VALUES (?, ?, NOW()) ON CONFLICT (name) DO NOTHING')
            ->execute([$permission, '']);
        $permissionId = (int) $this->scalar("SELECT id FROM permissions WHERE name = '" . $permission . "'");
        $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())')
            ->execute([$roleId, $permissionId]);
        RoleChecker::clearCache();
    }

    private function scalar(string $sql): mixed
    {
        return $this->statement($sql)->fetchColumn();
    }

    private function statement(string $sql, ?PDO $pdo = null): \PDOStatement
    {
        $stmt = ($pdo ?? $this->pdo)->query($sql);
        if ($stmt === false) {
            self::fail('query failed: ' . $sql);
        }

        return $stmt;
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded, $response->getBody());

        return $decoded;
    }

    private function databaseFor(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn (): PDO => $pdo, 86400, 86400);
        $db->forceConnect();

        return $db;
    }

    /**
     * Two workspaces, each with an admin (the seeded `admin` role, which holds
     * settings:write and so signup:manage), a staff member in A with the base
     * `user` role, and Bob, who already has an account as staff in B.
     */
    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);

        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::TENANT_A . ", 'tenant-a', 'tenant-a')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::TENANT_B . ", 'tenant-b', 'tenant-b')");

        $this->adminRole = (int) $this->statement("SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL", $pdo)->fetchColumn();
        $this->userRole = (int) $this->statement("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL", $pdo)->fetchColumn();
        self::assertGreaterThan(0, $this->adminRole);

        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (" . self::ADMIN_A . ", 'admin-a', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::ADMIN_B . ", 'admin-b', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (" . self::STAFF_A . ", 'staff-a', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");
        $pdo->exec("
            INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at) VALUES
                (" . self::ADMIN_A . ", 'admin-a@example.test', true, true, 'link', CURRENT_TIMESTAMP),
                (" . self::ADMIN_B . ", 'admin-b@example.test', true, true, 'link', CURRENT_TIMESTAMP),
                (" . self::STAFF_A . ", 'staff-a@example.test', true, true, 'link', CURRENT_TIMESTAMP)
        ");
        $pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES
                (" . self::ADMIN_A . ", " . self::TENANT_A . ", {$this->adminRole}, 'active', CURRENT_TIMESTAMP),
                (" . self::ADMIN_B . ", " . self::TENANT_B . ", {$this->adminRole}, 'active', CURRENT_TIMESTAMP),
                (" . self::STAFF_A . ", " . self::TENANT_A . ", {$this->userRole}, 'active', CURRENT_TIMESTAMP)
        ");

        $pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Bob', '\$2y\$10\$original', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->existingProfileId = (int) $pdo->lastInsertId();
        $pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at)
             VALUES (?, ?, true, true, \'link\', NOW())'
        )->execute([$this->existingProfileId, 'bob@elsewhere.example']);
        $pdo->exec(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ('
            . $this->existingProfileId . ', ' . self::TENANT_B . ", {$this->userRole}, 'active', NOW())"
        );

        SchemaFromMigrations::syncSequences($pdo);

        // A role that may only submit forms, owned by A: customer-safe.
        $pdo->exec("INSERT INTO roles (name, description, tenant_id, created_at) VALUES ('customers', '', " . self::TENANT_A . ', CURRENT_TIMESTAMP)');
        $this->customerRole = (int) $this->statement("SELECT id FROM roles WHERE name = 'customers' AND tenant_id = " . self::TENANT_A, $pdo)->fetchColumn();
        $permissionId = (int) $this->statement("SELECT id FROM permissions WHERE name = 'forms:submit'", $pdo)->fetchColumn();
        self::assertGreaterThan(0, $permissionId);
        $pdo->exec('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (' . $this->customerRole . ', ' . $permissionId . ', CURRENT_TIMESTAMP)');

        return $pdo;
    }
}
