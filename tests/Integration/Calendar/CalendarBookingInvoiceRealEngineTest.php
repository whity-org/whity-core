<?php

declare(strict_types=1);

namespace Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Ledger;
use Whity\Core\Accounting\Payments;
use Whity\Core\Accounting\Periods;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Calendar\BookingInvoices;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarRejectedException;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Database\SequenceCounters;
use Whity\Sdk\Contribute\WorkspaceEInvoicing;
use Whity\Sdk\Hooks\Events;

/**
 * Make invoice from a booking (WHIT-1449, design section 39 §9.3, AP.26,
 * MO.1; owner, 28 November 2026). A draft invoice for the booking's
 * services at the prices it kept, made once. An applied deposit is recorded
 * once as a Whity Pay payment with the provider's reference, and settles the
 * invoice when it is issued, so the invoice shows it as paid. A kept or
 * refunded deposit never goes on it. A booking in another currency than the
 * books' is refused; nothing is converted. Real engine.
 */
final class CalendarBookingInvoiceRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const CUSTOMER = 41;

    private PDO $pdo;
    private BookingService $service;
    private BookingInvoices $bookingInvoices;
    private Invoices $invoices;
    private Payments $payments;
    private HookManager $hooks;
    private int $cake;
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (11, 1, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, is_customer, is_supplier) VALUES (41, 1, 'Example Cafe', true, false), (42, 1, 'Jordan Flour Mills', false, true)");
        SchemaFromMigrations::syncSequences($this->pdo);

        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setTenant(1, 'timezone', 'Asia/Amman');
        $settings->setTenant(1, 'calendar.min_notice_minutes', '0');
        $this->now = new DateTimeImmutable('2026-11-15 04:00:00', new DateTimeZone('UTC'));
        $calendar = new CalendarRepository($this->pdo);
        $services = new ServiceRepository($this->pdo);
        $bookings = new BookingRepository($this->pdo);
        $this->service = new BookingService($this->pdo, $calendar, $services, $bookings, $settings, null, clock: fn (): DateTimeImmutable => $this->now);
        $this->cake = $services->insert(1, [
            'name' => ['en' => 'Cake tasting'], 'description' => [], 'duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'price_minor' => 12500, 'currency' => 'JOD', 'bookable_online' => true, 'active' => true, 'sort_order' => 0,
        ]);
        $services->replaceStaff(1, $this->cake, [self::AMRO]);
        $calendar->ensureStaff(1, self::AMRO);
        $calendar->replaceHours(1, self::AMRO, array_map(static fn (int $d): array => ['weekday' => $d, 'start_time' => '09:00', 'end_time' => '17:00'], [1, 2, 3, 4, 5, 6, 7]));

        $db = new AccountingDb($this->pdo);
        $hooks = $this->hooks = new HookManager();
        $books = new AccountingWorkspace($db, static fn (int $t): string => 'JOD');
        $ledger = new Ledger($db, $books, new Periods($db, $books), new SequenceCounters($this->pdo));
        $invDb = new InventoryDb($this->pdo);
        $invWorkspace = new InventoryWorkspace($invDb);
        $units = new UnitCatalog($invDb, $invWorkspace);
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-16');
        $this->invoices = new Invoices(
            $db,
            $books,
            $ledger,
            new Taxes($db, $books),
            new ItemService($invDb, $invWorkspace, $units, static fn (int $t): string => 'JOD'),
            $units,
            new SequenceCounters($this->pdo),
            static fn (int $t): array => ['accounting.invoice_payment_terms_days' => '30'],
            $hooks,
            static fn (): ?WorkspaceEInvoicing => null,
            $clock,
        );
        $this->payments = new Payments($db, $books, $ledger, $this->invoices, new SequenceCounters($this->pdo), $hooks, $clock);
        $this->bookingInvoices = new BookingInvoices($this->pdo, $bookings, $services, $books, $this->invoices, $this->payments, fn (int $t): DateTimeZone => $this->service->settingsFor($t)->zone);
        $this->bookingInvoices->subscribe($hooks);
    }

    public function testADraftInvoiceAtTheBookingsPriceMadeOnce(): void
    {
        $id = $this->booking();

        $made = $this->bookingInvoices->make(1, $id, self::AMRO);

        self::assertFalse($made['repeated']);
        self::assertSame('draft', $made['invoice']['status']);
        self::assertSame(BookingInvoices::DEPOSIT_NONE, $made['deposit']);
        $invoice = $this->invoices->get(1, $made['invoice']['id']);
        self::assertSame(self::CUSTOMER, $invoice['contact_id']);
        self::assertSame('JOD', $invoice['currency']);
        self::assertCount(1, $invoice['lines']);
        self::assertSame('Cake tasting', $invoice['lines'][0]['description']);
        self::assertSame(12500, $invoice['lines'][0]['unit_price_minor'], 'the price the booking kept');
        self::assertSame('Booking on 2026-11-16 10:00 (Asia/Amman)', $invoice['notes']);

        $again = $this->bookingInvoices->make(1, $id, self::AMRO);
        self::assertTrue($again['repeated']);
        self::assertSame($made['invoice']['id'], $again['invoice']['id']);
        self::assertSame($made['invoice'], $this->bookingInvoices->invoiceFor(1, $id));
        self::assertSame(1, $this->rows('acc_invoices'));
    }

    public function testAnAppliedDepositSettlesTheInvoiceWhenItIsIssued(): void
    {
        $id = $this->booking();
        $this->deposit($id, attended: true);

        $made = $this->bookingInvoices->make(1, $id, self::AMRO);
        self::assertSame(BookingInvoices::DEPOSIT_WHEN_ISSUED, $made['deposit']);
        $payment = $this->depositPayment($id);
        self::assertSame(3125, (int) $payment['amount_minor']);
        self::assertSame('whity_pay', $payment['method']);
        self::assertSame('ord-41', $payment['reference'], 'the provider\'s reference');
        self::assertSame('2026-11-15', substr((string) $payment['paid_on'], 0, 10), 'the day it was paid');

        $issued = $this->invoices->issue(1, $made['invoice']['id'], self::AMRO);
        $after = $this->invoices->get(1, $issued['id']);
        self::assertSame('partly_paid', $after['status']);
        self::assertSame(3125, $after['paid_minor']);
        self::assertSame($after['total_minor'] - 3125, $after['due_minor'], 'the rest is due');

        // Pressed again: nothing is recorded or settled twice.
        $again = $this->bookingInvoices->make(1, $id, self::AMRO);
        self::assertSame(BookingInvoices::DEPOSIT_ON_INVOICE, $again['deposit']);
        self::assertSame(1, $this->rows('acc_payments'));
        self::assertSame(3125, $this->invoices->get(1, $issued['id'])['paid_minor']);
    }

    public function testADepositAppliedAfterTheInvoiceWasIssuedSettlesItOnTheNextPress(): void
    {
        $id = $this->booking();
        $made = $this->bookingInvoices->make(1, $id, self::AMRO);
        $this->invoices->issue(1, $made['invoice']['id'], self::AMRO);
        $this->deposit($id, attended: false);
        self::assertSame(BookingInvoices::DEPOSIT_NOT_YET, $this->bookingInvoices->make(1, $id, self::AMRO)['deposit'], 'paid, the visit still to come');

        $this->pdo->exec("UPDATE calendar_bookings SET attendance = 'attended' WHERE id = {$id}");
        self::assertSame(BookingInvoices::DEPOSIT_ON_INVOICE, $this->bookingInvoices->make(1, $id, self::AMRO)['deposit']);
        self::assertSame(3125, $this->invoices->get(1, $made['invoice']['id'])['paid_minor']);
    }

    public function testAReservedDepositIsOnTheInvoiceOnlyOnceItIsTaken(): void
    {
        $id = $this->booking();
        $this->deposit($id, attended: true);
        $this->pdo->exec("INSERT INTO pay_intents (id, tenant_id, reference, gateway, subject_type, subject_id, amount_minor, currency, capture_mode, state, created_at, updated_at)
            VALUES (7, 1, 'pi_7', 'fake', 'booking', {$id}, 3125, 'JOD', 'later', 'authorised', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        $this->pdo->exec("UPDATE calendar_bookings SET payment_intent_id = 7 WHERE id = {$id}");
        $made = $this->bookingInvoices->make(1, $id, self::AMRO);
        $this->invoices->issue(1, $made['invoice']['id'], self::AMRO);
        self::assertSame(BookingInvoices::DEPOSIT_NOT_YET, $made['deposit']);
        self::assertSame(0, $this->rows('acc_payments'), 'nothing was taken yet');

        $this->pdo->exec("UPDATE pay_intents SET state = 'captured', captured_minor = 3000 WHERE id = 7");
        $news = ['tenant_id' => 1, 'payment_id' => 7, 'subject_type' => 'booking', 'subject_id' => $id];
        $this->hooks->dispatch(Events::PAYMENT_CAPTURED, $news);
        $this->hooks->dispatch(Events::PAYMENT_CAPTURED, $news);
        self::assertSame(1, $this->rows('acc_payments'));
        self::assertSame(3000, $this->invoices->get(1, $made['invoice']['id'])['paid_minor'], 'as much as was taken');
    }

    public function testAKeptOrRefundedDepositNeverGoesOnTheInvoice(): void
    {
        $kept = $this->booking('2026-11-16T10:00:00+03:00');
        $this->deposit($kept, attended: false);
        $this->pdo->exec("UPDATE calendar_bookings SET attendance = 'no_show' WHERE id = {$kept}");
        self::assertSame(BookingInvoices::DEPOSIT_NONE, $this->bookingInvoices->make(1, $kept, self::AMRO)['deposit']);

        $refunded = $this->booking('2026-11-16T11:00:00+03:00');
        $this->deposit($refunded, attended: true);
        $this->pdo->exec("UPDATE calendar_bookings SET deposit_refunded_at = '2026-11-16 09:00:00' WHERE id = {$refunded}");
        self::assertSame(BookingInvoices::DEPOSIT_NONE, $this->bookingInvoices->make(1, $refunded, self::AMRO)['deposit']);

        self::assertSame(0, $this->rows('acc_payments'));
    }

    public function testABookingInAnotherCurrencyIsRefusedAndNothingIsConverted(): void
    {
        $id = $this->booking();
        $this->deposit($id, attended: true);
        $this->pdo->exec("UPDATE calendar_bookings SET currency = 'USD' WHERE id = {$id}");

        try {
            $this->bookingInvoices->make(1, $id, self::AMRO);
            self::fail('A USD booking was invoiced in JOD books');
        } catch (CalendarRejectedException $e) {
            self::assertSame('other_currency', $e->extra['code']);
            self::assertSame('This booking is in USD and your books are in JOD. Invoices in other currencies come later, so make this one by hand.', $e->clientMessage);
        }
        self::assertSame(0, $this->rows('acc_invoices'));
        self::assertSame(0, $this->rows('acc_payments'));
    }

    public function testOnlyABookingGoingAheadWithACustomerIsInvoiced(): void
    {
        $noCustomer = $this->booking('2026-11-16T10:00:00+03:00', null);
        $this->pdo->exec("UPDATE calendar_bookings SET customer_name = '' WHERE id = {$noCustomer}");
        $this->expectCode('no_customer', fn () => $this->bookingInvoices->make(1, $noCustomer, self::AMRO));

        $cancelled = $this->booking('2026-11-16T11:00:00+03:00');
        $this->pdo->exec("UPDATE calendar_bookings SET status = 'cancelled' WHERE id = {$cancelled}");
        $this->expectCode('not_invoiceable', fn () => $this->bookingInvoices->make(1, $cancelled, self::AMRO));

        // A supplier, not a customer: accounting says so in plain words.
        $supplier = $this->booking('2026-11-16T12:00:00+03:00', 42);
        try {
            $this->bookingInvoices->make(1, $supplier, self::AMRO);
            self::fail('A supplier was invoiced');
        } catch (CalendarRejectedException $e) {
            self::assertStringContainsString('is not marked as a customer', $e->clientMessage);
            self::assertSame('not_customer', $e->extra['code']);
        }
    }

    public function testSomeoneWhoGaveOnlyANameBecomesACustomerAndIsInvoiced(): void
    {
        $id = $this->booking('2026-11-16T10:00:00+03:00', null);
        $this->pdo->exec("UPDATE calendar_bookings SET customer_name = 'Example Visitor', customer_phone = '079 000 0001' WHERE id = {$id}");

        $made = $this->bookingInvoices->make(1, $id, self::AMRO);

        $contact = $this->contactOf($id);
        self::assertSame('Example Visitor', $contact['name']);
        self::assertSame('0790000001', $contact['mobile'], 'so they are found by it the next time');
        self::assertSame((int) $contact['id'], $this->invoices->get(1, $made['invoice']['id'])['contact_id']);
        self::assertTrue($this->bookingInvoices->make(1, $id, self::AMRO)['repeated']);
        self::assertSame(3, $this->rows('contacts'), 'Made once');
    }

    public function testSomeoneLikeThemInContactsIsOfferedBeforeASecondIsMade(): void
    {
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, mobile, is_customer) VALUES (43, 1, 'Example C.', '+962790000001', true)");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (2, 'Example Salon', 'example-salon')");
        $this->pdo->exec("INSERT INTO contacts (id, tenant_id, name, mobile, is_customer) VALUES (44, 2, 'Example Cafe', '0790000001', true)");
        SchemaFromMigrations::syncSequences($this->pdo);
        $id = $this->booking('2026-11-16T10:00:00+03:00', null);
        $this->pdo->exec("UPDATE calendar_bookings SET customer_phone = '079 000 0001' WHERE id = {$id}");

        try {
            $this->bookingInvoices->make(1, $id, self::AMRO);
            self::fail('A second contact was made without asking');
        } catch (CalendarRejectedException $e) {
            self::assertSame('contact_exists', $e->extra['code']);
            self::assertSame([
                ['id' => 43, 'name' => 'Example C.', 'phone_end' => '0001', 'same_phone' => true, 'is_customer' => true],
                ['id' => self::CUSTOMER, 'name' => 'Example Cafe', 'phone_end' => '', 'same_phone' => false, 'is_customer' => true],
            ], $e->extra['contacts'], 'The same phone first, never a whole number, never another workspace\'s');
        }
        self::assertSame(0, $this->rows('acc_invoices'));
        $this->expectCode('not_offered', fn () => $this->bookingInvoices->make(1, $id, self::AMRO, 42));

        $this->bookingInvoices->make(1, $id, self::AMRO, 43);
        self::assertSame(43, (int) $this->contactOf($id)['id']);
        self::assertSame(3, $this->rows('contacts'), 'None was added');

        $other = $this->booking('2026-11-16T11:00:00+03:00', null);
        $this->bookingInvoices->make(1, $other, self::AMRO, newContact: true);
        self::assertNotSame(self::CUSTOMER, (int) $this->contactOf($other)['id'], 'Somebody else with the same name');
        self::assertSame(4, $this->rows('contacts'));
    }

    /** @return array<string, mixed> */
    private function contactOf(int $bookingId): array
    {
        $stmt = $this->pdo->prepare('SELECT c.* FROM calendar_bookings b JOIN contacts c ON c.id = b.contact_id WHERE b.id = :id');
        $stmt->execute([':id' => $bookingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    public function testAnInvoiceNotMadeFromABookingIsLeftAlone(): void
    {
        $id = $this->booking();
        $this->deposit($id, attended: true);
        $other = $this->invoices->create(1, self::AMRO, [
            'contact_id' => self::CUSTOMER, 'lines' => [['description' => 'Catering', 'unit_price_minor' => 50000]],
        ])['invoice'];

        $this->invoices->issue(1, $other['id'], self::AMRO);

        self::assertSame(0, $this->invoices->get(1, $other['id'])['paid_minor']);
        self::assertSame(0, $this->rows('acc_payments'));
    }

    private function booking(string $at = '2026-11-16T10:00:00+03:00', ?int $contact = self::CUSTOMER): int
    {
        $id = (int) $this->service->book(1, [
            'service_id' => $this->cake, 'profile_id' => self::AMRO, 'starts_at' => new DateTimeImmutable($at),
            'customer_profile_id' => null, 'customer_name' => 'Example Cafe', 'customer_email' => '',
            'customer_phone' => '', 'customer_note' => '', 'source' => 'staff',
            'created_by_profile_id' => self::AMRO, 'enforce_hours' => false, 'public' => false, 'notify' => false,
        ])['id'];
        $this->pdo->exec('UPDATE calendar_bookings SET contact_id = ' . ($contact === null ? 'NULL' : $contact) . " WHERE id = {$id}");

        return $id;
    }

    private function deposit(int $id, bool $attended): void
    {
        // A 25% deposit of JOD 12.500, paid online through the provider.
        $this->pdo->exec("UPDATE calendar_bookings SET deposit_minor = 3125, deposit_paid_at = '2026-11-15 05:00:00', payment_ref = 'ord-41'"
            . ($attended ? ", attendance = 'attended'" : '') . " WHERE id = {$id}");
    }

    /** @return array<string, mixed> */
    private function depositPayment(int $bookingId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM acc_payments WHERE tenant_id = 1 AND external_ref = :ref');
        $stmt->execute([':ref' => 'booking-deposit:' . $bookingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row, 'the deposit was recorded');

        return $row;
    }

    private function rows(string $table): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE tenant_id = 1');
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function expectCode(string $code, \Closure $call): void
    {
        try {
            $call();
            self::fail('Expected ' . $code);
        } catch (CalendarRejectedException $e) {
            self::assertSame($code, $e->extra['code'] ?? null);
        }
    }
}
