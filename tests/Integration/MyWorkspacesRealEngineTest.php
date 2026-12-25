<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InvitationAcceptHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Api\MeWorkspacesApiHandler;
use Whity\Api\TenantsApiHandler;
use Whity\Api\WorkspaceFromPath;
use Whity\Api\WorkspaceOwnersApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Billing\WorkspacePause;
use Whity\Core\Billing\WorkspaceTrial;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Document\Signing\SigningChallengeRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Security\GatedApproval;
use Whity\Core\Security\IdentityCheck;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\Handles;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceCreator;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Database\Database;
use Whity\Http\Middleware\PaymentWall;
use Whity\Sdk\Http\Response;

/**
 * My workspaces (WHIT-1365): two workspaces and the people in them.
 *
 * Sara owns Northwind and works at Orbit. Omar owns Orbit and is not in
 * Northwind. Every route acts in the workspace its path names, never in the
 * session's active one, so most tests here sit in one workspace and reach for
 * the other.
 */
final class MyWorkspacesRealEngineTest extends TestCase
{
    public const GOOD_CODE = '246810';

    private PDO $pdo;
    private SettingsService $settings;
    private SubscriptionService $subscriptions;
    private InvitationService $invitations;
    private MeWorkspacesApiHandler $api;
    private InvitationsApiHandler $inviting;
    private InvitationAcceptHandler $answering;
    private WorkspaceOwnersApiHandler $owners;
    private int $northwind;
    private int $orbit;
    private int $sara;
    private int $omar;
    /** @var array<string, true> "profile@tenant" the two-step rule refuses */
    private array $twoStepRefuses = [];

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED, 'true');
        $this->subscriptions = new SubscriptionService(new SubscriptionRepository($this->pdo), $this->settings);

        $this->sara = $this->profile('Sara Haddad', 'sara@northwind.example');
        $this->omar = $this->profile('Omar Nasser', 'omar@orbit.example');
        $creator = new WorkspaceCreator($this->pdo, $this->settings);
        $this->northwind = (int) $creator->createFor($this->sara, 'Northwind')['tenant_id'];
        $this->orbit = (int) $creator->createFor($this->omar, 'Orbit')['tenant_id'];
        $this->join($this->sara, $this->orbit, 'user');

        $this->build();
        $this->signedInTo($this->northwind);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    // ── the list and one workspace ──────────────────────────────────────────

    public function testTheListIsThePersonsOwnFromWhicheverWorkspaceTheyAreIn(): void
    {
        foreach ([$this->northwind, $this->orbit, 0] as $active) {
            $this->signedInTo($active);
            $data = $this->data($this->api->list($this->as($this->sara)));
            self::assertSame([$this->northwind, $this->orbit], array_column($data['workspaces'], 'id'));
        }
        [$mine, $work] = $data['workspaces'];

        self::assertTrue($mine['is_owner']);
        self::assertSame(['Sara Haddad'], array_column($mine['owners'], 'name'));
        self::assertTrue($mine['can_invite']);
        self::assertTrue($mine['handle_generated']);
        self::assertSame(1, $mine['staff_count']);

        self::assertFalse($work['is_owner']);
        self::assertSame(['Omar Nasser'], array_column($work['owners'], 'name'));
        self::assertFalse($work['can_invite']);
        self::assertSame(2, $work['staff_count']);
        self::assertStringNotContainsString('omar@orbit.example', (string) json_encode($data), 'owners are names, never addresses');

        $omars = $this->data($this->api->list($this->as($this->omar)));
        self::assertSame([$this->orbit], array_column($omars['workspaces'], 'id'));
    }

    public function testAPrivatePersonSeesNoMoreOfTheBusinessThanACustomerAndInvitesNobody(): void
    {
        $lina = $this->profile('Lina Odeh', 'lina@example.test');
        $this->join($lina, $this->orbit, 'user');
        $this->pdo->prepare('INSERT INTO roles (name, description, tenant_id, private_set_by, created_at) VALUES (\'Learner\', \'\', :t, \'admin\', NOW())')->execute([':t' => $this->orbit]);
        $learner = (int) $this->pdo->lastInsertId();
        // Even a private role that was given the permission to invite.
        $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id) SELECT :r, id FROM permissions WHERE name = \'users:write\'')->execute([':r' => $learner]);
        $this->pdo->prepare('UPDATE memberships SET role_id = :r WHERE profile_id = :p')->execute([':r' => $learner, ':p' => $lina]);
        RoleChecker::clearCache();

        $orbit = $this->data($this->api->show($this->as($lina, [], 'GET'), $this->in($this->orbit)));
        self::assertNull($orbit['plan']);
        self::assertNull($orbit['staff_count']);
        self::assertFalse($orbit['can_invite']);
        self::assertSame([], $orbit['invite_roles']);
        self::assertSame(['Omar Nasser'], array_column($orbit['owners'], 'name'), 'whom to ask, and nobody else');

        // Paused: they are not told whose it is. The staff still are, to ask them.
        $this->subscriptions->setSubscription($this->orbit, ['status' => SubscriptionService::STATUS_EXPIRED, 'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL]);
        $paused = $this->data($this->api->show($this->as($lina, [], 'GET'), $this->in($this->orbit)));
        self::assertSame([], $paused['owners']);
        self::assertNull($paused['plan']);
        self::assertStringNotContainsString('Omar', (string) json_encode($this->data($this->api->list($this->as($lina)))));
        self::assertSame(['Omar Nasser'], array_column($this->data($this->api->show($this->as($this->sara, [], 'GET'), $this->in($this->orbit)))['owners'], 'name'));
        $this->subscriptions->setSubscription($this->orbit, ['status' => SubscriptionService::STATUS_ACTIVE]);

        $refused = $this->inviting->create($this->as($lina, ['email' => 'friend@example.test']), $this->in($this->orbit));
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame([], $this->invitedTo('friend@example.test'));
    }

    public function testAWorkspaceThatIsNotYoursLooksLikeOneThatDoesNotExist(): void
    {
        $this->signedInTo($this->orbit);
        $missing = $this->api->show($this->as($this->omar), $this->in(999999));
        self::assertSame(404, $missing->getStatusCode());

        foreach ($this->everyRoute($this->omar, $this->northwind) as $name => $response) {
            self::assertSame(404, $response->getStatusCode(), $name);
            self::assertSame($missing->getBody(), $response->getBody(), $name);
        }
        self::assertSame('Northwind', $this->nameOf($this->northwind));
    }

    public function testASuspendedOrInvitedMemberIsNotIn(): void
    {
        foreach (['suspended', 'invited'] as $status) {
            $this->pdo->prepare('UPDATE memberships SET status = :s WHERE profile_id = :p AND tenant_id = :t')
                ->execute([':s' => $status, ':p' => $this->sara, ':t' => $this->orbit]);
            RoleChecker::clearCache();

            self::assertSame([$this->northwind], array_column($this->data($this->api->list($this->as($this->sara)))['workspaces'], 'id'));
            foreach ($this->everyRoute($this->sara, $this->orbit) as $name => $response) {
                self::assertSame(404, $response->getStatusCode(), $status . ' ' . $name);
            }
        }
    }

    public function testTheSystemWorkspaceIsNeverOneOfThem(): void
    {
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'System', 'system')");
        $this->join($this->sara, 0, 'admin');

        self::assertSame([$this->northwind, $this->orbit], array_column($this->data($this->api->list($this->as($this->sara)))['workspaces'], 'id'));
        self::assertSame(404, $this->api->show($this->as($this->sara), $this->in(0))->getStatusCode());
    }

    public function testACustomerSeesTheNameTheirRoleAndWhomToAskButNothingOfTheBusiness(): void
    {
        $nour = $this->profile('Nour Aziz', 'nour@example.test');
        $this->join($nour, $this->northwind, 'user', 'customer');

        $seen = $this->data($this->api->show($this->as($nour), $this->in($this->northwind)));
        self::assertSame('customer', $seen['kind']);
        self::assertSame(['Sara Haddad'], array_column($seen['owners'], 'name'));
        self::assertNull($seen['plan']);
        self::assertNull($seen['staff_count']);
        self::assertFalse($seen['can_invite']);
        self::assertSame([], $seen['invite_roles']);

        self::assertSame(403, $this->owners->list($this->as($nour, [], 'GET'), $this->in($this->northwind))->getStatusCode());
        self::assertSame(403, $this->inviting->create($this->as($nour, ['email' => 'a@example.test']), $this->in($this->northwind))->getStatusCode());
        // A customer is not one of the staff.
        self::assertSame(1, $this->data($this->api->show($this->as($this->sara), $this->in($this->northwind)))['staff_count']);
    }

    public function testStaffWhoDoNotOwnItSeeTheOwnersNamesAndNobodyElse(): void
    {
        $lina = $this->profile('Lina Odeh', 'lina@example.test');
        $rami = $this->profile('Rami Qasem', 'rami@example.test');
        $this->join($lina, $this->northwind, 'user');
        $this->join($rami, $this->northwind, 'user');

        $page = $this->api->show($this->as($lina), $this->in($this->northwind));
        self::assertSame(200, $page->getStatusCode());
        self::assertSame(['Sara Haddad'], array_column($this->data($page)['owners'], 'name'));
        self::assertStringNotContainsString('Rami Qasem', $page->getBody());
        self::assertStringNotContainsString('@example.test', $page->getBody());

        // The owners' list has addresses, so it is for owners.
        $list = $this->owners->list($this->as($lina, [], 'GET'), $this->in($this->northwind));
        self::assertSame(403, $list->getStatusCode());
        self::assertStringNotContainsString('@example.test', $list->getBody());
    }

    // ── name and handle ─────────────────────────────────────────────────────

    public function testAnOwnerRenamesFromAnotherWorkspaceAndTheOtherStaysAsItWas(): void
    {
        $this->signedInTo($this->orbit);

        $saved = $this->api->update($this->as($this->sara, ['name' => 'Northwind Trading', 'handle' => 'northwind']), $this->in($this->northwind));

        self::assertSame(200, $saved->getStatusCode(), $saved->getBody());
        self::assertSame('Northwind Trading', $this->data($saved)['name']);
        self::assertSame('northwind', $this->data($saved)['handle']);
        self::assertFalse($this->data($saved)['handle_generated']);
        self::assertSame('Orbit', $this->nameOf($this->orbit));

        $audited = $this->pdo->query("SELECT tenant_id FROM audit_log WHERE action = 'tenant.updated'");
        self::assertNotFalse($audited);
        self::assertSame([$this->northwind], array_map('intval', $audited->fetchAll(PDO::FETCH_COLUMN)), 'recorded in the workspace that changed');
    }

    public function testOnlyAnOwnerRenames(): void
    {
        $this->pdo->prepare("UPDATE memberships SET role_id = (SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL) WHERE profile_id = :p AND tenant_id = :t")
            ->execute([':p' => $this->sara, ':t' => $this->orbit]);

        // Not even from the System workspace, where the old route would let an operator through.
        foreach ([$this->orbit, 0] as $active) {
            $this->signedInTo($active);
            $refused = $this->api->update($this->as($this->sara, ['name' => 'Mine now']), $this->in($this->orbit));
            self::assertSame(403, $refused->getStatusCode());
        }
        self::assertSame('Orbit', $this->nameOf($this->orbit));
    }

    public function testAnEmptyChangeAndAnEmptyHandleAreRefused(): void
    {
        self::assertSame(422, $this->api->update($this->as($this->sara, ['nonsense' => 1]), $this->in($this->northwind))->getStatusCode());
        self::assertSame(422, $this->api->update($this->as($this->sara, ['handle' => ' ']), $this->in($this->northwind))->getStatusCode());
        self::assertSame(422, $this->api->update($this->as($this->sara, ['name' => ' ']), $this->in($this->northwind))->getStatusCode());
    }

    public function testAHandleChangesOnceAMonthForAnOwnerWhoIsAlsoAnOperator(): void
    {
        $this->signedInTo(0);
        // Choosing the first handle isn't a change yet; the second is, and the third has to wait.
        self::assertSame(200, $this->api->update($this->as($this->sara, ['handle' => 'northwind']), $this->in($this->northwind))->getStatusCode());
        self::assertSame(200, $this->api->update($this->as($this->sara, ['handle' => 'northwind-two']), $this->in($this->northwind))->getStatusCode());
        self::assertSame(409, $this->api->update($this->as($this->sara, ['handle' => 'northwind-three']), $this->in($this->northwind))->getStatusCode());
        self::assertNotNull($this->data($this->api->show($this->as($this->sara), $this->in($this->northwind)))['handle_change_allowed_at']);
    }

    // ── owners ──────────────────────────────────────────────────────────────

    public function testOwnersActInTheWorkspaceThePathNames(): void
    {
        $lina = $this->profile('Lina Farah', 'lina@northwind.example');
        $this->join($lina, $this->northwind, 'admin');
        $this->signedInTo($this->orbit);
        $offer = ['to_profile_id' => $lina, 'kind' => 'co_owner'];

        self::assertSame(200, $this->owners->offerIdentityCheck($this->as($this->sara, $offer), $this->in($this->northwind))->getStatusCode());
        self::assertSame(403, $this->owners->offer($this->as($this->sara, $offer + ['code' => '000000']), $this->in($this->northwind))->getStatusCode(), 'the identity check still decides');
        $made = $this->owners->offer($this->as($this->sara, $offer + ['code' => self::GOOD_CODE]), $this->in($this->northwind));
        self::assertSame(201, $made->getStatusCode(), $made->getBody());
        self::assertSame($this->northwind, $this->data($made)['tenant_id']);

        // The same person, in a workspace they only work in.
        self::assertSame(403, $this->owners->offerIdentityCheck($this->as($this->sara, ['to_profile_id' => $this->omar, 'kind' => 'transfer']), $this->in($this->orbit))->getStatusCode());

        self::assertCount(1, $this->data($this->api->list($this->as($lina)))['offers']);
        self::assertSame([], $this->data($this->api->list($this->as($this->sara)))['offers']);
    }

    // ── inviting ────────────────────────────────────────────────────────────

    public function testInvitingNeedsThePermissionInThatWorkspace(): void
    {
        // Signed in where they may invite, reaching for the one where they may not.
        $refused = $this->inviting->create($this->as($this->sara, ['email' => 'new@example.test', 'role' => 'user']), $this->in($this->orbit));
        self::assertSame(403, $refused->getStatusCode());

        $this->signedInTo($this->orbit);
        $sent = $this->inviting->create($this->as($this->sara, ['email' => 'new@example.test', 'role' => 'user']), $this->in($this->northwind));
        self::assertSame(201, $sent->getStatusCode(), $sent->getBody());
        self::assertSame([$this->northwind], $this->invitedTo('new@example.test'));

        $roles = $this->data($this->api->show($this->as($this->sara), $this->in($this->northwind)))['invite_roles'];
        self::assertContains('user', array_column($roles, 'name'));
    }

    // ── invitations waiting for me ──────────────────────────────────────────

    public function testAnInvitationWaitsForThePersonWhoConfirmedTheAddressOnly(): void
    {
        $id = $this->invite($this->northwind, 'omar@orbit.example');

        $waiting = $this->data($this->api->list($this->as($this->omar)))['invitations'];
        self::assertSame([$id], array_column($waiting, 'id'));
        self::assertSame('Northwind', $waiting[0]['workspace_name']);
        self::assertArrayHasKey('workspace_names', $waiting[0]);
        self::assertArrayNotHasKey('token', $waiting[0]);
        self::assertStringNotContainsString('token', (string) json_encode($waiting));

        self::assertSame([], $this->data($this->api->list($this->as($this->sara)))['invitations'], 'not the inviter, and nobody else');
        foreach (['acceptMine', 'declineMine'] as $answer) {
            self::assertSame(404, $this->answering->{$answer}($this->as($this->sara), ['id' => (string) $id])->getStatusCode());
        }
        self::assertSame('pending', $this->statusOf($id));
    }

    public function testAnAddressAddedButNotConfirmedShowsAndAcceptsNothing(): void
    {
        $id = $this->invite($this->northwind, 'ceo@orbit.example');
        $this->address($this->omar, 'ceo@orbit.example', false);

        self::assertSame([], $this->data($this->api->list($this->as($this->omar)))['invitations']);
        self::assertSame(404, $this->answering->acceptMine($this->as($this->omar), ['id' => (string) $id])->getStatusCode());
        self::assertSame(404, $this->answering->declineMine($this->as($this->omar), ['id' => (string) $id])->getStatusCode());

        $this->pdo->exec("UPDATE profile_emails SET verified = true, shown_by = 'link' WHERE email = 'ceo@orbit.example'");
        self::assertSame([$id], array_column($this->data($this->api->list($this->as($this->omar)))['invitations'], 'id'), 'a second address counts once it is confirmed');
    }

    public function testAcceptingJoinsOnceWithTheInvitedRole(): void
    {
        $id = $this->invite($this->northwind, 'omar@orbit.example');

        $accepted = $this->answering->acceptMine($this->as($this->omar), ['id' => (string) $id]);
        self::assertSame(200, $accepted->getStatusCode(), $accepted->getBody());
        self::assertSame('accepted', $this->statusOf($id));

        $data = $this->data($this->api->list($this->as($this->omar)));
        self::assertSame([], $data['invitations']);
        self::assertSame([$this->northwind, $this->orbit], array_column($data['workspaces'], 'id'));
        self::assertSame('user', $data['workspaces'][0]['role']);
        self::assertSame(404, $this->answering->acceptMine($this->as($this->omar), ['id' => (string) $id])->getStatusCode());
    }

    public function testAcceptingIsNoWayAroundASuspension(): void
    {
        $id = $this->invite($this->northwind, 'omar@orbit.example');
        $this->join($this->omar, $this->northwind, 'user', 'member', 'suspended');

        self::assertSame([], $this->data($this->api->list($this->as($this->omar)))['invitations']);
        self::assertSame(409, $this->answering->acceptMine($this->as($this->omar), ['id' => (string) $id])->getStatusCode());
        self::assertSame(404, $this->api->show($this->as($this->omar), $this->in($this->northwind))->getStatusCode());
    }

    public function testDecliningClosesItAndTheEmailedLink(): void
    {
        $made = $this->invitations->invite($this->northwind, 'omar@orbit.example', $this->role('user'), null, $this->sara);

        self::assertSame(204, $this->answering->declineMine($this->as($this->omar), ['id' => (string) $made['id']])->getStatusCode());
        self::assertSame('declined', $this->statusOf($made['id']));
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->invitations->accept($made['token'], null)['result']);
        self::assertSame([$this->orbit], array_column($this->data($this->api->list($this->as($this->omar)))['workspaces'], 'id'));

        // Asked again, they may change their mind.
        $again = $this->invite($this->northwind, 'omar@orbit.example');
        self::assertSame([$again], array_column($this->data($this->api->list($this->as($this->omar)))['invitations'], 'id'));
    }

    public function testExpiredAndWithdrawnInvitationsDoNotWait(): void
    {
        $id = $this->invite($this->northwind, 'omar@orbit.example');
        $this->pdo->exec("UPDATE invitations SET expires_at = '2000-01-01 00:00:00'");
        self::assertSame([], $this->data($this->api->list($this->as($this->omar)))['invitations']);
        self::assertSame(404, $this->answering->acceptMine($this->as($this->omar), ['id' => (string) $id])->getStatusCode());

        $second = $this->invite($this->northwind, 'omar@orbit.example');
        $this->invitations->revoke($second, $this->northwind);
        self::assertSame([], $this->data($this->api->list($this->as($this->omar)))['invitations']);
    }

    // ── the workspace's own rules still hold ────────────────────────────────

    public function testAPausedWorkspaceIsSeenButNotChangedAndNeverLocksTheOthers(): void
    {
        $this->subscriptions->setSubscription($this->northwind, [
            'status' => SubscriptionService::STATUS_EXPIRED,
            'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL,
        ]);

        self::assertSame(200, $this->api->list($this->as($this->sara))->getStatusCode());
        self::assertSame(200, $this->api->show($this->as($this->sara), $this->in($this->northwind))->getStatusCode());
        self::assertSame(402, $this->api->update($this->as($this->sara, ['name' => 'Free ride']), $this->in($this->northwind))->getStatusCode());
        self::assertSame(402, $this->inviting->create($this->as($this->sara, ['email' => 'new@example.test']), $this->in($this->northwind))->getStatusCode());
        self::assertSame('Northwind', $this->nameOf($this->northwind));

        self::assertSame(200, $this->api->update($this->as($this->omar, ['name' => 'Orbit Labs']), $this->in($this->orbit))->getStatusCode());
    }

    public function testTheTwoStepRuleOfThatWorkspaceHolds(): void
    {
        $this->twoStepRefuses[$this->sara . '@' . $this->northwind] = true;
        $this->signedInTo($this->orbit);

        $refused = $this->api->update($this->as($this->sara, ['name' => 'Around it']), $this->in($this->northwind));
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame(403, $this->owners->list($this->as($this->sara, [], 'GET'), $this->in($this->northwind))->getStatusCode());
        self::assertSame(200, $this->api->show($this->as($this->sara), $this->in($this->northwind))->getStatusCode());
        self::assertSame('Northwind', $this->nameOf($this->northwind));
    }

    // ── internals ───────────────────────────────────────────────────────────

    /** @return array<string, Response> */
    private function everyRoute(int $profileId, int $tenantId): array
    {
        $in = $this->in($tenantId);
        $offer = ['to_profile_id' => $this->sara, 'kind' => 'transfer', 'code' => self::GOOD_CODE];

        return [
            'show' => $this->api->show($this->as($profileId, [], 'GET'), $in),
            'update' => $this->api->update($this->as($profileId, ['name' => 'Taken over', 'handle' => 'taken-over']), $in),
            'invite' => $this->inviting->create($this->as($profileId, ['email' => 'spy@example.test', 'role' => 'admin']), $in),
            'owners' => $this->owners->list($this->as($profileId, [], 'GET'), $in),
            'offer check' => $this->owners->offerIdentityCheck($this->as($profileId, $offer), $in),
            'offer' => $this->owners->offer($this->as($profileId, $offer), $in),
            'cancel' => $this->owners->cancel($this->as($profileId, [], 'DELETE'), $in + ['id' => '1']),
            'remove check' => $this->owners->removeIdentityCheck($this->as($profileId), $in + ['profileId' => (string) $this->sara]),
            'remove' => $this->owners->removeOwner($this->as($profileId, ['code' => self::GOOD_CODE], 'DELETE'), $in + ['profileId' => (string) $this->sara]),
        ];
    }

    private function build(): void
    {
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $db = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $db->forceConnect();
        $roles = new RoleChecker($db, $registry);
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $hooks = new HookManager();
        $audit->subscribe($hooks);
        $jwt = new JwtParser('test_jwt_secret_min_32_chars_for_hs256_zz');
        $tokens = new TokenValidator($jwt, $this->pdo);
        $wall = new PaymentWall($this->subscriptions, enabled: true, exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES);
        $fromPath = new WorkspaceFromPath(
            $this->pdo,
            $wall->refusalFor(...),
            fn (int $profileId, int $tenantId): bool => isset($this->twoStepRefuses[$profileId . '@' . $tenantId]),
        );
        $identity = new class ($this->pdo) extends IdentityCheck {
            public function __construct(PDO $pdo)
            {
                parent::__construct($pdo, new SigningChallengeRepository($pdo));
            }

            /** @return array{method: string, email_hint: ?string} */
            public function start(int $tenantId, int $profileId, string $purpose, string $what): array
            {
                return ['method' => self::TOTP, 'email_hint' => null];
            }

            public function verify(int $tenantId, int $profileId, string $purpose, ?string $code): ?string
            {
                return $code === MyWorkspacesRealEngineTest::GOOD_CODE ? self::TOTP : null;
            }
        };

        $ownership = new WorkspaceOwnership($this->pdo, $audit, $hooks);
        $handles = new Handles($this->pdo, null, $audit, $hooks);
        $this->invitations = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo), $hooks);
        $this->inviting = new InvitationsApiHandler($this->pdo, $this->invitations, $roles, $audit, new DatabaseSharedStore($this->pdo), $this->settings);
        $this->inviting->useWorkspaceFromPath($fromPath);
        $this->answering = new InvitationAcceptHandler($this->invitations, new DatabaseSharedStore($this->pdo), $audit);
        $this->owners = new WorkspaceOwnersApiHandler($ownership, $tokens, new GatedApproval($identity), $fromPath);
        $this->api = new MeWorkspacesApiHandler(
            $this->pdo,
            $fromPath,
            (new AuthHandler($this->pdo, $jwt, $tokens))->listActiveMemberships(...),
            $ownership,
            $this->invitations,
            $this->inviting,
            new TenantsApiHandler($this->pdo, $hooks, $handles),
            $handles,
            $roles,
            new WorkspaceTrial($this->pdo, $this->subscriptions, $this->settings),
            new WorkspacePause($this->subscriptions, new WorkspaceOwners($this->pdo)),
            new BrandingService($this->settings),
        );
    }

    private function signedInTo(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    /** @return array<string, string> */
    private function in(int $tenantId): array
    {
        return [WorkspaceFromPath::PARAM => (string) $tenantId];
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, array $body = [], string $method = 'POST'): Request
    {
        $request = new Request($method, '/api/v1/me/workspaces', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        self::assertLessThan(300, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertIsArray($body['data'] ?? null);

        return $body['data'];
    }

    private function invite(int $tenantId, string $email): int
    {
        return $this->invitations->invite($tenantId, $email, $this->role('user'), null, $this->sara)['id'];
    }

    /** @return list<int> */
    private function invitedTo(string $email): array
    {
        $stmt = $this->pdo->prepare('SELECT tenant_id FROM invitations WHERE email = :e ORDER BY id');
        $stmt->execute([':e' => $email]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function statusOf(int $invitationId): string
    {
        $stmt = $this->pdo->prepare('SELECT status FROM invitations WHERE id = :id');
        $stmt->execute([':id' => $invitationId]);

        return (string) $stmt->fetchColumn();
    }

    private function nameOf(int $tenantId): string
    {
        $stmt = $this->pdo->prepare('SELECT name FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);

        return (string) $stmt->fetchColumn();
    }

    private function role(string $name): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM roles WHERE name = :n AND tenant_id IS NULL');
        $stmt->execute([':n' => $name]);

        return (int) $stmt->fetchColumn();
    }

    private function join(int $profileId, int $tenantId, string $role, string $kind = 'member', string $status = 'active'): void
    {
        $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, is_primary, status, kind, created_at)
             VALUES (:p, :t, :r, NULL, true, :s, :k, NOW())'
        )->execute([':p' => $profileId, ':t' => $tenantId, ':r' => $this->role($role), ':s' => $status, ':k' => $kind]);
        RoleChecker::clearCache();
    }

    private function profile(string $name, string $email): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (:n, '', false, NULL, 0, 0, 'active', NOW(), NOW())"
        )->execute([':n' => $name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->address($id, $email, true, true);

        return $id;
    }

    private function address(int $profileId, string $email, bool $confirmed, bool $primary = false): void
    {
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at)
             VALUES (:p, :e, ' . ($confirmed ? 'true' : 'false') . ', ' . ($primary ? 'true' : 'false') . ', ' . ($confirmed ? "'link'" : 'NULL') . ', NOW())'
        )->execute([':p' => $profileId, ':e' => $email]);
    }
}
