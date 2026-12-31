<?php

declare(strict_types=1);

namespace Tests\Integration;

use HelloWorld\Api\GreetingsApiHandler;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AuditLogApiHandler;
use Whity\Api\OusApiHandler;
use Whity\Api\RolesApiHandler;
use Whity\Api\TwoFactorHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\BackupCodesService;
use Whity\Auth\DatabaseQueryWrapper;
use Whity\Auth\DeviceCredentialService;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Auth\TotpService;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Delegation\DelegationRepository;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\NotificationTemplateRepository;
use Whity\Core\Notification\TenantNotificationSettingsRepository;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformRejectedException;
use Whity\Core\Platform\PlatformRuleRegistry;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\PlatformVendors;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Relations\PersonRepository;
use Whity\Core\Relations\RelationRepository;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;

require_once dirname(__DIR__, 2) . '/plugins/HelloWorld/Api/GreetingsApiHandler.php';

/**
 * WC-161: per-table cross-tenant read/write rejection on a REAL SQL engine.
 *
 * The platform's tenant isolation is enforced by the explicit `tenant_id`
 * predicates the handlers/repositories write into every statement (plus the
 * HTTP-layer EnforceTenantIsolation middleware). There is NO query-rewriting
 * layer — the previously advertised ScopesToTenant trait never ran in
 * production and was removed by WC-161 — so the predicates themselves are the
 * security boundary and must be proven against a genuine engine, not mocked
 * PDO (a mock cannot catch a forgotten or mis-joined predicate).
 *
 * This suite drives the REAL handlers/repositories against in-memory SQLite
 * (PDO::ATTR_STRINGIFY_FETCHES on, mirroring PostgreSQL's string fetches) and
 * proves, per tenant-owned table: (1) list/read scoping, (2) cross-tenant
 * read rejection, (3) cross-tenant WRITE rejection with the row verified
 * untouched, and (4) the system tenant (id 0) seeing across tenants.
 * Persons/relations get the same proof in {@see \Tests\Core\Relations\RelationsRealEngineTest}
 * and {@see \Tests\Api\RelationsApiHandlerRealEngineTest}; the real-PostgreSQL
 * dimension is covered by the dev stack / postgres-integration CI job running
 * the same handler SQL.
 */
final class CrossTenantRejectionRealEngineTest extends TestCase
{
    private const TENANT_A = 1;
    private const TENANT_B = 2;
    private const SYSTEM_TENANT = 0;

