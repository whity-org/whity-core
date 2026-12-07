<?php

declare(strict_types=1);

namespace Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarPlugins;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\Deposits;
use Whity\Core\Calendar\Interval;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Payments\BookingDeposits;
use Whity\Core\Payments\Gateways;
use Whity\Core\Payments\PaymentIntents;
use Whity\Core\Payments\PaymentStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Calendar\BookingPaymentStep;
use Whity\Sdk\Calendar\BookingQuote;
use Whity\Sdk\Calendar\PaymentHandoff;
use Whity\Sdk\Calendar\PaymentRequirement;
use Whity\Sdk\Calendar\PendingBooking;
use Whity\Sdk\Payments\GatewayCapabilities;
use Whity\Sdk\Payments\IntentState;
use Whity\Sdk\Payments\PaymentGatewayException;
use Whity\Sdk\Testing\FakePaymentGateway;

/**
 * Booking deposits as payments (WHIT-1518, design section 45 §7.1, AP.26,
 * MK.14): with the gateway a workspace chose, taken when the customer books or
 * reserved until the visit. A workspace that chose none keeps the payment step
 * its plugin gives, exactly as it was. Real engine.
 */
final class BookingDepositPaymentsRealEngineTest extends TestCase
{
    private PDO $pdo;
    private BookingService $service;
    private CalendarPlugins $plugins;
    private PaymentStore $store;
    private Gateways $gateways;
    private PaymentIntents $payments;
    private FakePaymentGateway $card;
    private DateTimeImmutable $now;
    private int $cake;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setTenant(1, 'timezone', 'Asia/Amman');
        $settings->setTenant(1, 'calendar.min_notice_minutes', '0');
        $settings->setTenant(1, 'calendar.late_cancel_hours', '24');

        // Tomorrow at 07:00 in Amman: the payments keep real times.
        $this->now = (new DateTimeImmutable('tomorrow', new DateTimeZone('UTC')))->setTime(4, 0);
        $clock = fn (): DateTimeImmutable => $this->now;
        $calendar = new CalendarRepository($this->pdo);
        $services = new ServiceRepository($this->pdo);
        $rows = new BookingRepository($this->pdo);
        $this->service = new BookingService($this->pdo, $calendar, $services, $rows, $settings, null, clock: $clock);
        $this->plugins = new CalendarPlugins();
        $this->service->setPlugins($this->plugins);
        $this->service->setManageUrlBase('https://bakery.test/booking');

        $this->store = new PaymentStore(new AccountingDb($this->pdo));
        $this->gateways = new Gateways($this->store->db);
        $this->card = new FakePaymentGateway();
        $this->gateways->offer('Fake', $this->card);
        $this->gateways->turn(1, 'fake', true);
        $this->payments = new PaymentIntents($this->store, $this->gateways, clock: $clock);
        $deposits = new BookingDeposits($this->payments, $this->gateways, $rows, fn (): BookingService => $this->service, $clock);
        $this->payments->setSubject(BookingDeposits::SUBJECT, $deposits);
        $this->plugins->setDeposits($deposits);

