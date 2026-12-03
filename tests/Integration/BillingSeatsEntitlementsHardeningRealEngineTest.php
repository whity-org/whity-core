<?php

declare(strict_types=1);

namespace Tests\Integration;

use DateTimeImmutable;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Affiliate\CommissionAccrualRun;
use Whity\Core\Affiliate\ReferredPayment;
use Whity\Core\Affiliate\ReferredPaymentSource;
use Whity\Core\Entitlement\EntitlementRegistry;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\MeterService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Identity\AssignableRole;
use Whity\Core\Identity\InvitationService;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Core\Identity\TenantEmailDomainPolicyService;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Money\Money;
use Whity\Core\Payment\PaymentEvent;
use Whity\Core\Payment\PaymentEventType;
use Whity\Core\Payment\PaymentLedger;
use Whity\Core\Seat\SeatService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\TenantContext;

/**
 * Real-engine security regression tests for PR B:
 * - #2652: PaymentLedger::record() updates amount_minor & currency on pending->settled conflict
 * - #2663: SeatService::used() counts pending staff invitations; InvitationService::accept()
 *          and TenantEmailDomainPolicyService enforce members.max
 * - #2683: MeterService timezone-flip resistance, inactive-affiliate refund clawback,
 *          and SubscriptionService explicit null-clear & fail-closed isCurrent()
 */
final class BillingSeatsEntitlementsHardeningRealEngineTest extends TestCase
{
    private PDO $pdo;
    private int $tenantId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->prepare("INSERT INTO tenants (name, slug) VALUES ('Billing Hardening', ?)")
            ->execute(['bill-' . bin2hex(random_bytes(4))]);
        $this->tenantId = (int) $this->pdo->lastInsertId();
        TenantContext::setTenantId($this->tenantId);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testPaymentLedgerUpdatesAmountAndCurrencyOnSettlementConflict(): void
    {
        $ledger = new PaymentLedger($this->pdo);
        $now = new DateTimeImmutable('2026-12-03 10:00:00 UTC');

        // 1. Pending row recorded for full invoice amount: $100.00 USD.
        $pending = new PaymentEvent(
            PaymentEventType::Pending,
            'stripe',
            'pi_partial_test_1',
            Money::of(10000, 'USD'),
            $now,
            rawPayload: '{"stage":"pending"}',
        );
        self::assertSame(PaymentLedger::APPLIED, $ledger->record($pending, $this->tenantId, null));

        // 2. Provider settles with only $0.01 EUR against the same external_reference.
        $settled = new PaymentEvent(
            PaymentEventType::Succeeded,
            'stripe',
            'pi_partial_test_1',
            Money::of(1, 'EUR'),
            $now->modify('+5 seconds'),
            rawPayload: '{"stage":"succeeded"}',
        );
        self::assertSame(PaymentLedger::APPLIED, $ledger->record($settled, $this->tenantId, null));

        // 3. The settled row MUST reflect the actual settled amount (1) and currency (EUR), NOT 10000 USD (#2652).
        $stmt = $this->pdo->prepare(
            "SELECT status, amount_minor, currency FROM payment_transactions WHERE provider = 'stripe' AND external_reference = 'pi_partial_test_1'"
        );
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('succeeded', $row['status']);
        self::assertSame(1, (int) $row['amount_minor']);
        self::assertSame('EUR', $row['currency']);
    }

