<?php

declare(strict_types=1);

namespace Tests\Api;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CustomerAreaApiHandler;
use Whity\Auth\TenantConfinement;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Catalogue\IssuedCoupons;
use Whity\Core\CustomerArea\CustomerRecords;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Loyalty\LoyaltyAccounts;
use Whity\Core\Loyalty\LoyaltyPrograms;
use Whity\Core\Messaging\CoreMessaging;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Proposals\Catalog;
use Whity\Core\Proposals\ProposalAnswers;
use Whity\Core\Proposals\ProposalsFactory;
use Whity\Core\Request;
use Whity\Core\Sales\QuoteConversions;
use Whity\Core\Sales\Quotes;
use Whity\Database\SequenceCounters;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Promotions\NewCoupon;

/**
 * The customer area against a real schema (WHIT-1416, design section 41 §6
 * and §13): a customer sees their own records and nothing else.
 *
 * Example Bakery (1) has two customers, Ahmad (31) and Ibrahim (32). Emad
 * (41) is a customer of Other Bakery (2) only. Amro (11) is staff at Example
 * Bakery. Every cross-customer and cross-workspace read must answer exactly
 * what an id that does not exist answers.
 */
final class CustomerAreaApiHandlerRealEngineTest extends TestCase
{
    private const NOW = '2026-11-25 08:00:00';

    private PDO $pdo;
    private CustomerAreaApiHandler $handler;
    private SettingsService $settings;
    /** @var array<string, mixed>|null */
    private ?array $claims = null;
    private ?\Whity\Auth\RequestSession $sessions = null;

