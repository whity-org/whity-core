<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\LabelsApiHandler;
use Whity\Api\TimeLogApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\RouteTemplate\RouteTemplateRepository;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Labels\LabelResolver;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Sales\QuoteRoutes;
use Whity\Core\Sales\SalesRejectedException;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\TimeLog\TimeLog;
use Whity\Core\TimeLog\TimeLogRejectedException;
use Whity\Database\Database;

/**
 * Real-engine security regression tests for PR C:
 * - #2653 & #2670: TimeLog external_ref cross-user IDOR prevention & locked timer/entry guards
 * - #2654: TimeLogApiHandler McpCallerScope enforcement on time:read_all
 * - #2669: LabelsApiHandler McpCallerScope enforcement
 * - #2672: QuoteRoutes::issue() fails closed when configured route template is missing
 */
final class TimeLogMcpConcurrencyHardeningRealEngineTest extends TestCase
{
    private PDO $pdo;
    private int $tenantId;
    private RoleChecker $roleChecker;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->prepare("INSERT INTO tenants (name, slug) VALUES ('TimeLog Hardening', ?)")
            ->execute(['tl-' . bin2hex(random_bytes(4))]);
        $this->tenantId = (int) $this->pdo->lastInsertId();
        TenantContext::setTenantId($this->tenantId);

        $pdo = $this->pdo;
        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $this->roleChecker = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        RoleChecker::clearCache();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    public function testTimeLogExternalRefIsScopedToOwnerAndLockedTimerCannotBeStopped(): void
    {
        $roleId = $this->insertRole('member', [CorePermissions::TIME_LOG]);
        $alice = $this->insertUser('alice@tl.test', $roleId);
        $bob = $this->insertUser('bob@tl.test', $roleId);

        $log = new TimeLog(new InventoryDb($this->pdo));
        $log->ensureDefaults($this->tenantId);
        $codeStmt = $this->pdo->prepare('SELECT id FROM time_codes WHERE tenant_id = ? LIMIT 1');
        $codeStmt->execute([$this->tenantId]);
        $codeId = (int) $codeStmt->fetchColumn();

        // Alice logs an entry with external_ref 'ext-secret-1'.
        $first = $log->log($this->tenantId, $alice, [
            'work_date' => '2026-12-01',
            'minutes' => 60,
            'time_code_id' => $codeId,
            'note' => 'Alice private work',
        ], ['external_ref' => 'ext-secret-1']);
        self::assertFalse($first['repeated']);

        // Same user replaying external_ref gets idempotent replay.
        $replay = $log->log($this->tenantId, $alice, [
            'work_date' => '2026-12-01',
            'minutes' => 60,
            'time_code_id' => $codeId,
        ], ['external_ref' => 'ext-secret-1']);
        self::assertTrue($replay['repeated']);
        self::assertSame($first['entry']['id'], $replay['entry']['id']);

        // Bob trying to reuse Alice's external_ref MUST get 409 without disclosing Alice's entry (#2653).
        try {
            $log->log($this->tenantId, $bob, [
                'work_date' => '2026-12-01',
                'minutes' => 15,
                'time_code_id' => $codeId,
            ], ['external_ref' => 'ext-secret-1']);
            self::fail('Expected 409 TimeLogRejectedException on foreign external_ref');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(409, $e->status);
            self::assertStringNotContainsString('Alice private work', $e->getMessage());
        }

        // Start a timer for Alice, lock the row, and verify stop() refuses with 409 (#2670).
        $started = $log->start($this->tenantId, $alice, ['time_code_id' => $codeId, 'work_date' => '2026-12-02']);
        $this->pdo->prepare('UPDATE time_entries SET locked_at = NOW() WHERE id = ?')->execute([$started['entry']['id']]);

        try {
            $log->stop($this->tenantId, $alice);
            self::fail('Expected 409 TimeLogRejectedException when stopping a locked timer');
        } catch (TimeLogRejectedException $e) {
            self::assertSame(409, $e->status);
        }
    }