    public function testSeatServiceCountsPendingInvitationsAndEnforcesCapOnAcceptAndDomainAutoJoin(): void
    {
        $entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $globalSettings = new GlobalSettingsRepository($this->pdo);
        $tenantSettings = new TenantSettingsRepository($this->pdo);
        $settings = new SettingsService($globalSettings, $tenantSettings);
        $globalSettings->set(SettingsRegistry::SEATS_ENFORCEMENT, SeatService::MODE_BLOCK);
        $globalSettings->set(SettingsRegistry::SEATS_COUNT_INVITED, 'true');
        $entitlements->set($this->tenantId, EntitlementRegistry::MEMBERS_MAX, '2');

        $seats = new SeatService($this->pdo, $entitlements, $settings);

        // Create a role and 1 active staff member.
        $roleId = $this->insertRole('staff');
        $adminId = $this->insertProfile('admin@seat.test');
        $this->insertMembership($adminId, $roleId, 'active');

        self::assertSame(1, $seats->used($this->tenantId));
        self::assertTrue($seats->decide($this->tenantId)->allowed);

        // Send a pending staff invitation -> used() MUST now be 2 and decide() MUST refuse a 3rd (#2663).
        $invService = new InvitationService($this->pdo, new ProfileProvisioner($this->pdo));
        $invService->useSeats($seats);
        $inv1 = $invService->invite($this->tenantId, 'invitee1@seat.test', $roleId, null, $adminId, 7);
        self::assertSame(InvitationService::INVITE_CREATED, $inv1['result']);
        self::assertSame(2, $seats->used($this->tenantId));
        self::assertFalse($seats->decide($this->tenantId)->allowed);

        // Accepting inv1 frees its own pending slot inside the transaction and takes the active slot -> ALLOWED!
        $accepted = $invService->accept($inv1['token'], password_hash('Pass!1234', PASSWORD_BCRYPT));
        self::assertSame(InvitationService::ACCEPT_JOINED, $accepted['result']);
        self::assertSame(2, $seats->used($this->tenantId));

        // Now workspace is at 2/2 active. Create an extra invitation directly (e.g., from before a downgrade)
        // and verify InvitationService::accept() refuses with ACCEPT_SEAT_LIMIT (#2663).
        $inv2 = $invService->invite($this->tenantId, 'invitee2@seat.test', $roleId, null, $adminId, 7);
        $refused = $invService->accept($inv2['token'], password_hash('Pass!1234', PASSWORD_BCRYPT));
        self::assertSame(InvitationService::ACCEPT_SEAT_LIMIT, $refused['result']);
        self::assertSame(2, $this->activeStaffCount());

        // Verified email domain auto-join MUST also respect members.max (#2663).
        $this->pdo->prepare(
            "INSERT INTO tenant_email_domains (tenant_id, domain, default_role_id, auto_provision, verification_token, verified_at, created_at)
             VALUES (?, 'seat.test', ?, true, 'tok', NOW(), NOW())"
        )->execute([$this->tenantId, $roleId]);

        $newUserId = $this->insertProfile('autojoin@seat.test');
        $domainPolicy = new TenantEmailDomainPolicyService(
            new TenantEmailDomainsRepository($this->pdo),
            new MembershipRepository($this->pdo),
            new AssignableRole($this->pdo),
        );
        $domainPolicy->useSeats($seats);
        $domainPolicy->applyToVerifiedEmail('autojoin@seat.test', $newUserId);
        self::assertSame(2, $this->activeStaffCount(), 'Domain auto-join must not exceed members.max');
    }

    public function testMeterServicePinsTimezoneToPreventQuotaMultiplication(): void
    {
        $entitlements = new EntitlementService(new TenantEntitlementRepository($this->pdo));
        $globalSettings = new GlobalSettingsRepository($this->pdo);
        $tenantSettings = new TenantSettingsRepository($this->pdo);
        $settings = new SettingsService($globalSettings, $tenantSettings);
        $globalSettings->set(SettingsRegistry::METERS_ENFORCEMENT, 'block');
        $entitlements->set($this->tenantId, EntitlementRegistry::DOCUMENTS_RENDER_PER_DAY, '1');

        $meters = new MeterService(new DatabaseSharedStore($this->pdo), $entitlements, $settings);
        $now = new DateTimeImmutable('2026-12-03 12:00:00 UTC');

        // Start in Pacific/Kiritimati (UTC+14 -> 2026-12-04 02:00) and spend the 1 daily unit.
        $tenantSettings->set($this->tenantId, SettingsRegistry::TIMEZONE, 'Pacific/Kiritimati');
        self::assertTrue($meters->consume($this->tenantId, [EntitlementRegistry::DOCUMENTS_RENDER_PER_DAY], 1, $now)->allowed);

        // Attacker flips timezone to Pacific/Niue (UTC-11 -> 2026-12-03 01:00) to jump to a different date key.
        $tenantSettings->set($this->tenantId, SettingsRegistry::TIMEZONE, 'Pacific/Niue');
        $second = $meters->consume($this->tenantId, [EntitlementRegistry::DOCUMENTS_RENDER_PER_DAY], 1, $now);
        self::assertFalse($second->allowed, 'Flipping tenant timezone mid-period must not grant a fresh quota (#2683)');
    }

    public function testCommissionAccrualClawsBackRefundsForDeactivatedAffiliates(): void
    {
        $this->pdo->prepare(
            "INSERT INTO affiliates (code, name, email, commission_bp, window_months, is_active, created_at, updated_at)
             VALUES ('AFF1', 'Partner One', 'partner@example.test', 1000, 12, true, NOW(), NOW())"
        )->execute();
        $affId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            'INSERT INTO affiliate_referrals (affiliate_id, tenant_id, created_at) VALUES (?, ?, NOW())'
        )->execute([$affId, $this->tenantId]);

