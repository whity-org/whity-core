<?php

declare(strict_types=1);

namespace Tests\Security;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AccountingInvoicesApiHandler;
use Whity\Api\InvitationsApiHandler;
use Whity\Api\OusApiHandler;
use Whity\Api\UsersApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Document\SavedBlock\SavedBlockExpander;
use Whity\Core\Document\SavedBlock\SavedBlockRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Database\SequenceCounters;

/**
 * Security regression tests for #2513, #2514, #2531, #2550, and #2577.
 */
final class AccessControlRegressionRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    /** #2513 & #2514: OU re-parenting, creation under privileged parent, and OU placement cannot escalate privileges. */
    public function testOuReparentingAndPlacementRefuseUnheldPermissions(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Acme', 'acme')");

        $mgrPerms = ['users:read', 'users:write', 'ous:read', 'ous:write', 'ous:assign', 'roles:read', 'invitations:create'];
        $adminRole = $this->seedRole('exec-admin', 1, array_merge($mgrPerms, ['settings:write', 'audit:read']));
        $mgrRole = $this->seedRole('manager', 1, $mgrPerms);
        $helperRole = $this->seedRole('helper', 1, ['users:read']);

        $admin = $this->seedMember(10, 'admin-user', $adminRole);
        $manager = $this->seedMember(11, 'manager', $mgrRole);
        $memberA = $this->seedMember(12, 'member-a', $helperRole);
        $memberB = $this->seedMember(13, 'member-b', $helperRole);

        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES (50, 1, NULL, 'Exec', 'exec', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES (51, 1, NULL, 'Staff', 'staff', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO organizational_units (id, tenant_id, parent_id, name, slug, created_at) VALUES (52, 1, NULL, 'General', 'general', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO ou_role_assignments (tenant_id, ou_id, role_id, created_at) VALUES (1, 50, {$adminRole}, CURRENT_TIMESTAMP)");
        $this->pdo->exec("UPDATE memberships SET ou_id = 51 WHERE profile_id = {$memberB} AND tenant_id = 1");
        SchemaFromMigrations::syncSequences($this->pdo);

        $database = Database::withFactory(fn (): PDO => $this->pdo);
        $database->setMaxLifetimeSeconds(86400);
        $database->setPingIntervalSeconds(86400);
        $database->forceConnect();
        $checker = new RoleChecker($database, new PermissionRegistry());
        $guard = new RoleGrantGuard($checker);
        $usersHandler = new UsersApiHandler($this->pdo, new HookManager(), null, $guard);
        $ousHandler = new OusApiHandler($this->pdo, new HookManager(), $guard);
        $invitesHandler = new InvitationsApiHandler(
            $this->pdo,
            new InvitationService($this->pdo, new ProfileProvisioner($this->pdo)),
            $checker,
            new AuditLogger($this->pdo),
            new DatabaseSharedStore($this->pdo),
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
        );

        TenantContext::setTenantId(1);

        // #2514: Manager cannot move memberA into Exec OU (50)
        $moveRes = $usersHandler->update($this->jsonReq('PATCH', "/api/users/{$memberA}", ['ou_id' => 50], $manager), ['id' => (string) $memberA]);
        self::assertSame(403, $moveRes->getStatusCode());
        RoleChecker::clearCache();
        self::assertFalse($checker->hasPermissionForProfile($memberA, 'settings:write', 1));

        // #2514: Manager cannot create a user directly in Exec OU (50)
        $createRes = $usersHandler->create($this->jsonReq('POST', '/api/users', [
            'email' => 'newbie@acme.test',
            'password' => 'StrongPass!987654',
            'role_id' => $helperRole,
            'ou_id' => 50,
        ], $manager));
        self::assertSame(403, $createRes->getStatusCode());

        // #2514: Manager cannot invite a user into Exec OU (50)
        $inviteRes = $invitesHandler->create($this->jsonReq('POST', '/api/invitations', [
            'email' => 'invitee@acme.test',
            'role_id' => $helperRole,
            'ou_id' => 50,
        ], $manager));
        self::assertSame(403, $inviteRes->getStatusCode());

        // #2513: Manager cannot re-parent Staff OU (51) under Exec OU (50)
        $reparentRes = $ousHandler->update($this->jsonReq('PUT', '/api/ous/51', ['parent_id' => 50], $manager), ['id' => '51']);
        self::assertSame(403, $reparentRes->getStatusCode());
        RoleChecker::clearCache();
        self::assertFalse($checker->hasPermissionForProfile($memberB, 'settings:write', 1));

        // #2513: Manager cannot create a new child OU under Exec OU (50)
        $createOuRes = $ousHandler->create($this->jsonReq('POST', '/api/ous', [
            'name' => 'Sub-Exec',
            'parent_id' => 50,
        ], $manager));
        self::assertSame(403, $createOuRes->getStatusCode());

        // Positive checks: Manager CAN place into non-privileged OU (52), and Admin CAN re-parent under Exec OU (50)
        $okMove = $usersHandler->update($this->jsonReq('PATCH', "/api/users/{$memberA}", ['ou_id' => 52], $manager), ['id' => (string) $memberA]);
        self::assertSame(200, $okMove->getStatusCode());

        $okReparent = $ousHandler->update($this->jsonReq('PUT', '/api/ous/51', ['parent_id' => 50], $admin), ['id' => '51']);
        self::assertSame(200, $okReparent->getStatusCode());
    }

    /** #2550: GET /api/accounting/invoices must never return supplier bills (kind=purchase). */
    public function testInvoicesEndpointRejectsPurchaseKindAndOmitsBills(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Bakery', 'bakery')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (11, 'Amro', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Cafe', true, false), (42, 1, 'Supplier', false, true)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $db = new AccountingDb($this->pdo);
        $hooks = new HookManager();
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $periods = new Periods($db, $books, $hooks);
        $ledger = new Ledger($db, $books, $periods, new SequenceCounters($this->pdo), $hooks);
        $taxes = new Taxes($db, $books);
        $invDb = new InventoryDb($this->pdo);
        $invWs = new InventoryWorkspace($invDb);
        $units = new UnitCatalog($invDb, $invWs);
        $items = new ItemService($invDb, $invWs, $units, static fn (int $t): string => 'JOD', null, $hooks);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $invoices = new Invoices(
            $db, $books, $ledger, $taxes, $items, $units, new SequenceCounters($this->pdo),
            static fn (int $t): array => $settings->effective($t), $hooks, static fn () => null,
            static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-22'),
        );

        $invoices->create(1, 11, [
            'kind' => 'sale',
            'contact_id' => 41,
            'lines' => [['description' => 'Cake', 'quantity' => '1', 'unit_price_minor' => 5000, 'tax_category' => 'exempt', 'account_code' => '4100']],
        ]);
        $invoices->create(1, 11, [
            'kind' => 'purchase',
            'contact_id' => 42,
            'supplier_number' => 'SUP-SECRET-99',
            'lines' => [['description' => 'Flour', 'quantity' => '1', 'unit_price_minor' => 50000, 'tax_category' => 'exempt', 'account_code' => '5100']],
        ]);

        TenantContext::setTenantId(1);
        $handler = new AccountingInvoicesApiHandler($invoices, $taxes, $settings, new BranchAccess($this->pdo, static fn (): array => [null]));

        // Explicit ?kind=purchase is rejected with 422
        $reqPurchase = new Request('GET', '/api/accounting/invoices?kind=purchase');
        $reqPurchase->user = (object) ['profile_id' => 11, 'user_id' => 11, 'tenant_id' => 1];
        self::assertSame(422, $handler->list($reqPurchase)->getStatusCode());

        // Unfiltered list returns only the sales invoice, never the purchase bill
        $reqAll = new Request('GET', '/api/accounting/invoices');
        $reqAll->user = (object) ['profile_id' => 11, 'user_id' => 11, 'tenant_id' => 1];
        $resAll = $handler->list($reqAll);
        self::assertSame(200, $resAll->getStatusCode());
        $data = json_decode($resAll->getBody(), true)['data'] ?? [];
        self::assertCount(1, $data);
        self::assertSame('sale', $data[0]['kind']);
    }

    /** #2577: SavedBlockExpander must not expand another user's private (sharing='me') saved block. */
    public function testSavedBlockExpanderHidesPrivateBlocksFromNonOwners(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Acme', 'acme')");
        foreach ([10 => 'Alice', 11 => 'Bob'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $repo = new SavedBlockRepository($this->pdo);
        $privateId = $repo->create(1, [
            'name' => 'Alice Private',
            'description' => '',
            'mode' => 'synced',
            'sharing' => 'me',
            'owner_profile_id' => 10,
            'blocks' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'TOP-SECRET-ALICE']]]],
        ]);
        $sharedId = $repo->create(1, [
            'name' => 'Shared Header',
            'description' => '',
            'mode' => 'synced',
            'sharing' => 'workspace',
            'owner_profile_id' => 10,
            'blocks' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'WORKSPACE-SHARED']]]],
        ]);

        $expander = new SavedBlockExpander($repo);
        $doc = [
            ['type' => 'savedBlock', 'savedBlockId' => $privateId],
            ['type' => 'savedBlock', 'savedBlockId' => $sharedId],
        ];

        // Bob (11) and anonymous (null) must NOT see Alice's private block, but DO see workspace block
        $forBob = json_encode($expander->expand(1, $doc, 'en', 11), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('TOP-SECRET-ALICE', $forBob);
        self::assertStringContainsString('WORKSPACE-SHARED', $forBob);

        $forAnon = json_encode($expander->expand(1, $doc, 'en', null), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('TOP-SECRET-ALICE', $forAnon);
        self::assertStringContainsString('WORKSPACE-SHARED', $forAnon);

        // Alice (10, owner) DOES see her own private block
        $forAlice = json_encode($expander->expand(1, $doc, 'en', 10), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('TOP-SECRET-ALICE', $forAlice);
    }

    /** #2531: Promoted 1:1 DM history cutoff must hold for 4th+ and re-added members. */
    public function testPromotedDirectChatPreservesHistoryCutoffForFourthAndReaddedMembers(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Acme', 'acme')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([10 => 'Amro', 11 => 'Awss', 12 => 'Ahmad', 13 => 'Dana'] as $id => $name) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                              VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $chat = new ChatService(new ChatRepository($this->pdo));
        $amro = ChatViewer::person(10);
        $ahmad = ChatViewer::person(12);
        $dana = ChatViewer::person(13);

        $chatId = $chat->directWithPerson(1, $amro, 11);
        $chat->post(1, $amro, $chatId, 'SECRET-1ON1-MSG');

        // 3rd member promotes DM -> group
        $ahmadMemberId = $chat->addPerson(1, $amro, $chatId, 12);
        $chat->post(1, $amro, $chatId, 'GROUP-WELCOME');

        // 4th member added later must NOT see SECRET-1ON1-MSG
        $chat->addPerson(1, $amro, $chatId, 13);
        $danaBodies = array_column($chat->messages(1, $dana, $chatId, null, null, 50), 'body');
        self::assertNotContains('SECRET-1ON1-MSG', $danaBodies);
        self::assertContains('GROUP-WELCOME', $danaBodies);

        // Removing and re-adding Ahmad must also keep SECRET-1ON1-MSG hidden
        $chat->removeMember(1, $amro, $chatId, $ahmadMemberId);
        $chat->addPerson(1, $amro, $chatId, 12);
        $ahmadBodies = array_column($chat->messages(1, $ahmad, $chatId, null, null, 50), 'body');
        self::assertNotContains('SECRET-1ON1-MSG', $ahmadBodies);
    }

    /** @param list<string> $perms */
    private function seedRole(string $name, ?int $tenantId, array $perms): int
    {
        $this->pdo->prepare('INSERT INTO roles (name, description, tenant_id, created_at) VALUES (?, ?, ?, CURRENT_TIMESTAMP)')->execute([$name, '', $tenantId]);
        $id = (int) $this->pdo->lastInsertId();
        foreach ($perms as $p) {
            $stmt = $this->pdo->query('SELECT id FROM permissions WHERE name = ' . $this->pdo->quote($p));
            $pid = $stmt !== false ? $stmt->fetchColumn() : false;
            if ($pid === false) {
                $this->pdo->prepare('INSERT INTO permissions (name, description, created_at) VALUES (?, ?, CURRENT_TIMESTAMP)')->execute([$p, '']);
                $pid = (int) $this->pdo->lastInsertId();
            }
            $this->pdo->exec("INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES ({$id}, " . (int) $pid . ', CURRENT_TIMESTAMP)');
        }

        return $id;
    }

    private function seedMember(int $id, string $name, int $roleId): int
    {
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
                          VALUES ({$id}, '{$name}@acme.test', true, true, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at)
                          VALUES ({$id}, 1, {$roleId}, 'active', 'member', CURRENT_TIMESTAMP)");

        return $id;
    }

    /** @param array<string, mixed> $body */
    private function jsonReq(string $method, string $path, array $body, int $actorId): Request
    {
        $req = new Request($method, $path, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
        $req->user = (object) ['profile_id' => $actorId, 'user_id' => $actorId, 'tenant_id' => 1];

        return $req;
    }
}
