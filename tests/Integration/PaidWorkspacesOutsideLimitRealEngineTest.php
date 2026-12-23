<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\RoleChecker;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Plan\PlanPriceRepository;
use Whity\Core\Plan\PlanRepository;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\WorkspaceCreator;
use Whity\Core\Tenant\WorkspaceOwners;

/**
 * Paid workspaces don't count towards the limit of workspaces one person may
 * own (WHIT-1817, owner 23 December 2026), and everything else does. The plan
 * of the next workspace still goes by all of them.
 */
final class PaidWorkspacesOutsideLimitRealEngineTest extends TestCase
{
    private const PAST = '2020-01-01 00:00:00';
    private const FUTURE = '2099-01-01 00:00:00';

    private PDO $pdo;
    private SettingsService $settings;
    private WorkspaceCreator $creator;
    /** @var array<string, int> */
    private array $plans = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->settings = new SettingsService(
            new GlobalSettingsRepository($this->pdo),
            new TenantSettingsRepository($this->pdo)
        );
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_SELF_CREATE_ENABLED, 'true');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_MAX_OWNED_PER_PERSON, '1');
        $this->settings->setGlobal(SettingsRegistry::BILLING_DEFAULT_PLAN, 'free');
        $this->settings->setGlobal(SettingsRegistry::WORKSPACES_ADDITIONAL_PLAN, 'team');
        $this->creator = new WorkspaceCreator($this->pdo, $this->settings);

        $plans = new PlanRepository($this->pdo);
        foreach (['free', 'team', 'contract', 'zero'] as $i => $key) {
            $this->plans[$key] = $plans->createPlan($key, ucfirst($key), null, true, $i, false);
        }
        $prices = new PlanPriceRepository($this->pdo);
        $prices->create($this->plans['team'], 'USD', 6900, PlanPriceRepository::PERIOD_MONTH);
        $prices->create($this->plans['zero'], 'USD', 0, PlanPriceRepository::PERIOD_MONTH);
        RoleChecker::clearCache();
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
    }

    /** @return iterable<string, array{0: string, 1: array{status?: ?string, current_period_end?: ?string, grace_until?: ?string, external_ref?: ?string}, 2: bool}> plan, its state, counts? */
    public static function kinds(): iterable
    {
        yield 'paid by card' => ['team', ['status' => 'active', 'external_ref' => 'sub_1', 'current_period_end' => self::FUTURE], false];
        yield 'paid by invoice' => ['team', ['status' => 'active'], false];
        yield 'paid by contract, on a plan with no listed price' => ['contract', ['status' => 'active'], false];
        yield 'payment failed, grace with no date' => ['team', ['status' => 'past_due'], false];
        yield 'payment failed, within the grace time' => ['team', ['status' => 'past_due', 'grace_until' => self::FUTURE], false];
        yield 'payment failed, grace over' => ['team', ['status' => 'past_due', 'grace_until' => self::PAST], true];
        yield 'subscription ended' => ['team', ['status' => 'canceled', 'current_period_end' => self::PAST], true];
        yield 'expired' => ['team', ['status' => 'expired'], true];
        yield 'free plan, not billed' => ['free', [], true];
        yield 'free plan, marked active' => ['free', ['status' => 'active'], true];
        yield 'a plan priced at nothing' => ['zero', ['status' => 'active'], true];
        yield 'paid plan only assigned by an operator' => ['team', [], true];
        yield 'running trial' => ['team', ['status' => 'trialing', 'current_period_end' => self::FUTURE], true];
        yield 'running trial with a card' => ['team', ['status' => 'trialing', 'current_period_end' => self::FUTURE, 'external_ref' => 'sub_1'], true];
        yield 'ended trial' => ['team', ['status' => 'trialing', 'current_period_end' => self::PAST], true];
    }

    /** @param array{status?: ?string, current_period_end?: ?string, grace_until?: ?string, external_ref?: ?string} $state */
    #[DataProvider('kinds')]
    public function testWhatCounts(string $plan, array $state, bool $counts): void
    {
        $pid = $this->profile('Amro Saleh');
        $this->put($this->create($pid, 'Example Bakery'), $plan, $state);

        $now = $this->creator->stateFor($pid);
        self::assertSame([1, $counts ? 1 : 0, 1], [$now['owned'], $now['counted'], $now['limit']]);
        self::assertSame(!$counts, $now['allowed']);

        $next = $this->creator->createFor($pid, 'Example Cafe');
        self::assertSame($counts ? WorkspaceCreator::LIMIT_REACHED : WorkspaceCreator::CREATED, $next['status']);
        self::assertSame($counts ? 1 : null, $next['counted'] ?? null);
    }

    public function testATrialWhosePlanInvoiceWasPaidIsPaid(): void
    {
        $pid = $this->profile('Amro Saleh');
        $id = $this->create($pid, 'Example Bakery');
        $this->put($id, 'team', ['status' => 'trialing', 'current_period_end' => self::FUTURE]);
        $this->invoice($id, 'open', 'INV-1');
        self::assertSame(1, $this->creator->stateFor($pid)['counted']);

        $this->pdo->prepare("UPDATE invoices SET status = 'paid' WHERE tenant_id = :t")->execute([':t' => $id]);
        self::assertSame(0, $this->creator->stateFor($pid)['counted']);
    }

    public function testAClosingWorkspaceCountsEvenWhenItIsPaid(): void
    {
        $pid = $this->profile('Amro Saleh');
        $id = $this->create($pid, 'Example Bakery');
        $this->put($id, 'team', ['status' => 'active']);
        $this->pdo->prepare("UPDATE tenants SET lifecycle = 'closing', deletion_purge_at = :at WHERE id = :t")
            ->execute([':at' => self::FUTURE, ':t' => $id]);

        self::assertSame(1, $this->creator->stateFor($pid)['counted']);
        self::assertSame(WorkspaceCreator::LIMIT_REACHED, $this->creator->createFor($pid, 'Example Cafe')['status']);
    }

    public function testAPaidWorkspaceCountsForNoneOfItsOwners(): void
    {
        $owner = $this->profile('Ibrahim Mansour');
        $coOwner = $this->profile('Emad Nasser');
        $shared = $this->create($owner, 'Example Bakery');
        (new WorkspaceOwners($this->pdo))->add($shared, $coOwner, $owner);

        foreach ([$owner, $coOwner] as $pid) {
            self::assertSame(1, $this->creator->stateFor($pid)['counted']);
        }
        $this->put($shared, 'team', ['status' => 'active']);
        foreach ([$owner, $coOwner] as $pid) {
            $now = $this->creator->stateFor($pid);
            self::assertSame([1, 0, true], [$now['owned'], $now['counted'], $now['allowed']]);
        }
    }

    public function testPaidThenLapsedTakesNothingAwayAndStopsTheNextOne(): void
    {
        $pid = $this->profile('Amro Saleh');
        $first = $this->create($pid, 'Example Bakery');
        $this->put($first, 'team', ['status' => 'active']);
        $second = $this->create($pid, 'Example Cafe');

        $this->put($first, 'team', ['status' => 'past_due', 'grace_until' => self::PAST]);
        $now = $this->creator->stateFor($pid);
        self::assertSame([2, 2, 1, false], [$now['owned'], $now['counted'], $now['limit'], $now['allowed']]);
        self::assertSame(WorkspaceCreator::LIMIT_REACHED, $this->creator->createFor($pid, 'Example Deli')['status']);
        $owners = new WorkspaceOwners($this->pdo);
        self::assertTrue($owners->isOwner($first, $pid));
        self::assertTrue($owners->isOwner($second, $pid));

        // Paying for both makes room again.
        $this->put($first, 'team', ['status' => 'active', 'grace_until' => null]);
        $this->put($second, 'team', ['status' => 'active']);
        self::assertTrue($this->creator->stateFor($pid)['allowed']);
    }

    public function testAPaidWorkspaceDoesNotMakeTheNextOneFree(): void
    {
        $pid = $this->profile('Amro Saleh');
        $this->put($this->create($pid, 'Example Bakery'), 'team', ['status' => 'active']);

        self::assertSame('team', $this->creator->stateFor($pid)['next_plan']['plan_key'] ?? null);
        $second = $this->creator->createFor($pid, 'Example Cafe');
        self::assertSame('team', $second['paid_plan'] ?? null);
        $stmt = $this->pdo->prepare('SELECT status FROM tenant_plan WHERE tenant_id = :t');
        $stmt->execute([':t' => (int) $second['tenant_id']]);
        self::assertSame('trialing', $stmt->fetchColumn());
    }

    private function create(int $pid, string $name): int
    {
        $made = $this->creator->createFor($pid, $name);
        self::assertSame(WorkspaceCreator::CREATED, $made['status']);

        return (int) $made['tenant_id'];
    }

    /** @param array{status?: ?string, current_period_end?: ?string, grace_until?: ?string, external_ref?: ?string} $state */
    private function put(int $tenantId, string $plan, array $state): void
    {
        (new PlanRepository($this->pdo))->setTenantPlan($tenantId, $this->plans[$plan], null);
        if ($state !== []) {
            (new SubscriptionService(new SubscriptionRepository($this->pdo), $this->settings))->setSubscription($tenantId, $state);
        }
    }

    private function invoice(int $tenantId, string $status, string $number): void
    {
        $this->pdo->prepare(
            "INSERT INTO invoices (tenant_id, series, number, status, currency, subtotal_minor, total_minor, plan_id)
             VALUES (:t, 'test', :n, :s, 'USD', 6900, 6900, :plan)"
        )->execute([':t' => $tenantId, ':n' => $number, ':s' => $status, ':plan' => $this->plans['team']]);
    }

    private function profile(string $displayName): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (:n, '', false, NULL, 0, 0, 'active', NOW(), NOW())"
        )->execute([':n' => $displayName]);
        $id = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($id, 'person' . $id . '@example.test', true, true);

        return $id;
    }
}
