<?php

declare(strict_types=1);

namespace Tests\Integration\Platform;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Billing\External\AccessRecorder;
use Whity\Core\Billing\External\HostAccessRefresh;
use Whity\Core\Billing\External\NullBillingPortal;
use Whity\Core\Billing\External\PluginBillingPortals;
use Whity\Core\Billing\External\ResolvingBillingPortal;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Plan\PlanRepository;
use Whity\Core\Platform\OwnedPlatform;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformMembership;
use Whity\Core\Platform\PlatformPlans;
use Whity\Core\Platform\PlatformRejectedException;
use Whity\Core\Platform\PlatformRuleRegistry;
use Whity\Core\Platform\PlatformRules;
use Whity\Core\Platform\Platforms;
use Whity\Core\Platform\PlatformVendors;
use Whity\Core\Platform\VendorBilling;
use Whity\Core\Platform\VendorEvents;
use Whity\Core\Platform\VendorLifecycle;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Sdk\Billing\AccessSnapshot;
use Whity\Sdk\Billing\BillingCapabilities;
use Whity\Sdk\Billing\BillingNotice;
use Whity\Sdk\Billing\BillingPortal;
use Whity\Sdk\Billing\BillingPortalException;
use Whity\Sdk\Billing\CheckoutHandoff;
use Whity\Sdk\Billing\PlanPriceTerms;
use Whity\Sdk\Billing\SellerCheckout;
use Whity\Sdk\Hooks\HookVetoException;

/**
 * A vendor pays its platform for a plan (WHIT-1519, design section 45 §4.3), on
 * the real schema with a payment plugin that sells for workspaces.
 *
 * Example Market (1) owns a platform with a free plan, Pro (USD 29 a month) and
 * Plus (USD 59). Example Bakery (2) is on Pro; Example Café (3) is on it too.
 * Other Market (4) owns another platform.
 */
final class VendorBillingRealEngineTest extends TestCase
{
    private const MARKET = 1;
    private const BAKERY = 2;
    private const CAFE = 3;
    private const OTHER_MARKET = 4;
    private const AWSS = 12;

    private PDO $pdo;
    private InventoryDb $db;
    private FakeSellerPortal $provider;
    private PluginBillingPortals $slot;
    private VendorBilling $billing;
    private VendorLifecycle $lifecycle;
    private PlatformPlans $plans;
    private OwnedPlatform $market;
    private int $free;
    private int $pro;
    private int $plus;
    private int $bakery;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Market', 'example-market'), (2, 'Example Bakery', 'example-bakery'), (3, 'Example Café', 'example-cafe'), (4, 'Other Market', 'other-market')");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->db = new InventoryDb($this->pdo);
        $this->provider = new FakeSellerPortal();
        $this->slot = new PluginBillingPortals();
        $this->slot->offer('WhityPay', $this->provider);
        $portal = new ResolvingBillingPortal(new NullBillingPortal(), $this->slot);
        $this->billing = new VendorBilling($this->db, $portal->pluginBridge(...), 'https://app.example.test/admin/settings/platform');