        $paidAt = new DateTimeImmutable('2026-12-01 10:00:00 UTC');
        $source = new class ($paidAt) implements ReferredPaymentSource {
            public bool $refunded = false;
            public bool $addSecondPayment = false;

            public function __construct(private readonly DateTimeImmutable $paidAt) {}

            public function paymentsFor(int $tenantId): array
            {
                $list = [
                    new ReferredPayment('local', 'inv-1', 10000, 'USD', $this->paidAt, $this->refunded, false),
                ];
                if ($this->addSecondPayment) {
                    $list[] = new ReferredPayment('local', 'inv-2', 10000, 'USD', $this->paidAt->modify('+1 day'), false, false);
                }

                return $list;
            }
        };

        $run = new CommissionAccrualRun($this->pdo, $source, clawbackOnRefund: true);
        $r1 = $run->run();
        self::assertSame(1, $r1['accrued']);

        // Deactivate the affiliate, then refund inv-1 and add a new payment inv-2.
        $this->pdo->prepare('UPDATE affiliates SET is_active = false WHERE id = ?')->execute([$affId]);
        $source->refunded = true;
        $source->addSecondPayment = true;

        $r2 = $run->run();
        self::assertSame(1, $r2['reversed'], 'Refund on deactivated affiliate MUST still claw back (#2683)');
        self::assertSame(0, $r2['accrued'], 'Deactivated affiliate MUST NOT accrue new commissions');
    }

    public function testSubscriptionServiceAllowsNullClearAndFailsClosedOnBadTimestamp(): void
    {
        $repo = new SubscriptionRepository($this->pdo);
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $service = new SubscriptionService($repo, $settings, static fn (): int => strtotime('2026-12-03 12:00:00 UTC'));

        $service->setSubscription($this->tenantId, [
            'status' => SubscriptionService::STATUS_PAST_DUE,
            'grace_until' => '2026-12-10 00:00:00',
            'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL,
        ]);
        $sub1 = $service->getSubscription($this->tenantId);
        self::assertIsArray($sub1);
        self::assertSame('2026-12-10 00:00:00', $sub1['grace_until'] ?? null);

        // Explicitly clearing grace_until to null MUST take effect (#2683).
        $service->setSubscription($this->tenantId, ['grace_until' => null]);
        $sub2 = $service->getSubscription($this->tenantId);
        self::assertIsArray($sub2);
        self::assertNull($sub2['grace_until'] ?? null);

        // Unparseable deadline MUST fail closed (block), NOT fail open (#2683).
        // PostgreSQL rejects non-timestamp strings at the column type level, so exercise
        // SubscriptionService::isCurrent()'s defensive parse check against an in-memory SQLite table.
        $memPdo = new PDO('sqlite::memory:');
        $memPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $memPdo->exec(
            'CREATE TABLE tenant_plan (
                tenant_id INTEGER PRIMARY KEY,
                plan_id INTEGER NULL,
                status TEXT NULL,
                current_period_end TEXT NULL,
                grace_until TEXT NULL,
                enforcement_mode TEXT NULL,
                external_ref TEXT NULL,
                billed_externally INTEGER NOT NULL DEFAULT 0
            )'
        );
        $memPdo->prepare(
            'INSERT INTO tenant_plan (tenant_id, status, current_period_end, enforcement_mode, billed_externally)
             VALUES (?, ?, ?, ?, 0)'
        )->execute([
            $this->tenantId,
            SubscriptionService::STATUS_TRIALING,
            'not-a-valid-date',
            SubscriptionService::MODE_BLOCK_ALL,
        ]);
        $memRepo = new SubscriptionRepository($memPdo);
        $memService = new SubscriptionService($memRepo, $settings, static fn (): int => strtotime('2026-12-03 12:00:00 UTC'));
        self::assertFalse($memService->decide($this->tenantId, true)->allowed);
    }

    private function insertRole(string $name): int
    {
        $this->pdo->prepare('INSERT INTO roles (tenant_id, name, description, created_at) VALUES (?, ?, ?, NOW())')
            ->execute([$this->tenantId, $name . '_' . bin2hex(random_bytes(3)), $name]);

        return (int) $this->pdo->lastInsertId();
    }

    private function insertProfile(string $email): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, 'x', false, 0, 0, NOW(), NOW())"
        )->execute([$email]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())'
        )->execute([$id, strtolower($email)]);

        return $id;
    }

    private function insertMembership(int $profileId, int $roleId, string $status): void
    {
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at)
             VALUES (?, ?, ?, ?, 'member', true, NOW())"
        )->execute([$profileId, $this->tenantId, $roleId, $status]);
    }

    private function activeStaffCount(): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM memberships WHERE tenant_id = ? AND status = 'active' AND kind = 'member'"
        );
        $stmt->execute([$this->tenantId]);

        return (int) $stmt->fetchColumn();
    }
}