        $this->cake = $services->insert(1, [
            'name' => ['en' => 'Cake tasting'], 'description' => [], 'duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'price_minor' => 12500, 'currency' => 'JOD', 'bookable_online' => true, 'active' => true, 'sort_order' => 0,
            'deposit' => ['kind' => Deposits::FIXED, 'amount_minor' => 5000],
        ]);
        $services->replaceStaff(1, $this->cake, [11]);
        $calendar->ensureStaff(1, 11);
        $calendar->replaceHours(1, 11, array_map(static fn (int $d): array => ['weekday' => $d, 'start_time' => '09:00', 'end_time' => '17:00'], [1, 2, 3, 4, 5, 6, 7]));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testTheCustomerPaysTheDepositAndTheBookingIsConfirmed(): void
    {
        $this->gateways->setDeposits(1, 'fake', 'now');
        $booking = $this->book('+1 day', '10:00');
        self::assertSame('pending_payment', $booking['status']);
        self::assertSame(5000, $booking['payment']['amount_minor']);
        $intent = $this->intentOf($booking['id']);
        self::assertSame(['booking', $booking['id'], 'now', 'Lina Haddad'], [$intent['subject_type'], $intent['subject_id'], $intent['capture_mode'], $this->store->customerOf(1, $intent['id'])]);
        self::assertSame($booking['payment']['url'], $intent['pay_url']);

        $this->pays($intent);
        $paid = $this->service->bookingOrFail(1, $booking['id']);
        self::assertSame(['confirmed', 'paid', $intent['id'], false], [$paid['status'], $paid['deposit']['state'], $paid['deposit']['payment_id'], $paid['deposit']['held']]);

        // Cancelled in time: the money waits for a person's press, and goes back once.
        $this->service->cancel(1, $booking['id'], 'staff', '', 'business');
        $this->sweep('+10 minutes');
        self::assertSame(0, $this->card->refundedMinor((string) $intent['gateway_ref']));
        $back = $this->service->refundDeposit(1, $booking['id'], 11, false);
        self::assertSame(['refunded', 'Amro Saleh'], [$back['deposit']['state'], $back['deposit']['refunded_by']['name']]);
        self::assertSame(5000, $this->card->refundedMinor((string) $intent['gateway_ref']));
        $this->refused(422, $booking['id']);
    }

    public function testAReservedDepositIsTakenWhenTheyCameOrMissedItAndLetGoWhenCancelledInTime(): void
    {
        $this->gateways->setDeposits(1, 'fake', 'hold');
        $came = $this->reserved('+1 day', '10:00');
        $missed = $this->reserved('+1 day', '11:00');
        $late = $this->reserved('+0 days', '15:00');
        $early = $this->reserved('+3 days', '10:00');
        self::assertTrue($this->service->bookingOrFail(1, $came)['deposit']['held']);
        $this->service->cancel(1, $late, 'customer', '');
        $this->service->cancel(1, $early, 'customer', '');
        $this->sweep('+10 minutes');
        self::assertSame([IntentState::Captured, IntentState::Voided, IntentState::Authorised], array_map(fn (int $id): IntentState => $this->intentOf($id)['state'], [$late, $early, $came]));
        self::assertSame('kept', $this->service->bookingOrFail(1, $late)['deposit']['state']);
        self::assertSame('refunded', $this->service->bookingOrFail(1, $early)['deposit']['state'], 'nothing was taken, so nobody has to press Refund');

        $this->sweep('+1 day');
        $this->now = $this->now->modify('+6 hours');
        $this->service->markAttendance(1, $came, 'attended', 11);
        $this->service->markAttendance(1, $missed, 'no_show', 11);
        $this->sweep('+10 minutes');
        self::assertSame([5000, 5000], array_map(fn (int $id): int => $this->intentOf($id)['captured_minor'], [$came, $missed]));
        self::assertSame(['applied', 'kept'], array_map(fn (int $id): string => $this->service->bookingOrFail(1, $id)['deposit']['state'], [$came, $missed]));
    }

    public function testAReservedDepositIsTakenAsAgreedADayBeforeItIsLost(): void
    {
        $this->gateways->setDeposits(1, 'fake', 'hold');
        // Seven days are held, so a visit after the sixth is paid at once.
        $far = $this->book('+8 days', '10:00');
        self::assertSame('now', $this->intentOf($far['id'])['capture_mode']);

        $id = $this->reserved('+4 days', '10:00');
        $this->service->move(1, $id, Interval::fromApi($this->now->modify('+9 days')->format('Y-m-d') . 'T10:00:00+03:00') ?? $this->now, null, true, false);
        $this->sweep('+3 days');
        self::assertSame(IntentState::Authorised, $this->intentOf($id)['state']);
        $this->sweep('+3 days');
        self::assertSame(IntentState::Captured, $this->intentOf($id)['state']);
        self::assertSame('paid', $this->service->bookingOrFail(1, $id)['deposit']['state']);
    }