        $rules = new PlatformRules($this->db, new PlatformRuleRegistry());
        $this->plans = new PlatformPlans($this->db, $rules);
        $this->lifecycle = new VendorLifecycle(
            new PlatformVendors($this->db, $this->plans, new PlatformCategories($this->db), $rules),
            new PlatformMembership($this->db, $rules),
            new VendorEvents(new HookManager()),
            billing: $this->billing,
        );
        $this->market = $this->platform(self::MARKET);
        $this->platform(self::OTHER_MARKET);
        $this->free = $this->plan('free', 0);
        $this->pro = $this->plan('pro', 2900);
        $this->plus = $this->plan('plus', 5900);
        $this->bakery = $this->joins(self::BAKERY, $this->pro);
    }

    public function testAVendorPaysItsPlanAndTheMoneyIsTheOwners(): void
    {
        self::assertSame(['status' => 'due', 'paid_until' => null, 'renews' => false, 'can_pay' => true], $this->payment());

        $url = $this->billing->checkout(self::BAKERY, self::AWSS);

        self::assertSame('https://provider.example.test/c/1', $url);
        $subject = $this->subject($this->pro);
        self::assertSame([self::MARKET, 'profile:12', $subject, 'price_1_' . $this->pro, 'https://app.example.test/admin/settings/platform'], $this->provider->checkouts[0]);
        self::assertEquals(new PlanPriceTerms($this->pro, "platform-{$this->market->id}.pro", 'Pro', 'USD', 2900, 'month'), $this->provider->terms);
        self::assertSame('due', $this->payment()['status'] ?? null, 'going to the page is not paying');

        $this->provider->pays($subject);
        self::assertTrue($this->billing->reread($subject));
        $paid = ['status' => 'paid', 'paid_until' => '2027-02-14T00:00:00Z', 'renews' => true, 'can_pay' => false];
        self::assertSame($paid, $this->payment());
        self::assertSame([$this->bakery => $paid], $this->billing->ofVendors($this->market, [$this->bakery]), 'the owner sees the same');
        $this->assertRefused('already_paid', fn () => $this->billing->checkout(self::BAKERY, self::AWSS));
        self::assertCount(1, $this->provider->checkouts);
        self::assertFalse($this->scalar('SELECT COUNT(*) FROM tenant_plan WHERE tenant_id = 2') > 0, 'its own plan on this installation is another matter');
    }

    public function testAFailedPaymentIsSeenAndAnEndedOneCanBePaidAgain(): void
    {
        $subject = $this->paid();

        $this->provider->says($subject, new AccessSnapshot($subject, true, null, 'past_due', '2027-02-14T00:00:00Z', false, 'sub_1'));
        $this->billing->refresh(self::BAKERY);
        self::assertSame(['status' => 'past_due', 'paid_until' => '2027-02-14T00:00:00Z', 'renews' => true, 'can_pay' => false], $this->payment());

        $this->provider->says($subject, new AccessSnapshot($subject, false, null, 'unpaid', null, false, 'sub_1'));
        $this->billing->refresh(self::BAKERY);
        $this->assertRefused('already_paid', fn () => $this->billing->checkout(self::BAKERY, self::AWSS), 'one the provider may still charge is not started twice');

        $this->provider->says($subject, new AccessSnapshot($subject, false, null, 'canceled', '2027-02-14T00:00:00Z', false, 'sub_1'));
        $this->billing->refresh(self::BAKERY);
        self::assertSame(['status' => 'due', 'paid_until' => null, 'renews' => false, 'can_pay' => true], $this->payment());
        $this->billing->checkout(self::BAKERY, self::AWSS);
        self::assertCount(2, $this->provider->checkouts);
    }

    public function testOnAnotherPlanTheOldOneStopsAndTheNewOneWaitsToBePaid(): void
    {
        $old = $this->paid();

        $this->lifecycle->update($this->market, $this->bakery, ['plan_id' => $this->plus], self::AWSS);

        self::assertSame([[self::MARKET, 'profile:12', $old]], $this->provider->ended);
        self::assertCount(1, $this->provider->checkouts, 'nothing is charged because the owner changed the plan');
        self::assertSame('due', $this->payment()['status'] ?? null);
        self::assertSame([], $this->billing->ofWorkspace(self::BAKERY)['still_charged']);

        $this->lifecycle->update($this->market, $this->bakery, ['own_commission_bp' => 500], self::AWSS);
        $this->lifecycle->update($this->market, $this->bakery, ['plan_id' => $this->free], self::AWSS);
        self::assertNull($this->payment(), 'a free plan is not paid');
        self::assertCount(1, $this->provider->ended);
    }

    public function testLeavingEndsItAndOneThatCouldNotBeEndedIsShownUntilItIs(): void
    {
        $subject = $this->paid();
        $this->provider->down = true;

        $this->lifecycle->leave(self::BAKERY, self::AWSS);

        $now = $this->billing->ofWorkspace(self::BAKERY);
        self::assertNull($now['payment']);
        self::assertSame([['platform' => ['en' => 'Example Market'], 'plan' => ['en' => 'Pro']]], $now['still_charged']);
        $this->assertStatus(503, fn () => $this->billing->refresh(self::BAKERY));

        $this->provider->down = false;
        $this->billing->refresh(self::BAKERY);
        self::assertSame([[self::MARKET, 'job:platform-plan-ended', $subject]], $this->provider->ended);
        self::assertSame([], $this->billing->ofWorkspace(self::BAKERY)['still_charged']);
    }

    public function testTheDailyCheckHearsWhatNobodyToldUs(): void
    {
        $this->billing->checkout(self::BAKERY, self::AWSS);
        $this->provider->pays($this->subject($this->pro));
        self::assertSame(['read' => 1, 'failed' => 0], $this->billing->sweep());
        self::assertSame('paid', $this->payment()['status'] ?? null);

        $this->provider->endsFail = true;
        $this->lifecycle->leave(self::BAKERY, self::AWSS);
        try {
            $this->billing->reread($this->subject($this->pro));
            self::fail('a notification we could not act on must come again');
        } catch (\Whity\Core\Billing\External\BillingPortalException $e) {
            self::assertTrue($e->isTransient());
        }
        self::assertSame(['read' => 0, 'failed' => 1], $this->billing->sweep());
        $this->provider->endsFail = false;
        self::assertSame(['read' => 1, 'failed' => 0], $this->billing->sweep());
        self::assertCount(1, $this->provider->ended);
        self::assertSame([], $this->billing->ofWorkspace(self::BAKERY)['still_charged']);
        self::assertSame(['read' => 0, 'failed' => 0], (new VendorBilling($this->db, static fn () => null, ''))->sweep());
    }

    public function testOneThatDoesNotRenewIsOverWhenItsTimeIs(): void
    {
        $subject = $this->paid();
        $this->provider->says($subject, new AccessSnapshot($subject, true, null, 'active', '2027-02-14T00:00:00Z', true, 'sub_1'));
        $this->billing->refresh(self::BAKERY);
        self::assertSame(['status' => 'paid', 'paid_until' => '2027-02-14T00:00:00Z', 'renews' => false, 'can_pay' => false], $this->payment());

        $later = new VendorBilling($this->db, (new ResolvingBillingPortal(new NullBillingPortal(), $this->slot))->pluginBridge(...), '', clock: static fn () => new \DateTimeImmutable('2027-02-15T00:00:00Z'));
        self::assertSame(['status' => 'due', 'paid_until' => null, 'renews' => false, 'can_pay' => true], $later->ofWorkspace(self::BAKERY)['payment']);
    }

    public function testARemovedVendorIsChargedNothingMoreAndASuspendedOneKeepsItsPlan(): void
    {
        $this->paid();

        $this->lifecycle->suspend($this->market, $this->bakery, 'A check', null);
        self::assertSame([], $this->provider->ended);
        self::assertSame('paid', $this->payment()['status'] ?? null);

        $this->lifecycle->remove($this->market, $this->bakery, 'Closed', null);
        self::assertCount(1, $this->provider->ended);
    }

    public function testAPaymentFinishedAfterTheVendorMovedOnIsEndedWhenItIsHeardOf(): void
    {
        $this->billing->checkout(self::BAKERY, self::AWSS);
        $subject = $this->subject($this->pro);
        $this->lifecycle->leave(self::BAKERY, self::AWSS);
        self::assertSame([[self::MARKET, 'profile:12', $subject]], $this->provider->ended, 'the page left open is closed');
        $this->provider->ended = [];

        $this->provider->pays($subject);
        $this->billing->reread($subject);

        self::assertSame([[self::MARKET, 'job:platform-plan-ended', $subject]], $this->provider->ended);
    }

    public function testAWorkspaceIsDeletedOnlyWhenNothingGoesOnCharging(): void
    {
        foreach ([self::BAKERY, self::MARKET] as $deleted) {
            $subject = $this->paid();
            $this->provider->down = true;
            $hooks = new HookManager();
            $this->billing->subscribe($hooks);
            try {
                $hooks->dispatch('tenant.deleting', ['id' => $deleted]);
                self::fail('it would be deleted and go on charging');
            } catch (HookVetoException) {
                self::assertSame([], $this->provider->ended);
            }
            $this->provider->down = false;
            self::assertTrue($this->billing->endAllOf($deleted));
            self::assertSame([[self::MARKET, 'job:platform-plan-ended', $subject]], $this->provider->ended);
            $this->provider->ended = [];
            $this->pdo->exec('DELETE FROM platform_subscriptions');
            $this->provider->says($subject, AccessSnapshot::none($subject));
        }
        self::assertTrue($this->billing->endAllOf(self::OTHER_MARKET));

        $this->paid();
        self::assertTrue((new VendorBilling($this->db, static fn () => null, ''))->endAllOf(self::BAKERY), 'with nobody to ask it is not kept for ever');
    }

    public function testNobodyPaysWhereThePluginCantSellForTheOwner(): void
    {
        $this->provider->ready = [];
        self::assertNull($this->payment());
        self::assertSame([], $this->billing->ofVendors($this->market, [$this->bakery]));
        $this->assertRefused('not_sold', fn () => $this->billing->checkout(self::BAKERY, self::AWSS));

        $this->provider->ready = [self::MARKET];
        $this->provider->refusesPrice = true;
        $this->assertRefused('not_sold', fn () => $this->billing->checkout(self::BAKERY, self::AWSS));
        $this->provider->down = true;
        $this->assertStatus(503, fn () => $this->billing->checkout(self::BAKERY, self::AWSS));

        $plain = new VendorBilling($this->db, static fn () => null, 'https://app.example.test');
        self::assertNull($plain->ofWorkspace(self::BAKERY)['payment']);
        self::assertFalse($plain->reread($this->subject($this->pro)));
        self::assertSame([], $this->provider->checkouts);
    }

    public function testOnlyAVendorThatIsInHasSomethingToPay(): void
    {
        $this->lifecycle->invite($this->market, 'example-cafe', ['plan_id' => $this->pro], null);
        $this->assertRefused('nothing_to_pay', fn () => $this->billing->checkout(self::CAFE, self::AWSS));
        $this->assertRefused('nothing_to_pay', fn () => $this->billing->checkout(self::OTHER_MARKET, self::AWSS));

        $self = $this->joins(self::MARKET, $this->pro);
        self::assertArrayNotHasKey($self, $this->billing->ofVendors($this->market, [$self, $this->bakery]), 'an owner that sells on its own platform pays itself nothing');
        $this->assertRefused('nothing_to_pay', fn () => $this->billing->checkout(self::MARKET, self::AWSS));
    }

    public function testAPlansPriceStaysOnceAVendorWentToPayForIt(): void
    {
        $this->billing->checkout(self::BAKERY, self::AWSS);
        $this->lifecycle->update($this->market, $this->bakery, ['plan_id' => null], null);

        $this->assertRefused('in_use', fn () => $this->plans->update($this->market, $this->pro, ['price_minor' => 100], null));
        self::assertSame(6000, $this->plans->update($this->market, $this->plus, ['price_minor' => 6000], null)['price_minor']);
    }

    public function testOnlyASubjectWeMadeIsRead(): void
    {
        $this->paid();
        $asked = $this->provider->asked;

        foreach (['tenant-2', 'platform-1-vendor-1', "platform-0{$this->market->id}-vendor-{$this->bakery}-plan-{$this->pro}", $this->subject($this->pro) . "\n", 'platform-1-vendor-99-plan-1', $this->subject($this->plus), 'platform-99999999999-vendor-1-plan-1', 'platform-2147483648-vendor-1-plan-1'] as $other) {
            self::assertFalse($this->billing->reread($other), $other);
        }
        self::assertSame($asked, $this->provider->asked);
    }

    public function testAPluginMayAskForItToBeReadAgain(): void
    {
        $this->billing->checkout(self::BAKERY, self::AWSS);
        $subject = $this->subject($this->pro);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $refresh = new HostAccessRefresh(
            new ResolvingBillingPortal(new NullBillingPortal(), $this->slot),
            new AccessRecorder(new SubscriptionService(new SubscriptionRepository($this->pdo), $settings), new PlanRepository($this->pdo)),
            new ArraySharedStore(),
        );
        self::assertFalse($refresh->refresh($subject), 'nobody listens yet');
        $refresh->useVendorBilling($this->billing);
        $this->provider->pays($subject);

        self::assertTrue($refresh->refresh($subject));
        self::assertSame('paid', $this->payment()['status'] ?? null);
        self::assertFalse($refresh->refresh($subject), 'once in a while is enough');
        self::assertFalse($refresh->refresh('something-else'));
    }

    // ---- helpers ----

    private function platform(int $owner): OwnedPlatform
    {
        $platforms = new Platforms($this->db, static fn (int $t): string => 'USD', static fn (int $t, int $form): bool => false);
        $platforms->create($owner, ['name' => $owner === self::MARKET ? 'Example Market' : 'Other Market', 'join_mode' => 'open'], null);
        $platform = OwnedPlatform::of($this->db, $owner) ?? throw new \LogicException('no platform');
        $platforms->update($platform, ['status' => 'live']);

        return $platform;
    }

    private function plan(string $key, int $price): int
    {
        return $this->plans->create($this->market, ['key' => $key, 'name' => ucfirst($key), 'price_minor' => $price], null)['id'];
    }

    private function joins(int $tenant, int $plan): int
    {
        $this->lifecycle->apply(self::MARKET, $tenant, self::AWSS, [], null);
        $id = (int) $this->scalar("SELECT id FROM platform_vendors WHERE tenant_id = {$tenant}");
        $this->lifecycle->update($this->market, $id, ['plan_id' => $plan], null);

        return $id;
    }

    /** Example Bakery has paid for Pro. */
    private function paid(): string
    {
        $this->billing->checkout(self::BAKERY, self::AWSS);
        $subject = $this->subject($this->pro);
        $this->provider->pays($subject);
        $this->billing->reread($subject);

        return $subject;
    }

    private function subject(int $plan): string
    {
        return "platform-{$this->market->id}-vendor-{$this->bakery}-plan-{$plan}";
    }

    /** @return array{status: string, paid_until: ?string, renews: bool, can_pay: bool}|null */
    private function payment(): ?array
    {
        return $this->billing->ofWorkspace(self::BAKERY)['payment'];
    }

    private function assertRefused(string $code, \Closure $do, string $what = ''): void
    {
        try {
            $do();
            self::fail('it was allowed ' . $what);
        } catch (PlatformRejectedException $e) {
            self::assertSame([409, $code], [$e->status, $e->extra['code'] ?? null], $what);
        }
    }

    private function assertStatus(int $status, \Closure $do): void
    {
        try {
            $do();
            self::fail('it was allowed');
        } catch (PlatformRejectedException $e) {
            self::assertSame($status, $e->status);
        }
    }

    private function scalar(string $sql): mixed
    {
        $found = $this->pdo->query($sql);
        self::assertNotFalse($found);

        return $found->fetchColumn();
    }
}