    /** @var list<array{0: int, 1: int, 2: string}> what the invoice PDF was asked for (WHIT-1542) */
    private array $pdfAsked = [];

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'customer', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([11 => 'Amro Saleh', 31 => 'Ahmad Khalil', 32 => 'Ibrahim Mansour', 41 => 'Emad Nasser', 51 => 'Awss Haddad'] as $id => $name) {
            $this->pdo->exec(
                "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                 VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
            );
        }
        foreach ([31 => 'ahmad@example.test', 32 => 'ibrahim@example.test', 41 => 'emad@example.test'] as $id => $email) {
            $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by) VALUES ({$id}, '{$email}', true, true, 'link')");
        }
        // Awss's address was never confirmed.
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES (51, 'awss@example.test', false, true)");
        foreach ([[11, 1, 'member'], [31, 1, 'customer'], [32, 1, 'customer'], [41, 2, 'customer'], [51, 1, 'customer']] as [$p, $t, $kind]) {
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$p}, {$t}, 901, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
        // Contacts: Ahmad's is linked; Ibrahim's carries his verified address
        // but is not linked yet; Awss's carries her unverified address.
        $this->pdo->exec(
            "INSERT INTO contacts (id, tenant_id, name, email, is_customer, is_supplier, profile_id) VALUES
             (61, 1, 'Ahmad Khalil', 'ahmad@example.test', true, false, 31),
             (62, 1, 'Ibrahim Mansour', 'IBRAHIM@example.test', true, false, NULL),
             (63, 1, 'Awss Haddad', 'awss@example.test', true, false, NULL),
             (64, 2, 'Emad Nasser', 'emad@example.test', true, false, 41)"
        );
        $this->pdo->exec(
            "INSERT INTO sales_quotes (id, tenant_id, number, revision, status, contact_id, issue_date, valid_until, currency, total_minor, subtotal_minor, tax_minor)
             VALUES (71, 1, 'Q-0001', 0, 'sent', 61, '2026-11-20', '2026-12-20', 'JOD', 49000, 49000, 0),
                    (72, 1, 'Q-0002', 0, 'sent', 62, '2026-11-21', '2026-12-21', 'JOD', 12000, 12000, 0),
                    (73, 1, 'Q-0003', 0, 'draft', 61, '2026-11-22', '2026-12-22', 'JOD', 5000, 5000, 0),
                    (74, 2, 'Q-0001', 0, 'sent', 64, '2026-11-22', '2026-12-22', 'USD', 3000, 3000, 0)"
        );
        $this->pdo->exec(
            "INSERT INTO acc_invoices (id, tenant_id, kind, number, status, contact_id, issue_date, due_date, currency, subtotal_minor, tax_minor, total_minor, paid_minor, credited_minor)
             VALUES (81, 1, 'sale', 'INV-0001', 'issued', 61, '2026-11-01', '2026-11-15', 'JOD', 30000, 0, 30000, 10000, 0),
                    (82, 1, 'sale', 'INV-0002', 'draft', 61, '2026-11-02', '2026-11-16', 'JOD', 1000, 0, 1000, 0, 0),
                    (83, 1, 'purchase', 'B-0001', 'issued', 61, '2026-11-02', '2026-11-16', 'JOD', 1000, 0, 1000, 0, 0),
                    (84, 1, 'sale', 'INV-0003', 'issued', 62, '2026-11-03', '2026-11-17', 'JOD', 2000, 0, 2000, 0, 0)"
        );
        // Bookings: Ahmad's own (by profile), one made with his verified
        // address, one someone else made with his number (another email), and
        // Ibrahim's.
        $this->pdo->exec(
            "INSERT INTO calendar_services (id, tenant_id, name, duration_minutes, price_minor, currency, bookable_online, active)
             VALUES (91, 1, '{\"en\":\"Cake tasting\",\"ar\":\"تذوق الكعك\"}', 30, 12500, 'JOD', true, true)"
        );
        $booking = "INSERT INTO calendar_bookings (id, tenant_id, service_id, profile_id, customer_profile_id, customer_name, customer_email, starts_at, ends_at, blocks_from, blocks_until, status, source, contact_id, created_at)
                    VALUES (%d, 1, 91, 11, %s, '%s', '%s', '%s', '%s', '%s', '%s', 'confirmed', 'public', %d, CURRENT_TIMESTAMP)";
        foreach ([
            [101, '31', 'Ahmad', 'ahmad@example.test', '2026-12-01 09:00:00', 61],
            [102, 'NULL', 'Ahmad', 'AHMAD@example.test', '2026-12-02 09:00:00', 61],
            [103, 'NULL', 'Someone else', 'someone@example.test', '2026-12-03 09:00:00', 61],
            [104, '32', 'Ibrahim', 'ibrahim@example.test', '2026-12-04 09:00:00', 62],
            [105, '31', 'Ahmad', 'ahmad@example.test', '2026-11-01 09:00:00', 61],
        ] as [$id, $cp, $name, $email, $start, $contact]) {
            $end = (new DateTimeImmutable($start))->modify('+30 minutes')->format('Y-m-d H:i:s');
            $this->pdo->exec(sprintf($booking, $id, $cp, $name, $email, $start, $end, $start, $end, $contact));
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->handler = $this->handler();
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** WHIT-1745: private chats answer in the workspace of the address, to its own people alone. */
    public function testPrivateChatsAreReachedByThePeopleOfTheHandleOnly(): void
    {
        $registry = new \Whity\Core\Chat\Lists\ChatListRegistry();
        $rule = new \Whity\Core\Chat\Lists\PrivateChatRule($this->pdo, $registry);
        $repo = new \Whity\Core\Chat\ChatRepository($this->pdo);
        $settings = new \Whity\Core\Chat\PrivateChats\PrivateChatSettings($this->pdo, new \Whity\Core\Chat\PrivateChats\PrivateChatModerators($rule, static fn (): bool => true));
        $groups = new \Whity\Core\Chat\PrivateChats\PrivateGroups($this->pdo, $repo, $rule, $settings, $registry, new \Whity\Core\Chat\Lists\ChatListCopy($this->pdo, $registry));
        $directs = new \Whity\Core\Chat\PrivateChats\PrivateDirects($this->pdo, $repo, $rule, $settings, new \Whity\Core\Chat\PrivateChats\PrivateChatStaff($this->pdo, static fn (): DateTimeZone => new DateTimeZone('UTC')), $groups);
        $router = new \Whity\Core\Router();
        $router->register('GET', '/api/me/private-chats/{id:\d+}', static fn (Request $r, array $p): \Whity\Core\Response => \Whity\Core\Response::json(['who' => $r->user->profile_id ?? null, 'where' => TenantContext::getTenantId(), 'chat' => $p['id']]), null);
        $door = new \Whity\Api\CustomerPrivateChats($router, new \Whity\Core\Chat\PrivateChats\PrivateChatHome($rule, $groups, $directs));
        $this->handler = $this->handler(static fn (): \Whity\Api\CustomerPrivateChats => $door);

        self::assertSame(401, $this->call('privateChat', 'example-bakery', ['rest' => '7'])['status']);
        // Their session is in another workspace, or in none: the address decides.
        $this->as(31, ['tenant_id' => 2]);
        self::assertSame(['who' => 31, 'where' => 1, 'chat' => '7'], $this->call('privateChat', 'example-bakery', ['rest' => '7'])['body']);
        self::assertSame(404, $this->call('privateChat', 'other-bakery', ['rest' => '7'])['status'], 'not a customer there');
        self::assertSame(404, $this->call('privateChat', 'no-such-place', ['rest' => '7'])['status']);
        self::assertFalse($this->call('conversations', 'example-bakery')['body']['data']['private_chats']);
        $this->as(41);
        self::assertSame(404, $this->call('privateChat', 'example-bakery', ['rest' => '7'])['status'], 'a customer of another workspace');
    }

    public function testSignedOutSeesTheFrontDoorAndNoTabs(): void
    {
        $out = $this->call('area', 'example-bakery');

        self::assertSame(200, $out['status']);
        self::assertSame('Example Bakery', $out['body']['data']['workspace']['name']);
        self::assertNull($out['body']['data']['me']);
        self::assertSame([], $out['body']['data']['tabs']);
        self::assertSame(401, $this->call('home', 'example-bakery')['status']);
        self::assertSame(401, $this->call('bills', 'example-bakery')['status']);
    }

    /**
     * WHIT-1534: an account named after its address ("ahmad") is greeted by
     * the name the workspace knows the person by, on their contact here. A
     * name the person gave themselves stays theirs.
     */
    public function testTheAreaUsesTheContactsNameWhenTheAccountIsNamedAfterItsAddress(): void
    {
        $this->as(31);
        self::assertSame('Ahmad Khalil', $this->call('area', 'example-bakery')['body']['data']['me']['name']);

        $this->pdo->exec("UPDATE profiles SET display_name = 'ahmad' WHERE id = 31");
        $this->pdo->exec("UPDATE contacts SET name = 'Ahmad K.' WHERE id = 61");
        self::assertSame('Ahmad K.', $this->call('area', 'example-bakery')['body']['data']['me']['name']);

        $this->pdo->exec("UPDATE profiles SET display_name = 'Abu Khalil' WHERE id = 31");
        self::assertSame('Abu Khalil', $this->call('area', 'example-bakery')['body']['data']['me']['name']);
    }

    public function testAnUnknownHandleAndTheSystemWorkspaceAreNotHere(): void
    {
        $this->as(31);
        self::assertSame(404, $this->call('area', 'no-such-place')['status']);
        self::assertSame(404, $this->call('home', 'no-such-place')['status']);
    }

    public function testACustomerSeesOnlyTheirOwnBills(): void
    {
        $this->as(31);
        $bills = $this->call('bills', 'example-bakery')['body']['data']['bills'];

        $seen = array_map(static fn (array $b): string => $b['kind'] . ':' . $b['id'], $bills);
        sort($seen);
        // Not the draft quote (73), the draft invoice (82), the supplier bill
        // (83), nor anything of Ibrahim's or of the other workspace.
        self::assertSame(['invoice:81', 'quote:71'], $seen);
        $invoice = array_values(array_filter($bills, static fn (array $b): bool => $b['kind'] === 'invoice'))[0];
        self::assertSame(20000, $invoice['due_minor']);
        self::assertTrue($invoice['overdue']);
    }

    public function testACustomerSeesTheirOwnSalesOrdersButNotACancelledOneOrAnothers(): void
    {
        // WHIT-1584: Ahmad's open order (111) and cancelled one (112), and
        // Ibrahim's (113).
        $this->pdo->exec(
            "INSERT INTO sales_orders (id, tenant_id, number, status, contact_id, order_date, expected_on, currency, subtotal_minor, tax_minor, total_minor, customer_ref, notes)
             VALUES (111, 1, 'SO-0001', 'partly_delivered', 61, '2026-11-20', '2026-12-01', 'JOD', 45000, 0, 45000, 'PO 77', 'Team only: nut allergy'),
                    (112, 1, 'SO-0002', 'cancelled', 61, '2026-11-21', NULL, 'JOD', 1000, 0, 1000, '', ''),
                    (113, 1, 'SO-0003', 'open', 62, '2026-11-22', NULL, 'JOD', 2000, 0, 2000, '', '')"
        );
        $this->pdo->exec(
            "INSERT INTO sales_order_lines (tenant_id, order_id, position, description, quantity, quantity_decimals, delivered_quantity, invoiced_quantity, needs_delivery, price_minor, discount_bp, tax_category, tax_bp, line_total_minor)
             VALUES (1, 111, 1, 'Birthday cake', 4, 0, 1, 0, false, 11250, 0, '', 0, 45000)"
        );
        $this->as(31);

        $orders = array_values(array_filter($this->call('bills', 'example-bakery')['body']['data']['bills'], static fn (array $b): bool => $b['kind'] === 'order'));
        self::assertSame([111], array_column($orders, 'id'));

        $one = $this->call('order', 'example-bakery', ['id' => '111']);
        self::assertSame(200, $one['status']);
        self::assertSame('SO-0001', $one['body']['data']['number']);
        self::assertStringNotContainsString('nut allergy', (string) json_encode($one['body']), "the team's notes are not the customer's");
        self::assertSame(404, $this->call('order', 'example-bakery', ['id' => '113'])['status'], "Ibrahim's order answers like none");
        self::assertSame(404, $this->call('order', 'example-bakery', ['id' => '112'])['status'], 'a cancelled order is gone from the area');
        self::assertSame(404, $this->call('order', 'example-bakery', ['id' => '999'])['status']);
    }

    public function testAProposalIsReadAndAnsweredPhaseByPhase(): void
    {
        $catalog = new Catalog(new InventoryDb($this->pdo), static fn (int $t): string => 'JOD');
        $proposals = ProposalsFactory::reader($this->pdo, $this->settings);
        $catalogId = $catalog->createCatalog(1, ['name' => ['en' => 'Apps', 'ar' => 'التطبيقات']], 11)['id'];
        $draft = $proposals->create(1, 11, ['catalog_id' => $catalogId, 'title' => 'Ordering app', 'contact_id' => 61])['proposal']['id'];
        foreach (['Ordering' => 'الطلب', 'Delivery' => 'التوصيل'] as $en => $ar) {
            $group = $catalog->createGroup(1, $catalogId, ['key' => strtolower($en), 'name' => ['en' => $en, 'ar' => $ar], 'is_phase' => true])['id'];
            $option = $catalog->createOption(1, $catalogId, [
                'key' => strtolower($en) . '-app', 'group_id' => $group, 'name' => ['en' => $en . ' app', 'ar' => $ar], 'pricing' => 'fixed', 'fixed_price_minor' => 900000,
                'includes' => ['en' => 'Menu', 'ar' => 'القائمة'], 'excludes' => ['en' => 'Cards', 'ar' => 'البطاقات'],
            ], 11)['id'];
            $catalog->publish(1, $option, '', 11);
            $proposals->addItem(1, $draft, ['option_id' => $option]);
        }
        $this->as(31);
        $id = ['id' => (string) $draft];
        self::assertSame(404, $this->call('proposal', 'example-bakery', $id)['status'], 'not sent yet');
        $sent = $proposals->send(1, $draft, 11)['proposal'];
        [$ordering, $delivery] = array_column($sent['contracts'], 'phase_id');

        $row = array_values(array_filter($this->call('bills', 'example-bakery')['body']['data']['bills'], static fn (array $b): bool => ($b['proposal']['phase']['en'] ?? '') === 'Ordering'))[0];
        self::assertSame([$draft, $sent['number'], 'Ordering app', true], [$row['proposal']['id'], $row['proposal']['number'], $row['proposal']['title'], $row['waiting']]);
        // Its quote points to it, and cannot be answered without the record.
        $quote = ['id' => (string) $row['id']];
        self::assertSame($draft, $this->call('quote', 'example-bakery', $quote)['body']['data']['proposal_id']);
        self::assertSame(409, $this->call('acceptQuote', 'example-bakery', $quote, 'POST', [])['status']);
        self::assertSame(409, $this->call('declineQuote', 'example-bakery', $quote, 'POST', [])['status']);

        $page = $this->call('proposal', 'example-bakery', $id);
        self::assertSame([200, ['sent', 'sent'], 'Example Bakery'], [$page['status'], array_column($page['body']['data']['phases'], 'status'), $page['body']['data']['workspace']['name']]);
        self::assertSame(404, $this->call('proposalPdf', 'example-bakery', $id)['status'], 'no PDF was kept');
        $phase = $id + ['phaseId' => (string) $ordering];
        self::assertSame(422, $this->call('acceptPhase', 'example-bakery', $phase, 'POST', ['name' => 'Ahmad Khalil'])['status'], 'not ticked');
        $answered = $this->call('acceptPhase', 'example-bakery', $phase, 'POST', ['name' => 'Ahmad Khalil', 'agreed' => true, 'language' => 'en']);
        self::assertSame([200, ['accepted', 'sent']], [$answered['status'], array_column($answered['body']['data']['phases'], 'status')]);
        $kept = json_decode((string) $this->scalar('SELECT evidence FROM prop_phase_quotes WHERE id = ' . $ordering), true);
        self::assertSame(['Ahmad Khalil', 31, 'online'], [$kept['name'], $kept['signed_in_profile_id'], $kept['how']]);
        self::assertSame(409, $this->call('acceptPhase', 'example-bakery', $phase, 'POST', ['name' => 'Ahmad Khalil', 'agreed' => true])['status']);
        $declined = $this->call('declinePhase', 'example-bakery', $id + ['phaseId' => (string) $delivery], 'POST', ['reason' => 'Later']);
        self::assertSame([200, ['accepted', 'declined']], [$declined['status'], array_column($declined['body']['data']['phases'], 'status')]);

        // Nobody else's, and not through another workspace.
        $missing = $this->call('proposal', 'example-bakery', ['id' => '999999']);
        $this->as(32);
        self::assertSame($missing, $this->call('proposal', 'example-bakery', $id));
        self::assertSame(404, $this->call('acceptPhase', 'example-bakery', $phase, 'POST', ['name' => 'Ibrahim Mansour', 'agreed' => true])['status']);
        self::assertSame(404, $this->call('declinePhase', 'example-bakery', $phase, 'POST', [])['status']);
        $this->as(41);
        self::assertSame(404, $this->call('proposal', 'other-bakery', $id)['status']);
    }

    public function testAnotherCustomersRecordsAnswerExactlyLikeMissingOnes(): void
    {
        $this->as(31);
        $missing = $this->call('quote', 'example-bakery', ['id' => '999999']);
        $theirs = $this->call('quote', 'example-bakery', ['id' => '72']);
        self::assertSame(404, $missing['status']);
        self::assertSame($missing, $theirs);

        self::assertSame(404, $this->call('invoice', 'example-bakery', ['id' => '84'])['status']);
        self::assertSame(404, $this->call('invoice', 'example-bakery', ['id' => '82'])['status'], 'a draft is not the customer\'s yet');
        self::assertSame(404, $this->call('invoice', 'example-bakery', ['id' => '83'])['status'], 'a supplier bill is never shown');
        self::assertSame(404, $this->call('booking', 'example-bakery', ['id' => '104'])['status']);
        self::assertSame(404, $this->call('cancelBooking', 'example-bakery', ['id' => '104'], 'POST', [])['status']);
        self::assertSame(404, $this->call('acceptQuote', 'example-bakery', ['id' => '72'], 'POST', [])['status']);
        self::assertSame('sent', $this->scalar('SELECT status FROM sales_quotes WHERE id = 72'));
    }

    public function testACustomerDownloadsOnlyTheirOwnIssuedInvoicesPdfInTheirLanguage(): void
    {
        $this->as(31);
        $request = new Request('GET', '/api/v1/customer-area/example-bakery/bills/invoices/81/pdf', [], '');
        $own = $this->handler->invoicePdf($request, ['handle' => 'example-bakery', 'id' => '81']);
        self::assertSame(200, $own->getStatusCode());
        self::assertSame("%PDF-1.4 81 %%EOF", $own->getBody());
        self::assertSame('application/pdf', array_change_key_case($own->getHeaders())['content-type'] ?? null);
        self::assertSame([[1, 81, 'en']], $this->pdfAsked);

        foreach (['84' => "someone else's", '82' => 'a draft', '83' => 'a supplier bill', '999999' => 'missing'] as $id => $why) {
            self::assertSame(404, $this->call('invoicePdf', 'example-bakery', ['id' => (string) $id])['status'], $why);
        }
        self::assertSame(404, $this->call('invoicePdf', 'other-bakery', ['id' => '81'])['status'], 'not through another workspace');
        self::assertCount(1, $this->pdfAsked, 'nothing is made for an invoice that is not theirs');

        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = 31");
        self::assertSame(200, $this->call('invoicePdf', 'example-bakery', ['id' => '81'])['status']);
        self::assertSame([[1, 81, 'en'], [1, 81, 'ar']], $this->pdfAsked);

        $this->claims = null;
        self::assertSame(401, $this->call('invoicePdf', 'example-bakery', ['id' => '81'])['status']);
    }

    public function testAnotherWorkspacesRecordsAreNotReachableThroughThisHandle(): void
    {
        $this->as(41);
        // Emad is not a customer of Example Bakery at all.
        self::assertSame(404, $this->call('home', 'example-bakery')['status']);
        self::assertSame('none', $this->call('area', 'example-bakery')['body']['data']['me']['state']);
        // And his own quote is not reachable by id through Example Bakery.
        self::assertSame(404, $this->call('quote', 'example-bakery', ['id' => '74'])['status']);
        self::assertSame(200, $this->call('quote', 'other-bakery', ['id' => '74'])['status']);
    }

    public function testBookingsShowOnlyThoseMadeByThePersonOrWithAVerifiedAddress(): void
    {
        $this->as(31);
        $upcoming = $this->call('bookings', 'example-bakery')['body']['data']['bookings'];
        self::assertSame([101, 102], array_map(static fn (array $b): int => $b['id'], $upcoming));
        self::assertSame('Cake tasting', $upcoming[0]['service_name']['en']);
        self::assertSame([105], array_map(static fn (array $b): int => $b['id'], $this->call('bookings', 'example-bakery', [], 'GET', null, '?when=past')['body']['data']['bookings']));
        // Made with his number but someone else's email: not his to see.
        self::assertSame(404, $this->call('booking', 'example-bakery', ['id' => '103'])['status']);
    }

    public function testACustomerCancelsTheirOwnBooking(): void
    {
        $this->as(31);
        $out = $this->call('cancelBooking', 'example-bakery', ['id' => '101'], 'POST', ['reason' => 'Travelling']);

        self::assertSame(200, $out['status']);
        self::assertSame('cancelled', $this->scalar('SELECT status FROM calendar_bookings WHERE id = 101'));
    }

    public function testOpeningTheAreaLinksAContactOnlyByAVerifiedAddress(): void
    {
        $this->as(32);
        $area = $this->call('area', 'example-bakery')['body']['data'];
        self::assertSame('customer', $area['me']['state']);
        self::assertSame('32', (string) $this->scalar('SELECT profile_id FROM contacts WHERE id = 62'));
        self::assertContains('bills', array_column($area['tabs'], 'id'));
        // A quote to answer and an invoice with something due.
        self::assertSame(2, array_values(array_filter($area['tabs'], static fn (array $t): bool => $t['id'] === 'bills'))[0]['count']);
        self::assertSame(200, $this->call('quote', 'example-bakery', ['id' => '72'])['status']);

        $this->as(51);
        $this->call('area', 'example-bakery');
        self::assertNull($this->scalar('SELECT profile_id FROM contacts WHERE id = 63'), 'an unverified address never links');
        self::assertSame([], $this->call('bills', 'example-bakery')['body']['data']['bills']);
    }

    public function testStaffSeeTheAreaAsACustomerWithNothingOfTheWorkspaces(): void
    {
        $this->as(11);
        $area = $this->call('area', 'example-bakery')['body']['data'];

        self::assertSame('customer', $area['me']['state']);
        self::assertTrue($area['me']['staff']);
        self::assertSame([], $this->call('bills', 'example-bakery')['body']['data']['bills']);
        self::assertSame(409, $this->call('leave', 'example-bakery', [], 'POST', [])['status']);
    }

    /** A new address on a contact with bills opens them only once somebody who may read them says so. */
    public function testAChangedAddressWaitsForAColleagueWhenThereAreBills(): void
    {
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch) VALUES (71, 'Lina', 'x', false, 0, 0)");
        $this->pdo->exec("INSERT INTO memberships (tenant_id, profile_id, role_id, status, kind) SELECT 1, 71, role_id, 'active', 'customer' FROM memberships WHERE profile_id = 31 AND tenant_id = 1 LIMIT 1");
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by) VALUES (71, 'second@example.test', true, true, 'link')");
        $contacts = new \Whity\Core\Contacts\ContactService(new \Whity\Core\Contacts\ContactRepository($this->pdo), new \Whity\Core\Contacts\ContactTags($this->pdo));
        $bills = function (): array {
            $this->as(71);
            $this->call('area', 'example-bakery');

            return $this->call('bills', 'example-bakery')['body']['data']['bills'] ?? [];
        };

        $changed = $contacts->update(1, 61, ['email' => 'second@example.test'], static fn (string $p): bool => $p === 'contacts:write', 11);
        self::assertNull($changed['profile_id']);
        self::assertTrue($changed['link_waits']);
        self::assertSame([], $bills());
        foreach ([['profile_id' => 71], ['link_confirmed' => true]] as $try) {
            try {
                $contacts->update(1, 61, $try, static fn (string $p): bool => $p === 'contacts:write', 11);
                self::fail('confirmed without the rights');
            } catch (\Whity\Core\Contacts\ContactRejectedException) {
                self::assertSame([], $bills());
            }
        }
        // Not by the person whose address it is either, even with every right.
        foreach ([['profile_id' => 71], ['link_confirmed' => true]] as $try) {
            try {
                $contacts->update(1, 61, $try, static fn (string $p): bool => true, 71);
                self::fail('confirmed their own address');
            } catch (\Whity\Core\Contacts\ContactRejectedException) {
                self::assertSame([], $bills());
            }
        }
        self::assertFalse($contacts->update(1, 61, ['link_confirmed' => true], static fn (string $p): bool => true, 51)['link_waits']);
        self::assertNotSame([], $bills());

        // A contact without any keeps the short way: its address is enough.
        $new = $contacts->create(1, ['name' => 'Lina', 'email' => 'first@example.test'], 11)['id'];
        self::assertFalse($contacts->update(1, $new, ['email' => 'second@example.test'], null, 11)['link_waits']);
        // A proposal alone is something to protect too.
        $this->pdo->exec("INSERT INTO prop_catalogs (id, tenant_id, name, currency) VALUES (901, 1, 'Cakes', 'USD')");
        $this->pdo->exec("INSERT INTO prop_proposals (tenant_id, title, catalog_id, contact_id, currency, valid_until) VALUES (1, 'Wedding cake', 901, {$new}, 'USD', '2030-01-01')");
        self::assertTrue($contacts->update(1, $new, ['email' => 'third@example.test'], null, 11)['link_waits']);

        // So are points on a loyalty card; an empty card is not.
        $member = $contacts->create(1, ['name' => 'Lina', 'email' => 'fourth@example.test'], 11)['id'];
        $this->pdo->exec("INSERT INTO loy_programs (id, tenant_id, kind, name, names, earn_rules) VALUES (901, 1, 'points', 'Cake club', '{}', '{}')");
        $this->pdo->exec("INSERT INTO loy_accounts (tenant_id, program_id, contact_id, code, balance) VALUES (1, 901, {$member}, 'CARD00000901', 0)");
        self::assertFalse($contacts->update(1, $member, ['email' => 'fifth@example.test'], null, 11)['link_waits']);
        $this->pdo->exec("UPDATE loy_accounts SET balance = 40 WHERE contact_id = {$member}");
        self::assertTrue($contacts->update(1, $member, ['email' => 'sixth@example.test'], null, 11)['link_waits']);
    }

    /** Whoever keeps the contacts doesn't get a customer's bills by it: a colleague makes the link, and it is written down. */
    public function testStaffDoNotBecomeACustomerByEditingTheContact(): void
    {
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by) VALUES (11, 'amro@example.test', true, true, 'link')");
        $contacts = new \Whity\Core\Contacts\ContactService(
            new \Whity\Core\Contacts\ContactRepository($this->pdo),
            new \Whity\Core\Contacts\ContactTags($this->pdo),
            null,
            null,
            new \Whity\Core\Audit\AuditLogger($this->pdo),
        );
        $this->as(11);

        try {
            $contacts->update(1, 61, ['profile_id' => 11], null, 11);
            self::fail('linked to themselves');
        } catch (\Whity\Core\Contacts\ContactRejectedException $e) {
            self::assertSame('profile_id', $e->extra['field']);
        }
        $contacts->update(1, 61, ['email' => 'amro@example.test', 'profile_id' => null], null, 11);
        $this->call('area', 'example-bakery');
        self::assertSame(404, $this->quoteStatus());
        self::assertSame([], $this->call('bills', 'example-bakery')['body']['data']['bills']);

        // Every right but one is not enough; with all of them the link opens nothing new.
        foreach (\Whity\Core\Contacts\ContactLinks::OPENS as $missing) {
            try {
                $contacts->update(1, 61, ['profile_id' => 11], static fn (string $p): bool => $p !== $missing, 11);
                self::fail('linked without ' . $missing);
            } catch (\Whity\Core\Contacts\ContactRejectedException) {
                self::assertSame(404, $this->quoteStatus());
            }
        }
        // The address was changed to Amro's own, so somebody else confirms it first.
        try {
            $contacts->update(1, 61, ['profile_id' => 11], static fn (string $p): bool => true, 11);
            self::fail('confirmed their own address');
        } catch (\Whity\Core\Contacts\ContactRejectedException) {
            self::assertSame(404, $this->quoteStatus());
        }
        $contacts->update(1, 61, ['link_confirmed' => true], static fn (string $p): bool => true, 51);
        $contacts->update(1, 61, ['profile_id' => 11], static fn (string $p): bool => true, 11);
        self::assertSame(200, $this->quoteStatus());
        $contacts->update(1, 61, ['profile_id' => null], null, 11);

        // A colleague may say that this customer works here too, when they may read it all themselves.
        try {
            $contacts->update(1, 61, ['profile_id' => 11], static fn (string $p): bool => $p !== 'invoices:read', 51);
            self::fail('linked by somebody who may not read the bills');
        } catch (\Whity\Core\Contacts\ContactRejectedException $e) {
            self::assertSame(['field' => 'profile_id', 'missing' => ['invoices:read']], $e->extra);
            self::assertStringContainsString('See invoices and credit notes', $e->getMessage());
        }
        $contacts->update(1, 61, ['profile_id' => 11], static fn (string $p): bool => true, 51);
        self::assertSame(200, $this->quoteStatus());
        $contacts->update(1, 61, ['profile_id' => 11, 'name' => 'Amro Saleh'], null, 11);
        $log = $this->pdo->query("SELECT action, actor_user_id FROM audit_log WHERE target_type = 'contact' ORDER BY id");
        self::assertNotFalse($log);
        self::assertSame(
            [['contact.unlinked', 11], ['contact.address_confirmed', 51], ['contact.linked', 11], ['contact.unlinked', 11], ['contact.linked', 51]],
            array_map(static fn (array $r): array => [$r[0], (int) $r[1]], $log->fetchAll(PDO::FETCH_NUM)),
        );
    }

    /** @phpstan-impure the contact changes between calls */
    private function quoteStatus(): int
    {
        return $this->call('quote', 'example-bakery', ['id' => '71'])['status'];
    }

    public function testASessionConfinedToAnotherWorkspaceIsTreatedAsSignedOut(): void
    {
        $this->as(31, [TenantConfinement::CLAIM => 2]);

        self::assertNull($this->call('area', 'example-bakery')['body']['data']['me']);
        self::assertSame(401, $this->call('home', 'example-bakery')['status']);
    }

    public function testTurningTheAreaOffClosesItButKeepsTheFrontDoor(): void
    {
        $this->settings->setTenant(1, 'customer_area.enabled', 'false');
        $this->as(31);

        $area = $this->call('area', 'example-bakery')['body']['data'];
        self::assertFalse($area['enabled']);
        self::assertNull($area['me']);
        self::assertSame(404, $this->call('bills', 'example-bakery')['status']);
    }

    public function testHiddenTabsStayHiddenAndOrderIsKept(): void
    {
        $this->settings->setTenant(1, 'customer_area.hidden_tabs', '["bookings"]');
        $this->as(31);

        self::assertNotContains('bookings', array_column($this->call('area', 'example-bakery')['body']['data']['tabs'], 'id'));
    }

    public function testACustomerLeavesAndTheBusinessKeepsTheRecords(): void
    {
        $this->as(31);
        self::assertSame(200, $this->call('leave', 'example-bakery', [], 'POST', [])['status']);

        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM memberships WHERE profile_id = 31 AND tenant_id = 1"));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM sales_quotes WHERE id = 71'));
        self::assertSame(404, $this->call('home', 'example-bakery')['status']);
    }

    /** WHIT-1617: somebody who signed in with a code finds what they sent, and only that. */
    public function testHomeListsTheFormsThePersonSentHere(): void
    {
        $this->pdo->exec("INSERT INTO forms (id, tenant_id, form_key, name, status) VALUES (70, 1, 'application', 'Application', 'published')");
        foreach ([71 => 31, 72 => 32] as $id => $person) {
            $this->pdo->exec("INSERT INTO form_submissions (id, tenant_id, form_id, form_version, submitted_by_profile_id, submitted_at, created_at) VALUES ({$id}, 1, 70, 1, {$person}, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }

        $this->as(31);
        $sent = $this->call('home', 'example-bakery')['body']['data']['sent_forms'];
        self::assertSame([71], array_column($sent, 'id'));
        self::assertSame('not routed', $sent[0]['state']);
        self::assertArrayNotHasKey('data', $sent[0], 'where it is, not the answers');
    }

    public function testPluginTabsAndHomeCardsShowOnlyWithTheirPermission(): void
    {
        $this->as(31);
        $tabs = $this->call('area', 'example-bakery')['body']['data']['tabs'];
        self::assertSame('x:courses', $tabs[0]['id'], 'plugin tabs come first, after Home');
        self::assertNotContains('x:grades', array_column($tabs, 'id'));
        self::assertSame(['next-lesson'], array_column($this->call('home', 'example-bakery')['body']['data']['cards'], 'id'));
        self::assertSame(200, $this->call('screen', 'example-bakery', ['screen' => 'courses'])['status']);
        self::assertSame(404, $this->call('screen', 'example-bakery', ['screen' => 'grades'])['status']);

        // Ibrahim holds none of it.
        $this->as(32);
        self::assertSame([], array_values(array_filter(array_column($this->call('area', 'example-bakery')['body']['data']['tabs'], 'id'), static fn (string $id): bool => str_starts_with($id, 'x:'))));
        self::assertSame(404, $this->call('screen', 'example-bakery', ['screen' => 'courses'])['status']);
        self::assertSame(404, $this->call('screenToken', 'example-bakery', ['screen' => 'courses'], 'POST', [])['status']);
    }

    public function testAPluginScreenAnswersInTheCustomersLanguage(): void
    {
        $this->as(31);
        $read = fn (): array => [
            $this->call('screen', 'example-bakery', ['screen' => 'courses'])['body']['data']['blocks'][0]['children'],
            $this->call('home', 'example-bakery')['body']['data']['cards'][0]['blocks'],
        ];

        [$screen, $card] = $read();
        self::assertSame(['Your courses', 'CS101'], [$screen[0]['text'], $screen[1]['value']]);
        self::assertSame('Lesson 4', $card[0]['value']);

        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = 31");
        [$screen, $card] = $read();
        self::assertSame(['دوراتك', 'CS101'], [$screen[0]['text'], $screen[1]['value']]);
        self::assertSame('الدرس 4', $card[0]['value']);
    }

    public function testAScreenTheWorkspaceTurnedOffShowsToNobody(): void
    {
        // WHIT-1438 (Q8): Settings › Customer area turned Courses off.
        $this->settings->setTenant(1, 'customer_area.hidden_screens', '["courses"]');
        $this->as(31);
        self::assertNotContains('x:courses', array_column($this->call('area', 'example-bakery')['body']['data']['tabs'], 'id'));
        self::assertSame(['next-lesson'], array_column($this->call('home', 'example-bakery')['body']['data']['cards'], 'id'), 'other screens stay');
        self::assertSame(404, $this->call('screen', 'example-bakery', ['screen' => 'courses'])['status']);
        self::assertSame(404, $this->call('screenToken', 'example-bakery', ['screen' => 'courses'], 'POST', [])['status']);
    }

    public function testAScreenTokenIsBoundToThisWorkspaceAndMarkedForCustomers(): void
    {
        $this->as(31, ['type' => 'access', 'jti' => 'session-1', 'active_tenant_id' => 2]);
        $out = $this->call('screenToken', 'example-bakery', ['screen' => 'courses'], 'POST', []);

        self::assertSame(200, $out['status']);
        $claims = (new \Whity\Auth\JwtParser('customer-area-test-secret-at-least-32-bytes-long'))->parse($out['body']['data']['token']);
        self::assertIsArray($claims);
        self::assertSame(\Whity\Core\Plugin\PluginFrameTokens::TYPE, $claims['type']);
        self::assertSame('customer', $claims['audience']);
        self::assertSame(1, $claims['active_tenant_id'], 'bound to the area\'s workspace, not the session\'s');
        self::assertSame('Courses', $claims['plugin_ns']);
        self::assertSame('session-1', $claims['session_jti']);
    }

    public function testLoyaltyShowsTheirOwnStampsAndNoStaffNotes(): void
    {
        [$card, $accounts] = $this->coffeeCard();
        $accounts->earn(1, ['program_id' => $card, 'contact_id' => 61, 'points' => 9, 'note' => 'Regular, be nice'], 11);
        $accounts->earn(1, ['program_id' => $card, 'contact_id' => 62, 'points' => 2], 11);

        $this->as(31);
        $tabs = array_column($this->call('area', 'example-bakery')['body']['data']['tabs'], 'count', 'id');
        self::assertSame(1, $tabs['loyalty'], 'one reward is ready');
        $page = $this->call('loyalty', 'example-bakery');
        $mine = $page['body']['data']['programs'];
        self::assertSame([1, 9, true, 'earn'], [count($mine), $mine[0]['account']['balance'], $mine[0]['rewards'][0]['ready'], $mine[0]['account']['entries'][0]['kind']]);
        self::assertSame([], array_diff(array_keys($mine[0]['account']['entries'][0]), ['id', 'kind', 'points', 'reward_names', 'reversed', 'at']));
        foreach (['be nice', 'Amro', 'contact'] as $hidden) {
            self::assertStringNotContainsString($hidden, (string) json_encode($page['body']));
        }

        $this->as(32);
        $this->call('area', 'example-bakery'); // links the contact with their confirmed address
        self::assertSame(2, $this->call('loyalty', 'example-bakery')['body']['data']['programs'][0]['account']['balance']);
        // Emad is a customer of Other Bakery only, which has no programme.
        $this->as(41);
        self::assertSame(404, $this->call('loyalty', 'example-bakery')['status']);
        self::assertSame(404, $this->call('joinLoyalty', 'example-bakery', ['id' => (string) $card], 'POST', [])['status']);
        self::assertSame([], $this->call('loyalty', 'other-bakery')['body']['data']['programs']);
        self::assertSame(404, $this->call('joinLoyalty', 'other-bakery', ['id' => (string) $card], 'POST', [])['status']);
        self::assertNotContains('loyalty', array_column($this->call('area', 'other-bakery')['body']['data']['tabs'], 'id'));
    }

    public function testCouponsShowOnlyTheirOwnWithTheCodeToType(): void
    {
        $coupons = $this->coupons(new InventoryDb($this->pdo), static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW, new DateTimeZone('UTC')));
        $mine = $coupons->issue(1, new NewCoupon(31, 'referrals.attribution', 5, ['en' => 'Thanks for the friend'], percentBp: 1000));
        $used = $coupons->issue(1, new NewCoupon(31, 'referrals.attribution', 6, ['en' => 'Sorry for the wait'], amountMinor: 500));
        $this->pdo->exec("INSERT INTO promo_redemptions (tenant_id, rule_id, subject_type, subject_id, profile_id, amount_minor, currency) VALUES (1, {$used->id}, 'order', 1, 31, 500, 'USD')");
        $coupons->issue(1, new NewCoupon(31, 'referrals.attribution', 7, ['en' => 'Taken back'], percentBp: 500));
        $coupons->revoke(1, 'referrals.attribution', 7);
        $coupons->issue(1, new NewCoupon(32, 'referrals.attribution', 8, ['en' => 'For Ibrahim'], percentBp: 2000));
        $coupons->issue(2, new NewCoupon(41, 'referrals.attribution', 5, ['en' => 'From Other Bakery'], percentBp: 3000));

        $this->as(31);
        self::assertSame(1, array_column($this->call('area', 'example-bakery')['body']['data']['tabs'], 'count', 'id')['loyalty'] ?? null, 'Rewards shows with no programme, counting the coupon they can use');
        $page = $this->call('coupons', 'example-bakery')['body']['data']['coupons'];
        self::assertSame([[$mine->code, 'live', 1000], [$used->code, 'used', null]], array_map(static fn (array $c): array => [$c['code'], $c['state'], $c['percent_bp']], $page));
        self::assertSame([], array_diff(array_keys($page[0]), ['code', 'names', 'percent_bp', 'amount_minor', 'currency', 'min_subtotal_minor', 'expires_at', 'single_use', 'state']));

        $this->as(41);
        self::assertSame(404, $this->call('coupons', 'example-bakery')['status']);
        self::assertSame([3000], array_column($this->call('coupons', 'other-bakery')['body']['data']['coupons'], 'percent_bp'));
    }

    public function testACustomerJoinsALiveProgrammeOnce(): void
    {
        [$card, , $programs] = $this->coffeeCard();
        $join = fn (): array => $this->call('joinLoyalty', 'example-bakery', ['id' => (string) $card], 'POST', []);

        $this->as(31);
        self::assertNull($this->call('loyalty', 'example-bakery')['body']['data']['programs'][0]['account']);
        $code = $join()['body']['data']['programs'][0]['account']['code'];
        self::assertSame($code, $join()['body']['data']['programs'][0]['account']['code']);

        // Awss never confirmed the address on the contact, so it isn't given to them: they get their own.
        $this->as(51);
        self::assertSame(200, $join()['status']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM loy_accounts WHERE contact_id = 63'));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM loy_accounts a JOIN contacts c ON c.id = a.contact_id WHERE c.profile_id = 51'));

        // Paused: those who collect still see it, and nobody joins.
        $programs->update(1, $card, ['status' => 'paused']);
        self::assertCount(1, $this->call('loyalty', 'example-bakery')['body']['data']['programs']);
        $this->as(32);
        self::assertSame([], $this->call('loyalty', 'example-bakery')['body']['data']['programs']);
        self::assertSame(409, $join()['status']);
    }

    public function testACustomerAddsTheirOwnCardToAWalletThisWorkspaceHas(): void
    {
        [$card, $accounts] = $this->coffeeCard();
        $mine = $accounts->earn(1, ['program_id' => $card, 'contact_id' => 61, 'points' => 2], 11)['account']['code'];
        $theirs = $accounts->earn(1, ['program_id' => $card, 'contact_id' => 62, 'points' => 2], 11)['account']['code'];
        $add = fn (mixed $code, mixed $wallet): array => $this->call('loyaltyWallet', 'example-bakery', [], 'POST', ['code' => $code, 'wallet' => $wallet]);

        $this->as(31);
        self::assertSame(['apple'], $this->call('loyalty', 'example-bakery')['body']['data']['wallets']);
        self::assertStringStartsWith('https://apple.wallet.example/', $add($mine, 'apple')['body']['data']['url']);
        foreach ([[$theirs, 'apple'], [$mine, 'google'], [$mine, null], [null, 'apple']] as [$code, $wallet]) {
            self::assertSame(404, $add($code, $wallet)['status']);
        }
    }

    public function testACustomerGetsNewCodesForTheirOwnCardsThreeTimesADay(): void
    {
        [$card, $accounts, $programs] = $this->coffeeCard();
        $points = $programs->create(1, ['kind' => 'points', 'name' => 'Points', 'status' => 'live'], null)['id'];
        $old = $accounts->earn(1, ['program_id' => $card, 'contact_id' => 61, 'points' => 2], 11)['account'];
        $second = $accounts->earn(1, ['program_id' => $points, 'contact_id' => 61, 'points' => 5], 11)['account'];
        $theirs = $accounts->earn(1, ['program_id' => $card, 'contact_id' => 62, 'points' => 2], 11)['account'];
        $renew = fn (string $handle = 'example-bakery'): array => $this->call('newLoyaltyCode', $handle, [], 'POST', []);

        $this->claims = null;
        self::assertSame(401, $renew()['status']);
        $this->as(31);
        $page = $renew();
        self::assertSame(200, $page['status']);
        $codes = array_column(array_column($page['body']['data']['programs'], 'account'), 'code');
        self::assertCount(2, $codes);
        self::assertSame([], array_intersect($codes, [$old['code'], $second['code']]));
        self::assertSame([null, null], [$accounts->idForCode(1, $old['code']), $accounts->idForCode(1, $second['code'])]);
        self::assertSame([2, 1], [$accounts->get(1, $old['id'])['balance'], count($accounts->entries(1, $old['id'])['entries'])]);
        self::assertSame($theirs['code'], $accounts->get(1, $theirs['id'])['code']);
        self::assertSame($page['body'], $this->call('loyalty', 'example-bakery')['body'], 'the same page');

        $rows = $this->pdo->query("SELECT * FROM audit_log WHERE action = 'loyalty.code.renewed'");
        self::assertNotFalse($rows);
        $log = (string) json_encode($rows->fetchAll(PDO::FETCH_ASSOC));
        self::assertSame(2, (int) $this->scalar("SELECT COUNT(*) FROM audit_log WHERE action = 'loyalty.code.renewed'"));
        foreach ([...$codes, $old['code']] as $code) {
            self::assertStringNotContainsString($code, $log);
        }

        self::assertSame([200, 200], [$renew()['status'], $renew()['status']]);
        $last = $accounts->get(1, $old['id'])['code'];
        $limited = $renew();
        self::assertSame([429, 'rate_limited'], [$limited['status'], $limited['body']['details']['code']]);
        self::assertGreaterThan(0, $limited['body']['details']['retry_after']);
        self::assertSame($last, $accounts->get(1, $old['id'])['code']);

        // Not a customer here, and a customer with no card.
        $this->as(41);
        self::assertSame(404, $renew()['status']);
        $none = $renew('other-bakery');
        self::assertSame([409, 'no_card'], [$none['status'], $none['body']['details']['code']]);
    }

    // ---- Helpers ----

    /** @return array{0: int, 1: LoyaltyAccounts, 2: LoyaltyPrograms} Example Bakery's card: the tenth coffee is free */
    private function coffeeCard(): array
    {
        $db = new InventoryDb($this->pdo);
        $programs = new LoyaltyPrograms($db);
        $card = $programs->create(1, ['kind' => 'stamps', 'name' => 'Coffee card', 'status' => 'live'], null)['id'];
        $programs->addReward(1, $card, ['name' => 'A free coffee', 'cost' => 9]);

        return [$card, new LoyaltyAccounts($db, $programs), $programs];
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    // ---- WHIT-1834: a phone app's token, in the header ----

    public function testAnAppsTokenOpensTheAreaAsTheCookieDoes(): void
    {
        $this->realSessions();
        $token = $this->token(31);

        foreach (['area', 'home', 'bookings', 'bills', 'conversations', 'account', 'loyalty'] as $method) {
            $byCookie = $this->call($method, 'example-bakery', cookie: $token);
            self::assertSame(200, $byCookie['status'], $method);
            self::assertSame($byCookie, $this->call($method, 'example-bakery', bearer: $token), $method);
        }
        self::assertSame(401, $this->call('bills', 'example-bakery')['status'], 'neither one');
    }

    public function testAnAppsTokenShowsOnlyThePersonsOwnThings(): void
    {
        $this->realSessions();

        self::assertSame(200, $this->call('invoice', 'example-bakery', ['id' => '81'], bearer: $this->token(31))['status']);
        self::assertSame(404, $this->call('invoice', 'example-bakery', ['id' => '84'], bearer: $this->token(31))['status'], 'another customer\'s');
        self::assertSame(404, $this->call('invoice', 'example-bakery', ['id' => '81'], bearer: $this->token(32))['status']);
    }

    public function testAnAppsTokenFromAnotherWorkspaceIsRefused(): void
    {
        $this->realSessions();
        $elsewhere = $this->token(41, ['active_tenant_id' => 2]);

        foreach (['home', 'bills', 'account'] as $method) {
            $answer = $this->call($method, 'example-bakery', bearer: $elsewhere);
            self::assertContains($answer['status'], [401, 403, 404], $method);
            self::assertArrayNotHasKey('data', $answer['body'], $method);
        }
        self::assertSame(200, $this->call('home', 'other-bakery', bearer: $elsewhere)['status']);
        // A sign-in from one workspace's own provider stays in that workspace,
        // even for a person who is a customer of both.
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (31, 2, 901, 'active', 'customer', CURRENT_TIMESTAMP)");
        $confined = $this->token(31, ['active_tenant_id' => 2, TenantConfinement::CLAIM => 2]);
        self::assertSame(200, $this->call('home', 'other-bakery', bearer: $confined)['status']);
        self::assertSame(401, $this->call('home', 'example-bakery', bearer: $confined)['status']);
        self::assertNull($this->call('area', 'example-bakery', bearer: $confined)['body']['data']['me']);
    }

    public function testAStaffMembersTokenGivesNoMoreThanTheirCookie(): void
    {
        $this->realSessions();
        $staff = $this->token(11);

        foreach (['area', 'home', 'bills', 'bookings', 'account'] as $method) {
            self::assertSame(
                $this->call($method, 'example-bakery', cookie: $staff),
                $this->call($method, 'example-bakery', bearer: $staff),
                $method,
            );
        }
        self::assertSame(404, $this->call('invoice', 'example-bakery', ['id' => '81'], bearer: $staff)['status'], 'a customer\'s invoice is not theirs');
    }

    public function testATokenThatIsNotALiveSessionIsRefused(): void
    {
        $this->realSessions();
        $signedOut = $this->token(31);
        $jti = $this->jwt()->parse($signedOut)['jti'] ?? '';
        self::assertSame(200, $this->call('home', 'example-bakery', bearer: $signedOut)['status']);
        $this->pdo->prepare('INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?)')->execute([$jti, '2099-01-01 00:00:00']);

        $live = $this->jwt()->parse($this->token(31)) ?? [];
        $screen = \Whity\Core\Plugin\PluginFrameTokens::issueForCustomer($this->jwt(), $live, 'courses', 'Courses', 1)['token'];
        $refused = [
            'signed out' => $signedOut,
            'expired' => $this->token(31, seconds: -3600),
            'plugin screen' => $screen,
            'signed with another key' => (new \Whity\Auth\JwtParser(str_repeat('another-key-', 4)))->create($live, 3600, 'access'),
            'suspended in the workspace it is in' => $this->token(51),
            'nobody' => $this->token(0),
            'an API key' => 'whity_key_not_a_session',
            'empty' => ' ',
        ];
        foreach (['refresh', 'temp', 'mcp', 'connector', 'device', 'two_factor_enrollment', 'plugin_frame'] as $type) {
            $refused[$type] = $this->token(31, type: $type);
        }
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = 51");
        foreach ($refused as $what => $token) {
            self::assertSame(401, $this->call('home', 'example-bakery', bearer: $token)['status'], $what);
            self::assertNull($this->call('area', 'example-bakery', bearer: $token)['body']['data']['me'], $what);
        }

        // Signed out everywhere: every session from before is over.
        $before = $this->token(31);
        $this->pdo->exec('UPDATE profiles SET token_epoch = 1 WHERE id = 31');
        self::assertSame(401, $this->call('home', 'example-bakery', bearer: $before)['status']);
        self::assertSame(200, $this->call('home', 'example-bakery', bearer: $this->token(31, ['token_epoch' => 1]))['status']);
    }

    public function testAnAreaThatIsOffStaysOffForAnApp(): void
    {
        $this->realSessions();
        $this->settings->setTenant(1, 'customer_area.enabled', 'false');

        self::assertSame(404, $this->call('home', 'example-bakery', bearer: $this->token(31))['status']);
        self::assertSame(404, $this->call('bills', 'example-bakery', bearer: $this->token(31))['status']);
    }

    /** The rule every other route follows: a cookie that stands wins, else the header. */
    public function testWithBothTheCookieThatStandsWins(): void
    {
        $this->realSessions();
        $email = fn (?string $cookie, ?string $bearer): mixed => $this->call('account', 'example-bakery', cookie: $cookie, bearer: $bearer)['body']['data']['email'] ?? null;

        self::assertSame('ahmad@example.test', $email($this->token(31), $this->token(32)));
        self::assertSame('ahmad@example.test', $email($this->token(31), $this->token(32, type: 'refresh')));
        self::assertSame('ibrahim@example.test', $email($this->token(31, seconds: -3600), $this->token(32)));
    }

    /** A forged request rides on the cookie, so a cookie still needs the web app's header, with a token beside it or not. */
    public function testTheProtectionAgainstForgedRequestsStays(): void
    {
        $this->realSessions();
        $post = function (?string $cookie, ?string $bearer, bool $web): int {
            $headers = ['Content-Type' => 'application/json']
                + ($cookie === null ? [] : ['Cookie' => 'access_token=' . $cookie])
                + ($bearer === null ? [] : ['Authorization' => 'Bearer ' . $bearer])
                + ($web ? ['X-Requested-With' => 'XMLHttpRequest'] : []);
            TenantContext::reset();
            $_COOKIE = $cookie === null ? [] : ['access_token' => $cookie];
            $request = new Request('POST', '/api/v1/customer-area/example-bakery/bills/quotes/999/accept', $headers, '{}');
            $answer = (new \Whity\Http\Middleware\CsrfGuard())->handle($request, fn (Request $r): \Whity\Core\Response => $this->handler->acceptQuote($r, ['handle' => 'example-bakery', 'id' => '999']));
            $_COOKIE = [];

            return $answer->getStatusCode();
        };
        $token = $this->token(31);

        self::assertSame(403, $post($token, null, false));
        self::assertSame(403, $post($token, $token, false));
        self::assertSame(404, $post($token, null, true), 'through, to a quote that is not there');
        self::assertSame(404, $post(null, $token, false), 'an app has no cookie to forge with');
    }

    /** A private chat is answered as the person of the header's token too. */
    public function testAnAppsTokenReachesPrivateChatsAndPluginScreens(): void
    {
        $this->realSessions();
        $router = new \Whity\Core\Router();
        $router->register('GET', '/api/me/private-chats/{id:\d+}', static fn (Request $r, array $p): \Whity\Core\Response => \Whity\Core\Response::json(['who' => $r->user->profile_id ?? null, 'where' => TenantContext::getTenantId()]), null);
        $home = (new \ReflectionClass(\Whity\Core\Chat\PrivateChats\PrivateChatHome::class))->newInstanceWithoutConstructor();
        $this->handler = $this->handler(static fn (): \Whity\Api\CustomerPrivateChats => new \Whity\Api\CustomerPrivateChats($router, $home));

        self::assertSame(['who' => 31, 'where' => 1], $this->call('privateChat', 'example-bakery', ['rest' => '7'], bearer: $this->token(31))['body']);
        self::assertSame(401, $this->call('privateChat', 'example-bakery', ['rest' => '7'], bearer: $this->token(31, type: 'refresh'))['status']);
        self::assertSame(200, $this->call('screenToken', 'example-bakery', ['screen' => 'courses'], 'POST', bearer: $this->token(31))['status']);
    }

    /**
     * The workspace is the address's, not the one the session is in. A route
     * the gate locks to the session's workspace first can't enter it.
     */
    public function testEveryRouteOpensWithASessionThatIsInAnotherWorkspace(): void
    {
        $this->realSessions();
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (31, 2, 901, 'active', 'customer', CURRENT_TIMESTAMP)");
        $this->pdo->exec(
            "INSERT INTO sales_orders (id, tenant_id, number, status, contact_id, order_date, expected_on, currency, subtotal_minor, tax_minor, total_minor, customer_ref, notes)
             VALUES (111, 1, 'SO-0001', 'open', 61, '2026-11-20', NULL, 'JOD', 45000, 0, 45000, '', '')"
        );
        $gate = new \Whity\Http\Middleware\EnforceTenantIsolation($this->jwt());
        $token = $this->token(31, ['active_tenant_id' => 2]);
        foreach (['home' => 'home', 'bills/orders/111' => 'order', 'bills/invoices/81' => 'invoice', 'bills/quotes/71' => 'quote', 'bookings/101' => 'booking'] as $path => $method) {
            TenantContext::reset();
            $request = new Request('GET', '/api/v1/customer-area/example-bakery/' . $path, ['Authorization' => 'Bearer ' . $token], '');
            $params = ['handle' => 'example-bakery', 'id' => basename($path)];
            self::assertSame(200, $gate->handle($request, fn (Request $r): \Whity\Core\Response => $this->handler->{$method}($r, $params))->getStatusCode(), $path);
        }

        // Every published route of the area, so a new one can't miss the gate's list.
        $spec = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/public/openapi.json'), true);
        $locked = array_filter(array_map('strval', array_keys($spec['paths'])), static fn (string $path): bool => str_starts_with($path, '/api/v1/customer-area/')
            && !\Whity\Http\Middleware\EnforceTenantIsolation::pathBypassesTenantResolution(strtr($path, ['{handle}' => 'example-bakery', '{id}' => '5', '{phaseId}' => '6', '{rest}' => '7', '{screen}' => 'courses'])));
        self::assertSame([], array_values($locked));
    }

    /** From here on, who is signed in is read from the request, with real tokens. */
    private function realSessions(): void
    {
        $this->sessions = new \Whity\Auth\RequestSession(new \Whity\Auth\TokenValidator($this->jwt(), $this->pdo));
    }

    private function jwt(): \Whity\Auth\JwtParser
    {
        return new \Whity\Auth\JwtParser('customer-area-test-secret-at-least-32-bytes-long');
    }

    /** @param array<string, mixed> $extra */
    private function token(int $profileId, array $extra = [], string $type = 'access', int $seconds = 900): string
    {
        return $this->jwt()->create($extra + ['profile_id' => $profileId, 'active_tenant_id' => 1, 'token_epoch' => 0, 'email' => (string) $this->scalar("SELECT email FROM profile_emails WHERE profile_id = {$profileId}")], $seconds, $type);
    }

    /** @param array<string, mixed> $extra */
    private function as(int $profileId, array $extra = []): void
    {
        $email = $this->scalar("SELECT email FROM profile_emails WHERE profile_id = {$profileId}");
        $this->claims = ['profile_id' => $profileId, 'email' => is_string($email) ? $email : '', 'type' => 'access'] + $extra;
        TenantContext::reset();
    }

    /**
     * WHIT-2082: the phone sends a message again after a lost answer with the
     * same `request_id`; it is one message, the first comes back, and the id
     * is never shown. Other words under it are refused; a bad id is refused.
     */
    public function testAMessageSentAgainWithItsRequestIdIsOneMessage(): void
    {
        (new \Whity\Core\Messaging\MessagingSettings($this->pdo, new \Whity\Core\Security\EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1')))->save(1, true, null, null);
        $this->as(31);
        $list = $this->call('conversations', 'example-bakery');
        self::assertTrue($list['body']['data']['takes_request_id'] ?? null, 'the phone learns it may send again safely');

        $id = 'f0e1d2c3-b4a5-4968-8776-655443322110';
        $first = $this->call('startConversation', 'example-bakery', [], 'POST', ['message' => 'A reward was used and it was not me.', 'request_id' => $id]);
        $again = $this->call('startConversation', 'example-bakery', [], 'POST', ['message' => 'A reward was used and it was not me.', 'request_id' => $id]);
        self::assertSame([201, 201], [$first['status'], $again['status']]);
        self::assertSame($first['body']['data'], $again['body']['data']);
        self::assertStringNotContainsString($id, (string) json_encode([$first, $again]));
        self::assertSame(1, (int) $this->scalar('SELECT COUNT(*) FROM messages'));

        self::assertSame(409, $this->call('startConversation', 'example-bakery', [], 'POST', ['message' => 'Other words', 'request_id' => $id])['status']);
        self::assertSame(422, $this->call('startConversation', 'example-bakery', [], 'POST', ['message' => 'Hi', 'request_id' => 'short'])['status']);
        self::assertSame(422, $this->call('startConversation', 'example-bakery', [], 'POST', ['message' => 'Hi', 'request_id' => 'has_underscore_0123456789'])['status']);

        $conversation = (string) $first['body']['data']['conversation_id'];
        $reply = ['message' => 'Are you open today?', 'request_id' => 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee'];
        $r1 = $this->call('sendMessage', 'example-bakery', ['id' => $conversation], 'POST', $reply);
        $r2 = $this->call('sendMessage', 'example-bakery', ['id' => $conversation], 'POST', $reply);
        self::assertSame([201, 201], [$r1['status'], $r2['status']]);
        self::assertSame($r1['body']['data']['id'], $r2['body']['data']['id']);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM messages'));

        // The same id and words sent to another conversation of Ahmad's is
        // not the first message: refused, nothing filed there.
        $other = (new \Whity\Core\Messaging\ConversationRepository($this->pdo))->create(1, 'webchat', 'profile:31', 'Ahmad Khalil', 'Another chat', 31);
        $elsewhere = $this->call('sendMessage', 'example-bakery', ['id' => (string) $other], 'POST', $reply);
        self::assertSame(409, $elsewhere['status']);
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM messages WHERE conversation_id = {$other}"));
        // Writing to the workspace names no conversation: the same press is
        // the message it filed, wherever that went.
        $start = $this->call('startConversation', 'example-bakery', [], 'POST', $reply);
        self::assertSame(201, $start['status']);
        self::assertSame($r1['body']['data']['id'], $start['body']['data']['message']['id']);
        self::assertSame((int) $conversation, $start['body']['data']['conversation_id']);
        self::assertSame(2, (int) $this->scalar('SELECT COUNT(*) FROM messages'));

        $shown = $this->call('conversation', 'example-bakery', ['id' => $conversation]);
        self::assertSame(200, $shown['status']);
        self::assertStringNotContainsString('aaaaaaaa-bbbb', (string) json_encode($shown));
        self::assertStringNotContainsString($id, (string) json_encode($shown));
    }

    /**
     * @param array<string, string> $params
     * @param array<string, mixed>|null $body
     * @return array{status: int, body: array<string, mixed>}
     */
    private function call(string $method, string $handle, array $params = [], string $http = 'GET', ?array $body = null, string $query = '', ?string $cookie = null, ?string $bearer = null): array
    {
        TenantContext::reset();
        $_COOKIE = $cookie === null ? [] : ['access_token' => $cookie];
        $_GET = [];
        if ($query !== '') {
            parse_str(ltrim($query, '?'), $_GET);
        }
        $request = new Request($http, '/api/v1/customer-area/' . $handle . $query, ['Content-Type' => 'application/json'] + ($bearer === null ? [] : ['Authorization' => 'Bearer ' . $bearer]), $body === null ? '' : (string) json_encode($body));
        $response = $this->handler->{$method}($request, ['handle' => $handle] + $params);
        $_GET = [];
        $_COOKIE = [];
        $decoded = json_decode($response->getBody(), true);

        return ['status' => $response->getStatusCode(), 'body' => is_array($decoded) ? $decoded : []];
    }

    /** @param (\Closure(): \Whity\Api\CustomerPrivateChats)|null $privateChats */
    private function handler(?\Closure $privateChats = null): CustomerAreaApiHandler
    {
        $pdo = $this->pdo;
        $hooks = new HookManager();
        $clock = static fn (): DateTimeImmutable => new DateTimeImmutable(self::NOW, new DateTimeZone('UTC'));
        $booking = new BookingService($pdo, new CalendarRepository($pdo), new ServiceRepository($pdo), new BookingRepository($pdo), $this->settings, null, clock: $clock);

        $db = new InventoryDb($pdo);
        $workspace = new InventoryWorkspace($db);
        $units = new UnitCatalog($db, $workspace);
        $items = new ItemService($db, $workspace, $units, static fn (int $t): string => 'USD', null, $hooks);
        $wallets = new \Whity\Core\Loyalty\WalletIssuers();
        $wallets->offer('Cards', new \Whity\Sdk\Testing\FakeWalletPassIssuer([1 => ['apple']]));
        $quotes = new Quotes(
            $db, $workspace, $items, $units, new SequenceCounters($pdo), new QuoteConversions(),
            fn (int $t): array => $this->settings->effective($t), static fn (int $t): string => 'USD', $hooks, null,
            static fn (): DateTimeImmutable => new DateTimeImmutable('2026-11-25'),
        );
        $messaging = CoreMessaging::build(
            $pdo,
            new MessageChannelRegistry(),
            new class implements \Whity\Core\Mail\ThreadedMailer {
                public function sendThreaded(\Whity\Core\Mail\OutgoingEmail $email): void
                {
                }
            },
            new \Whity\Core\Security\EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'),
            static fn (string $name, array $payload, array $opts): int => 1,
        );
        $hostRepo = new TenantHostRepository($pdo);
        $signupSettings = new WorkspaceSignupSettings($pdo);

        return new CustomerAreaApiHandler(
            fn (Request $request): ?array => $this->sessions !== null ? $this->sessions->claims($request) : $this->claims,
            $pdo,
            new CustomerRecords($pdo),
            $hostRepo,
            new HostResolver($hostRepo, 'whity.test'),
            new BrandingService($this->settings),
            $this->settings,
            new MembershipRepository($pdo, $hooks),
            $signupSettings,
            new CustomerSignupService($pdo, $signupSettings, CustomerSafeRole::make($pdo), $hooks),
            $booking,
            $quotes,
            $messaging,
            new DatabaseSharedStore($pdo),
            new AuditLogger($pdo, new NullLogger()),
            // SDK 1.174: one plugin with a tab and a Home card, open to
            // holders of courses_course:read (Ahmad, 31, only).
            static fn (): array => [
                ['id' => 'courses', 'label' => ['en' => 'Courses', 'ar' => 'الدورات'], 'placement' => 'tab', 'screen' => 'blocks', 'requiredPermission' => 'courses_course:read', 'icon' => 'document', 'order' => 5, 'blocks' => [['type' => 'card', 'children' => [['type' => 'heading', 'level' => 2, 'text' => ['en' => 'Your courses', 'ar' => 'دوراتك']], ['type' => 'text', 'value' => 'CS101']]]], 'plugin' => 'Courses', 'namespace' => 'Courses'],
                ['id' => 'next-lesson', 'label' => 'Next lesson', 'placement' => 'home', 'screen' => 'blocks', 'requiredPermission' => 'courses_course:read', 'icon' => null, 'order' => 1, 'blocks' => [['type' => 'text', 'value' => ['en' => 'Lesson 4', 'ar' => 'الدرس 4']]], 'plugin' => 'Courses', 'namespace' => 'Courses'],
                ['id' => 'grades', 'label' => 'Grades', 'placement' => 'tab', 'screen' => 'blocks', 'requiredPermission' => 'courses_grade:read', 'icon' => null, 'order' => 6, 'blocks' => [], 'plugin' => 'Courses', 'namespace' => 'Courses'],
            ],
            static fn (int $profileId, string $permission, int $tenantId): bool => $profileId === 31 && $tenantId === 1 && $permission === 'courses_course:read',
            new \Whity\Auth\JwtParser('customer-area-test-secret-at-least-32-bytes-long'),
            new ProposalAnswers(ProposalsFactory::reader($pdo, $this->settings), $db, 'customer-area-test'),
            new LoyaltyAccounts($db, new LoyaltyPrograms($db), null, $clock),
            fn (int $profileId): string => (string) ($this->scalar("SELECT language_code FROM profiles WHERE id = {$profileId}") ?: 'en'),
            function (int $tenantId, int $invoiceId, string $lang): array {
                $this->pdfAsked[] = [$tenantId, $invoiceId, $lang];

                return ['bytes' => "%PDF-1.4 {$invoiceId} %%EOF", 'content_type' => 'application/pdf', 'number' => 'INV-0001'];
            },
            \Whity\Core\Loyalty\Loyalty::of($db, static fn (int $t): string => 'UTC', $wallets, new \Whity\Core\Queue\QueueService(new \Whity\Core\Queue\JobRepository($pdo)))->wallets,
            $this->coupons($db, $clock),
            orders: new \Whity\Core\Sales\SalesOrders(
                $db, $workspace, $items, $units,
                new \Whity\Core\Inventory\StockLedger($db, $workspace, $items, $units, $hooks, new \Whity\Core\Inventory\ReasonCatalog($db, $workspace)),
                new \Whity\Core\Inventory\Reservations($db), new SequenceCounters($pdo), static fn (int $t): string => 'USD', $hooks,
            ),
            privateChats: $privateChats,
        );
    }

    /** @param \Closure(): DateTimeImmutable $clock */
    private function coupons(InventoryDb $db, \Closure $clock): IssuedCoupons
    {
        return new IssuedCoupons($db, static fn (int $t): string => 'USD', $clock);
    }
}