    public function testAnUnpaidDepositFreesTheTimeAndALateOneIsTakenOnlyWhileItIsFree(): void
    {
        $this->gateways->setDeposits(1, 'fake', 'now');
        $failed = $this->book('+1 day', '10:00');
        $note = $this->card->customerGivesUp((string) $this->intentOf($failed['id'])['gateway_ref']);
        $this->payments->receive(1, 'fake', $note['body'], $note['headers']);
        self::assertSame('cancelled', $this->service->bookingOrFail(1, $failed['id'])['status']);

        // Nobody paid this one; the time goes to someone else, who does. Then the first one pays after all.
        $slow = $this->book('+1 day', '10:00');
        $slowIntent = $this->intentOf($slow['id']);
        $this->now = $this->now->modify('+1 hour');
        self::assertTrue($this->service->expireHold(1, $slow['id']));
        $quick = $this->book('+1 day', '10:00');
        $this->pays($this->intentOf($quick['id']));
        self::assertSame('confirmed', $this->service->bookingOrFail(1, $quick['id'])['status']);
        $this->pays($slowIntent);
        self::assertSame('expired', $this->service->bookingOrFail(1, $slow['id'])['status']);
        $late = $this->intentOf($slow['id']);
        self::assertSame([IntentState::Captured, 'late'], [$late['state'], $late['problem']]);
        $this->payments->refund(1, $late['id'], null, '', 'person:give-back', 11);
        self::assertNull($this->intentOf($slow['id'])['problem']);

        // One whose hold ended is stopped at the provider too.
        $gone = $this->book('+1 day', '12:00');
        $this->sweep('+2 hours');
        self::assertSame(IntentState::Voided, $this->intentOf($gone['id'])['state']);
    }

    public function testARefundTheProviderDoesNotAnswerIsTriedAgainAndARefusedOneCanBe(): void
    {
        $this->gateways->setDeposits(1, 'fake', 'now');
        $booking = $this->book('+3 days', '10:00');
        $intent = $this->intentOf($booking['id']);
        $this->pays($intent);
        $this->service->cancel(1, $booking['id'], 'customer', '');
        $this->card->failNext(PaymentGatewayException::refused('no'));
        $this->refused(502, $booking['id']);
        $this->card->failNext(PaymentGatewayException::unreachable('timeout'), true);
        $this->refused(503, $booking['id']);
        self::assertSame('to_refund', $this->service->bookingOrFail(1, $booking['id'])['deposit']['state']);
        self::assertSame('refunded', $this->service->refundDeposit(1, $booking['id'], 11, false)['deposit']['state'], 'pressed again, it is the same refund');
        self::assertSame(5000, $this->card->refundedMinor((string) $intent['gateway_ref']));
    }

    public function testARefundMadeAtTheProviderMarksTheBookingToo(): void
    {
        $this->gateways->setDeposits(1, 'fake', 'now');
        $booking = $this->book('+3 days', '10:00');
        $intent = $this->intentOf($booking['id']);
        $this->pays($intent);
        $note = $this->card->refundedAtTheProvider((string) $intent['gateway_ref'], 5000);
        $this->payments->receive(1, 'fake', $note['body'], $note['headers']);
        $deposit = $this->service->bookingOrFail(1, $booking['id'])['deposit'];
        self::assertSame(['refunded', null], [$deposit['state'], $deposit['refunded_by']]);
    }