/** A payment plugin that sells for workspaces too, in memory. */
final class FakeSellerPortal implements BillingPortal, SellerCheckout
{
    /** @var list<int> the workspaces that can be paid */
    public array $ready = [1, 4];
    public bool $refusesPrice = false;
    public bool $down = false;
    public bool $endsFail = false;
    public ?PlanPriceTerms $terms = null;
    /** @var list<array{int, string, string, string, string}> seller, who asked, subject, price, where to come back to */
    public array $checkouts = [];
    /** @var list<array{int, string, string}> seller, who asked, subject */
    public array $ended = [];
    public int $asked = 0;
    /** @var array<string, AccessSnapshot> */
    private array $state = [];

    public function pays(string $subject): void
    {
        $this->state[$subject] = new AccessSnapshot($subject, true, null, 'active', '2027-02-14T00:00:00Z', false, 'sub_1');
    }

    public function says(string $subject, AccessSnapshot $now): void
    {
        $this->state[$subject] = $now;
    }

    public function sellerIsReady(int $sellerTenantId): bool
    {
        return in_array($sellerTenantId, $this->ready, true);
    }

    public function priceRefForSeller(int $sellerTenantId, PlanPriceTerms $terms): string
    {
        if ($this->refusesPrice) {
            throw BillingPortalException::refused('currency');
        }
        $this->terms = $terms;

        return "price_{$sellerTenantId}_{$terms->priceId}";
    }

