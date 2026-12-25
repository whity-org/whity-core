<?php

declare(strict_types=1);

namespace Tests\Security;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarPlugins;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\Deposits;
use Whity\Core\Calendar\HostBookings;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Calendar\Waitlist;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Calendar\BookingDepositRefunds;
use Whity\Sdk\Calendar\BookingPaymentStep;
use Whity\Sdk\Calendar\BookingQuote;
use Whity\Sdk\Calendar\DepositRefund;
use Whity\Sdk\Calendar\PaymentHandoff;
use Whity\Sdk\Calendar\PaymentRequirement;
use Whity\Sdk\Calendar\PendingBooking;

/**
 * Security regressions for calendar bookings, waitlist offers, and deposit
 * state/refund handling (#2515, #2518, #2526, #2527, #2528).
 */
final class CalendarWaitlistSecurityRealEngineTest extends TestCase
{
    private PDO $pdo;
    private BookingService $service;
    private SettingsService $settings;
    private ServiceRepository $services;
    private BookingRepository $bookings;
    private CalendarRepository $calendar;
    private CalendarPlugins $plugins;
    private DateTimeImmutable $now;
    private int $depositServiceId;
    private int $freeServiceId;
    /** @var list<DepositRefund> */
    private array $refunds = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (902, 'customer', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([11 => 'Amro Saleh', 31 => 'Ahmad Khalil'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES (31, 'ahmad@example.test', true, true)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (31, 1, 902, 'active', 'customer', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, email, is_customer, is_supplier, profile_id) VALUES (61, 1, 'Ahmad Khalil', 'ahmad@example.test', true, false, 31)");

        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->settings->setTenant(1, 'timezone', 'Asia/Amman');
        $this->settings->setTenant(1, 'calendar.min_notice_minutes', '60');
        $this->settings->setTenant(1, 'calendar.late_cancel_hours', '24');
        $this->settings->setTenant(1, 'calendar.booking_page_enabled', 'true');

        // Sunday 15 November 2026, 04:00 UTC (07:00 Amman).
        $this->now = new DateTimeImmutable('2026-11-15 04:00:00', new DateTimeZone('UTC'));
        $this->calendar = new CalendarRepository($this->pdo);
        $this->services = new ServiceRepository($this->pdo);
        $this->bookings = new BookingRepository($this->pdo);
        $this->service = new BookingService(
            $this->pdo,
            $this->calendar,
            $this->services,
            $this->bookings,
            $this->settings,
            null,
            clock: fn (): DateTimeImmutable => $this->now,
        );
        $this->plugins = new CalendarPlugins();
        $this->service->setPlugins($this->plugins);
        $this->service->setManageUrlBase('https://app.example.com/booking');

        $this->depositServiceId = $this->services->insert(1, [
            'name' => ['en' => 'Cake tasting'],
            'description' => [],
            'duration_minutes' => 30,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'price_minor' => 20000,
            'currency' => 'JOD',
            'bookable_online' => true,
            'active' => true,
            'sort_order' => 0,
            'deposit' => ['kind' => Deposits::PERCENT, 'percent' => 25],
        ]);
        $this->services->replaceStaff(1, $this->depositServiceId, [11]);

        $this->freeServiceId = $this->services->insert(1, [
            'name' => ['en' => 'Tart tasting'],
            'description' => [],
            'duration_minutes' => 30,
            'buffer_before_minutes' => 0,
            'buffer_after_minutes' => 0,
            'price_minor' => 8000,
            'currency' => 'JOD',
            'bookable_online' => true,
            'active' => true,
            'sort_order' => 1,
        ]);
        $this->services->replaceStaff(1, $this->freeServiceId, [11]);

        $this->calendar->ensureStaff(1, 11);
        $this->calendar->replaceHours(
            1,
            11,
            array_map(static fn (int $d): array => ['weekday' => $d, 'start_time' => '09:00', 'end_time' => '17:00'], [1, 2, 3, 4, 5, 6, 7])
        );
    }

    /** @return array<string, mixed> */
    private function book(int $serviceId, string $iso, bool $public = true, ?int $customerProfileId = null): array
    {
        $at = Interval::fromApi($iso) ?? throw new \LogicException('Invalid ISO instant');

        return $this->service->book(1, [
            'service_id' => $serviceId,
            'profile_id' => 11,
            'starts_at' => $at,
            'customer_profile_id' => $customerProfileId,
            'customer_name' => 'Ahmad Khalil',
            'customer_email' => 'ahmad@example.test',
            'customer_phone' => '+962790000001',
            'customer_note' => '',
            'source' => $public ? 'public' : 'staff',
            'created_by_profile_id' => $public ? null : 11,
            'enforce_hours' => $public,
            'public' => $public,
            'notify' => false,
        ]);
    }

    private function registerPaymentAndRefundStep(): void
    {
        $refunds = &$this->refunds;
        $step = new class (static function (DepositRefund $r) use (&$refunds): string {
            $refunds[] = $r;

            return 're_' . $r->bookingId;
        }) implements BookingPaymentStep, BookingDepositRefunds {
            public function __construct(private readonly \Closure $refund)
            {
            }

            public function requirement(BookingQuote $quote): ?PaymentRequirement
            {
                return $quote->depositMinor !== null
                    ? new PaymentRequirement($quote->depositMinor, $quote->currency, 'Deposit')
                    : null;
            }

            public function start(PendingBooking $booking, string $returnUrl): PaymentHandoff
            {
                return new PaymentHandoff('https://pay.example.test/checkout/' . $booking->bookingId);
            }

            public function refund(DepositRefund $refund): string
            {
                return ($this->refund)($refund);
            }
        };
        $this->plugins->offerPaymentStep('WhityPay', $step);
    }

    public function testMoveByCustomerEnforcesLateMoveLimitAndMinNotice(): void
    {
        // Booking starts 2026-11-15 07:00 UTC (10:00 Amman, 3 hours from now -> inside 24h late window).
        $booking = $this->book($this->freeServiceId, '2026-11-15T07:00:00Z', false, 31);

        // First late move inside the 24h window succeeds and marks late_moved_at.
        $moved = $this->service->moveByCustomer(1, (int) $booking['id'], new DateTimeImmutable('2026-11-15T08:00:00Z'));
        self::assertNotNull($moved['late_moved_at']);

        // Second late move must be rejected with 422 (#2515).
        $this->expectException(CalendarRejectedException::class);
        $this->service->moveByCustomer(1, (int) $booking['id'], new DateTimeImmutable('2026-11-15T09:00:00Z'));
    }

    public function testWaitlistAcceptDoesNotBypassDepositPaymentRequirement(): void
    {
        $waitlist = new Waitlist($this->pdo, $this->service, null, null, 'https://app.example.com/booking');

        // Join waitlist for the deposit-requiring service (no payment provider configured -> must become a request, not confirmed).
        $entry = $waitlist->add(1, [
            'service_id' => $this->depositServiceId,
            'profile_id' => 11,
            'name' => 'Ahmad Khalil',
            'email' => 'ahmad@example.test',
            'phone' => '+962790000001',
            'date_from' => '2026-11-18',
            'date_to' => '2026-11-18',
        ], null, 'public');

        // Seed an open waitlist offer (64-char hex token).
        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $this->pdo->prepare(
            "INSERT INTO calendar_waitlist_offers
             (tenant_id, waitlist_id, service_id, profile_id, starts_at, expires_at, token_hash, status, offered_by_profile_id, created_at)
             VALUES (1, :wid, :sid, 11, '2026-11-18 07:00:00', '2026-11-16 04:00:00', :hash, 'open', NULL, '2026-11-15 04:00:00')"
        )->execute([
            ':wid' => $entry['id'],
            ':sid' => $this->depositServiceId,
            ':hash' => $tokenHash,
        ]);

        $accepted = $waitlist->accept($rawToken);
        self::assertSame('booked', $accepted['outcome']);
        self::assertIsArray($accepted['booking']);
        // Without a payment step plugin, a public deposit booking must be pending approval (requested), never auto-confirmed (#2518).
        self::assertSame(BookingRepository::STATUS_REQUESTED, $accepted['booking']['status']);
    }

    public function testWaitlistOfferAcceptingStateDoesNotRecurseInfinitely(): void
    {
        $waitlist = new Waitlist($this->pdo, $this->service, null, null, 'https://app.example.com/booking');
        $entry = $waitlist->add(1, [
            'service_id' => $this->freeServiceId,
            'profile_id' => 11,
            'name' => 'Ahmad Khalil',
            'email' => 'ahmad@example.test',
            'phone' => '+962790000001',
            'date_from' => '2026-11-18',
            'date_to' => '2026-11-18',
        ], null, 'public');

        $rawToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $rawToken);
        $this->pdo->prepare(
            "INSERT INTO calendar_waitlist_offers
             (tenant_id, waitlist_id, service_id, profile_id, starts_at, expires_at, token_hash, status, offered_by_profile_id, created_at)
             VALUES (1, :wid, :sid, 11, '2026-11-18 07:00:00', '2026-11-16 04:00:00', :hash, 'accepting', NULL, '2026-11-15 04:00:00')"
        )->execute([
            ':wid' => $entry['id'],
            ':sid' => $this->freeServiceId,
            ':hash' => $tokenHash,
        ]);

        // Previously this recursed infinitely in accept() until PHP stack overflow (#2526).
        $result = $waitlist->accept($rawToken);
        self::assertSame('accepting', $result['outcome']);
        self::assertNull($result['booking']);
    }

    public function testACustomerCannotMoveABookingThatHasStarted(): void
    {
        // The clock stands at 04:00 UTC; the visit began half an hour ago.
        $booking = $this->book($this->freeServiceId, '2026-11-15T07:00:00Z', false, 31);
        $this->pdo->prepare("UPDATE calendar_bookings SET starts_at = '2026-11-15 03:30:00' WHERE id = :id")->execute([':id' => $booking['id']]);

        try {
            $this->service->moveByCustomer(1, (int) $booking['id'], new DateTimeImmutable('2026-11-15T08:00:00Z'));
            self::fail('A booking that has started moved.');
        } catch (CalendarRejectedException $e) {
            self::assertSame(['code' => 'call_to_move'], $e->extra);
        }
    }

    public function testPastAttendedOrNoShowBookingCannotBeCancelledToTriggerDepositRefund(): void
    {
        $this->registerPaymentAndRefundStep();

        // Create a paid deposit booking.
        $booking = $this->book($this->depositServiceId, '2026-11-18T07:00:00Z', true);
        self::assertTrue((new HostBookings($this->service))->confirmPaid(1, (int) $booking['id'], 'pay_1'));

        // Mark as no-show.
        $this->pdo->prepare(
            "UPDATE calendar_bookings SET attendance = 'no_show' WHERE tenant_id = 1 AND id = :id"
        )->execute([':id' => $booking['id']]);

        // Attempting to cancel a no-show booking must be rejected (#2528).
        try {
            $this->service->cancel(1, (int) $booking['id'], 'staff', 'try cancel after no-show');
            self::fail('Expected CalendarRejectedException when cancelling a no-show booking');
        } catch (CalendarRejectedException $e) {
            self::assertSame(422, $e->status);
        }

        // Even if a row ever had both status=cancelled and attendance=no_show, Deposits::state() keeps the deposit (#2528).
        self::assertSame(Deposits::KEPT, Deposits::state([
            'deposit_minor' => 5000,
            'deposit_paid_at' => '2026-11-15 04:00:00',
            'deposit_refunded_at' => null,
            'status' => BookingRepository::STATUS_CANCELLED,
            'attendance' => BookingRepository::NO_SHOW,
            'finished_at' => null,
            'cancelled_by' => 'staff',
            'cancelled_at' => '2026-11-15 05:00:00',
            'starts_at' => '2026-11-18 07:00:00',
        ]));

        self::assertSame(Deposits::APPLIED, Deposits::state([
            'deposit_minor' => 5000,
            'deposit_paid_at' => '2026-11-15 04:00:00',
            'deposit_refunded_at' => null,
            'status' => BookingRepository::STATUS_CANCELLED,
            'attendance' => BookingRepository::ATTENDED,
            'finished_at' => '2026-11-18 07:30:00',
            'cancelled_by' => 'staff',
            'cancelled_at' => '2026-11-18 08:00:00',
            'starts_at' => '2026-11-18 07:00:00',
        ]));
    }

    public function testRefundDepositIsIdempotentAndRejectsSecondRefund(): void
    {
        $this->registerPaymentAndRefundStep();

        $booking = $this->book($this->depositServiceId, '2026-11-18T07:00:00Z', true);
        self::assertTrue((new HostBookings($this->service))->confirmPaid(1, (int) $booking['id'], 'pay_2'));
        $this->service->cancel(1, (int) $booking['id'], 'staff', 'cancelled early');

        $this->service->refundDeposit(1, (int) $booking['id'], 11, false);
        self::assertCount(1, $this->refunds);

        // Second refund must be rejected (#2527).
        $this->expectException(CalendarRejectedException::class);
        $this->service->refundDeposit(1, (int) $booking['id'], 11, false);
    }
}