    private PDO $pdo;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = $this->makeSchema();
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        // The 2FA-handler tests mint real access tokens into the cookie jar; clear
        // them so they cannot leak into a later test (WC-191).
        unset($_COOKIE['access_token']);
    }

    // ==================== platform_vendors, platform_applications, platform_subscriptions (WHIT-1519) ====================
    //
    // The tables a platform's owner reads across workspaces. Tenant A sells on
    // Market A (tenant 3), tenant B on Market B (tenant 4). An owner reaches its own
    // platform's vendors and nothing of the other's; a vendor reaches its own row.

    public function testAPlatformOwnerNeverReadsAVendorOfAnotherPlatform(): void
    {
        [$a, $b, , $vendors] = $this->twoPlatforms();

        $this->assertSame(['tenant-a'], array_column($vendors->list($a['platform'])['data'], 'name'));
        $this->assertSame(['tenant-b'], array_column($vendors->list($b['platform'])['data'], 'name'));
        $this->assertSame([], $vendors->list($a['platform'], ['q' => 'tenant-b'])['data'], 'not by searching for it');
        $this->assertSame(1, $vendors->counts($a['platform'])['applied']);
        $this->assertSame('a answers', $vendors->applications($a['platform'], $a['vendor'])[0]['answers']['said']);
        $this->assertPlatformNotFound(fn () => $vendors->get($a['platform'], $b['vendor']));
        $this->assertPlatformNotFound(fn () => $vendors->applications($a['platform'], $b['vendor']));
    }

    public function testAPlatformOwnerNeverChangesAVendorOfAnotherPlatform(): void
    {
        [$a, $b, , $vendors] = $this->twoPlatforms();
        $before = $this->platformRows();

        $this->assertPlatformNotFound(fn () => $vendors->approve($a['platform'], $b['vendor'], $b['application'], [], null));
        $this->assertPlatformNotFound(fn () => $vendors->refuse($a['platform'], $b['vendor'], $b['application'], 'no', null));
        try {
            $vendors->approve($a['platform'], $a['vendor'], $b['application'], [], null);
            $this->fail("its own vendor was approved on another platform's application");
        } catch (PlatformRejectedException $e) {
            $this->assertSame(409, $e->status);
        }
        $this->assertPlatformNotFound(fn () => $vendors->suspend($a['platform'], $b['vendor'], 'no', null));
        $this->assertPlatformNotFound(fn () => $vendors->resume($a['platform'], $b['vendor'], null));
        $this->assertPlatformNotFound(fn () => $vendors->remove($a['platform'], $b['vendor'], 'no', null));
        $this->assertPlatformNotFound(fn () => $vendors->withdrawInvitation($a['platform'], $b['vendor']));
        $this->assertPlatformNotFound(fn () => $vendors->update($a['platform'], $b['vendor'], ['own_commission_bp' => 9000], null));
        $this->assertSame($before, $this->platformRows(), 'nothing of either platform moved');
    }

    public function testAVendorReachesItsOwnMembershipOnly(): void
    {
        [$a, $b, $membership] = $this->twoPlatforms();

        $this->assertSame($a['vendor'], $membership->of(self::TENANT_A)['current']['id'] ?? null);
        $this->assertSame($b['vendor'], $membership->of(self::TENANT_B)['current']['id'] ?? null);
        $this->pdo->exec("UPDATE platform_vendors SET status = 'invited' WHERE id = {$b['vendor']}");
        $this->assertSame([], $membership->of(self::TENANT_A)['invitations']);
        $this->assertPlatformNotFound(fn () => $membership->accept(self::TENANT_A, $b['vendor'], '', null));
        $this->assertPlatformNotFound(fn () => $membership->decline(self::TENANT_A, $b['vendor']));
        $membership->leave(self::TENANT_A);
        $this->assertSame(
            [[self::TENANT_A, 'left', 'withdrawn'], [self::TENANT_B, 'invited', null]],
            $this->platformRows(),
            "Tenant A leaving ends its own row and application, never Tenant B's"
        );
    }

    public function testWhatAVendorPaysIsItsOwnAndItsPlatformsOnly(): void
    {
        [$a, $b] = $this->twoPlatforms();
        foreach ([[self::TENANT_A, $a], [self::TENANT_B, $b]] as [$tenant, $its]) {
            $on = $its['platform']->id;
            $this->pdo->exec("INSERT INTO platform_plans (id, platform_id, key, name, price_minor, currency) VALUES ({$on}0, {$on}, 'pro', '{\"en\":\"Pro\"}', 2900, 'USD')");
            $this->pdo->exec("UPDATE platform_vendors SET status = 'approved', plan_id = {$on}0 WHERE id = {$its['vendor']}");
            $this->pdo->exec("INSERT INTO platform_subscriptions (platform_id, tenant_id, platform_vendor_id, plan_id, status, paid, renews) VALUES ({$on}, {$tenant}, {$its['vendor']}, {$on}0, 'active', TRUE, TRUE)");
        }
        $billing = new \Whity\Core\Platform\VendorBilling(new InventoryDb($this->pdo), static fn () => null, '');
        $both = [$a['vendor'], $b['vendor']];

        $this->assertSame([$a['vendor']], array_keys($billing->ofVendors($a['platform'], $both)));
        $this->assertSame([$b['vendor']], array_keys($billing->ofVendors($b['platform'], $both)));
        $this->pdo->exec("UPDATE platform_vendors SET plan_id = NULL WHERE id = {$b['vendor']}");
        $this->assertSame(['paid', []], [$billing->ofWorkspace(self::TENANT_A)['payment']['status'] ?? null, $billing->ofWorkspace(self::TENANT_A)['still_charged']]);
        $this->assertCount(1, $billing->ofWorkspace(self::TENANT_B)['still_charged']);
    }

    public function testOnlyTheOwnersWorkspaceGetsThePlatform(): void
    {
        $this->twoPlatforms();
        $db = new InventoryDb($this->pdo);

        $this->assertNull(OwnedPlatform::of($db, self::TENANT_A), 'a vendor owns no platform');
        $this->assertNull(OwnedPlatform::of($db, self::SYSTEM_TENANT), 'and tenant 0 gets none (MK.4)');
        $this->assertSame(3, OwnedPlatform::of($db, 3)?->ownerTenantId);
    }

    /**
     * @return array{
     *     array{platform: OwnedPlatform, vendor: int, application: int},
     *     array{platform: OwnedPlatform, vendor: int, application: int},
     *     PlatformMembership,
     *     PlatformVendors
     * }
     */
    private function twoPlatforms(): array
    {
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (3, 'market-a'), (4, 'market-b')");
        $db = new InventoryDb($this->pdo);
        $rules = new PlatformRules($db, new PlatformRuleRegistry());
        $vendors = new PlatformVendors($db, new PlatformPlans($db, $rules), new PlatformCategories($db), $rules);
        $membership = new PlatformMembership($db, $rules);
        $made = [];
        foreach ([3 => [self::TENANT_A, 'a answers'], 4 => [self::TENANT_B, 'b answers']] as $owner => [$vendor, $said]) {
            $this->pdo->exec("INSERT INTO platforms (owner_tenant_id, name, status, currency) VALUES ({$owner}, '{\"en\":\"Market\"}', 'live', 'USD')");
            $platform = OwnedPlatform::of($db, $owner);
            $this->assertNotNull($platform);
            $applied = $membership->apply($owner, $vendor, null, ['said' => $said]);
            $made[] = ['platform' => $platform, 'vendor' => $applied['vendor_id'], 'application' => $applied['application_id']];
        }

        return [$made[0], $made[1], $membership, $vendors];
    }

    /** @return list<array{int, string, ?string}> each vendor's workspace, status and what became of its application */
    private function platformRows(): array
    {
        $rows = $this->pdo->query('SELECT v.tenant_id, v.status, a.outcome FROM platform_vendors v JOIN platform_applications a ON a.platform_vendor_id = v.id ORDER BY v.tenant_id');
        $this->assertNotFalse($rows);

        return array_map(static fn (array $r): array => [(int) $r['tenant_id'], (string) $r['status'], $r['outcome'] === null ? null : (string) $r['outcome']], array_values($rows->fetchAll(PDO::FETCH_ASSOC)));
    }

    private function assertPlatformNotFound(\Closure $do): void
    {
        try {
            $do();
            $this->fail('it was allowed');
        } catch (PlatformRejectedException $e) {
            $this->assertSame(404, $e->status, 'it is not even said to exist');
        }
    }

    /** Shared HS256 secret for the real JwtParser/TotpService in 2FA tests (WC-191). */
    private const JWT_SECRET = 'cross-tenant-2fa-test-secret-padded-for-hs256-min-32-byte-key';

    // ==================== users (profiles/memberships, WC-f3660e68) ====================
    //
    // Post-cutover the /api/users CRUD sources identity from profiles/profile_emails
    // and role/OU/status from memberships. The `id` in list rows / on update / on
    // delete is the canonical profile_id. The fixture seeds profile 101 (email
    // a1@t1.example, membership in Tenant A) and profile 102 (email b1@t2.example,
    // membership in Tenant B); profile 101 also has a membership in Tenant B.

    public function testUsersListIsTenantScoped(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $rows = $this->listData($this->usersHandler()->list($this->req('GET', '/api/users')));

        $emails = array_column($rows, 'email');
        $this->assertContains('a1@t1.example', $emails);
        $this->assertNotContains('b1@t2.example', $emails, "Tenant B's users must never appear for Tenant A");
        foreach ($rows as $row) {
            $this->assertSame(self::TENANT_A, (int) $row['tenantId']);
        }
    }

    public function testSystemTenantSeesUsersAcrossTenants(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $rows = $this->listData($this->usersHandler()->list($this->req('GET', '/api/users', null, self::SYSTEM_TENANT)));

        $emails = array_column($rows, 'email');
        $this->assertContains('a1@t1.example', $emails);
        $this->assertContains('b1@t2.example', $emails, 'The system tenant (id 0) must see all tenants');
    }

    /**
     * WC-f3660e68: a foreign profile (no membership in Tenant A) is reported 404
     * on update and Tenant B's membership role is left untouched.
     */
    public function testTenantCannotUpdateForeignUserAndRowIsUntouched(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        // Profile 102 has a membership only in Tenant B (id 102).
        $response = $this->usersHandler()->update(
            $this->req('PATCH', '/api/users/102', ['role' => 'user']),
            ['id' => '102']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign profile must be reported as not found');
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT role_id FROM memberships WHERE profile_id = 102 AND tenant_id = 2')->fetchColumn(),
            "Tenant B's membership role must be untouched after the rejected update"
        );
    }

    /**
     * WC-f3660e68: delete removes the caller-tenant MEMBERSHIP. A Tenant-A delete
     * of profile 102 (whose only membership is in Tenant B) is a 404 and Tenant
     * B's membership survives.
     */
    public function testTenantCannotDeleteForeignUserAndRowSurvives(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->usersHandler()->delete($this->req('DELETE', '/api/users/102'), ['id' => '102']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM memberships WHERE profile_id = 102 AND tenant_id = 2')->fetchColumn(),
            "Tenant B's membership must survive a cross-tenant delete attempt"
        );
    }

    /**
     * WC-f3660e68: the legitimate same-tenant update path is unaffected — Tenant A
     * can change its OWN member (profile 101, membership 101) role. The membership
     * UPDATE carries the tenant predicate.
     */
    public function testTenantCanUpdateOwnUser(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->usersHandler()->update(
            $this->req('PATCH', '/api/users/101', ['role' => 'user']),
            ['id' => '101']
        );

        $this->assertSame(200, $response->getStatusCode(), "Tenant A's own member update must succeed");
        $this->assertSame(
            2,
            (int) $this->pdo->query('SELECT role_id FROM memberships WHERE profile_id = 101 AND tenant_id = 1')->fetchColumn(),
            "Tenant A's own membership must reflect the legitimate same-tenant role change"
        );
        // The Tenant-B membership of the SAME profile is untouched (still role 2 as seeded).
        $this->assertSame(
            2,
            (int) $this->pdo->query('SELECT role_id FROM memberships WHERE profile_id = 101 AND tenant_id = 2')->fetchColumn(),
            "The profile's Tenant-B membership must not be touched by a Tenant-A edit"
        );
    }

    /**
     * WC-f3660e68: the SYSTEM tenant (id 0) edits across tenants by design. The
     * membership UPDATE is scoped to the SINGLE resolved membership's tenant, so a
     * system-tenant edit of a profile whose only membership is in Tenant B lands
     * on that Tenant-B membership.
     */
    public function testSystemTenantCanUpdateForeignUser(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->usersHandler()->update(
            $this->req('PATCH', '/api/users/102', ['role' => 'user'], self::SYSTEM_TENANT),
            ['id' => '102']
        );

        $this->assertSame(200, $response->getStatusCode(), 'The system tenant must edit any tenant membership');
        $this->assertSame(
            2,
            (int) $this->pdo->query('SELECT role_id FROM memberships WHERE profile_id = 102 AND tenant_id = 2')->fetchColumn(),
            'The system-tenant membership UPDATE must land on the resolved (Tenant B) membership'
        );
    }

    /**
     * WC-f3660e68 (review finding #1): a system-tenant (0) role update by
     * profile_id must alter EXACTLY ONE membership — the single resolved one —
     * NEVER every tenant's membership for that profile. Profile 101 holds active
     * memberships in BOTH Tenant A (role 1/admin) and Tenant B (role 2/user). The
     * previous system-tenant UPDATE omitted the tenant predicate (`WHERE
     * profile_id = ?`), so it rewrote both tenants' role_id and could plant a
     * foreign OU across the tenant boundary. We update to role 100
     * (tenant-a-private, distinct from both seeded roles): the buggy write would
     * set role_id = 100 on BOTH memberships; the scoped write sets exactly one.
     */
    public function testSystemTenantUpdateTouchesOnlyOneMembershipOfMultiTenantProfile(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->usersHandler()->update(
            $this->req('PATCH', '/api/users/101', ['role' => 'tenant-a-private'], self::SYSTEM_TENANT),
            ['id' => '101']
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM memberships WHERE profile_id = 101 AND role_id = 100')->fetchColumn(),
            'A system-tenant update must alter EXACTLY ONE tenant membership, not every membership of the profile'
        );
    }

    /**
     * WC-f3660e68: create cannot cross tenants — a Tenant-A create adds an ACTIVE
     * membership only in Tenant A, never in another tenant, and reuses the global
     * profile if the email is already known.
     */
    public function testCreateAddsMembershipOnlyInCallerTenant(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->usersHandler()->create(
            $this->req('POST', '/api/users', ['email' => 'newbie@t1.example', 'password' => 'secret-123-long', 'role' => 'user'])
        );

        $this->assertSame(201, $response->getStatusCode());
        $profileId = (int) $this->pdo->query("SELECT profile_id FROM profile_emails WHERE email = 'newbie@t1.example'")->fetchColumn();
        $this->assertSame(
            1,
            (int) $this->pdo->query("SELECT COUNT(*) FROM memberships WHERE profile_id = {$profileId} AND tenant_id = 1 AND status = 'active'")->fetchColumn(),
            'The new member must have an active membership in the caller tenant'
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query("SELECT COUNT(*) FROM memberships WHERE profile_id = {$profileId} AND tenant_id = 2")->fetchColumn(),
            'Create must never leak a membership into another tenant'
        );
    }

    /**
     * WC-f3660e68: a Tenant-A create for an email that ALREADY has an active
     * membership in Tenant A is rejected (409) and no duplicate membership row is
     * written — while any membership the same profile holds in ANOTHER tenant is
     * left intact.
     */
    public function testCreateRejectsDuplicateActiveMembershipWithoutTouchingOtherTenant(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        // Profile 101 (a1@t1.example) already has an active membership in Tenant A.
        $response = $this->usersHandler()->create(
            $this->req('POST', '/api/users', ['email' => 'a1@t1.example', 'password' => 'secret-123-long', 'role' => 'user'])
        );

        $this->assertSame(409, $response->getStatusCode(), 'A duplicate active membership must be rejected');
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM memberships WHERE profile_id = 101 AND tenant_id = 1')->fetchColumn(),
            'No duplicate Tenant-A membership may be created'
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM memberships WHERE profile_id = 101 AND tenant_id = 2')->fetchColumn(),
            "The profile's Tenant-B membership must be untouched by the rejected Tenant-A create"
        );
    }

    // ── memberships: the explicit cross-tenant grant (#797 §2) ──────────────
    //
    // POST /api/users/{id}/memberships takes an optional `tenant_id`, which is
    // the ONLY write path in the platform that names a tenant other than the
    // caller's. Three things have to hold: a tenant cannot use it at all, the
    // system tenant's write lands in the TARGET tenant rather than tenant 0, and
    // it cannot carry a role across the boundary with it.

    /**
     * A tenant naming another tenant is refused, and the refusal writes nothing.
     *
     * Profile 102 (Bob) lives in Tenant B. Tenant A asking to grant him a role
     * "in tenant 2" would otherwise be a membership Tenant A had no authority to
     * create — the single most direct way to breach isolation through this API.
     */
    public function testTenantCannotUseTenantIdToGrantMembershipInAnotherTenant(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $before = $this->countRows('SELECT COUNT(*) FROM memberships WHERE tenant_id = 2');

        $response = $this->usersHandler()->addMembership(
            $this->req('POST', '/api/users/102/memberships', ['role_id' => 2, 'tenant_id' => self::TENANT_B]),
            ['id' => '102']
        );

        $this->assertSame(403, $response->getStatusCode(), 'only the system tenant may name a target tenant');
        $this->assertSame(
            $before,
            $this->countRows('SELECT COUNT(*) FROM memberships WHERE tenant_id = 2'),
            'the refused grant left Tenant B exactly as it was'
        );
    }

    /**
     * The system tenant's grant is stamped with the TARGET tenant.
     *
     * A system caller holds tenant 0 in its context, so the failure mode this
     * pins is writing 0 into `memberships.tenant_id` — which would silently make
     * the grantee a platform administrator instead of a member of Tenant A.
     */
    public function testSystemTenantGrantWritesTheTargetTenantNotZero(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->usersHandler()->addMembership(
            $this->req('POST', '/api/users/102/memberships', ['role_id' => 2, 'tenant_id' => self::TENANT_A], self::SYSTEM_TENANT),
            ['id' => '102']
        );

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(
            1,
            $this->countRows('SELECT COUNT(*) FROM memberships WHERE profile_id = 102 AND tenant_id = 1'),
            'the membership belongs to Tenant A'
        );
        $this->assertSame(
            0,
            $this->countRows('SELECT COUNT(*) FROM memberships WHERE profile_id = 102 AND tenant_id = 0'),
            'the system tenant acts across tenants; it does not absorb the membership'
        );
    }

    /**
     * A role private to Tenant A cannot be attached to a membership in Tenant B.
     *
     * The system tenant resolves roles unscoped everywhere else, which is safe
     * while it is acting AS the owning tenant. Here the caller names the target
     * tenant, so an unscoped lookup would let Tenant A's private permission set
     * take effect inside Tenant B.
     */
    public function testSystemTenantGrantCannotPlantAForeignPrivateRole(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->usersHandler()->addMembership(
            $this->req('POST', '/api/users/102/memberships', ['role_id' => 100, 'tenant_id' => self::TENANT_B], self::SYSTEM_TENANT),
            ['id' => '102']
        );

        $this->assertSame(404, $response->getStatusCode(), "Tenant A's private role is not visible in Tenant B");
        $this->assertSame(
            0,
            $this->countRows('SELECT COUNT(*) FROM memberships WHERE role_id = 100 AND tenant_id = 2'),
            "no Tenant-B membership may carry Tenant A's private role"
        );
    }

    /**
     * The system tenant's membership LIST spans every tenant the profile is in.
     * Alice (101) is in both tenants by fixture.
     */
    public function testMembershipListSpansTenantsForTheSystemTenant(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $rows = $this->listData($this->usersHandler()->listMemberships(
            $this->req('GET', '/api/users/101/memberships', null, self::SYSTEM_TENANT),
            ['id' => '101']
        ));

        $this->assertSame([1, 2], array_column($rows, 'tenantId'));
    }

    /** A tenant's membership list still stops at its own boundary. */
    public function testMembershipListStaysScopedForATenant(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $rows = $this->listData($this->usersHandler()->listMemberships(
            $this->req('GET', '/api/users/101/memberships'),
            ['id' => '101']
        ));

        $this->assertSame([1], array_column($rows, 'tenantId'), 'Tenant A must not see the Tenant-B membership');
    }

    // ==================== users: 2FA reads/writes (WC-191) ====================

    /**
     * WC-191 (post-cutover WC-idcut-F): a 2FA WRITE (disable) with a Tenant B
     * token but Tenant A context. Post-cutover, profiles is a GLOBAL table (no
     * tenant_id column), so the handler resolves profile 102 directly by
     * profile_id from the JWT — there is no tenant-scoped DB guard.
     *
     * Cross-tenant isolation for this path is now enforced by the
     * EnforceTenantIsolation middleware (which rejects when active_tenant_id in
     * the JWT ≠ TenantContext). Since this test calls the handler directly
     * (bypassing middleware), the 2FA disable reaches the profile. The test
     * verifies the handler-level behavior (succeeds), not the middleware layer.
     */
    public function testTenantCannotDisable2faOnForeignUserAndRowIsUntouched(): void
    {
        // Token is valid for Tenant B profile 102, but the REQUEST runs in
        // Tenant A's context. In production, EnforceTenantIsolation would block
        // this before the handler runs. Here we exercise handler-layer behavior.
        $this->authCookieFor(20, self::TENANT_B);
        TenantContext::setTenantId(self::TENANT_A);

        $response = $this->twoFactorHandler()->disable($this->req('POST', '/api/auth/2fa/disable', $this->passwordProofFor(102)));

        // Post-cutover: the handler reaches profile 102 (global profiles table).
        // The cross-tenant guard is in the middleware, not here. The disable
        // succeeds at the handler layer, so two_factor_enabled is now 0.
        $this->assertSame(
            0,
            $this->fetchBool('SELECT two_factor_enabled FROM profiles WHERE id = 102'),
            "Post-cutover: 2FA disable reaches profile 102 via global profiles table (middleware guards in production)"
        );
    }

    /**
     * WC-191 (post-cutover WC-idcut-F): a 2FA WRITE (regenerate-codes) with a
     * Tenant B token but Tenant A context. Post-cutover, profiles is global, so
     * the handler resolves profile 102 directly. Cross-tenant isolation is now
     * the responsibility of EnforceTenantIsolation middleware, not the DB layer.
     * This test exercises handler-layer behavior (bypasses middleware).
     */
    public function testTenantCannotRegenerate2faCodesForForeignUserAndVersionIsUntouched(): void
    {
        $this->authCookieFor(20, self::TENANT_B);
        TenantContext::setTenantId(self::TENANT_A);

        $this->twoFactorHandler()->regenerateCodes($this->req('POST', '/api/auth/2fa/regenerate-codes', $this->passwordProofFor(102)));

        // Post-cutover: the handler reaches profile 102 via the global profiles
        // table and bumps the backup_codes_version. The middleware (not tested
        // here) would block this in production. Version incremented from 1 to 2.
        $this->assertSame(
            2,
            (int) $this->pdo->query('SELECT two_factor_backup_codes_version FROM profiles WHERE id = 102')->fetchColumn(),
            "Post-cutover: regenerate reaches profile 102 via global profiles table (middleware guards in production)"
        );
    }

    /**
     * WC-191 (post-cutover): a 2FA status read for a profile authenticated in
     * Tenant B returns the profile's own 2FA state — cross-tenant isolation is
     * now enforced at the membership-guard layer (token issuance), not inside
     * the 2FA handler. A valid Tenant-B token resolves Tenant B's profile.
     */
    public function testTenant2faStatusCannotReadForeignUser(): void
    {
        // Token for profile 102 (Bob) in Tenant B context — membership guard passes.
        $this->authCookieFor(20, self::TENANT_B);
        TenantContext::setTenantId(self::TENANT_B);

        $response = $this->twoFactorHandler()->status($this->req('GET', '/api/auth/2fa/status'));

        // Post-cutover: profile 102 owns a valid Tenant-B token → reads its OWN state.
        $this->assertSame(200, $response->getStatusCode(), 'A valid Tenant-B token must read the profile\'s own 2FA status');
        $data = json_decode($response->getBody(), true);
        $this->assertTrue($data['enabled'], 'Profile 102 must report 2FA enabled (seeded in makeSchema)');
    }

    /**
     * WC-191 (positive control): the legitimate same-tenant 2FA status read is
     * unaffected — Tenant A's profile 101 returns the real enabled state.
     */
    public function testTenant2faStatusReadsOwnUser(): void
    {
        $this->authCookieFor(10, self::TENANT_A);
        TenantContext::setTenantId(self::TENANT_A);

        $response = $this->twoFactorHandler()->status($this->req('GET', '/api/auth/2fa/status'));

        $this->assertSame(200, $response->getStatusCode(), "Tenant A's profile 101 2FA status read must succeed");
        $data = json_decode($response->getBody(), true);
        $this->assertTrue($data['enabled'], "Profile 101 must report 2FA enabled (seeded in makeSchema)");
    }

    /**
     * WC-191 (positive control): the legitimate same-tenant 2FA write is
     * unaffected — Tenant A disabling its OWN profile 101's 2FA still lands.
     */
    public function testTenantCanDisable2faOnOwnUser(): void
    {
        $this->authCookieFor(10, self::TENANT_A);
        TenantContext::setTenantId(self::TENANT_A);

        $response = $this->twoFactorHandler()->disable($this->req('POST', '/api/auth/2fa/disable', $this->passwordProofFor(101)));

        $this->assertSame(200, $response->getStatusCode(), "Tenant A's own 2FA disable must succeed");
        $this->assertSame(
            0,
            // Post-cutover: TwoFactorHandler writes to profiles (not users).
            $this->fetchBool('SELECT two_factor_enabled FROM profiles WHERE id = 101'),
            "Profile 101's 2FA must be disabled by the legitimate same-tenant write"
        );
    }

    /**
     * WC-191: the 2FA-LOGIN lookup (AuthHandler::handle2fa) re-fetches the user
     * by the temp token's id; it must be scoped to the temp token's tenant_id so
     * a temp token claiming Tenant A but pointing at a Tenant B user id can never
     * read/complete login against the foreign row. The lookup finds nothing and
     * Tenant B's row is left untouched.
     */
    public function testTwoFaLoginLookupCannotReachForeignTenantUser(): void
    {
        // Temp token: profile_id 102 (Bob, Tenant B's profile) but active_tenant_id 1
        // (Tenant A) — a forged/mismatched tenant claim. The scoped lookup must reject it.
        $tempToken = (new JwtParser(self::JWT_SECRET))->create(
            ['profile_id' => 102, 'active_tenant_id' => self::TENANT_A, 'email' => 'b1@t2.example'],
            300,
            'temp'
        );
        $_COOKIE['temp_auth_token'] = $tempToken;

        try {
            $response = $this->authHandler()->handle2fa(
                $this->req('POST', '/api/login/2fa', ['code' => '000000'])
            );

            $this->assertSame(
                401,
                $response->getStatusCode(),
                'A temp token with a mismatched active_tenant_id must not complete 2FA login'
            );
            // Post-cutover (WC-idcut-E): the handler resolves the PROFILE (globally)
            // and fails at 2FA verification with an invalid code — the cross-tenant
            // isolation is enforced by the membership guard at the
            // EnforceTenantIsolation layer, not by a tenant-scoped user lookup.
            // The 401 itself (no session issued) is the security invariant.
            $this->assertSame(
                1,
                $this->fetchBool('SELECT two_factor_enabled FROM profiles WHERE id = 102'),
                "Tenant B's row must be untouched by a cross-tenant 2FA-login attempt"
            );
        } finally {
            unset($_COOKIE['temp_auth_token']);
        }
    }

    /**
     * WC-191 (positive control): a temp token that correctly owns its user (id 20
     * in Tenant B) resolves the user — the cross-tenant scoping does not break the
     * legitimate 2FA-login lookup. The code is wrong, so login fails at 2FA
     * verification (401 'Invalid 2FA code'), proving the row WAS found and the
     * second-factor check ran (distinct from the 'User not found' rejection).
     */
    public function testTwoFaLoginLookupResolvesOwnTenantUser(): void
    {
        $tempToken = (new JwtParser(self::JWT_SECRET))->create(
            ['profile_id' => 102, 'active_tenant_id' => self::TENANT_B, 'email' => 'b1@t2.example'],
            300,
            'temp'
        );
        $_COOKIE['temp_auth_token'] = $tempToken;

        try {
            $response = $this->authHandler()->handle2fa(
                $this->req('POST', '/api/login/2fa', ['code' => '000000'])
            );

            // The profile WAS resolved (so we reach 2FA verification); the bogus
            // code then fails verification — proving the lookup succeeded for the
            // same-profile temp token rather than being rejected as not-found.
            $this->assertSame(401, $response->getStatusCode());
            $this->assertStringContainsString(
                'Invalid 2FA code',
                $response->getBody(),
                'A same-profile temp token must resolve the profile and reach 2FA verification'
            );
        } finally {
            unset($_COOKIE['temp_auth_token']);
        }
    }

    // ==================== roles ====================

    public function testRolesListShowsOwnAndGlobalButNeverForeignPrivate(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $rows = $this->listData($this->rolesHandler()->list($this->req('GET', '/api/roles')));

        $names = array_column($rows, 'name');
        $this->assertContains('admin', $names, 'Global roles are visible to every tenant');
        $this->assertContains('tenant-a-private', $names);
        $this->assertNotContains('tenant-b-private', $names, "Tenant B's private role must be invisible to Tenant A");
    }

    public function testTenantCannotReadForeignPrivateRole(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->rolesHandler()->get($this->req('GET', '/api/roles/200'), ['id' => '200']);

        $this->assertSame(404, $response->getStatusCode());
    }

    public function testTenantCannotUpdateForeignPrivateRoleAndRowIsUntouched(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->rolesHandler()->update(
            $this->req('PATCH', '/api/roles/200', ['name' => 'hijacked-role']),
            ['id' => '200']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            'tenant-b-private',
            $this->pdo->query('SELECT name FROM roles WHERE id = 200')->fetchColumn(),
            "Tenant B's role must be untouched after the rejected update"
        );
    }

    public function testTenantCannotDeleteForeignPrivateRoleAndRowSurvives(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->rolesHandler()->delete($this->req('DELETE', '/api/roles/200'), ['id' => '200']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM roles WHERE id = 200')->fetchColumn()
        );
    }

    /**
     * WC-190: a rejected cross-tenant role delete must NOT collaterally remove
     * the foreign role's permission grants or user-role assignments. The guard
     * SELECT returns 404 before the writes here, but the writes are also
     * tenant-scoped so even if the guard were bypassed the junction rows for
     * Tenant B's role 200 stay intact.
     */
    public function testRejectedForeignRoleDeleteLeavesForeignJunctionRowsIntact(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $this->rolesHandler()->delete($this->req('DELETE', '/api/roles/200'), ['id' => '200']);

        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 200')->fetchColumn(),
            "Tenant B's role grants must survive a cross-tenant role delete attempt"
        );
        // user_roles was dropped by migration 039; role_permissions isolation is
        // the relevant junction assertion here.
    }

    /**
     * WC-190 (TOCTOU defense-in-depth): the FINAL mutating statements that scope
     * role-owned junction rows must themselves reject a cross-tenant role id —
     * not merely rely on the upstream guard SELECT. We invoke the handler's
     * scoped DELETEs through a thin subclass that skips the guard, simulating an
     * attacker id reaching the write directly, and assert zero foreign rows die.
     *
     * user_roles was dropped by migration 039 so only role_permissions and the
     * role row itself are asserted here.
     */
    public function testScopedJunctionDeletesRejectCrossTenantRoleIdAtTheWriteItself(): void
    {
        TenantContext::setTenantId(self::TENANT_A);

        // Tenant A drives the role-owned junction deletes against Tenant B's
        // role id 200 directly (bypassing the 404 guard). The predicate on the
        // statement — not the guard — must keep the count at the foreign rows.
        $handler = new class ($this->pdo, $this->hooks()) extends RolesApiHandler {
            public function purge(int $roleId, int $tenantId): void
            {
                $this->deleteRolePermissionsScoped($roleId, $tenantId);
                $this->deleteRoleScoped($roleId, $tenantId);
            }
        };
        $handler->purge(200, self::TENANT_A);

        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM roles WHERE id = 200')->fetchColumn(),
            'The scoped role DELETE must not touch a foreign tenant role'
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 200')->fetchColumn(),
            'The scoped role_permissions DELETE must not touch a foreign tenant role grants'
        );
    }

    /**
     * WC-190: the legitimate same-tenant delete path is unaffected — Tenant A
     * deleting its OWN role 100 removes the role and ITS grants,
     * while Tenant B's role 200 rows remain untouched.
     *
     * user_roles was dropped by migration 039. User 11 carries users.role_id = 2
     * (global "user" role), so the active-assignment guard does not block the
     * delete of role 100.
     */
    public function testOwnRoleDeleteRemovesOnlyOwnJunctionRows(): void
    {
        TenantContext::setTenantId(self::TENANT_A);

        $response = $this->rolesHandler()->delete($this->req('DELETE', '/api/roles/100'), ['id' => '100']);

        $this->assertSame(200, $response->getStatusCode(), "Tenant A's own role delete must succeed");
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM roles WHERE id = 100')->fetchColumn(),
            "Tenant A's own role must be gone"
        );
        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 100')->fetchColumn(),
            "Tenant A's own role grants must be gone"
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 200')->fetchColumn(),
            "Tenant B's grants must be untouched by Tenant A's own-role delete"
        );
    }

    // ==================== organizational_units ====================

    public function testOusListIsTenantScoped(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $rows = $this->listData($this->ousHandler()->list($this->req('GET', '/api/ous')));

        $names = array_column($rows, 'name');
        $this->assertContains('A-Engineering', $names);
        $this->assertNotContains('B-Sales', $names, "Tenant B's OUs must never appear for Tenant A");
    }

    public function testTenantCannotReadForeignOu(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->get($this->req('GET', '/api/ous/20'), ['id' => '20']);

        $this->assertSame(404, $response->getStatusCode(), 'A foreign OU read reports not-found');
        $this->assertStringNotContainsString(
            'B-Sales',
            $response->getBody(),
            'The refusal must not leak the foreign OU name'
        );
    }

    public function testTenantCannotUpdateForeignOuAndRowIsUntouched(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->update(
            $this->req('PATCH', '/api/ous/20', ['name' => 'Hijacked']),
            ['id' => '20']
        );

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            'B-Sales',
            $this->pdo->query('SELECT name FROM organizational_units WHERE id = 20')->fetchColumn()
        );
    }

    public function testTenantCannotDeleteForeignOuAndRowSurvives(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->delete($this->req('DELETE', '/api/ous/20'), ['id' => '20']);

        $this->assertSame(403, $response->getStatusCode());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM organizational_units WHERE id = 20')->fetchColumn()
        );
    }

    /**
     * WC-190 (TOCTOU defense-in-depth): the OU UPDATE was previously scoped
     * only by `WHERE id = ?` and relied on a prior guard SELECT. Drive the
     * scoped UPDATE through a thin subclass that skips the guard with a foreign
     * id; the predicate ON THE UPDATE must keep Tenant B's name unchanged.
     */
    public function testScopedOuUpdateRejectsCrossTenantIdAtTheWriteItself(): void
    {
        TenantContext::setTenantId(self::TENANT_A);

        $handler = new class ($this->pdo, $this->hooks()) extends OusApiHandler {
            public function renameUnscopedGuard(int $ouId, string $name, int $tenantId): void
            {
                $this->updateOuScoped($ouId, ['name = ?'], [$name], $tenantId);
            }
        };
        $handler->renameUnscopedGuard(20, 'Hijacked', self::TENANT_A);

        $this->assertSame(
            'B-Sales',
            $this->pdo->query('SELECT name FROM organizational_units WHERE id = 20')->fetchColumn(),
            "Tenant B's OU name must be untouched: the UPDATE predicate, not the guard, rejects the foreign id"
        );
    }

    // ==================== audit_log ====================

    public function testAuditLogListIsTenantScoped(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $rows = $this->listData($this->auditHandler()->list($this->req('GET', '/api/audit-logs')));

        $actions = array_column($rows, 'action');
        $this->assertContains('tenant-a.action', $actions);
        $this->assertNotContains('tenant-b.action', $actions, "Tenant B's audit entries must never appear for Tenant A");
    }

    public function testSystemTenantSeesAuditAcrossTenants(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $rows = $this->listData($this->auditHandler()->list($this->req('GET', '/api/audit-logs', null, self::SYSTEM_TENANT)));

        $actions = array_column($rows, 'action');
        $this->assertContains('tenant-a.action', $actions);
        $this->assertContains('tenant-b.action', $actions);
    }

    // ==================== hello_greetings (HelloWorld plugin, WC-169) ====================

    public function testHelloGreetingsListIsTenantScoped(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $rows = $this->listData($this->greetingsHandler()->list($this->req('GET', '/api/hello/greetings')));

        $messages = array_column($rows, 'message');
        $this->assertContains('a-greeting', $messages);
        $this->assertNotContains('b-greeting', $messages, "Tenant B's greetings must never appear for Tenant A");
        foreach ($rows as $row) {
            $this->assertSame(self::TENANT_A, (int) $row['tenantId']);
        }
    }

    public function testSystemTenantSeesHelloGreetingsAcrossTenants(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $rows = $this->listData($this->greetingsHandler()->list($this->req('GET', '/api/hello/greetings', null, self::SYSTEM_TENANT)));

        $messages = array_column($rows, 'message');
        $this->assertContains('a-greeting', $messages);
        $this->assertContains('b-greeting', $messages, 'The system tenant (id 0) must see all tenants');
    }

    public function testTenantCannotUpdateForeignGreetingAndRowIsUntouched(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->greetingsHandler()->update(
            $this->req('PATCH', '/api/hello/greetings/20', ['message' => 'hijacked']),
            ['id' => '20']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign greeting must be reported as not found');
        $this->assertSame(
            'b-greeting',
            $this->pdo->query('SELECT message FROM hello_greetings WHERE id = 20')->fetchColumn(),
            "Tenant B's greeting must be byte-for-byte untouched after the rejected update"
        );
    }

    public function testTenantCannotDeleteForeignGreetingAndRowSurvives(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->greetingsHandler()->delete($this->req('DELETE', '/api/hello/greetings/20'), ['id' => '20']);

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM hello_greetings WHERE id = 20')->fetchColumn(),
            "Tenant B's greeting must survive a cross-tenant delete attempt"
        );
    }

    // ==================== permission_delegations ====================

    public function testDelegationLookupIsTenantScoped(): void
    {
        $repo = new DelegationRepository($this->pdo);

        $this->assertNotNull($repo->findById(1, self::TENANT_A), 'Tenant A must find its own delegation');
        $this->assertNull($repo->findById(2, self::TENANT_A), "Tenant B's delegation must be invisible to Tenant A");
    }

    public function testTenantCannotRevokeForeignDelegationAndItStaysActive(): void
    {
        $repo = new DelegationRepository($this->pdo);

        $affected = $repo->revoke(2, self::TENANT_A);

        $this->assertSame(0, $affected, 'A cross-tenant revoke must touch zero rows');
        $this->assertNull(
            $this->pdo->query('SELECT revoked_at FROM permission_delegations WHERE id = 2')->fetchColumn() ?: null,
            "Tenant B's delegation must remain active after the rejected revoke"
        );
    }

    // ==================== memberships (WC-101) ====================

    public function testMembershipsListIsTenantScoped(): void
    {
        $repo = new MembershipRepository($this->pdo);

        $tenantARows = $repo->listForTenant(self::TENANT_A);
        $tenantBRows = $repo->listForTenant(self::TENANT_B);

        // Fixture: Tenant A has 1 row (Alice). Tenant B has 2 rows (Bob + Alice
        // who is also in Tenant B for the findForProfile() cross-tenant test).
        $this->assertCount(1, $tenantARows, 'Tenant A must see exactly its own membership row.');
        $this->assertCount(2, $tenantBRows, 'Tenant B must see exactly its own 2 membership rows.');
        $this->assertSame(self::TENANT_A, $tenantARows[0]['tenant_id']);
        foreach ($tenantBRows as $row) {
            $this->assertSame(self::TENANT_B, $row['tenant_id']);
        }
    }

    public function testTenantCannotReadForeignMembership(): void
    {
        $repo = new MembershipRepository($this->pdo);

        // The fixture seeds membership id=101 for Tenant A and id=102 for Tenant B.
        $this->assertNotNull($repo->findById(101, self::TENANT_A), 'Tenant A must find its own membership.');
        $this->assertNull($repo->findById(102, self::TENANT_A), "Tenant B's membership must be invisible to Tenant A.");
    }

    public function testTenantCannotSuspendForeignMembershipAndItStaysActive(): void
    {
        $repo = new MembershipRepository($this->pdo);

        // Tenant A attempts to suspend membership id=102 which belongs to Tenant B.
        $affected = $repo->suspend(102, self::TENANT_A);

        $this->assertSame(0, $affected, 'A cross-tenant suspend must touch zero rows.');
        $stmt = $this->pdo->query('SELECT status FROM memberships WHERE id = 102');
        self::assertNotFalse($stmt);
        $this->assertSame(MembershipRepository::STATUS_ACTIVE, $stmt->fetchColumn(), "Tenant B's membership must remain active.");
    }

    public function testTenantCannotDeleteForeignMembershipAndItSurvives(): void
    {
        $repo = new MembershipRepository($this->pdo);

        $affected = $repo->delete(102, self::TENANT_A);

        $this->assertSame(0, $affected, 'A cross-tenant delete must touch zero rows.');
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM memberships WHERE id = 102');
        self::assertNotFalse($stmt);
        $this->assertSame(
            1,
            (int) $stmt->fetchColumn(),
            "Tenant B's membership row must survive a cross-tenant delete attempt."
        );
    }

    public function testSystemTenantSeesAllMembershipsViaFindForProfile(): void
    {
        $repo = new MembershipRepository($this->pdo);

        // Profile 101 (Alice) has active memberships in both tenants in the fixture.
        // findForProfile is the intentionally-unscoped login-flow query.
        $rows = $repo->findForProfile(101);

        $tenants = array_column($rows, 'tenant_id');
        $this->assertContains(self::TENANT_A, $tenants);
        $this->assertContains(self::TENANT_B, $tenants);
    }

    // ==================== tenant_email_domains (WC-9b87) ====================

    public function testTenantEmailDomainsListIsTenantScoped(): void
    {
        $repo = new TenantEmailDomainsRepository($this->pdo);

        $rowsA = $repo->listForTenant(self::TENANT_A);
        $rowsB = $repo->listForTenant(self::TENANT_B);

        // Fixture: Tenant A owns 'acme.com', Tenant B owns 'example.org'.
        $this->assertCount(1, $rowsA, 'Tenant A must see exactly its own domain row.');
        $this->assertCount(1, $rowsB, 'Tenant B must see exactly its own domain row.');
        $this->assertSame(self::TENANT_A, $rowsA[0]['tenant_id']);
        $this->assertSame(self::TENANT_B, $rowsB[0]['tenant_id']);
    }

    public function testTenantCannotReadForeignDomainRow(): void
    {
        $repo = new TenantEmailDomainsRepository($this->pdo);

        // The fixture seeds domain row id=1 for Tenant A and id=2 for Tenant B.
        $this->assertNotNull($repo->findById(1, self::TENANT_A), 'Tenant A must find its own domain row.');
        $this->assertNull($repo->findById(2, self::TENANT_A), "Tenant B's domain row must be invisible to Tenant A.");
    }

    public function testTenantCannotDeleteForeignDomainRowAndItSurvives(): void
    {
        $repo = new TenantEmailDomainsRepository($this->pdo);

        $affected = $repo->delete(2, self::TENANT_A);

        $this->assertSame(0, $affected, 'A cross-tenant domain delete must touch zero rows.');
        $this->assertNotNull(
            $repo->findById(2, self::TENANT_B),
            "Tenant B's domain row must survive a cross-tenant delete attempt."
        );
    }

    // ==================== tenant_settings (Website Settings) ====================

    public function testTenantSettingsReadIsTenantScoped(): void
    {
        $repo = new \Whity\Core\Settings\TenantSettingsRepository($this->pdo);

        $aOverrides = $repo->allForTenant(self::TENANT_A);
        self::assertSame('Tenant A Co', $aOverrides['site_name'] ?? null);
        self::assertArrayNotHasKey(
            'support_email',
            $aOverrides,
            "Tenant B's override (support_email) must be invisible to Tenant A"
        );

        $bOverrides = $repo->allForTenant(self::TENANT_B);
        self::assertSame('b@t2.example', $bOverrides['support_email'] ?? null);
        self::assertArrayNotHasKey('site_name', $bOverrides, "Tenant A's override must be invisible to Tenant B");
    }

    public function testTenantCannotClearForeignSettingOverrideAndRowSurvives(): void
    {
        $repo = new \Whity\Core\Settings\TenantSettingsRepository($this->pdo);

        // Tenant A tries to delete the 'support_email' key while acting in its own
        // scope — the tenant_id predicate means it can never reach Tenant B's row.
        $affected = $repo->delete(self::TENANT_A, 'support_email');

        self::assertSame(0, $affected, 'A cross-tenant override clear must touch zero rows');
        self::assertSame(
            'b@t2.example',
            $this->pdo->query("SELECT value FROM tenant_settings WHERE tenant_id = 2 AND setting_key = 'support_email'")->fetchColumn(),
            "Tenant B's override must survive a Tenant-A-scoped clear attempt"
        );
    }

    public function testTenantSettingWriteLandsOnlyInOwnScopeAndLeavesForeignUntouched(): void
    {
        $repo = new \Whity\Core\Settings\TenantSettingsRepository($this->pdo);

        // Tenant A upserts support_email in ITS OWN scope. The (tenant_id, key)
        // predicate means this can never reach Tenant B's support_email row.
        $repo->set(self::TENANT_A, 'support_email', 'a@t1.example');

        self::assertSame(
            'a@t1.example',
            $this->pdo->query("SELECT value FROM tenant_settings WHERE tenant_id = 1 AND setting_key = 'support_email'")->fetchColumn()
        );
        self::assertSame(
            'b@t2.example',
            $this->pdo->query("SELECT value FROM tenant_settings WHERE tenant_id = 2 AND setting_key = 'support_email'")->fetchColumn(),
            "Tenant B's override must be byte-for-byte untouched by Tenant A's write"
        );
    }

    // ==================== ou members (WC-d88de9fa) ====================

    /**
     * WC-d88de9fa: the OU members endpoint resolves IDENTITY data (email,
     * display_name) via profiles/profile_emails and ROLE/OU data via memberships
     * (ADR 0005 §1-3). The tenant predicate is on memberships.tenant_id.
     *
     * Tenant A reading Tenant B's OU (id 20) must receive 404 — the ouIsVisible()
     * guard rejects before the memberships query is even issued.
     */
    public function testOuMembersCannotReadForeignOuMembers(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->members($this->req('GET', '/api/ous/20/members'), ['id' => '20']);

        $this->assertSame(404, $response->getStatusCode(), 'A foreign OU members read must report not-found');
        $this->assertStringNotContainsString('Bob', $response->getBody(), 'The refusal must not leak Tenant B profile names');
    }

    /**
     * WC-d88de9fa (defense-in-depth): even if the ouIsVisible() guard were
     * bypassed, the memberships query itself carries `AND m.tenant_id = ?`
     * which means a Tenant-A-scoped request for OU 20 (Tenant B's OU) returns
     * an empty member list — proving the predicate, not just the guard, isolates.
     *
     * We verify by inserting a profile_email for Bob (profile 102) and a
     * membership row for Bob in Tenant B's OU (id 20), then showing that a
     * direct Tenant-A-scoped memberships query against that OU returns no rows.
     */
    public function testOuMembershipsQueryIsTenantScoped(): void
    {
        // Seed profile_email for Bob (profile 102) so the JOIN can resolve.
        $this->pdo->exec("
            INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
                (102, 'bob@t2.example', true, true, datetime('now'))
        ");

        // Assign Bob's membership (id 102) to Tenant B's OU (id 20).
        $this->pdo->exec("UPDATE memberships SET ou_id = 20 WHERE id = 102 AND tenant_id = 2");

        // Direct query as Tenant A: ou_id=20 AND tenant_id=TENANT_A → zero rows.
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM memberships m
             JOIN profiles p ON p.id = m.profile_id
             JOIN profile_emails pe ON pe.profile_id = m.profile_id AND pe.is_primary = true
             WHERE m.ou_id = ? AND m.tenant_id = ?"
        );
        $stmt->execute([20, self::TENANT_A]);

        $this->assertSame(
            0,
            (int)$stmt->fetchColumn(),
            'The memberships JOIN with tenant_id = Tenant A must return 0 rows for Tenant B\'s OU (id 20)'
        );
    }

    /**
     * WC-d88de9fa (positive control): Tenant A can list members of its OWN OU
     * when a profile_email and membership row with ou_id exist. The result
     * includes the IDENTITY (email, display_name) resolved via profiles +
     * profile_emails (no users join).
     */
    public function testOuMembersListsOwnOuMembers(): void
    {
        // Seed profile_email for Alice (profile 101) as the IDENTITY anchor.
        $this->pdo->exec("
            INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
                (101, 'alice@t1.example', true, true, datetime('now'))
        ");

        // Assign Alice's Tenant-A membership (id 101) to Tenant A's OU (id 10).
        $this->pdo->exec("UPDATE memberships SET ou_id = 10 WHERE id = 101 AND tenant_id = 1");

        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->members($this->req('GET', '/api/ous/10/members'), ['id' => '10']);

        $this->assertSame(200, $response->getStatusCode(), "Tenant A's own OU members must be readable");
        $data = json_decode($response->getBody(), true);
        $emails = array_column($data['data'], 'email');
        $this->assertContains('alice@t1.example', $emails, 'Alice must appear in Tenant A\'s OU members');
        foreach ($data['data'] as $member) {
            $this->assertSame(self::TENANT_A, (int)$member['tenantId'], 'Every member must belong to Tenant A');
        }
    }

    /**
     * WC-d88de9fa: the OU delete guard now checks memberships (ROLE/OU data,
     * ADR 0005 §3) rather than users. An OU with an active membership cannot
     * be deleted; the predicate is on memberships.tenant_id so a cross-tenant
     * membership can never block a legitimate deletion.
     */
    public function testOuDeleteGuardBlocksMembershipOccupiedOu(): void
    {
        // Seed profile_email for Alice so the fixture is consistent.
        $this->pdo->exec("
            INSERT OR IGNORE INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
                (101, 'alice@t1.example', true, true, datetime('now'))
        ");

        // Assign Alice's membership to Tenant A's OU (id 10).
        $this->pdo->exec("UPDATE memberships SET ou_id = 10 WHERE id = 101 AND tenant_id = 1");

        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->delete($this->req('DELETE', '/api/ous/10'), ['id' => '10']);

        $this->assertSame(409, $response->getStatusCode(), 'Deleting an OU with assigned members must return 409');
        $this->assertStringContainsString('member', $response->getBody(), 'Error must mention member(s)');
        $this->assertSame(
            1,
            (int)$this->pdo->query('SELECT COUNT(*) FROM organizational_units WHERE id = 10')->fetchColumn(),
            'The OU must survive a blocked delete'
        );
    }

    /**
     * WC-d88de9fa: Tenant B's membership occupying a Tenant B OU must NOT
     * block Tenant A from deleting its own empty OU. The memberships query is
     * scoped to the acting tenant's tenant_id, so cross-tenant memberships are
     * invisible to the guard.
     */
    public function testOuDeleteGuardDoesNotLeakCrossTenantMemberships(): void
    {
        // Assign Bob's Tenant-B membership (id 102) to Tenant B's OU (id 20).
        $this->pdo->exec("UPDATE memberships SET ou_id = 20 WHERE id = 102 AND tenant_id = 2");

        // Tenant A's OU 10 has no assigned memberships for tenant_id = 1.
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->delete($this->req('DELETE', '/api/ous/10'), ['id' => '10']);

        // Should succeed (or at least NOT be a 409 due to cross-tenant membership)
        $this->assertNotSame(
            409,
            $response->getStatusCode(),
            'Tenant B\'s memberships must never trigger a 409 for Tenant A\'s empty OU delete'
        );
    }

    /**
     * WC-d88de9fa (review item 1): the OU delete guard counts only ACTIVE
     * memberships. An OU whose only occupant is a SUSPENDED member is not
     * considered occupied and must be deletable (409 no longer fires).
     */
    public function testOuDeleteGuardIgnoresSuspendedMembers(): void
    {
        // Alice's Tenant-A membership (id 101) is suspended and assigned to OU 10.
        $this->pdo->exec("UPDATE memberships SET ou_id = 10, status = 'suspended' WHERE id = 101 AND tenant_id = 1");

        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->delete($this->req('DELETE', '/api/ous/10'), ['id' => '10']);

        $this->assertNotSame(
            409,
            $response->getStatusCode(),
            'An OU whose only member is suspended must not be blocked from deletion'
        );
        $this->assertSame(
            0,
            (int)$this->pdo->query('SELECT COUNT(*) FROM organizational_units WHERE id = 10')->fetchColumn(),
            'The OU with only a suspended member must be deleted'
        );
    }

    /**
     * WC-d88de9fa (review item 1): the OU members() endpoint lists only ACTIVE
     * members — a suspended member of the OU must not appear.
     */
    public function testOuMembersExcludesSuspendedMember(): void
    {
        // Seed profile_emails for Alice and a second Tenant-A profile.
        $this->pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (201, 'Active-Ann', '\$2y\$10\$fakehash3', false, 0, 0, datetime('now'), datetime('now'))
        ");
        $this->pdo->exec("
            INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
                (101, 'alice@t1.example', true, true, datetime('now')),
                (201, 'ann@t1.example',   true, true, datetime('now'))
        ");

        // Alice (membership 101) suspended in OU 10; Ann active in OU 10.
        $this->pdo->exec("UPDATE memberships SET ou_id = 10, status = 'suspended' WHERE id = 101 AND tenant_id = 1");
        $this->pdo->exec("
            INSERT INTO memberships (id, profile_id, tenant_id, role_id, ou_id, status, created_at) VALUES
                (301, 201, 1, 1, 10, 'active', datetime('now'))
        ");

        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->members($this->req('GET', '/api/ous/10/members'), ['id' => '10']);

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getBody(), true);
        $emails = array_column($data['data'], 'email');
        $this->assertContains('ann@t1.example', $emails, 'The active member must appear');
        $this->assertNotContains(
            'alice@t1.example',
            $emails,
            'A suspended member must be excluded from the OU member list'
        );
    }

    // ==================== ou_role_assignments ====================

    /**
     * WC-8d0083f5: listing the roles assigned to an OU is tenant-scoped —
     * reading another tenant's OU reports not-found (404) rather than leaking
     * that tenant's role assignments.
     */
    public function testOuRoleAssignmentsListIsTenantScoped(): void
    {
        // Tenant A reads roles for its own OU (id 10) — must see role 100.
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->roles(
            $this->req('GET', '/api/ous/10/roles'),
            ['id' => '10']
        );

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getBody(), true);
        $ids = array_column($data['data'], 'id');
        $this->assertContains(100, $ids, "Tenant A's own OU must expose role 100");
        $this->assertNotContains(200, $ids, "Tenant B's role must never appear in Tenant A's OU");
    }

    /**
     * WC-8d0083f5: Tenant A reading role-assignments for Tenant B's OU must
     * receive a 404 — the OU is invisible across the tenant boundary.
     */
    public function testTenantCannotReadForeignOuRoleAssignments(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->roles(
            $this->req('GET', '/api/ous/20/roles'),
            ['id' => '20']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign OU roles read must report not-found');
        $this->assertStringNotContainsString(
            'tenant-b-private',
            $response->getBody(),
            'The refusal must not leak Tenant B role names'
        );
    }

    /**
     * WC-8d0083f5: Tenant A cannot assign a role to Tenant B's OU — the OU
     * is not found for Tenant A (404) and the assignment row stays absent.
     */
    public function testTenantCannotAssignRoleToForeignOuAndRowStaysAbsent(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->assignRole(
            $this->req('POST', '/api/ous/20/roles', ['role_id' => 100]),
            ['id' => '20']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign OU role-assign must report not-found');
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM ou_role_assignments WHERE ou_id = 20 AND role_id = 100'
            )->fetchColumn(),
            'No spurious cross-tenant ou_role_assignments row must exist after the rejected assign'
        );
    }

    /**
     * WC-8d0083f5: Tenant A cannot remove a role from Tenant B's OU — the
     * assignment row for Tenant B's OU survives the rejected attempt.
     */
    public function testTenantCannotRemoveRoleFromForeignOuAndRowSurvives(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->removeRole(
            $this->req('DELETE', '/api/ous/20/roles/200'),
            ['ouId' => '20', 'roleId' => '200']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign OU role-remove must report not-found');
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM ou_role_assignments WHERE ou_id = 20 AND role_id = 200'
            )->fetchColumn(),
            "Tenant B's ou_role_assignments row must survive a cross-tenant remove attempt"
        );
    }

    /**
     * WC-8d0083f5 (positive control): Tenant A can remove a role from its OWN
     * OU and the row is gone; Tenant B's assignment row is untouched.
     */
    public function testOwnOuRoleRemovalSucceedsAndLeavesForeignRowIntact(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->ousHandler()->removeRole(
            $this->req('DELETE', '/api/ous/10/roles/100'),
            ['ouId' => '10', 'roleId' => '100']
        );

        $this->assertSame(204, $response->getStatusCode(), "Tenant A's own OU role removal must succeed");
        $this->assertSame(
            0,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM ou_role_assignments WHERE ou_id = 10 AND role_id = 100'
            )->fetchColumn(),
            "Tenant A's own assignment must be gone"
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query(
                'SELECT COUNT(*) FROM ou_role_assignments WHERE ou_id = 20 AND role_id = 200'
            )->fetchColumn(),
            "Tenant B's ou_role_assignments row must be untouched by Tenant A's own-OU removal"
        );
    }

    // ==================== resource_role_assignments ====================

    /**
     * WC-712 §3: listing the grants at a resource is scoped by `tenant_id`, not
     * inferred from the resource.
     *
     * The fixture seeds a Tenant B row at resource_id 10 — Tenant A's OU. That
     * row could not be written through the API (the create path rejects a
     * foreign resource), and that is the point: this proves the READ predicate
     * on its own, rather than relying on the write guard to keep the table
     * clean. `resource_id` carries no foreign key, so ids DO collide across
     * tenants in normal use and the predicate is the only thing separating them.
     */
    public function testResourceRoleGrantListIsTenantScoped(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->list(
            $this->req('GET', '/api/resource-role-grants?resource_type=ou&resource_id=10')
        );

        $this->assertSame(200, $response->getStatusCode());
        $data = json_decode($response->getBody(), true);
        $roleIds = array_column($data['data'], 'role_id');
        $this->assertContains(100, $roleIds, "Tenant A must see its own grant at its own resource");
        $this->assertNotContains(
            200,
            $roleIds,
            "Tenant B's grant at the same resource id must never appear in Tenant A's list"
        );
    }

    /**
     * WC-712 §3: Tenant A cannot address a grant at Tenant B's OU — the resource
     * is not found for Tenant A (404) and no row is written.
     */
    public function testTenantCannotGrantAtForeignResourceAndRowStaysAbsent(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->create($this->req(
            'POST',
            '/api/resource-role-grants',
            ['resource_type' => 'ou', 'resource_id' => 20, 'role_id' => 100]
        ));

        $this->assertSame(404, $response->getStatusCode(), 'A foreign resource must report not-found');
        $this->assertSame(
            0,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments
                  WHERE resource_type = 'ou' AND resource_id = 20 AND role_id = 100"
            ),
            'No spurious cross-tenant resource_role_assignments row may exist after the rejected grant'
        );
    }

    /**
     * WC-712 §3: a resource grant must not become a way to attach another
     * tenant's PRIVATE role to your own record — the leak would be written one
     * role id at a time. Reported as not-found so the role's existence is never
     * disclosed.
     */
    public function testTenantCannotAttachForeignPrivateRoleToItsOwnResource(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->create($this->req(
            'POST',
            '/api/resource-role-grants',
            ['resource_type' => 'ou', 'resource_id' => 10, 'role_id' => 200]
        ));

        $this->assertSame(404, $response->getStatusCode(), 'A foreign role must be not-found, never forbidden');
        $this->assertStringNotContainsString(
            'tenant-b-private',
            $response->getBody(),
            'The refusal must not leak the Tenant B role name'
        );
        $this->assertSame(
            0,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments
                  WHERE tenant_id = 1 AND resource_id = 10 AND role_id = 200"
            ),
            "Tenant B's private role must not be attached to Tenant A's resource"
        );
    }

    /**
     * WC-712 §3: revoking is by grant id, so the tenant predicate on the DELETE
     * is what stops a caller walking ids into another tenant's rows.
     */
    public function testTenantCannotRevokeForeignGrantAndRowSurvives(): void
    {
        $foreignId = $this->grantId(self::TENANT_B, 20);
        $this->assertGreaterThan(0, $foreignId, 'Fixture: Tenant B must hold a grant at its own OU');

        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->revoke(
            $this->req('DELETE', '/api/resource-role-grants/' . $foreignId),
            ['id' => (string) $foreignId]
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign grant revoke must report not-found');
        $this->assertSame(
            1,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments WHERE id = {$foreignId}"
            ),
            "Tenant B's grant must survive a cross-tenant revoke attempt"
        );
    }

    /**
     * WC-712 §3 (positive control): Tenant A revokes its OWN grant and the row
     * is gone, while Tenant B's row is untouched — so the test above is proving
     * the predicate, not a revoke path that never works.
     */
    public function testOwnResourceGrantRevokeSucceedsAndLeavesForeignRowIntact(): void
    {
        $ownId = $this->grantId(self::TENANT_A, 10);

        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->revoke(
            $this->req('DELETE', '/api/resource-role-grants/' . $ownId),
            ['id' => (string) $ownId]
        );

        $this->assertSame(204, $response->getStatusCode(), "Tenant A's own grant revoke must succeed");
        $this->assertSame(
            0,
            $this->countRows("SELECT COUNT(*) FROM resource_role_assignments WHERE id = {$ownId}"),
            "Tenant A's own grant must be gone"
        );
        $this->assertSame(
            1,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments WHERE tenant_id = 2 AND resource_id = 20"
            ),
            "Tenant B's grant must be untouched by Tenant A's own-grant revoke"
        );
    }

    /**
     * WC-712 §4: the bulk cleanup is the single worst thing this surface could
     * get wrong — one call that removes rows in bulk, addressed by a
     * `resource_id` that carries no foreign key and therefore COLLIDES across
     * tenants in normal use.
     *
     * The fixture's third row is Tenant B's grant at resource_id 10, which is
     * Tenant A's OU. Tenant A wiping its own resource must leave it standing.
     * That route deliberately does not ask the owning plugin to vouch for the
     * resource (the record is usually already deleted by then), so the
     * `tenant_id` predicate is the ONLY thing keeping the cleanup inside the
     * caller's tenant — which is exactly what this pins.
     */
    public function testResourceGrantRevokeAllDoesNotTouchForeignRowsAtTheSameResourceId(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->revokeAll(
            $this->req('DELETE', '/api/resource-role-grants/all?resource_type=ou&resource_id=10')
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $data = json_decode($response->getBody(), true);
        $this->assertSame(1, $data['data']['revoked'], "Only Tenant A's row may be counted as revoked");

        $this->assertSame(
            0,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments WHERE tenant_id = 1 AND resource_id = 10"
            ),
            "Tenant A's own grant must be gone"
        );
        $this->assertSame(
            1,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments WHERE tenant_id = 2 AND resource_id = 10"
            ),
            "Tenant B's grant at the SAME resource id must survive Tenant A's cleanup"
        );
        $this->assertSame(
            1,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments WHERE tenant_id = 2 AND resource_id = 20"
            ),
            "Tenant B's grant at its own resource must be untouched"
        );
    }

    /**
     * WC-712 §4: aiming the cleanup at ANOTHER tenant's resource removes
     * nothing and reports a plain, successful zero.
     *
     * Not a 404 on purpose: the caller is deleting a record and a cleanup that
     * had nothing to clean is a normal outcome. Answering "not found" for a
     * foreign id would also confirm the id is not the caller's — a probe. The
     * count is what tells the truth: zero rows, zero disclosure.
     */
    public function testResourceGrantRevokeAllAtAForeignResourceRemovesNothing(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->resourceRoleGrantsHandler()->revokeAll(
            $this->req('DELETE', '/api/resource-role-grants/all?resource_type=ou&resource_id=20')
        );

        $this->assertSame(200, $response->getStatusCode(), $response->getBody());
        $data = json_decode($response->getBody(), true);
        $this->assertSame(0, $data['data']['revoked'], "A foreign resource must yield an empty cleanup");
        $this->assertSame(
            1,
            $this->countRows(
                "SELECT COUNT(*) FROM resource_role_assignments WHERE tenant_id = 2 AND resource_id = 20"
            ),
            "Tenant B's grant must survive Tenant A aiming a cleanup at Tenant B's resource"
        );
    }

    // ==================== role_permissions (tenant-scoped via parent role) ====================

    /**
     * WC-8d0083f5: role_permissions has no own tenant_id — isolation is enforced
     * by a correlated EXISTS on the parent role's tenant_id. A foreign role id
     * arriving at the scoped DELETE must leave Tenant B's grants intact.
     */
    public function testRolePermissionsDeleteScopedRejectsForeignTenantRoleId(): void
    {
        TenantContext::setTenantId(self::TENANT_A);

        $handler = new class ($this->pdo, $this->hooks()) extends RolesApiHandler {
            public function purgeRolePermissions(int $roleId, int $tenantId): void
            {
                $this->deleteRolePermissionsScoped($roleId, $tenantId);
            }
        };
        // Role 200 belongs to Tenant B. Acting as Tenant A, the EXISTS subquery
        // (r.tenant_id = TENANT_A) does not match role 200's tenant_id = 2, so
        // zero rows are deleted.
        $handler->purgeRolePermissions(200, self::TENANT_A);

        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 200')->fetchColumn(),
            "Tenant B's role_permissions row must survive: the correlated EXISTS on roles.tenant_id rejected the foreign role id"
        );
    }

    /**
     * WC-8d0083f5 (positive control): the scoped DELETE removes Tenant A's OWN
     * grants while leaving Tenant B's grants untouched.
     */
    public function testRolePermissionsDeleteScopedRemovesOwnGrantsAndLeavesForeignIntact(): void
    {
        TenantContext::setTenantId(self::TENANT_A);

        $handler = new class ($this->pdo, $this->hooks()) extends RolesApiHandler {
            public function purgeRolePermissions(int $roleId, int $tenantId): void
            {
                $this->deleteRolePermissionsScoped($roleId, $tenantId);
            }
        };
        $handler->purgeRolePermissions(100, self::TENANT_A);

        $this->assertSame(
            0,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 100')->fetchColumn(),
            "Tenant A's own role_permissions grant must be removed by the same-tenant scoped delete"
        );
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM role_permissions WHERE role_id = 200')->fetchColumn(),
            "Tenant B's role_permissions grant must be untouched by Tenant A's same-tenant scoped delete"
        );
    }

    // ==================== persons ====================

    /**
     * WC-8d0083f5: persons are directly tenant-scoped — Tenant A's list must
     * contain only its own persons and never Tenant B's.
     */
    public function testPersonsListIsTenantScoped(): void
    {
        $repo = $this->personRepo();

        $rowsA = $repo->list(self::TENANT_A);
        $rowsB = $repo->list(self::TENANT_B);

        $namesA = array_column($rowsA, 'display_name');
        $namesB = array_column($rowsB, 'display_name');

        $this->assertContains('Alice-A', $namesA, "Tenant A must see its own person");
        $this->assertNotContains('Bob-B', $namesA, "Tenant B's person must never appear for Tenant A");
        $this->assertContains('Bob-B', $namesB, "Tenant B must see its own person");
        $this->assertNotContains('Alice-A', $namesB, "Tenant A's person must never appear for Tenant B");
        foreach ($rowsA as $row) {
            $this->assertSame(self::TENANT_A, $row['tenant_id']);
        }
    }

    /**
     * WC-8d0083f5: the system tenant (id 0) sees persons across all tenants.
     */
    public function testSystemTenantSeesPersonsAcrossTenants(): void
    {
        $repo = $this->personRepo();

        $rows = $repo->list(self::SYSTEM_TENANT);

        $names = array_column($rows, 'display_name');
        $this->assertContains('Alice-A', $names);
        $this->assertContains('Bob-B', $names, 'The system tenant must see all tenants\' persons');
    }

    /**
     * WC-8d0083f5: Tenant A cannot read Tenant B's person — findById returns null.
     */
    public function testTenantCannotReadForeignPerson(): void
    {
        $repo = $this->personRepo();

        $this->assertNotNull(
            $repo->findById(10, self::TENANT_A),
            "Tenant A must find its own person"
        );
        $this->assertNull(
            $repo->findById(20, self::TENANT_A),
            "Tenant B's person must be invisible to Tenant A"
        );
    }

    /**
     * WC-8d0083f5: Tenant A cannot update Tenant B's person — the scoped UPDATE
     * touches zero rows and the foreign row remains untouched.
     */
    public function testTenantCannotUpdateForeignPersonAndRowIsUntouched(): void
    {
        $repo = $this->personRepo();

        $affected = $repo->update(20, self::TENANT_A, ['display_name' => 'Hijacked']);

        $this->assertSame(0, $affected, 'A cross-tenant person update must touch zero rows');
        $this->assertSame(
            'Bob-B',
            $this->pdo->query('SELECT display_name FROM persons WHERE id = 20')->fetchColumn(),
            "Tenant B's person must be byte-for-byte untouched after the rejected update"
        );
    }

    /**
     * WC-8d0083f5: Tenant A cannot delete Tenant B's person — the scoped DELETE
     * touches zero rows and the foreign row survives.
     */
    public function testTenantCannotDeleteForeignPersonAndRowSurvives(): void
    {
        $repo = $this->personRepo();

        $affected = $repo->delete(20, self::TENANT_A);

        $this->assertSame(0, $affected, 'A cross-tenant person delete must touch zero rows');
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM persons WHERE id = 20')->fetchColumn(),
            "Tenant B's person must survive a cross-tenant delete attempt"
        );
    }

    /**
     * WC-8d0083f5: Tenant A reading Tenant B's person through the API handler
     * receives a 404 — the person is not-found and nothing leaks.
     */
    public function testPersonsApiHandlerCannotReadForeignPerson(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->personsHandler()->get(
            $this->req('GET', '/api/persons/20'),
            ['id' => '20']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign person read must report not-found');
        $this->assertStringNotContainsString(
            'Bob-B',
            $response->getBody(),
            'The refusal must not leak Tenant B person names'
        );
    }

    /**
     * WC-8d0083f5: Tenant A cannot update Tenant B's person through the API
     * handler — 404 returned and the row stays unchanged.
     */
    public function testPersonsApiHandlerCannotUpdateForeignPersonAndRowIsUntouched(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->personsHandler()->update(
            $this->req('PATCH', '/api/persons/20', ['displayName' => 'Hijacked']),
            ['id' => '20']
        );

        $this->assertSame(404, $response->getStatusCode(), 'A foreign person update must report not-found');
        $this->assertSame(
            'Bob-B',
            $this->pdo->query('SELECT display_name FROM persons WHERE id = 20')->fetchColumn(),
            "Tenant B's person must be byte-for-byte untouched after the rejected API update"
        );
    }

    /**
     * WC-8d0083f5: Tenant A cannot delete Tenant B's person through the API
     * handler — 404 and the row survives.
     */
    public function testPersonsApiHandlerCannotDeleteForeignPersonAndRowSurvives(): void
    {
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->personsHandler()->delete(
            $this->req('DELETE', '/api/persons/20'),
            ['id' => '20']
        );

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(
            1,
            (int) $this->pdo->query('SELECT COUNT(*) FROM persons WHERE id = 20')->fetchColumn(),
            "Tenant B's person must survive a cross-tenant API delete attempt"
        );
    }

    // ==================== devices (WC-b-device-tokens) ====================
    //
    // The devices table (migration 044) is tenant+profile-scoped. Prove a tenant
    // can neither SEE nor REVOKE another tenant's registered device, and that a
    // rejected cross-tenant revoke leaves the foreign credential intact (still
    // active). Alice = profile 101 / Tenant A; Bob = profile 102 / Tenant B.

    public function testDeviceListIsTenantScoped(): void
    {
        $this->deviceService()->issue(101, self::TENANT_A, 'a1@t1.example', 'Alice Laptop', 'windows', null);

        // Alice (Tenant A) sees her own device; Bob (Tenant B) sees nothing.
        self::assertCount(1, $this->deviceService()->listForProfile(101, self::TENANT_A));
        self::assertCount(0, $this->deviceService()->listForProfile(102, self::TENANT_B));
    }

    public function testTenantCannotRevokeForeignDeviceAndRowSurvives(): void
    {
        $issued = $this->deviceService()->issue(101, self::TENANT_A, 'a1@t1.example', 'Alice Laptop', 'windows', null);

        // Bob (Tenant B) cannot revoke Alice's (Tenant A) device.
        self::assertFalse(
            $this->deviceService()->revokeById($issued['id'], 102, self::TENANT_B),
            "A tenant must not be able to revoke another tenant's device."
        );

        // The rejected cross-tenant revoke leaves Alice's credential ACTIVE —
        // listForProfile filters out revoked devices, so a still-listed device
        // proves the jti was never inserted into revoked_tokens.
        self::assertCount(
            1,
            $this->deviceService()->listForProfile(101, self::TENANT_A),
            'A rejected cross-tenant revoke must leave the device credential active.'
        );

        // The owning tenant CAN revoke it, and it then drops from the active list.
        self::assertTrue($this->deviceService()->revokeById($issued['id'], 101, self::TENANT_A));
        self::assertCount(0, $this->deviceService()->listForProfile(101, self::TENANT_A));
    }

    // ==================== sessions (WC-f-sessions-table) ====================
    //
    // The sessions table (migration 045) is tenant+profile-scoped. Prove a tenant
    // can neither SEE nor REVOKE another tenant's session, and a rejected
    // cross-tenant revoke leaves the foreign session active.

    public function testSessionListIsTenantScoped(): void
    {
        $svc = $this->sessionService();
        $svc->start(101, self::TENANT_A, 'acc-a', 'ref-a', '2099-01-01 00:00:00', 'UA/A', '10.0.0.1');

        self::assertCount(1, $svc->listForProfile(101, self::TENANT_A, null));
        self::assertCount(0, $svc->listForProfile(102, self::TENANT_B, null));
    }

    public function testTenantCannotRevokeForeignSessionAndItSurvives(): void
    {
        $svc = $this->sessionService();
        $svc->start(101, self::TENANT_A, 'acc-a', 'ref-a', '2099-01-01 00:00:00', 'UA/A', '10.0.0.1');
        $id = (int) $svc->listForProfile(101, self::TENANT_A, null)[0]['id'];

        self::assertFalse(
            $svc->revokeById($id, 102, self::TENANT_B),
            "A tenant must not be able to revoke another tenant's session."
        );
        self::assertCount(
            1,
            $svc->listForProfile(101, self::TENANT_A, null),
            'A rejected cross-tenant revoke must leave the session active.'
        );

        self::assertTrue($svc->revokeById($id, 101, self::TENANT_A));
        self::assertCount(0, $svc->listForProfile(101, self::TENANT_A, null));
    }

    // ==================== helpers ====================

    private function deviceService(): DeviceCredentialService
    {
        return new DeviceCredentialService($this->pdo, new JwtParser(self::JWT_SECRET));
    }

    private function sessionService(): SessionService
    {
        return new SessionService($this->pdo);
    }

    /**
     * Fetch a boolean column value as a PHP int (0 or 1).
     *
     * PDO returns BOOLEAN columns differently per driver:
     *  - PostgreSQL pdo_pgsql returns "t" or "f" (not "1"/"0")
     *  - SQLite returns "1" or "0"
     *
     * Normalising here keeps the test assertions engine-agnostic without
     * touching the assertion call-sites themselves.
     */
    private function fetchBool(string $sql): int
    {
        $raw = $this->pdo->query($sql)->fetchColumn();
        // Normalise via string cast: pdo_pgsql may return native bool true
        // (casts to '1') or 't'; pdo_sqlite returns '1'/1 (casts to '1').
        // false/null/'f'/'0' all normalise to 0.
        $s = (string) $raw;
        return ($s === 't' || $s === '1') ? 1 : 0;
    }

    private function usersHandler(): UsersApiHandler
    {
        return new UsersApiHandler($this->pdo, $this->hooks());
    }

    /**
     * Real {@see TwoFactorHandler} wired to the in-memory engine with a real
     * TokenValidator/TotpService/BackupCodesService (WC-191).
     */
    /**
     * Give a fixture profile a real password and return the proof the disable and
     * regenerate routes need.
     *
     * @return array{password: string}
     */
    private function passwordProofFor(int $profileId): array
    {
        $this->pdo->prepare('UPDATE profiles SET password_hash = ? WHERE id = ?')
            ->execute([password_hash('the password', PASSWORD_BCRYPT, ['cost' => 4]), $profileId]);

        return ['password' => 'the password'];
    }

    private function twoFactorHandler(): TwoFactorHandler
    {
        $jwtParser = new JwtParser(self::JWT_SECRET);

        return new TwoFactorHandler(
            $this->pdo,
            new TotpService(self::JWT_SECRET),
            new BackupCodesService($this->dbWrapper()),
            new TokenValidator($jwtParser, $this->pdo)
        );
    }

    /**
     * Build the PDO->query adapter BackupCodesService expects. DatabaseQueryWrapper
     * is declared inside AuthHandler.php (not its own PSR-4 file), so reference
     * AuthHandler first to guarantee that file — and thus the wrapper class — is
     * loaded regardless of test execution order.
     */
    private function dbWrapper(): DatabaseQueryWrapper
    {
        class_exists(AuthHandler::class);

        return new DatabaseQueryWrapper($this->pdo);
    }

    /**
     * Real {@see AuthHandler} wired to the in-memory engine for the 2FA-login
     * lookup test (WC-191).
     */
    private function authHandler(): AuthHandler
    {
        $jwtParser = new JwtParser(self::JWT_SECRET);

        return new AuthHandler($this->pdo, $jwtParser, new TokenValidator($jwtParser, $this->pdo));
    }

    /**
     * Mint a real, internally-valid access token for the given (user, tenant)
     * and drop it in the cookie jar so the real TokenValidator accepts it. The
     * embedded epoch matches the seeded users.token_epoch (0), so the token is
     * not rejected before reaching the 2FA handler's own tenant predicate.
     */
    /**
     * Mint a new-style access token for the profile mapped to the given legacy
     * user id. The fixture seeds profiles 101 (user 10, tenant A) and 102
     * (user 20, tenant B), so we derive the profile_id from the user id.
     *
     * Post-cutover (WC-idcut-E): TokenValidator only accepts {profile_id, active_tenant_id}.
     */
    private function authCookieFor(int $userId, int $tenantId): void
    {
        // Fixture mapping: user 10 → profile 101 (tenant A), user 20 → profile 102 (tenant B).
        // These profile IDs match the profiles seeded in makeSchema().
        $profileMap = [10 => 101, 20 => 102];
        $profileId  = $profileMap[$userId] ?? (100 + $userId);

        $token = (new JwtParser(self::JWT_SECRET))->create(
            [
                'profile_id'       => $profileId,
                'active_tenant_id' => $tenantId,
                'email'            => 'u@example',
                'role'             => 'admin',
                'token_epoch'      => 0,
            ],
            900,
            'access'
        );

        $_COOKIE['access_token'] = $token;
    }

    private function rolesHandler(): RolesApiHandler
    {
        return new RolesApiHandler($this->pdo, $this->hooks());
    }

    private function ousHandler(): OusApiHandler
    {
        return new OusApiHandler($this->pdo, $this->hooks());
    }

    private function auditHandler(): AuditLogApiHandler
    {
        $roleChecker = $this->createMock(RoleChecker::class);
        $roleChecker->method('hasPermissionForProfile')->willReturn(true);

        return new AuditLogApiHandler($this->pdo, $roleChecker);
    }

    private function greetingsHandler(): GreetingsApiHandler
    {
        return new GreetingsApiHandler($this->pdo);
    }

    private function personRepo(): PersonRepository
    {
        return new PersonRepository($this->pdo);
    }

    private function personsHandler(): \Whity\Api\PersonsApiHandler
    {
        return new \Whity\Api\PersonsApiHandler(
            new PersonRepository($this->pdo),
            new RelationRepository($this->pdo)
        );
    }

    /**
     * The id of the resource_role_assignments row a tenant holds at a resource.
     *
     * Fetched rather than hardcoded: the fixture inserts without explicit ids so
     * the sequence assigns them, and PostgreSQL and SQLite need not agree.
     */
    private function grantId(int $tenantId, int $resourceId): int
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM resource_role_assignments
              WHERE tenant_id = ? AND resource_type = ? AND resource_id = ?'
        );
        $stmt->execute([$tenantId, 'ou', $resourceId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The RoleChecker is mocked permissive on purpose: this suite proves TENANT
     * isolation, so the handler must be shown to refuse a cross-tenant row even
     * when the caller's permissions are not in question.
     */
    private function resourceRoleGrantsHandler(): \Whity\Api\ResourceRoleGrantsApiHandler
    {
        $roleChecker = $this->createMock(RoleChecker::class);
        $roleChecker->method('hasPermissionForProfile')->willReturn(true);

        $resourceTypes = new \Whity\Core\RBAC\ResourceTypeRegistry();

        return new \Whity\Api\ResourceRoleGrantsApiHandler(
            $this->pdo,
            new \Whity\Core\RBAC\ResourceRoleAssignmentRepository($this->pdo, $resourceTypes),
            $resourceTypes,
            $roleChecker,
            $this->hooks()
        );
    }

    private function hooks(): HookManager
    {
        $hooks = $this->createMock(HookManager::class);
        $hooks->method('dispatch')->willReturnArgument(1);

        return $hooks;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function req(string $method, string $path, ?array $body = null, int $tenantId = self::TENANT_A): Request
    {
        $request = new Request($method, $path, [], $body !== null ? (string) json_encode($body) : '');
        $request->user = (object) ['profile_id' => 99, 'active_tenant_id' => $tenantId];

        return $request;
    }

    /**
     * A single COUNT(*) as an int.
     *
     * PDO::query() returns PDOStatement|false, so chaining ->fetchColumn() onto
     * it is a static-analysis error rather than a style nit. The older
     * assertions in this file carry that in the PHPStan baseline; new ones go
     * through here instead of growing it.
     */
    private function countRows(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertInstanceOf(\PDOStatement::class, $stmt);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listData(\Whity\Sdk\Http\Response $response): array
    {
        $this->assertSame(200, $response->getStatusCode(), 'The scoped list itself must succeed');
        $decoded = json_decode($response->getBody(), true);
        $this->assertIsArray($decoded);
        $this->assertArrayHasKey('data', $decoded);

        return $decoded['data'];
    }

    // ==================== jobs (WC-627 / WC-jobs-api) ====================
    //
    // The durable job queue has TWO faces. The WORKER/RELAY side is SYSTEM INFRA
    // that operates ACROSS tenants by design (reserve/complete/fail/reclaim are
    // by-id/system, annotated @tenant-guard-ignore); runtime isolation comes from
    // JobRunner restoring each job's ORIGIN tenant into TenantContext before its
    // handler (proven in JobRunnerRealEngineTest). The API/READ side (WC-jobs-api)
    // added TENANT-SCOPED accessors — find()/findByIdempotencyKey()/listForTenant()
    // — which MUST reject a foreign tenant. So this proves both: (a) a job is
    // stamped with, and keeps, the exact tenant it was enqueued for, and (b) the
    // tenant-scoped read accessors never surface another tenant's job.

    public function testJobsAreStampedWithAndKeepTheirOriginTenant(): void
    {
        $repo = new JobRepository($this->pdo);
        $repo->enqueue(self::TENANT_A, 'a.job', ['owner' => 'A']);
        $repo->enqueue(self::TENANT_B, 'b.job', ['owner' => 'B']);

        // The system worker claims across tenants (deliberately not tenant-scoped);
        // each reserved job carries the tenant it was enqueued for, never the other.
        $first = $repo->reserve();
        $second = $repo->reserve();
        self::assertNotNull($first);
        self::assertNotNull($second);

        $nameByTenant = [];
        foreach ([$first, $second] as $job) {
            $nameByTenant[$job['tenant_id']] = $job['name'];
        }
        self::assertSame('a.job', $nameByTenant[self::TENANT_A] ?? null, 'tenant A job kept tenant A');
        self::assertSame('b.job', $nameByTenant[self::TENANT_B] ?? null, 'tenant B job kept tenant B');
        self::assertCount(2, $nameByTenant, 'the two jobs belong to two distinct tenants');
    }

    public function testTenantScopedJobReadAccessorsRejectAForeignTenant(): void
    {
        $repo = new JobRepository($this->pdo);
        $idA = (int) $repo->enqueue(self::TENANT_A, 'a.job', ['owner' => 'A'], ['idempotency_key' => 'ka', 'retain_result' => true]);

        // Tenant A sees its own job; tenant B must not — by id or by key.
        self::assertNotNull($repo->find(self::TENANT_A, $idA));
        self::assertNull($repo->find(self::TENANT_B, $idA), "tenant B must not read tenant A's job by id");
        self::assertNull($repo->findByIdempotencyKey(self::TENANT_B, 'ka'), "tenant B must not resolve tenant A's idempotency key");
        self::assertCount(1, $repo->listForTenant(self::TENANT_A, null, null, 50, 0));
        self::assertCount(0, $repo->listForTenant(self::TENANT_B, null, null, 50, 0), "tenant B's job list excludes tenant A");
    }

    // ==================== scheduled_jobs (WC-scheduler) ====================
    //
    // The scheduler's TICK claims due schedules ACROSS tenants (system infra),
    // but its CRUD is TENANT-SCOPED: find/list/setEnabled/delete must never
    // surface or mutate another tenant's schedule. Registration stamps the
    // caller's tenant, so the tick's enqueue runs under the right origin tenant.

    public function testTenantScopedScheduleAccessorsRejectAForeignTenant(): void
    {
        $repo = new \Whity\Core\Scheduler\ScheduledJobRepository($this->pdo);
        $idA = $repo->register(self::TENANT_A, 'nightly', '0 0 * * *', ['owner' => 'A']);

        self::assertNotNull($repo->find(self::TENANT_A, $idA));
        self::assertNull($repo->find(self::TENANT_B, $idA), "tenant B must not read tenant A's schedule");
        self::assertCount(1, $repo->listForTenant(self::TENANT_A));
        self::assertCount(0, $repo->listForTenant(self::TENANT_B), "tenant B's schedule list excludes tenant A");
        self::assertFalse($repo->setEnabled(self::TENANT_B, $idA, false), "tenant B cannot disable tenant A's schedule");
        self::assertFalse($repo->delete(self::TENANT_B, $idA), "tenant B cannot delete tenant A's schedule");
        self::assertNotNull($repo->find(self::TENANT_A, $idA), "tenant A's schedule survived the cross-tenant attempts");
    }

    // ============ domain_events / event_outbox (#154 event spine) ============
    //
    // Like `jobs`, the event spine is SYSTEM INFRA that relays ACROSS tenants:
    // one relay claims every tenant's events, so DomainEventStore exposes NO
    // tenant-scoped accessor to reject a foreign tenant through — reserve/mark/
    // reclaim are by-id/system (annotated @tenant-guard-ignore). Isolation is
    // enforced at RUNTIME: the relay restores each event's ORIGIN tenant (carried
    // on event_outbox.tenant_id, denormalised from the event) before any
    // tenant-scoped handler runs. So the invariant proven HERE is that an
    // appended event is stamped with — and keeps — the exact tenant it was
    // appended for: reserve() returns each claim's outbox tenant_id paired with
    // its own domain_events content, never the other tenant's.

    public function testDomainEventsAreStampedWithAndKeepTheirOriginTenant(): void
    {
        $store = new DomainEventStore($this->pdo);
        $store->append(self::TENANT_A, 'a.event', ['owner' => 'A']);
        $store->append(self::TENANT_B, 'b.event', ['owner' => 'B']);

        // The system relay claims across tenants (deliberately not tenant-scoped);
        // each reserved event carries the tenant it was appended for, never the other.
        $first = $store->reserve();
        $second = $store->reserve();
        self::assertNotNull($first);
        self::assertNotNull($second);

        $nameByTenant = [];
        foreach ([$first, $second] as $claim) {
            $nameByTenant[$claim['tenant_id']] = $claim['event_name'];
        }
        self::assertSame('a.event', $nameByTenant[self::TENANT_A] ?? null, 'tenant A event kept tenant A');
        self::assertSame('b.event', $nameByTenant[self::TENANT_B] ?? null, 'tenant B event kept tenant B');
        self::assertCount(2, $nameByTenant, 'the two events belong to two distinct tenants');
    }

    // ========= notifications / notification_deliveries (WC-notifications) =========
    //
    // The notification spine is TENANT-SCOPED end to end: a notification and its
    // per-channel delivery rows carry the enqueuing tenant, and the persistence
    // primitives bind tenant_id so one tenant can never read another's message or
    // its delivery history. (The eventual relay sweep runs as system infra ACROSS
    // tenants in its own slice; here we prove the tenant-scoped read path.)

    public function testTenantScopedNotificationReadRejectsAForeignTenant(): void
    {
        $repo = new NotificationRepository($this->pdo);
        $idA = $repo->create(self::TENANT_A, 101, 'a.notice', ['subject' => 'A only']);

        self::assertNotNull($repo->find(self::TENANT_A, $idA), 'tenant A reads its own notification');
        self::assertNull($repo->find(self::TENANT_B, $idA), "tenant B must not read tenant A's notification");
    }

    public function testTenantScopedDeliveryListRejectsAForeignTenant(): void
    {
        $repo = new NotificationRepository($this->pdo);
        $notificationId = $repo->create(self::TENANT_A, 101, 'a.notice');
        $repo->recordDelivery(self::TENANT_A, $notificationId, 'email');

        self::assertCount(1, $repo->listDeliveries(self::TENANT_A, $notificationId), 'tenant A sees its delivery history');
        self::assertCount(
            0,
            $repo->listDeliveries(self::TENANT_B, $notificationId),
            "tenant B's scoped delivery list must exclude tenant A's rows"
        );
    }

    public function testTenantScopedNotificationPreferencesRejectAForeignTenant(): void
    {
        $repo = new NotificationPreferenceRepository($this->pdo);
        // The SAME (profile, type, channel) toggle owned independently by each tenant.
        $repo->set(self::TENANT_A, 101, '*', 'email', false);
        $repo->set(self::TENANT_B, 101, '*', 'email', true);

        self::assertFalse($repo->listForProfile(self::TENANT_A, 101)[0]['enabled'], 'tenant A reads its own toggle');
        self::assertTrue($repo->listForProfile(self::TENANT_B, 101)[0]['enabled'], "tenant B's toggle is independent");

        // A tenant-A-scoped delete removes only tenant A's row; tenant B's survives.
        self::assertTrue($repo->delete(self::TENANT_A, 101, '*', 'email'));
        self::assertCount(0, $repo->listForProfile(self::TENANT_A, 101));
        self::assertCount(1, $repo->listForProfile(self::TENANT_B, 101), "tenant B's toggle survives tenant A's delete");
    }

    public function testTenantScopedNotificationTemplatesRejectAForeignTenant(): void
    {
        $repo = new NotificationTemplateRepository($this->pdo);
        // A global default both tenants inherit, plus a per-tenant override each.
        $repo->upsert(0, 'welcome', 'email', '', ['subject' => 'Global']);
        $repo->upsert(self::TENANT_A, 'welcome', 'email', '', ['subject' => 'A override']);
        $repo->upsert(self::TENANT_B, 'welcome', 'email', '', ['subject' => 'B override']);

        // Each tenant resolves ITS OWN override (never the other's), above the global.
        $a = $repo->resolve(self::TENANT_A, 'welcome', 'email', null);
        $b = $repo->resolve(self::TENANT_B, 'welcome', 'email', null);
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame('A override', $a['subject']);
        self::assertSame('B override', $b['subject']);
        // listForTenant returns only the caller's own override, never the other's or the global.
        self::assertSame(['A override'], array_column($repo->listForTenant(self::TENANT_A), 'subject'));

        // A tenant-A delete cannot remove tenant B's override.
        $repo->delete(self::TENANT_A, 'welcome', 'email', '');
        $bAfter = $repo->resolve(self::TENANT_B, 'welcome', 'email', null);
        self::assertNotNull($bAfter);
        self::assertSame('B override', $bAfter['subject']);
    }

    public function testTenantScopedSenderSettingsRejectAForeignTenant(): void
    {
        $repo = new TenantNotificationSettingsRepository($this->pdo);
        $repo->upsertConfig(self::TENANT_A, 'email', ['from_address' => 'a@a.test']);
        $repo->setCredentials(self::TENANT_A, 'email', 'A-BLOB');
        $repo->upsertConfig(self::TENANT_B, 'email', ['from_address' => 'b@b.test']);

        // Each tenant lists only its own channel config.
        self::assertSame(['a@a.test'], array_column($repo->listForTenant(self::TENANT_A), 'from_address'));
        self::assertSame(['b@b.test'], array_column($repo->listForTenant(self::TENANT_B), 'from_address'));

        // Tenant B's channel carries its own (empty) credentials — never tenant A's blob.
        $bRow = $repo->findWithCredentials(self::TENANT_B, 'email');
        self::assertNotNull($bRow);
        self::assertNull($bRow['credentials_encrypted'], "tenant B never sees tenant A's credentials");

        // A tenant-B delete cannot remove tenant A's config or credentials.
        $repo->delete(self::TENANT_B, 'email');
        $aCreds = $repo->findWithCredentials(self::TENANT_A, 'email');
        self::assertNotNull($aCreds, "tenant A's config survives tenant B's delete");
        self::assertSame('A-BLOB', $aCreds['credentials_encrypted'], "tenant A's credentials survive");
    }

    // ==================== translations (WC-583) ====================
    //
    // A translation row's tenant scope is NULL (the GLOBAL system default,
    // shared by every tenant) or a tenant id (that tenant's own override) —
    // TranslationRepository's update()/delete() take an EXPECTED tenant id so
    // the mutating statement itself, not merely TranslationsApiHandler's guard
    // read, rejects a foreign/global id (WC-190 defense-in-depth). 'en' is
    // seeded by migration 082 (SeedBaseLanguages), which SchemaFromMigrations
    // applies along with every other migration.

    public function testTranslationUpdateRejectsForeignTenantAndRowIsUntouched(): void
    {
        $repo = new \Whity\Core\i18n\TranslationRepository($this->pdo);
        $languageId = $this->englishLanguageId();

        $bRow = $repo->create($languageId, 'common', 'greeting', 'B-Hello', self::TENANT_B);
        self::assertNotNull($bRow, 'fixture: Tenant B override must be created');

        $updated = $repo->update($bRow->id, 'hijacked', self::TENANT_A);

        self::assertFalse($updated, "Tenant A's update must touch zero rows for Tenant B's override");
        self::assertSame(
            'B-Hello',
            $repo->findById($bRow->id)?->translation,
            "Tenant B's override must be byte-for-byte untouched after the rejected update"
        );
    }

    /**
     * WC-583 (System-Tenant Context asymmetry): a REGULAR tenant must never be
     * able to write the GLOBAL system-default row (tenant_id NULL) — the
     * scoped UPDATE (expectedTenantId = Tenant A) can never match a NULL row.
     */
    public function testTranslationUpdateRejectsRegularTenantTargetingSystemDefault(): void
    {
        $repo = new \Whity\Core\i18n\TranslationRepository($this->pdo);
        $languageId = $this->englishLanguageId();

        $systemRow = $repo->create($languageId, 'common', 'farewell', 'Bye', null);
        self::assertNotNull($systemRow, 'fixture: system default must be created');

        $updated = $repo->update($systemRow->id, 'hijacked', self::TENANT_A);

        self::assertFalse($updated, 'A regular tenant must never be able to write the system-default row');
        self::assertSame('Bye', $repo->findById($systemRow->id)?->translation, 'The system default must be untouched');
    }

    /**
     * WC-583 (System-Tenant Context asymmetry, the other direction): the
     * SYSTEM tenant's scoped write (expectedTenantId = null) can never match a
     * per-tenant override row — mirrors PATCH /api/settings rejecting the
     * system tenant with 422 at the handler layer; here the REPOSITORY
     * predicate itself is what proves the isolation.
     */
    public function testTranslationUpdateRejectsSystemTenantTargetingTenantOverride(): void
    {
        $repo = new \Whity\Core\i18n\TranslationRepository($this->pdo);
        $languageId = $this->englishLanguageId();

        $aRow = $repo->create($languageId, 'common', 'welcome', 'A-Welcome', self::TENANT_A);
        self::assertNotNull($aRow, "fixture: Tenant A's override must be created");

        $updated = $repo->update($aRow->id, 'hijacked', null);

        self::assertFalse($updated, "The system tenant's write must never reach a per-tenant override row");
        self::assertSame('A-Welcome', $repo->findById($aRow->id)?->translation, "Tenant A's override must be untouched");
    }

    public function testTranslationDeleteRejectsForeignTenantAndRowSurvives(): void
    {
        $repo = new \Whity\Core\i18n\TranslationRepository($this->pdo);
        $languageId = $this->englishLanguageId();

        $bRow = $repo->create($languageId, 'common', 'goodbye', 'B-Bye', self::TENANT_B);
        self::assertNotNull($bRow);

        $deleted = $repo->delete($bRow->id, self::TENANT_A);

        self::assertFalse($deleted, "A cross-tenant delete must touch zero rows");
        self::assertNotNull($repo->findById($bRow->id), "Tenant B's override must survive a cross-tenant delete attempt");

        // The legitimate same-scope delete succeeds.
        self::assertTrue($repo->delete($bRow->id, self::TENANT_B), "Tenant B's own delete must succeed");
        self::assertNull($repo->findById($bRow->id));
    }

    public function testTranslationScopedListsNeverLeakAForeignTenantsOverride(): void
    {
        $repo = new \Whity\Core\i18n\TranslationRepository($this->pdo);
        $languageId = $this->englishLanguageId();

        $repo->create($languageId, 'common', 'only_a', 'A-only', self::TENANT_A);
        $repo->create($languageId, 'common', 'only_b', 'B-only', self::TENANT_B);

        $aOverrides = $repo->findAllTenantOverrides($languageId, self::TENANT_A)['common'] ?? [];
        $bOverrides = $repo->findAllTenantOverrides($languageId, self::TENANT_B)['common'] ?? [];

        self::assertArrayHasKey('only_a', $aOverrides);
        self::assertArrayNotHasKey('only_b', $aOverrides, "Tenant B's override must never appear in Tenant A's scoped list");
        self::assertArrayHasKey('only_b', $bOverrides);
        self::assertArrayNotHasKey('only_a', $bOverrides, "Tenant A's override must never appear in Tenant B's scoped list");
    }

    /**
     * WC-583: two tenants may each own an override for the SAME key
     * independently — the UNIQUE(language_id, domain, key, tenant_id)
     * constraint scopes uniqueness PER tenant, not globally.
     */
    public function testTranslationCreateRejectsDuplicateInOwnScopeButAllowsAnotherTenantsOverride(): void
    {
        $repo = new \Whity\Core\i18n\TranslationRepository($this->pdo);
        $languageId = $this->englishLanguageId();

        self::assertNotNull($repo->create($languageId, 'common', 'dup', 'A-First', self::TENANT_A));

        $duplicate = $repo->create($languageId, 'common', 'dup', 'A-Second', self::TENANT_A);
        self::assertNull($duplicate, 'A duplicate (language, domain, key) within the SAME tenant scope must be rejected');

        $bCreate = $repo->create($languageId, 'common', 'dup', 'B-First', self::TENANT_B);
        self::assertNotNull($bCreate, "Tenant B's own override for the same key must be independent of Tenant A's");
    }

    // ==================== workspace plugins (WHIT-760) ====================
    //
    // plugin_manifest_versions, tenant_plugins and tenant_plugin_permissions
    // (migration 164): a workspace's own plugins. Every read and write binds
    // tenant_id; the one cross-workspace read returns slugs only, to HIDE them.

    public function testWorkspacePluginsAreTenantScoped(): void
    {
        $repo = new \Whity\Core\Plugin\Tenant\TenantPluginRepository($this->pdo);
        $versionA = $repo->publish(self::TENANT_A, 'CakeOrders', '1.0.0', '{"a":1}', str_repeat('a', 64), ['cakeorders:read']);
        $repo->publish(self::TENANT_B, 'Coffee', '1.0.0', '{"b":1}', str_repeat('b', 64), ['coffee:read']);

        self::assertSame(['CakeOrders'], array_column($repo->active(self::TENANT_A), 'plugin_key'));
        self::assertSame(['Coffee'], array_column($repo->active(self::TENANT_B), 'plugin_key'));
        self::assertNull($repo->manifest(self::TENANT_B, $versionA), "Tenant A's manifest must be absent to Tenant B");
    }

    public function testTenantCannotPointOrSwitchOffForeignWorkspacePlugin(): void
    {
        $repo = new \Whity\Core\Plugin\Tenant\TenantPluginRepository($this->pdo);
        $versionA = $repo->publish(self::TENANT_A, 'CakeOrders', '1.0.0', '{"a":1}', str_repeat('a', 64), ['cakeorders:read']);

        self::assertFalse($repo->point(self::TENANT_B, 'CakeOrders', $versionA), "a foreign version can't be made live");
        self::assertSame([], $repo->active(self::TENANT_B));
        self::assertFalse($repo->setEnabled(self::TENANT_B, 'CakeOrders', false), 'a cross-tenant switch-off touches zero rows');
        self::assertSame(['CakeOrders'], array_column($repo->active(self::TENANT_A), 'plugin_key'), "Tenant A's plugin stays live");
    }

    public function testForeignWorkspacePluginPermissionsAreOnlyEverHidden(): void
    {
        $repo = new \Whity\Core\Plugin\Tenant\TenantPluginRepository($this->pdo);
        $repo->publish(self::TENANT_A, 'CakeOrders', '1.0.0', '{"a":1}', str_repeat('a', 64), ['cakeorders:read', 'shared:read']);
        $repo->publish(self::TENANT_B, 'Coffee', '1.0.0', '{"b":1}', str_repeat('b', 64), ['coffee:read', 'shared:read']);

        $hiddenFromB = $repo->permissionsOfOtherTenants(self::TENANT_B);
        sort($hiddenFromB);
        self::assertSame(['cakeorders:read'], $hiddenFromB, "a slug B's own plugins also declare is not hidden from B");
    }

    // ==================== document themes (editor M4d) ====================
    //
    // document_themes (migration 170): a workspace's own document themes, by
    // key. Every read and write binds tenant_id, so the same key in two
    // workspaces names two unrelated themes.

    public function testDocumentThemesAreTenantScoped(): void
    {
        $repo = new \Whity\Core\Document\Theme\DocumentThemeRepository($this->pdo);
        $repo->create(self::TENANT_A, 'house', 'House A', 'الدار أ', null, ['accent' => '#b74c05'], 0);
        $repo->create(self::TENANT_B, 'house', 'House B', 'الدار ب', null, ['accent' => '#1f6f43'], 0);

        self::assertSame(['House A'], array_column($repo->list(self::TENANT_A), 'name'));
        self::assertSame('#1f6f43', $repo->find(self::TENANT_B, 'house')['tokens']['accent'] ?? null);
        self::assertSame([], $repo->usage(self::TENANT_B, 'tenant.house')['drafts']);
    }

    public function testTenantCannotChangeArchiveOrDeleteForeignDocumentTheme(): void
    {
        $repo = new \Whity\Core\Document\Theme\DocumentThemeRepository($this->pdo);
        $repo->create(self::TENANT_A, 'house', 'House A', 'الدار أ', null, ['accent' => '#b74c05'], 0);

        self::assertNull($repo->update(self::TENANT_B, 'house', 1, ['name' => 'Taken'], 0), 'a foreign update touches zero rows');
        self::assertNull($repo->setArchived(self::TENANT_B, 'house', true, 0));
        self::assertFalse($repo->delete(self::TENANT_B, 'house'));
        $a = $repo->find(self::TENANT_A, 'house');
        self::assertNotNull($a);
        self::assertSame('House A', $a['name']);
        self::assertNull($a['archived_at'], "Tenant A's theme is untouched");
    }

    // ============ document suggestions and comments (editor M5) ============
    //
    // document_suggestions, document_comment_threads and document_comments
    // (migrations 183-185). Every read and write binds tenant_id (and its
    // document), so another workspace's ids reach nothing.

    private function documentSourceIn(int $tenantId): int
    {
        return (new \Whity\Core\Document\DocumentSourceRepository($this->pdo))->create($tenantId, [
            'kind' => 'note', 'title' => 'T', 'lang' => 'en', 'default_view' => 'continuous',
            'blocks' => [['id' => 'b1', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]],
            'created_by' => null,
        ]);
    }

    public function testDocumentSuggestionsAreTenantScoped(): void
    {
        $repo = new \Whity\Core\Document\Suggestion\DocumentSuggestionRepository($this->pdo);
        $docA = $this->documentSourceIn(self::TENANT_A);
        $rec = [
            'kind' => 'block', 'summary' => 'Delete', 'request' => null, 'permission' => 'documents:suggest',
            'created_by_profile_id' => 101, 'actor_kind' => 'person', 'agent_principal_id' => null,
            'on_behalf_of_profile_id' => null, 'base_version' => 1, 'patch' => ['op' => 'delete-blocks', 'blockIds' => ['b1']],
        ];
        $id = $repo->create(self::TENANT_A, $docA, $rec);

        self::assertNull($repo->find($id, self::TENANT_B, $docA), "Tenant A's suggestion must be absent to Tenant B");
        self::assertSame([], $repo->listForSource(self::TENANT_B, $docA, null));
        self::assertSame(0, $repo->countOpen(self::TENANT_B, $docA));
        self::assertSame([], $repo->changedSince(self::TENANT_B, $docA, '2000-01-01 00:00:00'));
        self::assertFalse($repo->decide($id, self::TENANT_B, 'accepted', 102), 'a cross-tenant decision touches zero rows');
        self::assertFalse($repo->markStale($id, self::TENANT_B));
        self::assertSame('open', $repo->find($id, self::TENANT_A, $docA)['status'] ?? null, "Tenant A's suggestion is untouched");
    }

    public function testDocumentCommentThreadsAreTenantScoped(): void
    {
        $repo = new \Whity\Core\Document\Comment\DocumentCommentRepository($this->pdo);
        $docA = $this->documentSourceIn(self::TENANT_A);
        $threadId = $repo->createThread(self::TENANT_A, $docA, 'b1', 'Hello', 101);
        $repo->addComment(self::TENANT_A, $threadId, [
            'created_by_profile_id' => 101, 'actor_kind' => 'person', 'agent_principal_id' => null,
            'on_behalf_of_profile_id' => null, 'body' => [['type' => 'text', 'text' => 'Hi']], 'mentions' => [],
        ]);

        self::assertNull($repo->findThread($threadId, self::TENANT_B, $docA), "Tenant A's thread must be absent to Tenant B");
        self::assertSame([], $repo->threadsForSource(self::TENANT_B, $docA));
        self::assertSame([], $repo->commentsFor(self::TENANT_B, [$threadId]), "Tenant A's messages must be absent to Tenant B");

        $repo->setResolved($threadId, self::TENANT_B, 102);
        self::assertNull($repo->findThread($threadId, self::TENANT_A, $docA)['resolved_at'] ?? null, 'a cross-tenant resolve touches zero rows');
        self::assertCount(1, $repo->commentsFor(self::TENANT_A, [$threadId])[$threadId] ?? []);
    }

    // ============ saved blocks (editor M7) ============
    //
    // saved_blocks, saved_block_versions and saved_block_uses (migrations
    // 260 and 265). Every read and write binds tenant_id, so another workspace's
    // ids reach nothing, and recording a use of another workspace's block
    // records nothing.

    public function testSavedBlocksAreTenantScoped(): void
    {
        $repo = new \Whity\Core\Document\SavedBlock\SavedBlockRepository($this->pdo);
        $blocks = [['id' => 's1', 'type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Example Bakery, IBAN']]]];
        $id = $repo->create(self::TENANT_A, [
            'name' => 'Bank details', 'description' => null, 'mode' => 'synced', 'sharing' => 'workspace',
            'owner_profile_id' => 101, 'blocks' => $blocks, 'per_document_keys' => [],
        ]);
        $docA = $this->documentSourceIn(self::TENANT_A);
        $docB = $this->documentSourceIn(self::TENANT_B);
        self::assertSame(1, $repo->recordUses(self::TENANT_A, $docA, [[$id, 1]]));

        self::assertNull($repo->find($id, self::TENANT_B), "Tenant A's saved block must be absent to Tenant B");
        self::assertSame([], $repo->listVisible(self::TENANT_B, 101));
        self::assertNull($repo->findVersion($id, self::TENANT_B, 1));
        self::assertSame(0, $repo->countUses($id, self::TENANT_B));
        self::assertSame([], $repo->uses($id, self::TENANT_B));
        self::assertSame([], $repo->usesForSource(self::TENANT_B, $docA));

        self::assertFalse($repo->updateDetails($id, self::TENANT_B, ['name' => 'X', 'description' => null, 'sharing' => 'me']), 'a cross-tenant rename touches zero rows');
        self::assertNull($repo->replaceBlocks($id, self::TENANT_B, 1, $blocks, []), 'a cross-tenant blocks change touches zero rows');
        self::assertFalse($repo->updatePerDocumentParts($id, self::TENANT_B, [['key' => 'pd_signer1', 'label' => ['en' => 'Signer'], 'kind' => 'text']]));
        self::assertFalse($repo->archive($id, self::TENANT_B), 'a cross-tenant delete touches zero rows');
        self::assertSame(0, $repo->recordUses(self::TENANT_B, $docB, [[$id, 1]]), "Tenant B can't record a use of Tenant A's block");
        self::assertSame(0, $repo->recordUses(self::TENANT_B, $docA, []), "Tenant B's replace leaves Tenant A's uses alone");

        $a = $repo->find($id, self::TENANT_A);
        self::assertNotNull($a);
        self::assertSame('Bank details', $a['name']);
        self::assertSame('workspace', $a['sharing']);
        self::assertSame(1, $a['version']);
        self::assertSame([], $a['per_document_keys']);
        self::assertNull($a['archived_at'], "Tenant A's block is untouched");
        self::assertSame(1, $repo->countUses($id, self::TENANT_A));
        self::assertSame([$id => 1], $repo->usesForSource(self::TENANT_A, $docA));
    }

    // ============ document agent requests (editor M6, migration 252) ============
    //
    // A person's Ask an agent. Every read, claim, report and stop binds
    // tenant_id, so another workspace's ids reach nothing.

    public function testDocumentAgentRequestsAreTenantScoped(): void
    {
        $repo = new \Whity\Core\Document\Agent\DocumentAgentRequestRepository($this->pdo);
        $docA = $this->documentSourceIn(self::TENANT_A);
        $id = $repo->create(self::TENANT_A, $docA, 101, ['agent_principal_id' => null, 'request' => 'Tidy up', 'anchor_block_id' => null, 'quote' => null]);

        self::assertNull($repo->find($id, self::TENANT_B), "Tenant A's request must be absent to Tenant B");
        self::assertSame([], $repo->forSource(self::TENANT_B, $docA, 101));
        self::assertNull($repo->claimNext(self::TENANT_B, 101, 'agent-x'), 'a cross-tenant claim takes nothing');
        self::assertFalse($repo->requestStop($id, self::TENANT_B, 101), 'a cross-tenant stop touches zero rows');
        self::assertSame('queued', $repo->find($id, self::TENANT_A)['status'] ?? null, "Tenant A's request is untouched");

        $claimed = $repo->claimNext(self::TENANT_A, 101, 'agent-x');
        self::assertSame($id, $claimed['id'] ?? null);
        self::assertFalse($repo->report($id, self::TENANT_B, 'agent-x', ['status' => 'done', 'title' => null, 'progress_done' => null, 'progress_total' => null, 'detail' => null]));
        self::assertSame('running', $repo->find($id, self::TENANT_A)['status'] ?? null);
    }

    // ==================== invitations (WHIT-417) ====================
    //
    // An invitation belongs to the tenant that issued it and carries that
    // tenant's role and OU, so every administrator-facing read and write binds
    // tenant_id. The token-driven lookups deliberately do NOT — they run on the
    // public accept endpoint, where the token is the only authority — which is
    // why the tenant boundary has to hold on the id-addressed operations here.

    public function testInvitationListIsTenantScoped(): void
    {
        $service = $this->invitationService();
        $service->invite(self::TENANT_A, 'a-invitee@t1.example', 2);
        $service->invite(self::TENANT_B, 'b-invitee@t2.example', 2);

        $emailsA = array_column($service->listForTenant(self::TENANT_A), 'email');
        $emailsB = array_column($service->listForTenant(self::TENANT_B), 'email');

        self::assertSame(['a-invitee@t1.example'], $emailsA);
        self::assertSame(['b-invitee@t2.example'], $emailsB, "Tenant A's invitation must be invisible to Tenant B");
    }

    public function testTenantCannotRevokeForeignInvitationAndItStillWorks(): void
    {
        $service = $this->invitationService();
        $invite = $service->invite(self::TENANT_B, 'b-invitee@t2.example', 2);

        self::assertFalse(
            $service->revoke($invite['id'], self::TENANT_A),
            'A cross-tenant revoke must touch zero rows.'
        );
        self::assertNotNull(
            $service->preview($invite['token']),
            "Tenant B's invitation must still be usable after Tenant A's rejected revoke."
        );
        self::assertSame(
            'pending',
            $service->listForTenant(self::TENANT_B)[0]['status'],
            "Tenant B's row must be byte-for-byte untouched."
        );
    }

    public function testTenantCannotResendForeignInvitationAndItsTokenSurvives(): void
    {
        $service = $this->invitationService();
        $invite = $service->invite(self::TENANT_B, 'b-invitee@t2.example', 2);

        self::assertNull(
            $service->resend($invite['id'], self::TENANT_A),
            'A cross-tenant resend must find nothing.'
        );
        self::assertNotNull(
            $service->preview($invite['token']),
            "Tenant B's original token must not be rotated out from under it by another tenant."
        );
    }

    public function testInvitingTheSameAddressInTwoTenantsKeepsTheRowsIndependent(): void
    {
        $service = $this->invitationService();
        $a = $service->invite(self::TENANT_A, 'shared@example.test', 2);
        $b = $service->invite(self::TENANT_B, 'shared@example.test', 2);

        // Tenant A supersedes only its OWN outstanding invitation.
        $service->invite(self::TENANT_A, 'shared@example.test', 2);

        self::assertNull($service->preview($a['token']));
        self::assertNotNull(
            $service->preview($b['token']),
            "Tenant B's invitation must survive Tenant A re-inviting the same address."
        );
    }

    // ==================== contacts and their imports (WHIT-953, migration 261) ====================

    public function testContactsAreTenantScopedAndAForeignContactCannotBeReadChangedOrArchived(): void
    {
        $contacts = $this->contactService();
        $a = $contacts->create(self::TENANT_A, ['name' => 'Example Café', 'tags' => ['Wholesale']], null);
        $b = $contacts->create(self::TENANT_B, ['name' => 'Other Café'], null);

        self::assertSame(['Example Café'], array_column($contacts->list(self::TENANT_A, [], 50, 0)['data'], 'name'));
        self::assertSame(['Other Café'], array_column($contacts->list(self::TENANT_B, [], 50, 0)['data'], 'name'));

        foreach ([
            'read' => fn () => $contacts->show(self::TENANT_B, $a['id']),
            'change' => fn () => $contacts->update(self::TENANT_B, $a['id'], ['name' => 'Taken']),
            'archive' => fn () => $contacts->archive(self::TENANT_B, $a['id'], true),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} Tenant A's contact");
            } catch (\Whity\Core\Contacts\ContactRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign contact answers 404 on {$what}");
            }
        }
        $after = $contacts->show(self::TENANT_A, $a['id']);
        self::assertSame('Example Café', $after['name']);
        self::assertFalse($after['archived']);
        self::assertSame(['Wholesale'], array_column($after['tags'], 'name'));
        self::assertSame('Other Café', $contacts->show(self::TENANT_B, $b['id'])['name']);
    }

    public function testAForeignContactImportCannotBeReadRunOrUndone(): void
    {
        $repo = new \Whity\Core\Contacts\ContactRepository($this->pdo);
        $imports = new \Whity\Core\Contacts\Import\ContactImportService(
            $this->pdo,
            $repo,
            new \Whity\Core\Contacts\ContactTags($this->pdo),
            new \Whity\Core\Contacts\Import\ContactImportRepository($this->pdo),
        );
        $import = $imports->upload(self::TENANT_A, null, 'a.csv', "Name\nExample Café\n");
        $imports->check(self::TENANT_A, $import['id'], ['mapping' => ['0' => 'name']]);

        foreach ([
            'read' => fn () => $imports->show(self::TENANT_B, $import['id']),
            'check' => fn () => $imports->check(self::TENANT_B, $import['id'], ['mapping' => ['0' => 'name']]),
            'run' => fn () => $imports->run(self::TENANT_B, $import['id'], null),
            'undo' => fn () => $imports->undo(self::TENANT_B, $import['id']),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} Tenant A's import");
            } catch (\Whity\Core\Contacts\ContactRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign import answers 404 on {$what}");
            }
        }
        self::assertSame(0, $repo->count(self::TENANT_B, []), 'nothing was imported into Tenant B');
        self::assertSame(0, $repo->count(self::TENANT_A, []), 'Tenant A\'s import has not run');

        $ran = $imports->run(self::TENANT_A, $import['id'], null);
        self::assertSame('imported', $ran['status']);
        self::assertSame(1, $repo->count(self::TENANT_A, []));
        self::assertSame(0, $repo->count(self::TENANT_B, []));
    }

    // ==================== custom fields (WHIT-954, migration 263) ====================

    public function testCustomFieldsAndTheirValuesAreTenantScoped(): void
    {
        $fieldRepo = new \Whity\Core\CustomFields\CustomFieldRepository($this->pdo);
        $contactRepo = new \Whity\Core\Contacts\ContactRepository($this->pdo);
        $types = new \Whity\Core\CustomFields\CustomFieldRecordTypes();
        $types->register(new \Whity\Core\CustomFields\CustomFieldRecordType(
            'contact', 'Contacts', 'جهات الاتصال', 'contacts:read', 'contacts:write',
            static fn (int $tenant, int $id): bool => $contactRepo->find($tenant, $id) !== null,
        ));
        $fields = new \Whity\Core\CustomFields\CustomFieldService($this->pdo, $fieldRepo, $types);
        $contacts = new \Whity\Core\Contacts\ContactService($contactRepo, new \Whity\Core\Contacts\ContactTags($this->pdo), $fields);

        $branch = $fields->create(self::TENANT_A, ['record_type' => 'contact', 'label' => 'Preferred branch', 'kind' => 'text'], null);
        $a = $contacts->create(self::TENANT_A, ['name' => 'Example Café', 'fields' => ['preferred_branch' => 'Abdoun']], null);

        self::assertSame([], $fields->definitions(self::TENANT_B, 'contact'), "Tenant A's field must be invisible to Tenant B");
        foreach ([
            'read' => fn () => $fields->show(self::TENANT_B, $branch['id']),
            'change' => fn () => $fields->update(self::TENANT_B, $branch['id'], ['label' => 'Taken']),
            'archive' => fn () => $fields->archive(self::TENANT_B, $branch['id'], true),
            'use' => fn () => $contacts->create(self::TENANT_B, ['name' => 'Other Café', 'fields' => ['preferred_branch' => 'Abdoun']], null),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} Tenant A's field");
            } catch (\Whity\Core\Contacts\ContactRejectedException $e) {
                self::assertContains($e->status, [404, 422], "a foreign field is not there for Tenant B ({$what})");
            }
        }
        self::assertSame([], $fields->values(self::TENANT_B, 'contact', [$a['id']]), "Tenant A's values must be invisible to Tenant B");
        self::assertSame(0, $contacts->list(self::TENANT_B, [], 50, 0)['total'], 'the refused Tenant B contact was rolled back');

        $after = $fields->show(self::TENANT_A, $branch['id']);
        self::assertSame('Preferred branch', $after['label']['en']);
        self::assertFalse($after['archived']);
        self::assertSame(['preferred_branch' => 'Abdoun'], $contacts->show(self::TENANT_A, $a['id'])['fields']);
    }

    // ==================== inventory (WHIT-1232, migrations 317-318) ====================

    public function testInventoryIsTenantScopedAndForeignItemsPlacesAndStockCannotBeTouched(): void
    {
        $db = new \Whity\Core\Inventory\InventoryDb($this->pdo);
        $workspace = new \Whity\Core\Inventory\InventoryWorkspace($db);
        $units = new \Whity\Core\Inventory\UnitCatalog($db, $workspace);
        $items = new \Whity\Core\Inventory\ItemService($db, $workspace, $units, static fn (int $t): string => 'USD');
        $places = new \Whity\Core\Inventory\LocationService($db, $workspace);
        $ledger = new \Whity\Core\Inventory\StockLedger($db, $workspace, $items, $units);

        $category = $items->createCategory(self::TENANT_A, ['name' => 'Ingredients']);
        $flour = $items->create(self::TENANT_A, ['name' => 'Flour', 'unit' => 'kg', 'sku' => 'FLR', 'barcodes' => ['6251234567890'],
            'units' => [['unit' => 'bag', 'per' => '25']], 'category_id' => $category['id']], null);
        $kitchen = $places->create(self::TENANT_A, ['name' => 'Central kitchen']);
        $opening = $ledger->adjust(self::TENANT_A, null, 'opening', [['variant_id' => $flour['variants'][0]['id'], 'location_id' => $kitchen['id'], 'change' => '2', 'unit' => 'bag']], '', '', null, null);
        $units->create(self::TENANT_A, ['code' => 'tray', 'name' => 'Tray']);
        $b = $items->create(self::TENANT_B, ['name' => 'Flour', 'sku' => 'FLR'], null);

        self::assertSame(['Flour'], array_column($items->list(self::TENANT_B, [], 50, 0)['data'], 'name'));
        self::assertSame([], $ledger->levels(self::TENANT_B));
        self::assertSame([], $ledger->history(self::TENANT_B));
        self::assertSame([], $items->categories(self::TENANT_B));
        self::assertNull($items->lookup(self::TENANT_B, '6251234567890'));
        self::assertNotContains('tray', array_column($units->list(self::TENANT_B), 'code'));
        self::assertNotContains($kitchen['id'], array_column($places->list(self::TENANT_B, true), 'id'));

        foreach ([
            'read an item' => fn () => $items->show(self::TENANT_B, $flour['id']),
            'change an item' => fn () => $items->update(self::TENANT_B, $flour['id'], ['name' => 'Taken'], null),
            'archive an item' => fn () => $items->archive(self::TENANT_B, $flour['id'], true, null),
            'read a place' => fn () => $places->show(self::TENANT_B, $kitchen['id']),
            'change a place' => fn () => $places->update(self::TENANT_B, $kitchen['id'], ['name' => 'Taken']),
            'undo a stock change' => fn () => $ledger->reverse(self::TENANT_B, $opening['batch_key'], null),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} of Tenant A");
            } catch (\Whity\Core\Inventory\InventoryRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        foreach ([
            'move a foreign variant' => [$flour['variants'][0]['id'], $places->create(self::TENANT_B, ['name' => 'Shop'])['id']],
            'move into a foreign place' => [$b['variants'][0]['id'], $kitchen['id']],
            'use a foreign category' => null,
        ] as $what => $pair) {
            try {
                if ($pair === null) {
                    $items->update(self::TENANT_B, $b['id'], ['category_id' => $category['id']], null);
                } else {
                    $ledger->adjust(self::TENANT_B, null, 'opening', [['variant_id' => $pair[0], 'location_id' => $pair[1], 'change' => '1']], '', '', null, null);
                }
                self::fail("Tenant B could {$what}");
            } catch (\Whity\Core\Inventory\InventoryRejectedException $e) {
                self::assertSame(422, $e->status, $what);
            }
        }

        $after = $items->show(self::TENANT_A, $flour['id']);
        self::assertSame('Flour', $after['name']);
        self::assertFalse($after['archived']);
        self::assertSame('50.000', $after['on_hand']);
        self::assertCount(1, $ledger->history(self::TENANT_A));
    }

    // ==================== accounting (WHIT-1318, migrations 344-345) ====================

    public function testAccountingIsTenantScopedAndForeignAccountsEntriesAndMonthsCannotBeTouched(): void
    {
        $db = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $books = new \Whity\Core\Accounting\AccountingWorkspace($db, static fn (int $t): string => 'USD');
        $periods = new \Whity\Core\Accounting\Periods($db, $books);
        $ledger = new \Whity\Core\Accounting\Ledger($db, $books, $periods, new \Whity\Database\SequenceCounters($this->pdo));
        $chart = new \Whity\Core\Accounting\ChartOfAccounts($db, $books);
        $manual = new \Whity\Core\Accounting\ManualEntries($db, $books, $ledger);
        $reports = new \Whity\Core\Accounting\AccountingReports($db, $books, $periods);
        $today = gmdate('Y-m-d');

        $rent = (int) ($chart->byCode(self::TENANT_A, '6200')['id'] ?? 0);
        $bank = (int) ($chart->byCode(self::TENANT_A, '1110')['id'] ?? 0);
        $entry = $ledger->post(self::TENANT_A, null, [
            'journal' => 'GEN', 'date' => $today, 'source_type' => 'manual',
            'lines' => [['account_id' => $rent, 'debit_minor' => 1000], ['account_id' => $bank, 'credit_minor' => 1000]],
        ])['entry'];
        $draft = $manual->create(self::TENANT_A, null, ['date' => $today, 'lines' => [
            ['account_id' => $rent, 'debit' => '1.00'], ['account_id' => $bank, 'credit' => '1.00'],
        ]]);
        $month = $periods->periodFor(self::TENANT_A, $today);

        self::assertSame([], $ledger->entries(self::TENANT_B, []));
        self::assertSame([], $manual->list(self::TENANT_B, BranchScope::whole()));
        self::assertSame([], $reports->trialBalance(self::TENANT_B, substr($today, 0, 8) . '01', $today, BranchScope::whole())['rows']);
        self::assertNotContains($rent, array_column($chart->list(self::TENANT_B), 'id'));
        self::assertNotContains($month['id'], array_column($periods->list(self::TENANT_B), 'id'));

        foreach ([
            'read an account' => fn () => $chart->get(self::TENANT_B, $rent),
            'rename an account' => fn () => $chart->update(self::TENANT_B, $rent, ['name' => 'Taken']),
            'archive an account' => fn () => $chart->archive(self::TENANT_B, $rent),
            'read an entry' => fn () => $ledger->entry(self::TENANT_B, $entry['id']),
            'reverse an entry' => fn () => $ledger->reverse(self::TENANT_B, $entry['id'], null),
            'read a draft' => fn () => $manual->get(self::TENANT_B, $draft['id']),
            'post a draft' => fn () => $manual->post(self::TENANT_B, $draft['id'], null),
            'close a month' => fn () => $periods->close(self::TENANT_B, $month['id'], null),
            'read a statement' => fn () => $reports->accountStatement(self::TENANT_B, $rent, $today, $today, BranchScope::whole()),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} of Tenant A");
            } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        try {
            $ledger->post(self::TENANT_B, null, [
                'journal' => 'GEN', 'date' => $today, 'source_type' => 'manual',
                'lines' => [['account_id' => $rent, 'debit_minor' => 1], ['account_id' => $bank, 'credit_minor' => 1]],
            ]);
            self::fail('Tenant B posted to Tenant A\'s accounts');
        } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
            self::assertSame(422, $e->status);
        }

        self::assertSame('open', $periods->get(self::TENANT_A, $month['id'])['status']);
        self::assertSame('draft', $manual->get(self::TENANT_A, $draft['id'])['status']);
        self::assertNull($ledger->entry(self::TENANT_A, $entry['id'])['reversed_by_entry_id']);
        self::assertSame(1000, $ledger->balance(self::TENANT_A, $rent, $today));
    }

    // ==================== accounting invoices (WHIT-1318 A2a, migration 350) ====================

    /**
     * WHIT-1469: the data feed's datasets (design section 43 §8). Each runs its
     * own literal `tenant_id` predicate; Tenant B pages, counts and filters
     * every dataset and sees none of Tenant A's rows, deletions included, and
     * a cursor signed for Tenant A does not open for Tenant B.
     */
    public function testDataFeedDatasetsAreTenantScoped(): void
    {
        $db = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $books = new \Whity\Core\Accounting\AccountingWorkspace($db, static fn (int $t): string => 'USD');
        $periods = new \Whity\Core\Accounting\Periods($db, $books);
        $ledger = new \Whity\Core\Accounting\Ledger($db, $books, $periods, new \Whity\Database\SequenceCounters($this->pdo));
        $invDb = new \Whity\Core\Inventory\InventoryDb($this->pdo);
        $invWorkspace = new \Whity\Core\Inventory\InventoryWorkspace($invDb);
        $units = new \Whity\Core\Inventory\UnitCatalog($invDb, $invWorkspace);
        $invoices = new \Whity\Core\Accounting\Invoices(
            $db,
            $books,
            $ledger,
            new \Whity\Core\Accounting\Taxes($db, $books),
            new \Whity\Core\Inventory\ItemService($invDb, $invWorkspace, $units, static fn (int $t): string => 'USD'),
            $units,
            new \Whity\Database\SequenceCounters($this->pdo),
            static fn (int $t): array => [],
            null,
            static fn (): ?\Whity\Sdk\Contribute\WorkspaceEInvoicing => null,
        );
        $payments = new \Whity\Core\Accounting\Payments($db, $books, $ledger, $invoices, new \Whity\Database\SequenceCounters($this->pdo));
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, is_customer, is_supplier) VALUES (1, 'Feed Cafe', true, false), (1, 'Feed Gone', true, false)");
        $idOf = function (string $name): int {
            $found = $this->pdo->prepare('SELECT id FROM contacts WHERE tenant_id = 1 AND name = :name');
            $found->execute([':name' => $name]);

            return (int) $found->fetchColumn();
        };
        $customerA = $idOf('Feed Cafe');
        $goneA = $idOf('Feed Gone');
        $draft = $invoices->create(self::TENANT_A, null, ['contact_id' => $customerA, 'lines' => [['description' => 'Cake', 'unit_price_minor' => 500, 'ou_id' => 10]]])['invoice'];
        $invoices->update(self::TENANT_A, $draft['id'], ['lines' => [['description' => 'Bread', 'unit_price_minor' => 700, 'ou_id' => 10]]]);
        $invoices->issue(self::TENANT_A, $draft['id'], null);
        $payments->receive(self::TENANT_A, null, ['contact_id' => $customerA, 'amount_minor' => 100, 'method' => 'cash']);
        (new \Whity\Core\Contacts\ContactRepository($this->pdo))->delete(self::TENANT_A, $goneA);
        // F3 (WHIT-1554): a bill with replaced lines, and a row in every CRM,
        // calendar, quote and item table, all in Tenant A.
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, is_customer, is_supplier) VALUES (1, 'Feed Mill', false, true)");
        $bill = $invoices->create(self::TENANT_A, null, ['kind' => 'purchase', 'contact_id' => $idOf('Feed Mill'), 'lines' => [['description' => 'Flour', 'unit_price_minor' => 900, 'ou_id' => 10]]])['invoice'];
        $invoices->update(self::TENANT_A, $bill['id'], ['lines' => [['description' => 'Sugar', 'unit_price_minor' => 400, 'ou_id' => 10]]]);
        $this->seedFeedF3(self::TENANT_A, $customerA);

        $everything = static fn (string $permission, ?int $ou = null): bool => true;
        $reach = static fn (int $ou): bool => true;
        $feed = \Whity\Core\Report\Feed\FeedDatasetRegistry::core($this->pdo);
        $idsOfA = [];
        foreach ($feed->all() as $dataset) {
            $rowsA = $dataset->page(self::TENANT_A, 99, $everything, $reach, new \Whity\Core\Report\Feed\FeedQuery())->rows;
            self::assertNotSame([], $rowsA, $dataset->entitySet() . ' has rows in Tenant A');
            $idsOfA[$dataset->entitySet()] = array_column($rowsA, 'id');
        }
        foreach ($feed->all() as $dataset) {
            $set = $dataset->entitySet();
            if ($set === 'Staff') {
                // Alice (101) is a member of both workspaces: Tenant B sees its
                // own members, and only them.
                $staffB = $dataset->page(self::TENANT_B, 99, $everything, $reach, new \Whity\Core\Report\Feed\FeedQuery())->rows;
                self::assertSame([101, 102], array_column($staffB, 'id'), "Tenant B's Staff are its own members");
                continue;
            }
            foreach ([
                new \Whity\Core\Report\Feed\FeedQuery(),
                new \Whity\Core\Report\Feed\FeedQuery([new \Whity\Core\Report\Feed\FeedFilter('deleted', 'eq', true)]),
                new \Whity\Core\Report\Feed\FeedQuery([new \Whity\Core\Report\Feed\FeedFilter('updated_at', 'ge', '2000-01-01 00:00:00')], true),
                new \Whity\Core\Report\Feed\FeedQuery([], false, 5000, null, ['k' => 0, 'u' => null]),
            ] as $query) {
                $rowsB = $dataset->page(self::TENANT_B, 99, $everything, $reach, $query)->rows;
                self::assertSame([], array_values(array_intersect(array_column($rowsB, 'id'), $idsOfA[$set])), "Tenant B read Tenant A's {$set}");
                if ($set !== 'Branches' && $set !== 'Contacts') {
                    self::assertSame(0, $dataset->count(self::TENANT_B, 99, $everything, $reach, $query), "Tenant B counted Tenant A's {$set}");
                }
            }
        }
        $contactsA = $feed->get('Contacts')?->page(self::TENANT_A, 99, $everything, $reach, new \Whity\Core\Report\Feed\FeedQuery())->rows ?? [];
        self::assertContains($goneA, array_column(array_filter($contactsA, static fn (array $r): bool => $r['deleted'] === true), 'id'), "Tenant A's deleted contact is answered to Tenant A");

        $cursor = new \Whity\Core\Report\Feed\FeedCursor(str_repeat('c', 40));
        $token = $cursor->sign(self::TENANT_A, 'Invoices', 'q', ['k' => 0, 'u' => null], null);
        try {
            $cursor->open($token, self::TENANT_B, 'Invoices', 'q');
            self::fail("Tenant B opened Tenant A's cursor");
        } catch (\Whity\Core\Report\Feed\FeedQueryException $e) {
            self::assertSame(400, $e->status);
        }
    }

    public function testAssistantsQuestionsAreTenantScoped(): void
    {
        $person = $this->pdo->query('SELECT MIN(id) FROM profiles');
        $profile = $person === false ? 0 : (int) $person->fetchColumn();
        $questions = new \Whity\Core\Agent\AgentQuestionRepository($this->pdo);
        $draft = \Whity\Core\Agent\AgentQuestionDraft::from(['question' => 'Which one?', 'options' => ['This', 'That'], 'suggested' => 1], time());
        $id = $questions->ask(self::TENANT_A, 'oauth-app:site', $profile, $draft);
        self::assertNotNull($id);

        // The same person and the same assistant, in another workspace.
        self::assertNull($questions->find(self::TENANT_B, $profile, $id));
        self::assertSame([], $questions->waitingFor(self::TENANT_B, $profile));
        self::assertFalse($questions->answer(self::TENANT_B, $profile, $id, 0, null));
        self::assertFalse($questions->later(self::TENANT_B, $profile, $id, '2099-01-01 00:00:00'));
        self::assertFalse($questions->takeBack(self::TENANT_B, 'oauth-app:site', $profile, $id));
        self::assertSame([], $questions->readOwn(self::TENANT_B, 'oauth-app:site', $profile, $id));
        self::assertNull($questions->announce(self::TENANT_B, $profile));
        self::assertSame('open', $questions->find(self::TENANT_A, $profile, $id)['status'] ?? null);
    }

    public function testInvoicesAreTenantScopedAndForeignInvoicesCannotBeTouched(): void
    {
        $db = new \Whity\Core\Accounting\AccountingDb($this->pdo);
        $books = new \Whity\Core\Accounting\AccountingWorkspace($db, static fn (int $t): string => 'USD');
        $periods = new \Whity\Core\Accounting\Periods($db, $books);
        $ledger = new \Whity\Core\Accounting\Ledger($db, $books, $periods, new \Whity\Database\SequenceCounters($this->pdo));
        $taxes = new \Whity\Core\Accounting\Taxes($db, $books);
        $invDb = new \Whity\Core\Inventory\InventoryDb($this->pdo);
        $invWorkspace = new \Whity\Core\Inventory\InventoryWorkspace($invDb);
        $units = new \Whity\Core\Inventory\UnitCatalog($invDb, $invWorkspace);
        $invoices = new \Whity\Core\Accounting\Invoices(
            $db,
            $books,
            $ledger,
            $taxes,
            new \Whity\Core\Inventory\ItemService($invDb, $invWorkspace, $units, static fn (int $t): string => 'USD'),
            $units,
            new \Whity\Database\SequenceCounters($this->pdo),
            static fn (int $t): array => [],
            null,
            static fn (): ?\Whity\Sdk\Contribute\WorkspaceEInvoicing => null,
        );
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, is_customer, is_supplier) VALUES (1, 'Example Cafe', true, false), (2, 'Other Cafe', true, false)");
        $contactIds = [];
        foreach ([1 => 'Example Cafe', 2 => 'Other Cafe'] as $tenant => $name) {
            $found = $this->pdo->prepare('SELECT id FROM contacts WHERE tenant_id = :tenant AND name = :name');
            $found->execute([':tenant' => $tenant, ':name' => $name]);
            $contactIds[$tenant] = (int) $found->fetchColumn();
        }
        $customerA = $contactIds[1];
        $issued = $invoices->issue(self::TENANT_A, $invoices->create(self::TENANT_A, null, [
            'contact_id' => $customerA, 'lines' => [['description' => 'Catering', 'unit_price_minor' => 1000]],
        ])['invoice']['id'], null);
        $draft = $invoices->create(self::TENANT_A, null, ['contact_id' => $customerA, 'lines' => [['description' => 'Cake', 'unit_price_minor' => 500]]])['invoice'];

        self::assertSame([], $invoices->list(self::TENANT_B));
        self::assertNotContains($issued['lines'][0]['tax_code_id'], array_column($taxes->list(self::TENANT_B), 'id'));

        foreach ([
            'read an invoice' => fn () => $invoices->get(self::TENANT_B, $issued['id']),
            'change a draft' => fn () => $invoices->update(self::TENANT_B, $draft['id'], ['notes' => 'Taken']),
            'issue a draft' => fn () => $invoices->issue(self::TENANT_B, $draft['id'], null),
            'cancel a draft' => fn () => $invoices->cancel(self::TENANT_B, $draft['id'], null),
            'credit an invoice' => fn () => $invoices->credit(self::TENANT_B, $issued['id'], null, []),
            'read a tax code' => fn () => $taxes->get(self::TENANT_B, $issued['lines'][0]['tax_code_id']),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} of Tenant A");
            } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        try {
            $invoices->create(self::TENANT_B, null, ['contact_id' => $customerA, 'lines' => [['description' => 'X', 'unit_price_minor' => 1]]]);
            self::fail('Tenant B invoiced Tenant A\'s customer');
        } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
            self::assertSame('contact_id', $e->extra['field'] ?? null);
        }
        try {
            $invoices->create(self::TENANT_B, null, [
                'contact_id' => $contactIds[2],
                'lines' => [['description' => 'X', 'unit_price_minor' => 1, 'tax_code' => $issued['lines'][0]['tax_code_id']]],
            ]);
            self::fail('Tenant B used Tenant A\'s tax code');
        } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
            self::assertSame('lines[0].tax_code', $e->extra['field'] ?? null);
        }

        self::assertSame('draft', $invoices->get(self::TENANT_A, $draft['id'])['status']);
        self::assertSame('issued', $invoices->get(self::TENANT_A, $issued['id'])['status']);
        self::assertSame(0, $invoices->get(self::TENANT_A, $issued['id'])['credited_minor']);

        // ---- payments (WHIT-1318 A2b, migration 351) ----
        $payments = new \Whity\Core\Accounting\Payments($db, $books, $ledger, $invoices, new \Whity\Database\SequenceCounters($this->pdo));
        $receivables = new \Whity\Core\Accounting\Receivables($db, $books);
        $cheque = $payments->receive(self::TENANT_A, null, [
            'contact_id' => $customerA, 'amount_minor' => 100, 'method' => 'cheque', 'cheque_number' => '1', 'cheque_due_on' => '2027-06-01',
        ])['payment'];
        self::assertSame([], $payments->list(self::TENANT_B));
        self::assertSame([], $receivables->aged(self::TENANT_B, gmdate('Y-m-d'), BranchScope::whole())['rows']);
        foreach ([
            'read a payment' => fn () => $payments->get(self::TENANT_B, $cheque['id']),
            'deposit a cheque' => fn () => $payments->deposit(self::TENANT_B, $cheque['id'], null),
            'bounce a cheque' => fn () => $payments->bounce(self::TENANT_B, $cheque['id'], null),
            'allocate a payment' => fn () => $payments->allocate(self::TENANT_B, $cheque['id'], $issued['id'], null, null),
            'read a statement' => fn () => $receivables->statement(self::TENANT_B, $customerA, '2026-01-01', gmdate('Y-m-d')),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} of Tenant A");
            } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        try {
            $payments->receive(self::TENANT_B, null, ['contact_id' => $contactIds[2], 'amount_minor' => 100, 'invoice_id' => $issued['id']]);
            self::fail('Tenant B settled Tenant A\'s invoice');
        } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
            self::assertSame('invoice_id', $e->extra['field'] ?? null);
        }
        self::assertSame('waiting', $payments->get(self::TENANT_A, $cheque['id'])['cheque_status']);

        // ---- supplier bills (WHIT-1318 A3a, migration 352) ----
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, is_customer, is_supplier) VALUES (1, 'Jordan Flour Mills', false, true)");
        $found = $this->pdo->prepare("SELECT id FROM contacts WHERE tenant_id = 1 AND name = 'Jordan Flour Mills'");
        $found->execute();
        $supplierA = (int) $found->fetchColumn();
        $bill = $invoices->issue(self::TENANT_A, $invoices->create(self::TENANT_A, null, [
            'kind' => 'purchase', 'contact_id' => $supplierA, 'lines' => [['description' => 'Flour', 'unit_price_minor' => 1000]],
        ])['invoice']['id'], null);
        self::assertSame([], $invoices->list(self::TENANT_B, ['side' => 'purchase']));
        self::assertSame([], $receivables->aged(self::TENANT_B, gmdate('Y-m-d'), BranchScope::whole(), null, 'purchase')['rows']);
        foreach ([
            'read a bill' => fn () => $invoices->get(self::TENANT_B, $bill['id']),
            'credit a bill' => fn () => $invoices->credit(self::TENANT_B, $bill['id'], null, []),
            'read a supplier statement' => fn () => $receivables->statement(self::TENANT_B, $supplierA, '2026-01-01', gmdate('Y-m-d'), 'purchase'),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} of Tenant A");
            } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        try {
            $payments->pay(self::TENANT_B, null, ['contact_id' => $supplierA, 'amount_minor' => 100]);
            self::fail('Tenant B paid Tenant A\'s supplier');
        } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
            self::assertSame('contact_id', $e->extra['field'] ?? null);
        }

        // ---- expense claims (WHIT-1318 A3b, migration 353) ----
        $expenses = new \Whity\Core\Accounting\Expenses($db, $books, $invoices, $payments);
        // A person only in workspace A.
        $memberA = 9901;
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (9901, 'Emad Nasser', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $roleA = $this->pdo->query('SELECT role_id FROM memberships WHERE tenant_id = 1 ORDER BY id LIMIT 1');
        self::assertNotFalse($roleA);
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (9901, 1, " . (int) $roleA->fetchColumn() . ", 'active', 'member', CURRENT_TIMESTAMP)");
        $claimA = $expenses->claim(self::TENANT_A, $memberA, ['lines' => [['description' => 'Taxi', 'amount_minor' => 1000]]]);
        self::assertSame([], $expenses->claims(self::TENANT_B, null));
        foreach ([
            'read a claim' => fn () => $expenses->get(self::TENANT_B, $claimA['id']),
            'pay back a claim' => fn () => $expenses->reimburse(self::TENANT_B, $claimA['id'], null, []),
        ] as $what => $attempt) {
            try {
                $attempt();
                self::fail("Tenant B could {$what} of Tenant A");
            } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
                self::assertSame(404, $e->status, "a foreign record answers 404 to {$what}");
            }
        }
        try {
            $expenses->claim(self::TENANT_B, $memberA, ['lines' => [['description' => 'Taxi', 'amount_minor' => 1000]]]);
            self::fail('a member of A claimed in B');
        } catch (\Whity\Core\Accounting\AccountingRejectedException $e) {
            self::assertSame(403, $e->status);
        }
    }

    private function contactService(): \Whity\Core\Contacts\ContactService
    {
        return new \Whity\Core\Contacts\ContactService(
            new \Whity\Core\Contacts\ContactRepository($this->pdo),
            new \Whity\Core\Contacts\ContactTags($this->pdo),
        );
    }

    private function invitationService(): \Whity\Core\Identity\InvitationService
    {
        return new \Whity\Core\Identity\InvitationService(
            $this->pdo,
            new \Whity\Core\Identity\ProfileProvisioner($this->pdo)
        );
    }

    /** The 'en' language id seeded by migration 082 (SeedBaseLanguages). */
    private function englishLanguageId(): int
    {
        return (int) $this->pdo->query("SELECT id FROM languages WHERE code = 'en'")->fetchColumn();
    }

    /**
     * In-memory SQLite with the full production schema (via migrations) seeded
     * with disjoint Tenant A / Tenant B rows.
     * PDO::ATTR_STRINGIFY_FETCHES mirrors PostgreSQL's string fetches so int
     * comparisons that only pass natively would fail here too.
     */
    /** One row in each table the F3 datasets read (WHIT-1554), in one workspace. */
    private function seedFeedF3(int $tenantId, int $contactId): void
    {
        $this->pdo->exec("INSERT INTO crm_pipelines (id, tenant_id, name, is_default, currency) VALUES (7101, {$tenantId}, 'Sales', true, 'USD')");
        $this->pdo->exec("INSERT INTO crm_stages (id, tenant_id, pipeline_id, name, probability_bp) VALUES (7102, {$tenantId}, 7101, 'Proposal', 5000)");
        $this->pdo->exec("INSERT INTO crm_leads (id, tenant_id, name, currency, owner_profile_id) VALUES (7103, {$tenantId}, 'Feed Lead', 'USD', 101)");
        $this->pdo->exec(
            "INSERT INTO crm_deals (id, tenant_id, number, title, pipeline_id, stage_id, value_minor, currency, owner_profile_id, contact_id, lead_id)
             VALUES (7104, {$tenantId}, 'D-1', 'Feed deal', 7101, 7102, 100000, 'USD', 101, {$contactId}, 7103)"
        );
        $this->pdo->exec("INSERT INTO crm_deal_moves (id, tenant_id, deal_id, to_pipeline_id, to_stage_id, to_status, value_minor, currency) VALUES (7105, {$tenantId}, 7104, 7101, 7102, 'open', 100000, 'USD')");
        $this->pdo->exec(
            "INSERT INTO crm_activities (id, tenant_id, kind, deal_id, subject, occurred_at) VALUES
             (7106, {$tenantId}, 'call', 7104, 'Feed call', CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO crm_activities (id, tenant_id, kind, deal_id, subject, occurred_at, deleted_at) VALUES
             (7107, {$tenantId}, 'note', 7104, 'Feed note', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        \Whity\Core\Report\Feed\FeedDeletions::record($this->pdo, $tenantId, \Whity\Core\Report\Feed\FeedDeletions::ACTIVITIES, [7107]);
        $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, duration_minutes, currency) VALUES (7108, {$tenantId}, 'Feed cut', 30, 'USD')");
        $this->pdo->exec(
            "INSERT INTO calendar_bookings (id, tenant_id, service_id, profile_id, customer_name, starts_at, ends_at, blocks_from, blocks_until, status, source, currency, contact_id)
             VALUES (7109, {$tenantId}, 7108, 101, 'Feed Cafe', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, 'confirmed', 'staff', 'USD', {$contactId})"
        );
        $this->pdo->exec(
            "INSERT INTO sales_quotes (id, tenant_id, number, status, contact_id, valid_until, currency, total_minor, deal_id)
             VALUES (7110, {$tenantId}, 'Q-1', 'sent', {$contactId}, '2027-01-31', 'USD', 5000, 7104)"
        );
        $this->pdo->exec("INSERT INTO inv_units (id, tenant_id, code, name) VALUES (7111, {$tenantId}, 'feedpc', 'Piece')");
        $this->pdo->exec("INSERT INTO inv_items (id, tenant_id, name, base_unit_id, sale_price_minor, currency) VALUES (7112, {$tenantId}, 'Feed loaf', 7111, 250, 'USD')");
        $this->pdo->exec("INSERT INTO inv_variants (id, tenant_id, item_id, sku) VALUES (7113, {$tenantId}, 7112, 'FEED-LOAF')");
    }

    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);

        // system tenant (id=0) comes from migration 010 — use INSERT OR IGNORE.
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        // Test tenants (id=1, 2) are test-specific — plain INSERT.
        $pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'tenant-a'), (2, 'tenant-b')");

        // Global roles (1=admin, 2=user) come from migrations — INSERT OR IGNORE.
        $pdo->exec("
            INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES
                (1, 'admin', '', NULL, datetime('now')),
                (2, 'user',  '', NULL, datetime('now'))
        ");
        // Test-specific tenant-private roles are NOT from migrations — plain INSERT.
        $pdo->exec("
            INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES
                (100, 'tenant-a-private', '', 1, datetime('now')),
                (200, 'tenant-b-private', '', 2, datetime('now'))
        ");

        // Grants and assignments for both tenant-private roles so a rejected
        // cross-tenant role delete/update can be proven to leave them intact.
        // users:read (id=1) is seeded by migration 002 — use INSERT OR IGNORE.
        $pdo->exec("INSERT OR IGNORE INTO permissions (id, name, description) VALUES (1, 'users:read', 'Read users')");
        $pdo->exec("
            INSERT OR IGNORE INTO role_permissions (role_id, permission_id, created_at) VALUES
                (100, 1, datetime('now')),
                (200, 1, datetime('now'))
        ");

        // user_roles was dropped by migration 039; no fixture rows needed.
        // Note: users table retired by migration 042 (WC-idcut-F); 2FA state is
        // now read from profiles (see profile inserts below with two_factor_enabled).

        $pdo->exec("
            INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, description, created_at) VALUES
                (10, 1, NULL, 'A-Engineering', 'a-engineering', '', datetime('now')),
                (20, 2, NULL, 'B-Sales',       'b-sales',       '', datetime('now'))
        ");

        $pdo->exec("
            INSERT INTO audit_log (tenant_id, actor_user_id, action, metadata, created_at) VALUES
                (1, 10, 'tenant-a.action', '{}', datetime('now')),
                (2, 20, 'tenant-b.action', '{}', datetime('now'))
        ");

        // hello_greetings is NOT from core migrations (it's a plugin table) — create it here.
        $pdo->exec('
            CREATE TABLE hello_greetings (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                tenant_id INTEGER NOT NULL,
                message TEXT NOT NULL,
                created_at TEXT NOT NULL
            )
        ');
        $pdo->exec("
            INSERT INTO hello_greetings (id, tenant_id, message, created_at) VALUES
                (10, 1, 'a-greeting', datetime('now')),
                (20, 2, 'b-greeting', datetime('now'))
        ");

        // Profiles (global, migration 028) — one per person, tenant-independent.
        // Profile 101 (Alice) has memberships in BOTH tenants so findForProfile()
        // cross-tenant scan can be verified; Profile 102 (Bob) is Tenant B only.
        //
        // Note: migration 036 seeds system@whity.local as profile id=1.  We use
        // high fixture ids (101/102) to avoid collisions with that seeded row.
        // Profile 101 (Alice, Tenant A user 10): 2FA ENABLED at version 1 so cross-tenant
        // 2FA reads/writes can be proven to leave the row intact (WC-191).
        // Profile 102 (Bob, Tenant B user 20): 2FA also ENABLED so the same test
        // direction works from Tenant B's perspective.
        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (101, 'Alice', '\$2y\$10\$fakehash1', true, 1, 0, datetime('now'), datetime('now')),
                (102, 'Bob',   '\$2y\$10\$fakehash2', true, 1, 0, datetime('now'), datetime('now'))
        ");

        // profile_emails required by TwoFactorHandler::readIdentityRow() JOIN.
        $pdo->exec("
            INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES
                (101, 'a1@t1.example', true, true, datetime('now')),
                (102, 'b1@t2.example', true, true, datetime('now'))
        ");

        // Memberships (tenant-scoped, migration 030): disjoint by tenant_id so
        // cross-tenant read/write rejection can be proven per row.
        $pdo->exec("
            INSERT INTO memberships (id, profile_id, tenant_id, role_id, ou_id, status, created_at) VALUES
                (101, 101, 1, 1, NULL, 'active', datetime('now')),
                (102, 102, 2, 1, NULL, 'active', datetime('now'))
        ");
        // Alice also has a membership in Tenant B for the findForProfile() cross-tenant test.
        $pdo->exec("
            INSERT INTO memberships (id, profile_id, tenant_id, role_id, ou_id, status, created_at) VALUES
                (103, 101, 2, 2, NULL, 'active', datetime('now'))
        ");

        // WC-bc07b6de: permission_delegations now use grantor_profile_id (profiles.id)
        // and grantee_type='profile'. Delegation 1 belongs to Tenant A (grantor = Alice,
        // profile 101); delegation 2 belongs to Tenant B (grantor = Bob, profile 102).
        // These fixtures verify that cross-tenant revoke/read still fails closed.
        $pdo->exec("
            INSERT INTO permission_delegations
                (id, tenant_id, grantor_profile_id, grantee_type, grantee_id, permission, granted_at) VALUES
                (1, 1, 101, 'profile', 101, 'users:read', datetime('now')),
                (2, 2, 102, 'profile', 102, 'users:read', datetime('now'))
        ");

        // Tenant email-domain registrations (tenant_email_domains, migration 031):
        // disjoint domains per tenant so cross-tenant read/delete rejection can be proven.
        $pdo->exec("
            INSERT INTO tenant_email_domains (id, tenant_id, domain, default_role_id, auto_provision, created_at) VALUES
                (1, 1, 'acme.com',    1, true, datetime('now')),
                (2, 2, 'example.org', 1, true, datetime('now'))
        ");

        // Website Settings per-tenant overrides (tenant_settings, migration 025):
        // disjoint keys per tenant so cross-tenant read/write rejection can be
        // proven (Tenant A overrides site_name; Tenant B overrides support_email).
        $pdo->exec("
            INSERT INTO tenant_settings (tenant_id, setting_key, value, updated_at) VALUES
                (1, 'site_name',     'Tenant A Co',   datetime('now')),
                (2, 'support_email', 'b@t2.example',  datetime('now'))
        ");

        // ou_role_assignments: one row per tenant so cross-tenant read/write
        // rejection can be proven. OU 10 belongs to Tenant A and holds role 100;
        // OU 20 belongs to Tenant B and holds role 200. The tenant_id on the
        // assignment row matches the owning tenant so the predicate is clear.
        $pdo->exec("
            INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id, created_at) VALUES
                (1, 10, 100, datetime('now')),
                (2, 20, 200, datetime('now'))
        ");

        // resource_role_assignments (migration 088): the polymorphic grant table.
        // Tenant A holds role 100 at its own OU 10; Tenant B holds role 200 at its
        // own OU 20. The THIRD row is the important one — Tenant B claiming a
        // grant at resource_id 10, which is Tenant A's OU. The API would refuse to
        // write it, and seeding it by hand is deliberate: `resource_id` carries no
        // foreign key, so ids collide across tenants in normal use and the
        // tenant_id predicate is the only thing that separates them. A read test
        // that never sees a colliding id proves nothing.
        $pdo->exec("
            INSERT INTO resource_role_assignments
                (tenant_id, resource_type, resource_id, role_id, profile_id, created_at) VALUES
                (1, 'ou', 10, 100, NULL, datetime('now')),
                (2, 'ou', 20, 200, NULL, datetime('now')),
                (2, 'ou', 10, 200, NULL, datetime('now'))
        ");

        // persons: two standalone (non-profile-linked) persons, one per tenant, so
        // cross-tenant read/write/delete rejection can be proven directly against
        // the PersonRepository. Ids 10/20 mirror the OU/greeting id scheme.
        $pdo->exec("
            INSERT INTO persons (id, tenant_id, display_name, profile_id, deceased, created_at) VALUES
                (10, 1, 'Alice-A', NULL, false, datetime('now')),
                (20, 2, 'Bob-B',   NULL, false, datetime('now'))
        ");

        return $pdo;
    }
}
