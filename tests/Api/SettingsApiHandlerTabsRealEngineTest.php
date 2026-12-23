<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\i18n\LanguageRepository;
use Whity\Core\i18n\ServerLabels;
use Whity\Core\i18n\TranslationRepository;
use Whity\Core\Tenant\StaticTenantContextAdapter;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SettingsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * Real-engine tests for {@see SettingsApiHandler::tabs()} (WC-tabs-nav-be):
 * the settings console's tab bar is now RBAC-filtered SERVER-SIDE per tab
 * (mirrors {@see \Whity\Api\NavigationApiHandler}) rather than each settings
 * page independently re-deriving `show*` visibility booleans client-side.
 */
final class SettingsApiHandlerTabsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SettingsApiHandler $handler;
    private int $tenantId;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make();

        $stmt = $this->pdo->prepare('INSERT INTO tenants (name, slug, created_at) VALUES (:n, :s, NOW())');
        self::assertNotFalse($stmt);
        $stmt->execute([':n' => 'Acme', ':s' => 'acme']);
        $this->tenantId = (int) $this->pdo->lastInsertId();

        $this->handler = $this->handlerWith([]);
    }

    /** @param array<string, \Closure(int): bool> $tabConditions */
    private function handlerWith(array $tabConditions): SettingsApiHandler
    {
        $settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo)
        );
        $roleChecker = new RoleChecker(self::wrapSqlite($this->pdo), new PermissionRegistry());

        return new SettingsApiHandler($settings, $roleChecker, $this->serverLabels(), tabConditions: $tabConditions);
    }

    private static function wrapSqlite(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn(): PDO => $pdo);
        $db->setMaxLifetimeSeconds(86400);
        $db->setPingIntervalSeconds(86400);
        $db->forceConnect();

        return $db;
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    /**
     * Seed a profile with an active membership holding exactly the given
     * permissions (via a fresh throwaway role), in the given tenant.
     *
     * @param list<string> $permissions
     */
    private function seedProfileWithPermissions(int $tenantId, array $permissions): int
    {
        static $roleSuffix = 0;
        $roleSuffix++;

        $roleStmt = $this->pdo->prepare(
            "INSERT INTO roles (name, created_at) VALUES (?, datetime('now'))"
        );
        $roleStmt->execute(["tabs-test-role-{$roleSuffix}"]);
        $roleId = (int) $this->pdo->lastInsertId();

        foreach ($permissions as $permission) {
            $this->pdo->prepare(
                "INSERT OR IGNORE INTO permissions (name, description, created_at) VALUES (?, ?, datetime('now'))"
            )->execute([$permission, null]);
            $permissionStmt = $this->pdo->query("SELECT id FROM permissions WHERE name = '{$permission}'");
            self::assertNotFalse($permissionStmt);
            $permissionId = (int) $permissionStmt->fetchColumn();
            $this->pdo->prepare(
                'INSERT INTO role_permissions (role_id, permission_id, created_at) VALUES (?, ?, datetime(\'now\'))'
            )->execute([$roleId, $permissionId]);
        }

        $profileStmt = $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('tabs-test', 'x', false, 0, 0, datetime('now'), datetime('now'))"
        );
        $profileStmt->execute();
        $profileId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
             VALUES (?, ?, ?, NULL, \'active\', datetime(\'now\'))'
        )->execute([$profileId, $tenantId, $roleId]);

        return $profileId;
    }

    /**
     * Seed a profile with an active membership holding a role of the EXACT
     * given name (distinct from {@see seedProfileWithPermissions()}'s
     * throwaway-named roles) — needed to exercise requiredRole gating, which
     * checks the effective role NAME, not a permission.
     */
    private function seedProfileWithRoleName(int $tenantId, string $roleName): int
    {
        // `roles.name` is globally UNIQUE and the migrated schema may already
        // seed a role named e.g. 'admin' — find-or-create rather than assume
        // a fresh insert.
        $existing = $this->pdo->prepare('SELECT id FROM roles WHERE name = ?');
        $existing->execute([$roleName]);
        $roleId = $existing->fetchColumn();

        if ($roleId === false) {
            $roleStmt = $this->pdo->prepare(
                "INSERT INTO roles (name, created_at) VALUES (?, datetime('now'))"
            );
            $roleStmt->execute([$roleName]);
            $roleId = (int) $this->pdo->lastInsertId();
        } else {
            $roleId = (int) $roleId;
        }

        $profileStmt = $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('tabs-role-test', 'x', false, 0, 0, datetime('now'), datetime('now'))"
        );
        $profileStmt->execute();
        $profileId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
             VALUES (?, ?, ?, NULL, \'active\', datetime(\'now\'))'
        )->execute([$profileId, $tenantId, $roleId]);

        return $profileId;
    }

    private function requestAs(int $profileId, int $tenantId): Request
    {
        TenantContext::setTenantId($tenantId);
        $request = new Request('GET', '/api/settings/tabs', [], '');
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    /**
     * @return list<string>
     */
    private function tabIds(\Whity\Sdk\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return array_column($decoded['data'], 'id');
    }

    public function testNoPermissionsSeesNothing(): void
    {
        $profileId = $this->seedProfileWithPermissions($this->tenantId, []);

        $response = $this->handler->tabs($this->requestAs($profileId, $this->tenantId));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame([], $this->tabIds($response));
    }

    public function testSettingsReadSeesGeneralBrandingAndOwnersOnlyInATenant(): void
    {
        $profileId = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::SETTINGS_READ]);

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));

        // Owners (WHIT-1170) and the customer area (WHIT-1416) are workspace pages, never the system tenant's.
        $this->assertSame(['general', 'branding', 'owners', 'customer-area', 'desktop'], $tabs);
    }

    /** WHIT-1745: private chats show only to those who may change them, where a plugin supplies a list. */
    public function testPrivateChatsAreATabOnlyWhereTheyArePossible(): void
    {
        $changes = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::SETTINGS_READ, CorePermissions::SETTINGS_WRITE]);
        $tabs = function (int $profileId): array {
            TenantContext::reset();

            return $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));
        };
        self::assertNotContains('private-chats', $tabs($changes));

        $possible = $this->tenantId;
        $this->handler = $this->handlerWith(['private-chats-possible' => static function (int $tenantId) use (&$possible): bool {
            return $tenantId === $possible;
        }]);
        self::assertContains('private-chats', $tabs($changes));
        $reads = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::SETTINGS_READ]);
        self::assertNotContains('private-chats', $tabs($reads));
        $possible = -1;
        self::assertNotContains('private-chats', $tabs($changes));
    }

    /** WHIT-1819: comparing looks names other workspaces, so it is the operator's page only. */
    public function testComparingLooksIsATabForTheOperatorOnlyAndOnlyWithTwoLooks(): void
    {
        $manage = [CorePermissions::SETTINGS_READ, CorePermissions::SETTINGS_WRITE, CorePermissions::SETTINGS_MANAGE];
        $admin = $this->seedProfileWithPermissions($this->tenantId, $manage);
        $operator = $this->seedProfileWithPermissions(0, $manage);
        $tabs = function (int $profileId, int $tenantId): array {
            TenantContext::reset();

            return $this->tabIds($this->handler->tabs($this->requestAs($profileId, $tenantId)));
        };
        self::assertNotContains('looks', $tabs($operator, 0), 'one look');

        $this->handler = $this->handlerWith(['two-looks' => static fn (): bool => true]);
        self::assertContains('looks', $tabs($operator, 0));
        self::assertNotContains('looks', $tabs($admin, $this->tenantId));
    }

    public function testASettingsPageTheOperatorHidIsNotATab(): void
    {
        // #2386: settings.<id> hides a Settings page; a bare id is a menu item
        // and leaves the tabs alone.
        $profileId = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::SETTINGS_READ]);
        $_ENV[\Whity\Core\Navigation\HiddenNavIds::ENV] = 'settings.owners,branding';

        try {
            $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));
        } finally {
            unset($_ENV[\Whity\Core\Navigation\HiddenNavIds::ENV]);
        }

        $this->assertSame(['general', 'branding', 'customer-area', 'desktop'], $tabs);
    }

    public function testAuthProvidersManageAloneShowsOnlySsoEvenWithoutSettingsRead(): void
    {
        $profileId = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::AUTH_PROVIDERS_MANAGE]);

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));

        $this->assertSame(['sso'], $tabs, 'A caller with ONLY auth_providers:manage must still see the SSO tab.');
    }

    public function testSettingsManageInARegularTenantDoesNotUnlockSystemTenantOnlyTabs(): void
    {
        $profileId = $this->seedProfileWithPermissions(
            $this->tenantId,
            [CorePermissions::SETTINGS_READ, CorePermissions::SETTINGS_MANAGE]
        );

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));

        $this->assertSame(
            ['general', 'branding', 'owners', 'customer-area', 'desktop', 'ai-models'],
            $tabs,
            'settings:manage in a non-system tenant must not reveal Sign-up/Email/Storage.'
        );
    }

    public function testSettingsManageInTheSystemTenantUnlocksSystemTenantOnlyTabs(): void
    {
        $profileId = $this->seedProfileWithPermissions(
            0,
            [CorePermissions::SETTINGS_READ, CorePermissions::SETTINGS_MANAGE]
        );

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, 0)));

        $this->assertSame(
            ['general', 'branding', 'signup', 'email', 'storage', 'feature-flags', 'error-tracking', 'ai-models'],
            $tabs
        );
    }

    public function testFeatureFlagsTabIsHiddenForSettingsManageInARegularTenant(): void
    {
        // settings:manage in a REGULAR tenant must not reveal Feature flags —
        // it is a system-tenant resource, exactly like Sign-up/Email/Storage.
        $regularTenantProfile = $this->seedProfileWithPermissions(
            $this->tenantId,
            [CorePermissions::SETTINGS_MANAGE]
        );
        $regularTabs = $this->tabIds($this->handler->tabs($this->requestAs($regularTenantProfile, $this->tenantId)));
        $this->assertNotContains('feature-flags', $regularTabs);
    }

    public function testFeatureFlagsTabIsVisibleForSettingsManageInTheSystemTenant(): void
    {
        // settings:manage in the SYSTEM tenant (0) does unlock it.
        $systemProfile = $this->seedProfileWithPermissions(0, [CorePermissions::SETTINGS_MANAGE]);
        $systemTabs = $this->tabIds($this->handler->tabs($this->requestAs($systemProfile, 0)));
        $this->assertContains('feature-flags', $systemTabs);
    }

    public function testSecurityManageShowsOnlySecurityTab(): void
    {
        $profileId = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::SECURITY_MANAGE]);

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));

        $this->assertSame(['security'], $tabs);
    }

    public function testEmailDomainsTabFollowsThePermissionUnderAnyRoleName(): void
    {
        // A renamed administrative role holds the permission and must see the
        // tab; the route behind it has always been gated on the permission.
        $profileId = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::EMAIL_DOMAINS_MANAGE]);

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));

        $this->assertSame(['email-domains'], $tabs);
    }

    public function testSignupManageShowsTheWorkspaceSignupTabOutsideTheSystemTenantOnly(): void
    {
        // WHIT-915: a workspace's own customer sign-up, never in the system
        // tenant, where Sign-up is the operator's platform governance.
        $profileId = $this->seedProfileWithPermissions($this->tenantId, [CorePermissions::SIGNUP_MANAGE]);
        $this->assertSame(['customer-signup'], $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId))));

        TenantContext::reset();
        $systemProfile = $this->seedProfileWithPermissions(0, [CorePermissions::SIGNUP_MANAGE]);
        $this->assertNotContains('customer-signup', $this->tabIds($this->handler->tabs($this->requestAs($systemProfile, 0))));
    }

    public function testARoleWithoutThePermissionDoesNotSeeTheEmailDomainsTab(): void
    {
        $profileId = $this->seedProfileWithRoleName($this->tenantId, 'a-role-that-is-not-admin');

        $tabs = $this->tabIds($this->handler->tabs($this->requestAs($profileId, $this->tenantId)));

        $this->assertNotContains('email-domains', $tabs);
    }

    public function testUnresolvedTenantContextRefusesWith403(): void
    {
        TenantContext::reset();
        $request = new Request('GET', '/api/settings/tabs', [], '');
        $request->user = (object) ['profile_id' => 1];

        $response = $this->handler->tabs($request);

        $this->assertSame(403, $response->getStatusCode());
    }

    public function testUnauthenticatedCallerRefusesWith403(): void
    {
        TenantContext::setTenantId($this->tenantId);
        $request = new Request('GET', '/api/settings/tabs', [], '');

        $response = $this->handler->tabs($request);

        $this->assertSame(403, $response->getStatusCode());
    }

    /**
     * A translator over an empty schema, so tab names stay as declared.
     *
     * `ServerLabels` is `final` and required here on purpose (#1044). Given a
     * registry with no tables its lookup throws and the helper answers with the
     * declared English, which is what these assertions expect.
     */
    private function serverLabels(): ServerLabels
    {
        $pdo = new \PDO('sqlite::memory:');

        return new ServerLabels(new LanguageRegistry(
            new LanguageRepository($pdo),
            new TranslationRepository($pdo),
            new StaticTenantContextAdapter(),
        ));
    }
}