    public function startCheckoutForSeller(int $sellerTenantId, string $actor, string $subjectRef, string $priceRef, string $returnUrl, ?string $cancelUrl = null, array $payer = []): CheckoutHandoff
    {
        $this->checkouts[] = [$sellerTenantId, $actor, $subjectRef, $priceRef, $returnUrl];

        return new CheckoutHandoff('https://provider.example.test/c/' . count($this->checkouts), 'cs_' . count($this->checkouts));
    }

    public function endForSeller(int $sellerTenantId, string $actor, string $subjectRef): void
    {
        $this->reach();
        if ($this->endsFail) {
            throw BillingPortalException::unreachable('down');
        }
        $this->ended[] = [$sellerTenantId, $actor, $subjectRef];
    }

    public function accessFor(string $subjectRef): AccessSnapshot
    {
        $this->reach();
        $this->asked++;

        return $this->state[$subjectRef] ?? AccessSnapshot::none($subjectRef);
    }

    public function name(): string
    {
        return 'whity-pay';
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function capabilities(): BillingCapabilities
    {
        return new BillingCapabilities(true, true, true, true, true, []);
    }

    public function priceRefFor(PlanPriceTerms $terms): string
    {
        throw new \LogicException('the installation is not the seller');
    }

    public function startCheckout(string $actor, string $subjectRef, string $priceRef, string $returnUrl, ?string $cancelUrl = null, array $payer = []): CheckoutHandoff
    {
        throw new \LogicException('the installation is not the seller');
    }

    public function checkoutStatus(string $reference): string
    {
        return 'complete';
    }

    public function receiptsFor(string $subjectRef): array
    {
        return [];
    }

    public function subscriptionsFor(string $subjectRef): array
    {
        return [];
    }

    public function changeQuantity(string $actor, string $subscriptionRef, int $quantity): void
    {
    }

    public function changePlan(string $actor, string $subscriptionRef, string $priceRef, string $proration = self::PRORATION_IMMEDIATE, bool $invoice = true, ?string $idempotencyKey = null): void
    {
    }

    public function customerPortalUrl(string $subjectRef, string $returnUrl): string
    {
        return $returnUrl;
    }

    public function refund(string $actor, string $subjectRef, string $receiptRef, ?int $amountMinor = null): void
    {
    }

    public function verifyNotification(string $rawBody, array $headers): ?BillingNotice
    {
        return null;
    }

    private function reach(): void
    {
        if ($this->down) {
            throw BillingPortalException::unreachable('down');
        }
    }
}
