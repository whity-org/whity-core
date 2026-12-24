<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\FixedCodeGate;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\GivenPermissionsApiHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Api\RolesApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationMailer;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Plugin\PluginCoreGrants;
use Whity\Core\PluginRoleSeeder;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Contribute\CorePermissionRequestsInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginRolesInterface;

/**
 * An administrator gives calendar:visit_notes to a role without holding it
 * (WHIT-1778, AP.21): on purpose, confirmed and recorded. Every other way to
 * give it stays closed.
 */
final class GivenPermissionsRealEngineTest extends TestCase
{
    private const NOTES = 'calendar:visit_notes';
    private const NORTH = 7;
    private const SOUTH = 8;

    private PDO $pdo;
    private HookManager $hooks;
    private int $runs;
    private int $clinic;
    private int $adam;
    private int $mona;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        foreach ([self::NORTH => 'north', self::SOUTH => 'south'] as $id => $name) {
            $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES ({$id}, '{$name}', '{$name}')");
        }
        $this->runs = $this->role('runs it', self::NORTH, ['roles:write', 'roles:manage', 'roles:read', 'permissions:read', 'settings:write', 'users:write', 'calendar:read']);
        $this->clinic = $this->role('clinic', self::NORTH, ['calendar:read']);
        $this->adam = $this->profile('adam', $this->runs);
        $this->mona = $this->profile('mona', $this->clinic);
        SchemaFromMigrations::syncSequences($this->pdo);
        TenantContext::setTenantId(self::NORTH);
        $this->hooks = new HookManager();
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        ActiveApiKey::reset();
        McpCallerScope::reset();
    }

    public function testAnUpdateGivesItToNoRole(): void
    {
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name = '" . self::NOTES . "'"));
        self::assertSame([self::NOTES], RoleGrantGuard::GIVEN_ON_PURPOSE, 'one more here is a decision about what an administrator may open');
    }

    public function testAnAdministratorGivesItAfterConfirmingItIsThem(): void
    {
        self::assertSame(['permissions' => [['name' => self::NOTES, 'has' => false]], 'yours' => false, 'private' => false], $this->data($this->call('show', $this->clinic)));

        // Without a code, with a wrong one, and with one for another role.
        self::assertSame(403, $this->call('give', $this->clinic)->getStatusCode());
        self::assertSame(200, $this->call('identityCheck', $this->runs)->getStatusCode());
        self::assertSame('identity_check_failed', $this->details($this->call('give', $this->clinic, ['code' => FixedCodeGate::CODE]))['reason'] ?? null);
        self::assertSame(200, $this->call('identityCheck', $this->clinic)->getStatusCode());
        self::assertSame(403, $this->call('give', $this->clinic, ['code' => '000000'])->getStatusCode());
        self::assertFalse($this->has($this->clinic));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM audit_log WHERE action = 'role.permission_given'"));

        $given = $this->data($this->call('give', $this->clinic, ['code' => FixedCodeGate::CODE]));
        self::assertTrue($given['permissions'][0]['has']);
        self::assertTrue($this->checker()->hasPermissionForProfile($this->mona, self::NOTES, self::NORTH));
        self::assertFalse($this->checker()->hasPermissionForProfile($this->adam, self::NOTES, self::NORTH), 'the giver gets nothing');

        $entry = $this->entry();
        self::assertSame([$this->adam, 'role', $this->clinic, self::NORTH], [(int) $entry['actor_user_id'], $entry['target_type'], (int) $entry['target_id'], (int) $entry['tenant_id']]);
        self::assertNotEmpty($entry['created_at']);
        self::assertEquals(
            ['role' => 'clinic', 'permission' => self::NOTES, 'giver_held_it' => false, 'givers_own_role' => false, 'identity_check' => 'totp'],
            json_decode((string) $entry['metadata'], true)
        );
    }

    public function testTheirOwnRoleIsSaidBeforeAndRecorded(): void
    {
        self::assertTrue($this->data($this->call('show', $this->runs))['yours']);
        // Also when their role inherits from it.
        $base = $this->role('base', self::NORTH, []);
        $this->pdo->exec("UPDATE roles SET parent_id = {$base} WHERE id = {$this->runs}");
        RoleChecker::clearCache();
        self::assertTrue($this->data($this->call('show', $base))['yours']);

        $this->call('identityCheck', $base);
        self::assertSame(200, $this->call('give', $base, ['code' => FixedCodeGate::CODE])->getStatusCode());
        $metadata = json_decode((string) $this->entry()['metadata'], true);
        self::assertTrue($metadata['givers_own_role']);
        self::assertFalse($metadata['giver_held_it']);
    }

    public function testNoEntryInTheAuditLogMeansNoPermission(): void
    {
        $this->call('identityCheck', $this->clinic);
        $this->pdo->exec('ALTER TABLE audit_log RENAME TO audit_log_gone');
        self::assertSame(500, $this->call('give', $this->clinic, ['code' => FixedCodeGate::CODE])->getStatusCode());
        $this->pdo->exec('ALTER TABLE audit_log_gone RENAME TO audit_log');
        self::assertFalse($this->has($this->clinic));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function notPeople(): iterable
    {
        yield 'a connected app' => [['type' => 'mcp'], ''];
        yield 'an agent' => [['principal_kind' => McpPrincipal::KIND_AGENT], ''];
        yield 'an agent by the request' => [[], 'agent'];
        yield 'a call made for an app' => [[], 'scope'];
        yield 'an API key' => [['type' => 'api_key'], ''];
        yield 'an API key in use' => [[], 'key'];
        yield 'a plugin screen\'s token' => [['type' => 'plugin_frame'], ''];
    }

    /** @param array<string, mixed> $claims */
    #[DataProvider('notPeople')]
    public function testOnlyASignedInPerson(array $claims, string $how): void
    {
        // Started by the person: the code alone must not be enough for an app.
        $handler = $this->handler();
        $handler->identityCheck($this->request(['permission' => self::NOTES]), ['id' => (string) $this->clinic]);
        if ($how === 'key') {
            ActiveApiKey::set(new ActiveApiKey(1, self::NORTH, $this->adam, 'personal', 'k', ['roles' => 'write', 'settings' => 'write'], null));
        }
        foreach (['show', 'identityCheck', 'give', 'peopleIdentityCheck', 'addPeople'] as $method) {
            $request = $this->request(['permission' => self::NOTES, 'code' => FixedCodeGate::CODE], $this->adam, $claims);
            if ($how === 'agent') {
                $request->setAttribute(Request::ATTR_ACTOR_KIND, Request::ACTOR_AGENT);
            }
            $ask = fn (): Response => $handler->{$method}($request, ['id' => (string) $this->clinic]);
            $response = $how === 'scope' ? McpCallerScope::runAs((object) ['profile_id' => $this->adam], $ask) : $ask();
            self::assertSame([403, 'person_only'], [$response->getStatusCode(), $this->details($response)['code'] ?? null], $method);
        }
        self::assertFalse($this->has($this->clinic));
    }

    public function testOnlySomebodyWhoMayChangeRolesAndSettings(): void
    {
        self::assertSame(403, $this->call('give', $this->clinic, ['code' => FixedCodeGate::CODE], $this->mona)->getStatusCode());
        $half = $this->profile('half', $this->role('half', self::NORTH, ['roles:manage']));
        self::assertSame(403, $this->call('show', $this->clinic, [], $half)->getStatusCode());
        $otherHalf = $this->profile('other', $this->role('other', self::NORTH, ['settings:write']));
        self::assertSame(403, $this->call('identityCheck', $this->clinic, [], $otherHalf)->getStatusCode());
    }

    public function testOnlyInTheirOwnWorkspaceAndItsOwnRoles(): void
    {
        $elsewhere = $this->role('clinic', self::SOUTH, []);
        self::assertSame(404, $this->call('give', $elsewhere, ['code' => FixedCodeGate::CODE])->getStatusCode());
        $shared = $this->int("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        self::assertSame(404, $this->call('identityCheck', $shared)->getStatusCode(), 'a role all workspaces share');

        TenantContext::reset();
        TenantContext::setTenantId(self::SOUTH);
        self::assertSame(403, $this->call('give', $elsewhere, ['code' => FixedCodeGate::CODE])->getStatusCode(), 'a workspace they are not in');
    }

    public function testNeverAnyOtherPermission(): void
    {
        foreach (['users:delete', 'billing:pay', 'chat:moderate', '', null] as $other) {
            self::assertSame(403, $this->call('identityCheck', $this->clinic, ['permission' => $other])->getStatusCode(), (string) $other);
            self::assertSame(403, $this->call('give', $this->clinic, ['permission' => $other, 'code' => FixedCodeGate::CODE])->getStatusCode(), (string) $other);
        }
    }

    public function testNeverARoleForPeopleWhoDoNotWorkHere(): void
    {
        $learner = $this->role('learner', self::NORTH, []);
        $this->pdo->exec("UPDATE roles SET private_set_by = 'admin', parent_id = {$this->clinic} WHERE id = {$learner}");
        self::assertTrue($this->data($this->call('show', $this->clinic))['private']);
        foreach ([$learner, $this->clinic] as $role) {
            self::assertSame('private_role', $this->details($this->call('identityCheck', $role))['code'] ?? null);
            self::assertSame(409, $this->call('give', $role, ['code' => FixedCodeGate::CODE])->getStatusCode());
        }
    }

    /** The ordinary ways to change a role, an import's among them, keep "only what you hold". */
    public function testEveryOtherWayStaysClosed(): void
    {
        $roles = $this->roles();
        $body = ['permissions' => [self::NOTES]];
        foreach ([
            'grant' => $roles->grantPermissions($this->request($body), ['id' => (string) $this->clinic]),
            'edit' => $roles->update($this->request($body), ['id' => (string) $this->clinic]),
            'create' => $roles->create($this->request(['name' => 'new', 'description' => 'new'] + $body)),
        ] as $how => $response) {
            self::assertSame([403, 'exceeds_your_access'], [$response->getStatusCode(), $this->details($response)['reason'] ?? null], $how);
        }
        self::assertSame([self::NOTES], (new RoleGrantGuard($this->checker()))->notHeld($this->adam, self::NORTH, [self::NOTES]));

        // Taking it away needs nothing special.
        $this->call('identityCheck', $this->clinic);
        $this->call('give', $this->clinic, ['code' => FixedCodeGate::CODE]);
        self::assertSame(200, $roles->revokePermissions($this->request($body), ['id' => (string) $this->clinic])->getStatusCode());
        self::assertFalse($this->has($this->clinic));
    }

    // ── No private role ever has it, whichever comes first ───────────────────

    public function testARoleThatHasItCannotBeMadePrivate(): void
    {
        $this->allow($this->clinic);
        self::assertFalse($this->mayBePrivate($this->clinic));
        $this->assertRefused($this->edit($this->clinic, ['private' => true]));
        self::assertNull($this->privateMark($this->clinic));
        // Any other change still works, and so does taking it away in the same save.
        self::assertSame(200, $this->edit($this->clinic, ['description' => 'Doctors'])->getStatusCode());
        self::assertSame(200, $this->edit($this->clinic, ['private' => true, 'permissions' => []])->getStatusCode());
        self::assertSame('admin', $this->privateMark($this->clinic));
        self::assertTrue($this->mayBePrivate($this->clinic));
    }

    public function testNorOneThatInheritsIt(): void
    {
        $night = $this->role('night shift', self::NORTH, []);
        $this->pdo->exec("UPDATE roles SET parent_id = {$this->clinic} WHERE id = {$night}");
        self::assertTrue($this->mayBePrivate($night));
        $this->allow($this->clinic);
        self::assertFalse($this->mayBePrivate($night));
        $this->assertRefused($this->edit($night, ['private' => true]));
    }

    /** Somebody who holds it may tick it for a role, but not for a private one or its base. */
    public function testTheOrdinaryTickRefusesPrivateRolesToo(): void
    {
        $this->allow($this->runs);
        $learner = $this->role('learner', self::NORTH, []);
        $this->pdo->exec("UPDATE roles SET private_set_by = 'admin', parent_id = {$this->clinic} WHERE id = {$learner}");
        $body = ['permissions' => [self::NOTES]];
        foreach ([$learner, $this->clinic] as $role) {
            $this->assertRefused($this->roles()->grantPermissions($this->request($body), ['id' => (string) $role]));
            $this->assertRefused($this->edit($role, $body));
            self::assertFalse($this->has($role));
        }
        $this->assertRefused($this->roles()->create($this->request(['name' => 'new', 'description' => 'new', 'private' => true] + $body)));
        // An ordinary role is fine.
        self::assertSame(200, $this->edit($this->role('nurses', self::NORTH, []), $body)->getStatusCode());
    }

    public function testAPluginsPrivateRoleNeverBuildsOnItNorGetsIt(): void
    {
        $this->allow($this->clinic);
        $plugin = new class implements PluginInterface, PluginRolesInterface, CorePermissionRequestsInterface {
            public bool $private = true;

            public function getName(): string
            {
                return 'Learnco';
            }

            public function getVersion(): string
            {
                return '1.0.0';
            }

            public function getRoutes(): array
            {
                return [];
            }

            public function getPermissions(): array
            {
                return [];
            }

            public function getHooks(): array
            {
                return [];
            }

            public function getMigrations(): array
            {
                return [];
            }

            public function getRoles(): array
            {
                return ['learner' => ['parent' => 'clinic', 'private' => $this->private], 'coach' => ['parent' => 'clinic']];
            }

            public function getRolePermissions(): array
            {
                return [];
            }

            public function getCorePermissionRequests(): array
            {
                return ['learner' => ['calendar:visit_notes']];
            }
        };
        (new PluginRoleSeeder($this->pdo))->seed($plugin, self::NORTH);
        $id = fn (string $name): int => $this->int("SELECT id FROM roles WHERE name = '{$name}' AND tenant_id = " . self::NORTH);
        $learner = $id('learner');
        self::assertSame('plugin', $this->privateMark($learner));
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM roles WHERE id = {$learner} AND parent_id IS NOT NULL"));
        self::assertSame($this->clinic, $this->int('SELECT parent_id FROM roles WHERE id = ' . $id('coach')));

        try {
            (new PluginCoreGrants($this->pdo))->approve($plugin, 'learner', self::NORTH, null);
            self::fail('approved for a private role');
        } catch (\DomainException) {
            self::assertFalse($this->has($learner));
        }

        // Declared private only later, when the role has it already.
        $plugin->private = false;
        (new PluginRoleSeeder($this->pdo))->seed($plugin, self::NORTH);
        self::assertNull($this->privateMark($learner));
        (new PluginCoreGrants($this->pdo))->approve($plugin, 'learner', self::NORTH, null);
        $plugin->private = true;
        (new PluginRoleSeeder($this->pdo))->seed($plugin, self::NORTH);
        self::assertNull($this->privateMark($learner));
    }

    // ── People in a role that has it (WHIT-1780) ─────────────────────────────

    public function testPeopleArePutInTheRoleWithACodeForExactlyThem(): void
    {
        $role = $this->reads();
        $omar = $this->profile('omar', $this->clinic);
        $two = ['profile_ids' => [$this->mona, $omar]];

        // The ordinary ways stay closed.
        $users = new UsersApiHandler($this->pdo, $this->hooks, null, new RoleGrantGuard($this->checker()));
        self::assertSame(403, $users->addMembership($this->request(['role_id' => $role]), ['id' => (string) $this->mona])->getStatusCode());
        self::assertSame(403, $users->update($this->request(['role_id' => $role]), ['id' => (string) $this->mona])->getStatusCode());

        self::assertSame(403, $this->call('addPeople', $role, $two)->getStatusCode(), 'no code');
        self::assertSame(200, $this->call('peopleIdentityCheck', $role, ['profile_ids' => [$this->mona]])->getStatusCode());
        self::assertSame(403, $this->call('addPeople', $role, $two + ['code' => FixedCodeGate::CODE])->getStatusCode(), 'a code for one of them');
        self::assertSame(403, $this->call('addPeople', $role, ['profile_ids' => [$this->adam], 'code' => FixedCodeGate::CODE])->getStatusCode(), 'a code for somebody else');
        self::assertFalse($this->reader($this->mona));

        self::assertSame(200, $this->call('peopleIdentityCheck', $role, $two)->getStatusCode());
        self::assertSame(['added' => 2, 'invited' => null, 'delivery' => null, 'link' => null], $this->data($this->call('addPeople', $role, $two + ['code' => FixedCodeGate::CODE])));
        self::assertTrue($this->reader($this->mona) && $this->reader($omar));
        self::assertSame($this->clinic, $this->int("SELECT role_id FROM memberships WHERE profile_id = {$omar} AND is_primary"), 'they keep the role they had');
        self::assertSame(
            [[$this->mona, 'mona', false, false], [$omar, 'omar', false, false]],
            array_map(static fn (array $m): array => [$m['profile_id'], $m['person'], $m['adder_held_it'], $m['themselves']], $this->added())
        );
    }

    public function testThemselvesTooWithACodeAndSaidInTheEntry(): void
    {
        $role = $this->reads();
        $this->call('peopleIdentityCheck', $role, ['profile_ids' => [$this->adam]]);
        self::assertSame(200, $this->call('addPeople', $role, ['profile_ids' => [$this->adam], 'code' => FixedCodeGate::CODE])->getStatusCode());
        self::assertTrue($this->added()[0]['themselves']);
    }

    public function testAnInvitedAddressWithACodeForThatAddress(): void
    {
        $role = $this->reads();
        self::assertSame(403, $this->invitations(new RoleGrantGuard($this->checker()))->create($this->request(['email' => 'dr@example.test', 'role_id' => $role]))->getStatusCode());
        $this->call('peopleIdentityCheck', $role, ['email' => 'dr@example.test']);
        self::assertSame(403, $this->call('addPeople', $role, ['email' => 'other@example.test', 'code' => FixedCodeGate::CODE])->getStatusCode());
        self::assertSame(0, $this->int('SELECT COUNT(*) FROM invitations'));
        self::assertSame(200, $this->call('addPeople', $role, ['email' => 'DR@example.test', 'code' => FixedCodeGate::CODE])->getStatusCode());
        self::assertSame($role, $this->int("SELECT role_id FROM invitations WHERE email = 'dr@example.test'"));
        self::assertSame(['dr@example.test'], array_column($this->added(), 'invited'));
    }

    public function testNobodyIsAddedWhenOneCannotBeOrTheEntryIsNotWritten(): void
    {
        $role = $this->reads();
        $customer = $this->profile('customer', $this->clinic);
        $this->pdo->exec("UPDATE memberships SET kind = 'customer' WHERE profile_id = {$customer}");
        $learner = $this->role('learner', self::NORTH, []);
        $this->pdo->exec("UPDATE roles SET private_set_by = 'admin' WHERE id = {$learner}");
        $private = $this->profile('private', $learner);
        foreach ([$customer, $private, 99999] as $not) {
            $refused = $this->call('peopleIdentityCheck', $role, ['profile_ids' => [$this->mona, $not]]);
            self::assertSame([422, 'not_staff'], [$refused->getStatusCode(), $this->details($refused)['code'] ?? null]);
        }
        foreach ([[], ['profile_ids' => []], ['profile_ids' => ['1']], ['email' => 'no'], ['email' => 'a@example.test', 'profile_ids' => [$this->mona]]] as $body) {
            self::assertSame(422, $this->call('peopleIdentityCheck', $role, $body)->getStatusCode());
        }

        $mona = ['profile_ids' => [$this->mona]];
        $this->call('peopleIdentityCheck', $role, $mona);
        $this->pdo->exec('ALTER TABLE audit_log RENAME TO audit_log_gone');
        self::assertSame(500, $this->call('addPeople', $role, $mona + ['code' => FixedCodeGate::CODE])->getStatusCode());
        $this->pdo->exec('ALTER TABLE audit_log_gone RENAME TO audit_log');
        self::assertFalse($this->reader($this->mona));
    }

    public function testOnlyWhenItIsTheOnlyThingTheyDoNotHold(): void
    {
        $mona = ['profile_ids' => [$this->mona]];
        self::assertSame('not_needed', $this->details($this->call('peopleIdentityCheck', $this->clinic, $mona))['code'] ?? null);

        $more = $this->role('more', self::NORTH, ['users:delete']);
        $this->allow($more);
        $refused = $this->call('peopleIdentityCheck', $more, $mona);
        self::assertSame([403, ['users:delete']], [$refused->getStatusCode(), $this->details($refused)['permissions'] ?? null]);

        // Without users:write, or without settings:write, nobody.
        $role = $this->reads();
        $this->pdo->exec("DELETE FROM role_permissions WHERE role_id = {$this->runs} AND permission_id = (SELECT id FROM permissions WHERE name = 'users:write')");
        RoleChecker::clearCache();
        self::assertSame(403, $this->call('peopleIdentityCheck', $role, $mona)->getStatusCode());
    }

    public function testTheInvitationEmailLeavesOnlyAfterEverythingIsSaved(): void
    {
        $role = $this->reads();
        $dr = ['email' => 'dr@example.test'];
        $this->call('peopleIdentityCheck', $role, $dr);
        // The last thing written fails: nothing is kept, and nobody gets a link.
        $this->pdo->exec('ALTER TABLE audit_log RENAME TO audit_log_gone');
        self::assertSame(500, $this->call('addPeople', $role, $dr + ['code' => FixedCodeGate::CODE])->getStatusCode());
        self::assertSame([0, []], [$this->int('SELECT COUNT(*) FROM invitations'), $this->mails]);
        $this->pdo->exec('ALTER TABLE audit_log_gone RENAME TO audit_log');

        $this->call('peopleIdentityCheck', $role, $dr);
        self::assertSame(['added' => 0, 'invited' => 'dr@example.test', 'delivery' => 'sent', 'link' => null], $this->data($this->call('addPeople', $role, $dr + ['code' => FixedCodeGate::CODE])));
        self::assertSame([['dr@example.test', false]], $this->mails, 'sent once, with no transaction open');
    }

    /** @return iterable<string, array{0: string}> */
    public static function whatEndsAnInvitation(): iterable
    {
        yield 'the role no longer opens them' => ["DELETE FROM role_permissions WHERE role_id = {role} AND permission_id = (SELECT id FROM permissions WHERE name = 'calendar:visit_notes')"];
        yield 'the role gives something more' => ["INSERT INTO role_permissions (role_id, permission_id) SELECT {role}, id FROM permissions WHERE name = 'users:delete'"];
        yield 'the inviter may not change settings' => ["DELETE FROM role_permissions WHERE role_id = {runs} AND permission_id = (SELECT id FROM permissions WHERE name = 'settings:write')"];
        yield 'the inviter may not change people' => ["DELETE FROM role_permissions WHERE role_id = {runs} AND permission_id = (SELECT id FROM permissions WHERE name = 'users:write')"];
        yield 'the inviter left' => ["UPDATE memberships SET status = 'suspended' WHERE profile_id = {adam}"];
        yield 'the inviter is switched off' => ["UPDATE profiles SET status = 'inactive' WHERE id = {adam}"];
    }

    #[DataProvider('whatEndsAnInvitation')]
    public function testAnInvitationIsRefusedOnceItCouldNotBeSentAnyMore(string $change): void
    {
        $role = $this->reads();
        $this->call('peopleIdentityCheck', $role, ['email' => 'dr@example.test']);
        $this->call('addPeople', $role, ['email' => 'dr@example.test', 'code' => FixedCodeGate::CODE]);
        $token = $this->tokenOf('dr@example.test');
        self::assertNotNull($this->service()->preview($token));

        $this->pdo->exec(strtr($change, ['{role}' => (string) $role, '{runs}' => (string) $this->runs, '{adam}' => (string) $this->adam]));
        RoleChecker::clearCache();
        self::assertNull($this->service()->preview($token));
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service()->accept($token, 'hash')['result']);
        self::assertSame(0, $this->int("SELECT COUNT(*) FROM profile_emails WHERE email = 'dr@example.test'"));
    }

    public function testAnInvitationThatStillHoldsIsAccepted(): void
    {
        $role = $this->reads();
        $this->call('peopleIdentityCheck', $role, ['email' => 'dr@example.test']);
        $this->call('addPeople', $role, ['email' => 'dr@example.test', 'code' => FixedCodeGate::CODE]);
        $joined = $this->service()->accept($this->tokenOf('dr@example.test'), 'hash');
        self::assertSame(InvitationService::ACCEPT_JOINED, $joined['result']);
        self::assertTrue($this->reader((int) $joined['profile_id']));
    }

    public function testAnOrdinaryInvitationDoesNotBecomeAWayIn(): void
    {
        $role = $this->role('doctors', self::NORTH, ['calendar:read']);
        self::assertSame(201, $this->invitations(new RoleGrantGuard($this->checker()))->create($this->request(['email' => 'dr@example.test', 'role_id' => $role]))->getStatusCode());
        $token = $this->tokenOf('dr@example.test');
        self::assertNotNull($this->service()->preview($token));
        $this->allow($role);
        RoleChecker::clearCache();
        self::assertSame(InvitationService::ACCEPT_INVALID, $this->service()->accept($token, 'hash')['result']);
    }

    public function testTheRoleCanBeTakenAwayWithoutACodeAndNothingElseOfThePersonChanged(): void
    {
        $role = $this->reads();
        $this->call('peopleIdentityCheck', $role, ['profile_ids' => [$this->mona]]);
        $this->call('addPeople', $role, ['profile_ids' => [$this->mona], 'code' => FixedCodeGate::CODE]);
        self::assertTrue($this->reader($this->mona));
        $users = $this->users();
        $mona = ['id' => (string) $this->mona];
        foreach ([['email' => 'new@example.test'], ['password' => 'A-long-Passw0rd!'], ['accountStatus' => 'inactive'], ['role_id' => $this->runs]] as $change) {
            self::assertSame(403, $users->update($this->request($change), $mona)->getStatusCode(), (string) json_encode($change));
        }

        $extra = $mona + ['membershipId' => (string) $this->int("SELECT id FROM memberships WHERE profile_id = {$this->mona} AND role_id = {$role}")];
        $byAgent = $this->request([], claims: ['principal_kind' => 'ai-agent']);
        self::assertSame(403, $users->removeMembership($byAgent, $extra)->getStatusCode());
        self::assertSame(200, $users->removeMembership($this->request([]), $extra)->getStatusCode());
        self::assertFalse($this->reader($this->mona));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM audit_log WHERE action = 'user.membership.removed' AND target_id = {$this->mona}"));
    }

    public function testSomebodyInvitedIntoTheRoleIsMovedToAnotherOne(): void
    {
        $role = $this->reads();
        $this->pdo->exec("UPDATE memberships SET role_id = {$role} WHERE profile_id = {$this->mona}");
        RoleChecker::clearCache();
        $mona = ['id' => (string) $this->mona];
        $users = $this->users();
        self::assertSame(403, $users->update($this->request(['role_id' => $this->clinic, 'email' => 'new@example.test']), $mona)->getStatusCode());
        self::assertTrue($this->reader($this->mona));
        self::assertSame(200, $users->update($this->request(['role_id' => $this->clinic]), $mona)->getStatusCode());
        self::assertFalse($this->reader($this->mona));
        self::assertSame(1, $this->int("SELECT COUNT(*) FROM audit_log WHERE action = 'user.updated' AND target_id = {$this->mona}"));
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @var list<array{0: string, 1: bool}> each email sent, and whether a transaction was open */
    private array $mails = [];

    private function service(): InvitationService
    {
        $service = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
        $service->useRoles($this->checker());

        return $service;
    }

    private function users(): UsersApiHandler
    {
        (new AuditLogger($this->pdo, new NullLogger()))->subscribe($this->hooks);

        return new UsersApiHandler($this->pdo, $this->hooks, null, new RoleGrantGuard($this->checker()));
    }

    /** A link to the invitation, as its email carries it. */
    private function tokenOf(string $email): string
    {
        $again = $this->service()->resend($this->int("SELECT id FROM invitations WHERE email = '{$email}' AND status = 'pending'"), self::NORTH);
        self::assertNotNull($again);

        return $again['token'];
    }

    private ?GivenPermissionsApiHandler $made = null;

    private function roles(): RolesApiHandler
    {
        return new RolesApiHandler($this->pdo, $this->hooks, grantGuard: new RoleGrantGuard($this->checker()));
    }

    /** @param array<string, mixed> $body */
    private function edit(int $role, array $body): Response
    {
        return $this->roles()->update($this->request($body), ['id' => (string) $role]);
    }

    private function allow(int $role): void
    {
        $this->call('identityCheck', $role);
        self::assertSame(200, $this->call('give', $role, ['code' => FixedCodeGate::CODE])->getStatusCode());
    }

    /** A role that reads visit records, and nothing more than the administrator holds. */
    private function reads(): int
    {
        $role = $this->role('doctors', self::NORTH, ['calendar:read']);
        $this->allow($role);

        return $role;
    }

    private function reader(int $profileId): bool
    {
        RoleChecker::clearCache();

        return $this->checker()->hasPermissionForProfile($profileId, self::NOTES, self::NORTH);
    }

    /** @return list<array<string, mixed>> */
    private function added(): array
    {
        $stmt = $this->pdo->query("SELECT metadata FROM audit_log WHERE action = 'role.visit_records_person_added' ORDER BY id");

        $entries = [];
        foreach ($stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_COLUMN) as $metadata) {
            $entries[] = json_decode((string) $metadata, true);
        }

        return $entries;
    }

    private function invitations(RoleGrantGuard $guard): InvitationsApiHandler
    {
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setGlobal(SettingsRegistry::MAIL_EVENT_INVITATION, 'true');
        $mailer = new class (function (string $to): void {
            $this->mails[] = [$to, $this->pdo->inTransaction()];
        }) implements Mailer {
            /** @param \Closure(string): void $sent */
            public function __construct(private readonly \Closure $sent)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sent)($toEmail);
            }
        };
        $handler = new InvitationsApiHandler($this->pdo, new InvitationService($this->pdo, new ProfileProvisioner($this->pdo)), $this->checker(), new AuditLogger($this->pdo, new NullLogger()), new ArraySharedStore(), $settings, new InvitationMailer(new BrandedEmailSender($mailer, new EmailLayout(), $settings), 'https://app.test/accept', $this->pdo));
        $handler->useGrantGuard($guard);

        return $handler;
    }

    private function assertRefused(Response $response): void
    {
        self::assertSame([409, 'private_role'], [$response->getStatusCode(), $this->details($response)['code'] ?? null], $response->getBody());
    }

    private function mayBePrivate(int $role): bool
    {
        return $this->data($this->roles()->get($this->request([]), ['id' => (string) $role]))['mayBePrivate'];
    }

    private function privateMark(int $role): ?string
    {
        $stmt = $this->pdo->query("SELECT private_set_by FROM roles WHERE id = {$role}");
        $mark = $stmt === false ? null : $stmt->fetchColumn();

        return is_string($mark) ? $mark : null;
    }

    private function checker(): RoleChecker
    {
        $pdo = $this->pdo;

        return new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), new PermissionRegistry());
    }

    private function handler(): GivenPermissionsApiHandler
    {
        if ($this->made !== null) {
            return $this->made;
        }
        $checker = $this->checker();
        $confirmed = (new RoleGrantGuard($checker))->afterConfirming();
        $this->made = new GivenPermissionsApiHandler($this->pdo, $checker, new RoleGrantGuard($checker), $this->hooks, new AuditLogger($this->pdo, new NullLogger()), FixedCodeGate::make($this->pdo));
        $this->made->usePeople(new UsersApiHandler($this->pdo, $this->hooks, null, $confirmed), $this->invitations($confirmed));

        return $this->made;
    }

    /** @param array<string, mixed> $body */
    private function call(string $method, int $role, array $body = [], ?int $who = null): Response
    {
        return $this->handler()->{$method}($this->request($body + ['permission' => self::NOTES], $who), ['id' => (string) $role]);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $claims
     */
    private function request(array $body, ?int $who = null, array $claims = []): Request
    {
        $request = new Request('POST', '/api/roles/1/given-permissions', [], (string) json_encode($body));
        $request->user = (object) ($claims + ['type' => 'access', 'profile_id' => $who ?? $this->adam]);

        return $request;
    }

    /** @return array<string, mixed> */
    private function data(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }

    /** @return array<string, mixed> */
    private function details(Response $response): array
    {
        return json_decode($response->getBody(), true)['details'] ?? [];
    }

    /** @return array<string, mixed> */
    private function entry(): array
    {
        $stmt = $this->pdo->query("SELECT * FROM audit_log WHERE action = 'role.permission_given'");
        $rows = $stmt === false ? [] : $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function has(int $role): bool
    {
        return $this->int("SELECT COUNT(*) FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = {$role} AND p.name = '" . self::NOTES . "'") === 1;
    }

    private function int(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    /** @param list<string> $permissions */
    private function role(string $name, int $tenantId, array $permissions): int
    {
        $this->pdo->prepare('INSERT INTO roles (tenant_id, name, description) VALUES (?, ?, ?)')->execute([$tenantId, $name, $name]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($permissions as $permission) {
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id) SELECT ?, id FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }

        return $id;
    }

    private function profile(string $name, int $roleId): int
    {
        $this->pdo->prepare("INSERT INTO profiles (display_name, password_hash, created_at) VALUES (?, 'x', NOW())")->execute([$name]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary) VALUES (?, ?, ?, 'active', true)")->execute([$id, self::NORTH, $roleId]);

        return $id;
    }
}
