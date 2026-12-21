<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\FederatedProviderContext;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Plan\PlanRepository;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\FederatedWorkspaceProvisioner;
use Whity\Sdk\Hooks\Events;

/**
 * The provisioner's own guards, exercised directly rather than through the
 * sign-in callback, so a future caller that skips the callback's checks still
 * meets them (WHIT-669 review: every gate the callback relies on is re-checked
 * here).
 */
final class FederatedWorkspaceProvisionerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private SettingsService $settings;
    private FederatedWorkspaceProvisioner $provisioner;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo)
        );
        $this->settings->setGlobal(SettingsRegistry::SSO_SELF_PROVISION_WORKSPACE, 'true');
        $this->provisioner = new FederatedWorkspaceProvisioner($this->pdo, $this->settings);
    }

    private function profile(string $displayName, string $email, string $status = 'active'): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (:n, '', false, NULL, 0, 0, :s, NOW(), NOW())"
        )->execute([':n' => $displayName, ':s' => $status]);
        $id = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($id, $email, true, true);
        return $id;
    }

    private static function global(): FederatedProviderContext
    {
        return new FederatedProviderContext(1, 'oidc', 0);
    }

    /** @return array<string, mixed> */
    private function tenantOf(int $tenantId): array
    {
        $stmt = $this->pdo->prepare('SELECT name, slug FROM tenants WHERE id = :id');
        $stmt->execute([':id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        return $row;
    }

    public function testATenantsOwnProviderNeverProvisions(): void
    {
        $pid = $this->profile('Dana', 'dana@example.test');

        self::assertNull($this->provisioner->provisionFor($pid, 'dana@example.test', new FederatedProviderContext(9, 'acme', 1)));
        self::assertNotNull($this->provisioner->provisionFor($pid, 'dana@example.test', self::global()));
    }

    public function testADeactivatedProfileGetsNoWorkspace(): void
    {
        $pid = $this->profile('Mallory', 'mallory@example.test', 'inactive');

        self::assertNull($this->provisioner->provisionFor($pid, 'mallory@example.test', self::global()));
    }

    public function testThePaymentGateClosesTheWorkspaceInTheSameTransaction(): void
    {
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_PAYMENT_REQUIRED, 'true');
        $pid = $this->profile('Payer', 'payer@example.test');

        $tenantId = $this->provisioner->provisionFor($pid, 'payer@example.test', self::global());

        self::assertNotNull($tenantId);
        $stmt = $this->pdo->prepare('SELECT status, enforcement_mode FROM tenant_plan WHERE tenant_id = :t');
        $stmt->execute([':t' => $tenantId]);
        self::assertSame(['status' => 'expired', 'enforcement_mode' => 'block_all'], $stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function testFirstTrialStartsThePaidPlanInItsTrialInsteadOfTheGate(): void
    {
        $planId = (new PlanRepository($this->pdo))->createPlan('learnco', 'Learnco', null, true, 0, false);
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_PAYMENT_REQUIRED, 'true');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_ADDITIONAL_PLAN, 'learnco');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_ADDITIONAL_TRIAL_DAYS, '14');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_FIRST_TRIAL, 'true');
        $pid = $this->profile('Trier', 'trier@example.test');

        $before = time();
        $tenantId = $this->provisioner->provisionFor($pid, 'trier@example.test', self::global());

        self::assertNotNull($tenantId);
        $stmt = $this->pdo->prepare('SELECT plan_id, status, enforcement_mode, current_period_end FROM tenant_plan WHERE tenant_id = :t');
        $stmt->execute([':t' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame($planId, (int) $row['plan_id']);
        self::assertSame('trialing', $row['status']);
        self::assertSame('block_writes', $row['enforcement_mode']);
        $ends = (int) strtotime((string) $row['current_period_end']);
        self::assertGreaterThanOrEqual($before + 14 * 86400 - 1, $ends);
        self::assertLessThanOrEqual(time() + 14 * 86400 + 1, $ends);
    }

    public function testFirstTrialOffKeepsTheClosedGate(): void
    {
        (new PlanRepository($this->pdo))->createPlan('learnco', 'Learnco', null, true, 0, false);
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_PAYMENT_REQUIRED, 'true');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_ADDITIONAL_PLAN, 'learnco');
        $pid = $this->profile('Gated', 'gated@example.test');

        $tenantId = $this->provisioner->provisionFor($pid, 'gated@example.test', self::global());

        $stmt = $this->pdo->prepare('SELECT status, enforcement_mode FROM tenant_plan WHERE tenant_id = :t');
        $stmt->execute([':t' => $tenantId]);
        self::assertSame(['status' => 'expired', 'enforcement_mode' => 'block_all'], $stmt->fetch(PDO::FETCH_ASSOC));
    }

    public function testNoPaymentGateWritesNoPlanRow(): void
    {
        $pid = $this->profile('Free', 'free@example.test');

        $tenantId = $this->provisioner->provisionFor($pid, 'free@example.test', self::global());

        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM tenant_plan WHERE tenant_id = :t');
        $stmt->execute([':t' => $tenantId]);
        self::assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testTheSlugIsOpaqueSoADisplayNameCannotClaimAHost(): void
    {
        $pid = $this->profile('app', 'someone@example.test');

        $tenantId = $this->provisioner->provisionFor($pid, 'someone@example.test', self::global());

        self::assertNotNull($tenantId);
        $tenant = $this->tenantOf($tenantId);
        self::assertSame('app', $tenant['name']);
        self::assertMatchesRegularExpression('/^ws-[0-9a-f]{12}$/', $tenant['slug']);
    }

    public function testAnEmailNeverBecomesTheWorkspaceName(): void
    {
        $pid = $this->profile('', 'john.doe@example.test');

        $tenant = $this->tenantOf((int) $this->provisioner->provisionFor($pid, 'john.doe@example.test', self::global()));

        self::assertStringNotContainsString('@', $tenant['name']);
        self::assertStringNotContainsString('example', $tenant['slug']);
    }

    public function testControlAndBidiCharactersAreStrippedFromTheName(): void
    {
        $pid = $this->profile("Ev\u{202E}il\u{0007} Corp\u{200F}", 'evil@example.test');

        $tenant = $this->tenantOf((int) $this->provisioner->provisionFor($pid, 'evil@example.test', self::global()));

        self::assertSame('Evil Corp', $tenant['name']);
    }

    public function testATakenNameIsNumberedWhateverItsScript(): void
    {
        $this->pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('سارة', 'taken-1', NOW())");
        $pid = $this->profile('سارة', 'sara@example.test');

        $tenant = $this->tenantOf((int) $this->provisioner->provisionFor($pid, 'sara@example.test', self::global()));

        self::assertSame('سارة 2', $tenant['name']);
    }

    public function testItRefusesToRunInsideSomebodyElsesTransaction(): void
    {
        $pid = $this->profile('Nested', 'nested@example.test');
        $this->pdo->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $this->provisioner->provisionFor($pid, 'nested@example.test', self::global());
        } finally {
            $this->pdo->rollBack();
        }
    }

    // ── the "Create your workspace" step (WHIT-994) ─────────────────────────

    public function testStateForPicksTheScreenFromTheSameGates(): void
    {
        $fresh = $this->profile('Amro Saleh', 'amro@example.test');
        $banned = $this->profile('Banned', 'banned@example.test', 'inactive');
        $invited = $this->profile('Invitee', 'invitee@example.test');
        $this->pdo->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Acme', 'acme', NOW())");
        $acme = (int) $this->pdo->lastInsertId();
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id ASC LIMIT 1');
        self::assertNotFalse($roles);
        $roleId = (int) $roles->fetchColumn();
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
            VALUES (:p, :t, :r, NULL, 'invited', NOW())")->execute([':p' => $invited, ':t' => $acme, ':r' => $roleId]);
        $tenantIdp = new FederatedProviderContext(9, 'acme', $acme);

        self::assertSame(FederatedWorkspaceProvisioner::STATE_CREATE, $this->provisioner->stateFor($fresh, self::global()));
        self::assertTrue($this->provisioner->mayOffer($fresh, self::global()));
        self::assertSame(FederatedWorkspaceProvisioner::STATE_REFUSED, $this->provisioner->stateFor($fresh, $tenantIdp));
        self::assertFalse($this->provisioner->mayOffer($fresh, $tenantIdp));
        self::assertSame(FederatedWorkspaceProvisioner::STATE_REFUSED, $this->provisioner->stateFor($banned, self::global()));
        self::assertSame(FederatedWorkspaceProvisioner::STATE_REFUSED, $this->provisioner->stateFor(999999, self::global()));
        self::assertSame(FederatedWorkspaceProvisioner::STATE_WAITING, $this->provisioner->stateFor($invited, self::global()));
        self::assertSame([['name' => 'Acme', 'status' => 'invited']], $this->provisioner->waitingWorkspaces($invited));

        $this->settings->setGlobal(SettingsRegistry::SSO_SELF_PROVISION_WORKSPACE, 'false');
        self::assertSame(FederatedWorkspaceProvisioner::STATE_NEEDS_INVITE, $this->provisioner->stateFor($fresh, self::global()));
        self::assertFalse($this->provisioner->mayOffer($fresh, self::global()));
    }

    public function testTheNameTheyChoseIsUsedAndCleaned(): void
    {
        $pid = $this->profile('Amro Saleh', 'amro@example.test');

        $tenant = $this->tenantOf((int) $this->provisioner->provisionFor($pid, 'amro@example.test', self::global(), "Example\u{202E} Bakery"));

        self::assertSame('Example Bakery', $tenant['name']);
        self::assertMatchesRegularExpression('/^ws-[0-9a-f]{12}$/', $tenant['slug']);
    }

    public function testTheSuggestedNameIsTheirDisplayNameNeverTheirEmail(): void
    {
        self::assertSame('Amro Saleh', $this->provisioner->suggestedName($this->profile("Amro\u{200F} Saleh", 'amro@example.test')));
        self::assertSame('', $this->provisioner->suggestedName($this->profile('', 'john.doe@example.test')));
    }

    /**
     * SDK 1.233: what a plugin's "No workspace yet" page asked reaches the
     * plugin after the commit, with the verified profile and address, never
     * the browser's word for who is asking.
     */
    public function testTheNewWorkspaceIsAnnouncedWithWhatThePageAsked(): void
    {
        $hooks = new HookManager();
        $heard = [];
        $hooks->listen(Events::WORKSPACE_SELF_PROVISIONED, function (array $payload) use (&$heard): array {
            // The workspace is already committed when the plugin hears of it.
            $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM tenants WHERE id = :id');
            $stmt->execute([':id' => $payload['tenant_id']]);
            $payload['exists'] = (int) $stmt->fetchColumn();
            $heard[] = $payload;
            return $payload;
        });
        $provisioner = new FederatedWorkspaceProvisioner($this->pdo, $this->settings, $hooks);
        $pid = $this->profile('Amro Saleh', 'amro@example.test');

        $tenantId = $provisioner->provisionFor($pid, 'amro@example.test', self::global(), 'Example Bakery', ['country' => 'JO', 'role' => 'dean']);

        self::assertNotNull($tenantId);
        self::assertCount(1, $heard);
        self::assertSame($tenantId, $heard[0]['tenant_id']);
        self::assertSame($pid, $heard[0]['profile_id']);
        self::assertSame('amro@example.test', $heard[0]['email']);
        self::assertSame('oidc', $heard[0]['provider_key']);
        self::assertSame('active', $heard[0]['status']);
        self::assertSame(['country' => 'JO', 'role' => 'dean'], $heard[0]['details']);
        self::assertSame(1, $heard[0]['exists']);
    }

    public function testAListenerThatFailsNeverUndoesTheWorkspace(): void
    {
        $hooks = new HookManager();
        $hooks->listen(Events::WORKSPACE_SELF_PROVISIONED, static function (): never {
            throw new \RuntimeException('plugin down');
        });
        $provisioner = new FederatedWorkspaceProvisioner($this->pdo, $this->settings, $hooks);
        $pid = $this->profile('Awss Haddad', 'awss@example.test');

        $tenantId = $provisioner->provisionFor($pid, 'awss@example.test', self::global(), 'Example Bakery');

        self::assertNotNull($tenantId);
        self::assertSame('Example Bakery', $this->tenantOf($tenantId)['name']);
    }

    public function testNothingIsAnnouncedWhenNothingIsMade(): void
    {
        $hooks = new HookManager();
        $heard = 0;
        $hooks->listen(Events::WORKSPACE_SELF_PROVISIONED, static function (array $payload) use (&$heard): array {
            $heard++;
            return $payload;
        });
        $provisioner = new FederatedWorkspaceProvisioner($this->pdo, $this->settings, $hooks);
        $pid = $this->profile('Ahmad Khalil', 'ahmad@example.test', 'inactive');

        self::assertNull($provisioner->provisionFor($pid, 'ahmad@example.test', self::global(), 'Example Bakery', ['country' => 'JO']));
        self::assertSame(0, $heard);
    }
}