    public function testTimeLogApiHandlerEnforcesMcpCallerScopeForTimeReadAll(): void
    {
        $adminRole = $this->insertRole('tl_admin', [CorePermissions::TIME_LOG, CorePermissions::TIME_READ_ALL]);
        $alice = $this->insertUser('alice-mcp@tl.test', $adminRole);
        $bob = $this->insertUser('bob-mcp@tl.test', $adminRole);

        $log = new TimeLog(new InventoryDb($this->pdo));
        $log->ensureDefaults($this->tenantId);
        $codeStmt = $this->pdo->prepare('SELECT id FROM time_codes WHERE tenant_id = ? LIMIT 1');
        $codeStmt->execute([$this->tenantId]);
        $codeId = (int) $codeStmt->fetchColumn();
        $bobEntry = $log->log($this->tenantId, $bob, [
            'work_date' => '2026-12-01',
            'minutes' => 45,
            'time_code_id' => $codeId,
            'note' => 'Bob confidential entry',
        ]);

        $handler = new TimeLogApiHandler($log, $this->roleChecker);

        // Regular session request as Alice (holds time:read_all) CAN read Bob's entry.
        $normalReq = new Request('GET', '/api/time/entries/' . $bobEntry['entry']['id'], [], '');
        $normalReq->user = (object) ['profile_id' => $alice, 'active_tenant_id' => $this->tenantId];
        self::assertSame(200, $handler->entry($normalReq, ['id' => (string) $bobEntry['entry']['id']])->getStatusCode());

        // MCP token scoped ONLY to time:log MUST NOT see Bob's entry (#2654).
        $mcpReq = new Request('GET', '/api/time/entries/' . $bobEntry['entry']['id'], [], '');
        $mcpReq->user = (object) [
            'profile_id' => $alice,
            'active_tenant_id' => $this->tenantId,
            'type' => 'mcp',
            'scope' => [CorePermissions::TIME_LOG],
        ];
        self::assertSame(404, $handler->entry($mcpReq, ['id' => (string) $bobEntry['entry']['id']])->getStatusCode());
    }

    public function testLabelsApiHandlerEnforcesMcpCallerScope(): void
    {
        $adminRole = $this->insertRole('labels_admin', [CorePermissions::DOCUMENTS_READ, CorePermissions::CONTACTS_READ]);
        $alice = $this->insertUser('alice-labels@tl.test', $adminRole);

        $settings = new \Whity\Core\Settings\SettingsService(
            new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo),
            new \Whity\Core\Settings\TenantSettingsRepository($this->pdo)
        );
        $handler = new LabelsApiHandler(new LabelResolver($this->pdo), $this->roleChecker, $settings);

        // MCP token scoped ONLY to contacts:read MUST be denied surface=documents (#2669).
        $req = new Request(
            'POST',
            '/api/labels/resolve',
            ['Content-Type' => 'application/json'],
            (string) json_encode(['surface' => 'documents', 'profiles' => [$alice]])
        );
        $req->user = (object) [
            'profile_id' => $alice,
            'active_tenant_id' => $this->tenantId,
            'type' => 'mcp',
            'scope' => [CorePermissions::CONTACTS_READ],
        ];
        self::assertSame(403, $handler->resolve($req)->getStatusCode());
    }

    public function testQuoteRoutesFailsClosedWhenConfiguredTemplateIsMissing(): void
    {
        $templates = new RouteTemplateRepository($this->pdo);
        /** @var DocumentRouter $router */
        $router = (new \ReflectionClass(DocumentRouter::class))->newInstanceWithoutConstructor();
        $routes = new QuoteRoutes(
            $router,
            $templates,
            static fn (int $tenantId): array => [SettingsRegistry::SALES_QUOTE_ROUTE_TEMPLATE_ID => '999999']
        );

        $this->expectException(SalesRejectedException::class);
        $routes->issue($this->tenantId, 1, ['id' => 1, 'number' => 'Q-1', 'contact_name' => 'Acme']);
    }

    /** @param list<string> $permissions */
    private function insertRole(string $name, array $permissions): int
    {
        $uniqueName = $name . '_' . bin2hex(random_bytes(3));
        $this->pdo->prepare('INSERT INTO roles (tenant_id, name, description, created_at) VALUES (?, ?, ?, NOW())')
            ->execute([$this->tenantId, $uniqueName, $uniqueName]);
        $roleId = (int) $this->pdo->lastInsertId();

        foreach ($permissions as $perm) {
            $find = $this->pdo->prepare('SELECT id FROM permissions WHERE name = ?');
            $find->execute([$perm]);
            $permId = $find->fetchColumn();
            if ($permId === false) {
                $this->pdo->prepare('INSERT INTO permissions (name, created_at) VALUES (?, NOW())')->execute([$perm]);
                $permId = $this->pdo->lastInsertId();
            }
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, NOW())')
                ->execute([$roleId, (int) $permId]);
        }

        return $roleId;
    }

    private function insertUser(string $email, int $roleId): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, 'x', false, 0, 0, NOW(), NOW())"
        )->execute([$email]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())'
        )->execute([$id, strtolower($email)]);
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at)
             VALUES (?, ?, ?, 'active', 'member', true, NOW())"
        )->execute([$id, $this->tenantId, $roleId]);

        return $id;
    }
}