    public function testAGatewayThatCannotTakeItMakesTheBookingARequest(): void
    {
        $this->gateways->offer('Usd', new FakePaymentGateway('usd', new GatewayCapabilities(redirect: true, currencies: ['USD'])));
        $this->gateways->turn(1, 'usd', true);
        $this->gateways->setDeposits(1, 'usd', 'now');
        self::assertTrue($this->service->depositsConnected(1));
        self::assertSame('requested', $this->book('+1 day', '10:00')['status']);

        $this->gateways->setDeposits(1, 'fake', 'now');
        self::assertNull($this->gateways->depositsOf(1, 'usd'), 'one at a time');
        $this->card->failNext(PaymentGatewayException::notReady('its key was refused'));
        try {
            $this->book('+1 day', '11:00');
            self::fail('It can\'t be paid');
        } catch (CalendarRejectedException $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame(['cancelled'], $this->column("SELECT status FROM calendar_bookings WHERE status <> 'requested'"), 'and the time is free again');
    }

    public function testAWorkspaceThatChoseNoGatewayKeepsItsPluginsStep(): void
    {
        $step = new class implements BookingPaymentStep {
            public function requirement(BookingQuote $quote): ?PaymentRequirement
            {
                return $quote->depositMinor !== null ? new PaymentRequirement($quote->depositMinor, $quote->currency, 'Deposit') : null;
            }

            public function start(PendingBooking $booking, string $returnUrl): PaymentHandoff
            {
                return new PaymentHandoff('https://plugin.example.com/pay/' . $booking->bookingId);
            }
        };
        self::assertFalse($this->service->depositsConnected(1));
        $this->plugins->offerPaymentStep('Plugin', $step);
        self::assertTrue($this->service->depositsConnected(1));
        $booking = $this->book('+3 days', '10:00');
        self::assertSame('https://plugin.example.com/pay/' . $booking['id'], $booking['payment']['url']);
        self::assertSame(0, (int) $this->column('SELECT COUNT(*) FROM pay_intents')[0]);
        self::assertTrue($this->service->confirmPaid(1, $booking['id'], 'plugin_1'));

        // Chosen later, the gateway takes the new ones; the old one is still the plugin's.
        $this->gateways->setDeposits(1, 'fake', 'now');
        self::assertStringStartsWith('https://pay.example.com/', $this->book('+3 days', '11:00')['payment']['url']);
        $this->service->cancel(1, $booking['id'], 'customer', '');
        $this->refused(409, $booking['id']);
        self::assertSame('refunded', $this->service->refundDeposit(1, $booking['id'], 11, true)['deposit']['state']);
    }

    // ---- helpers ----

    /** @return list<mixed> */
    private function column(string $sql): array
    {
        $rows = $this->pdo->query($sql);
        self::assertNotFalse($rows);

        return array_values($rows->fetchAll(PDO::FETCH_COLUMN));
    }

    /** @return array<string, mixed> */
    private function book(string $day, string $time): array
    {
        $start = Interval::fromApi($this->now->modify($day)->format('Y-m-d') . 'T' . $time . ':00+03:00');
        self::assertNotNull($start);

        return $this->service->book(1, [
            'service_id' => $this->cake, 'profile_id' => 11, 'starts_at' => $start,
            'customer_profile_id' => null, 'customer_name' => 'Lina Haddad', 'customer_email' => 'lina@example.com',
            'customer_phone' => '', 'customer_note' => '', 'source' => 'public',
            'created_by_profile_id' => null, 'enforce_hours' => true, 'public' => true, 'notify' => false,
        ]);
    }

    private function reserved(string $day, string $time): int
    {
        $booking = $this->book($day, $time);
        $this->pays($this->intentOf($booking['id']));

        return $booking['id'];
    }

    /** @return array<string, mixed> */
    private function intentOf(int $bookingId): array
    {
        return $this->payments->get(1, (int) $this->column('SELECT payment_intent_id FROM calendar_bookings WHERE id = ' . $bookingId)[0]);
    }

    /** @param array<string, mixed> $intent */
    private function pays(array $intent): void
    {
        $note = $this->card->customerPays((string) $intent['gateway_ref']);
        self::assertTrue($this->payments->receive(1, 'fake', $note['body'], $note['headers']));
    }

    private function sweep(string $after): void
    {
        $this->now = $this->now->modify($after);
        $this->payments->sweep();
    }

    private function refused(int $status, int $bookingId): void
    {
        try {
            $this->service->refundDeposit(1, $bookingId, 11, false);
            self::fail('Refused with ' . $status);
        } catch (CalendarRejectedException $e) {
            self::assertSame($status, $e->status, $e->clientMessage);
        }
    }
}
