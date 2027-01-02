<?php

declare(strict_types=1);

namespace Tests\Integration\Calendar;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CalendarApiHandler;
use Whity\Api\PublicBookingApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Calendar\BookingReminderJob;
use Whity\Core\Calendar\BookingReminderSweepJob;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\BookingService;
use Whity\Core\Calendar\BookingVisitor;
use Whity\Core\Calendar\CalendarFeed;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Calendar\EmailBookingMessenger;
use Whity\Core\Calendar\ManageLinks;
use Whity\Core\Calendar\ServiceRepository;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Mail\ThreadedMailer;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * The public booking page, the customer's link, the spam checks, the ICS
 * file and feed, and the reminder job (WHIT-942, ADR 0017 sections 5 and 6).
 *
 * Example Bakery (tenant 1, slug `example-bakery`) takes bookings online for
 * a cake tasting with baker 11. Tenant 2 has its page off.
 */
final class PublicBookingRealEngineTest extends TestCase
{
    private const NOW = '2026-11-15 04:00:00';

    private PDO $pdo;
    private PublicBookingApiHandler $handler;
    private BookingService $service;
    private SettingsService $settings;
    private CalendarFeed $feed;
    private bool $mayReadCalendar = true;
    private QueueService $queue;
    /** @var list<array{to: string, subject: string, text: string}> */
    private array $sent = [];
    private int $cake;
    /** @var array<string, mixed>|null the visitor's session claims; null: signed out */
    private ?array $claims = null;
    private ?\Whity\Auth\RequestSession $sessions = null;
    /** What "now" is for the service and the emails; tests move it (WHIT-1417). */
    private string $now = self::NOW;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (901, 'staff', '', NULL, CURRENT_TIMESTAMP)");
        foreach ([11 => 1, 21 => 2] as $profile => $tenant) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES ({$profile}, 'Baker {$profile}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$profile}, {$tenant}, 901, 'active', 'member', CURRENT_TIMESTAMP)");
        }

        $globals = new GlobalSettingsRepository($this->pdo);
        // No bot provider here, so booking needs "allow without a bot check" (WHIT-1298).
        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $this->settings = new SettingsService($globals, new TenantSettingsRepository($this->pdo));
        foreach ([1, 2] as $tenant) {
            $this->settings->setTenant($tenant, 'timezone', 'Asia/Amman');
            $this->settings->setTenant($tenant, 'calendar.slot_step_minutes', '30');
            $this->settings->setTenant($tenant, 'calendar.min_notice_minutes', '60');
        }
        $this->settings->setTenant(1, 'calendar.booking_page_enabled', 'true');

        $calendar = new CalendarRepository($this->pdo);
        $services = new ServiceRepository($this->pdo);
        $bookings = new BookingRepository($this->pdo);
        $this->service = new BookingService($this->pdo, $calendar, $services, $bookings, $this->settings, null, clock: fn (): DateTimeImmutable => new DateTimeImmutable($this->now, new DateTimeZone('UTC')));
        $this->service->setLinks(new ManageLinks($this->pdo));
        $this->queue = new QueueService(new JobRepository($this->pdo));
        $this->service->setQueue($this->queue);
        $sent = &$this->sent;
        $mailer = new class (static function (string $to, string $subject, string $text) use (&$sent): void {
            $sent[] = ['to' => $to, 'subject' => $subject, 'text' => $text];
        }) implements Mailer {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->record)($toEmail, $subject, $textBody);
            }
        };
        $tenants = new TenantHostRepository($this->pdo);
        $messenger = new EmailBookingMessenger(new \Whity\Core\Mail\BrandedEmailSender($mailer, new EmailLayout(), $this->settings), $this->settings, $tenants, 'https://app.example.com/booking');
        $messenger->setClock(fn (): DateTimeImmutable => new DateTimeImmutable($this->now, new DateTimeZone('UTC')));
        $this->service->setMessenger($messenger);
        $this->feed = new CalendarFeed($this->pdo, $calendar, $bookings, fn (int $profile, string $permission): bool => $this->mayReadCalendar);

        $this->cake = $services->insert(1, [
            'name' => ['en' => 'Cake tasting', 'ar' => 'تذوق الكعك'], 'description' => [],
            'duration_minutes' => 30, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'price_minor' => 12500, 'currency' => 'JOD', 'bookable_online' => true, 'active' => true, 'sort_order' => 0,
        ]);
        $services->replaceStaff(1, $this->cake, [11]);
        $calendar->ensureStaff(1, 11);
        $calendar->replaceHours(1, 11, [['weekday' => 1, 'start_time' => '09:00', 'end_time' => '17:00']]);

        $this->handler = new PublicBookingApiHandler(
            $this->service,
            $calendar,
            $services,
            $bookings,
            new ManageLinks($this->pdo),
            $this->feed,
            $tenants,
            new HostResolver($tenants, ''),
            new BotCheck($globals, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            new BrandingService($this->settings),
            new BookingVisitor(fn (\Whity\Core\Request $r): ?array => $this->sessions !== null ? $this->sessions->claims($r) : $this->claims, $this->pdo),
            new \Whity\Core\Calendar\CustomerPrices($this->pdo, static fn (): string => '2026-11-16'),
        );
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** @param array<string, mixed> $body */
    private static function request(string $method, string $path, array $body = [], string $ip = '203.0.113.7'): Request
    {
        return new Request($method, $path, ['X-Whity-Client-Ip' => $ip, 'Host' => 'app.example.com'], $body === [] ? '' : (string) json_encode($body));
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /** @return array<string, mixed> */
    private static function data(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded, $response->getBody());

        return $decoded;
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function bookingBody(array $overrides = []): array
    {
        return $overrides + [
            'service_id' => $this->cake,
            'starts_at' => '2026-11-16T10:00:00+03:00',
            'name' => 'Lina Haddad',
            'email' => 'lina@example.com',
            'elapsed_ms' => 25000,
            'website' => '',
        ];
    }

    public function testThePageShowsOnlyWhenTurnedOnAndForItsOwnHost(): void
    {
        $page = $this->handler->page(self::request('GET', '/api/v1/public/booking/example-bakery'), ['workspace' => 'example-bakery']);
        self::assertSame(200, $page->getStatusCode());
        $data = self::data($page)['data'];
        self::assertSame('Asia/Amman', $data['settings']['time_zone']);
        self::assertSame([$this->cake], array_column($data['services'], 'id'));
        self::assertSame([['profile_id' => 11, 'display_name' => 'Baker 11', 'time_zone' => null]], $data['staff']);

        $off = $this->handler->page(self::request('GET', '/api/v1/public/booking/other-bakery'), ['workspace' => 'other-bakery']);
        $unknown = $this->handler->page(self::request('GET', '/api/v1/public/booking/nobody'), ['workspace' => 'nobody']);
        self::assertSame(404, $off->getStatusCode());
        self::assertSame($off->getBody(), $unknown->getBody(), 'a page that is off and one that does not exist look the same');
    }

    public function testThePageCarriesTheWorkspacesOwnBrandAndNothingElse(): void
    {
        // WHIT-1014: the instance has its own name and colour; the bakery sets its own colour and logo.
        $this->settings->setGlobal('site_name', 'Platform');
        $this->settings->setGlobal('branding_main_color', '#c53829');
        $this->settings->setTenant(1, 'branding_main_color', '#b74c05');
        $this->settings->setTenantAsset(1, 'branding_logo_square', 'tenants/1/branding/logo_square-abc.png');
        $this->settings->setTenant(1, 'support_email', 'owner@example.com');

        $brand = self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data']['brand'];
        self::assertSame(['name', 'logo_wide_url', 'logo_square_url', 'main_color', 'theme', 'built_on_whity', 'country', 'arabic_months', 'theme_high'], array_keys($brand), 'only public brand fields');
        self::assertSame('Example Bakery', $brand['name'], 'the workspace name, not the instance name');
        self::assertSame('#b74c05', $brand['main_color']);
        self::assertSame('/api/v1/branding/asset/1/logo_square-abc.png', $brand['logo_square_url']);
        self::assertNull($brand['logo_wide_url']);
        self::assertSame('#b74c05', $brand['theme']['light']['primary']);
        self::assertArrayHasKey('primary-foreground', $brand['theme']['light'], 'the label colour derived for contrast comes too');
        self::assertStringNotContainsString('owner@example.com', (string) json_encode($brand));

        $this->settings->setTenant(1, 'site_name', 'Example Bakery & Cafe');
        $named = self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data']['brand'];
        self::assertSame('Example Bakery & Cafe', $named['name'], 'its own site name when it set one');
    }

    public function testWithoutItsOwnColourThePageKeepsTheDefault(): void
    {
        $brand = self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data']['brand'];
        self::assertNull($brand['main_color']);
        self::assertNull($brand['theme']);
        self::assertSame('Example Bakery', $brand['name']);
    }

    public function testTheManageLinkCarriesTheWorkspacesBrand(): void
    {
        $this->settings->setTenant(1, 'branding_main_color', '#00792f');
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        self::assertArrayNotHasKey('brand', $made, 'booking answers only the manage link adds it to');

        $shown = self::data($this->handler->showBooking(self::request('GET', '/x', [], '198.51.100.1'), ['token' => (string) $made['manage_token']]))['data'];
        self::assertSame('#00792f', $shown['brand']['main_color']);
        self::assertSame('Example Bakery', $shown['brand']['name']);
    }

    /**
     * WHIT-1535 (owner, 6 Dec 2026): the page and the booking show prices as
     * the workspace chose, "plus tax" by default; what is stored stays.
     */
    public function testPricesShowPlusTaxOrWithTaxInAsTheWorkspaceChose(): void
    {
        $this->pdo->exec("INSERT INTO acc_tax_codes (tenant_id, code, name, direction, rate_bp, category) VALUES (1, 'S16', 'S16', 'output', 1600, 'standard')");
        $page = fn (): array => self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data']['services'][0];

        $plus = $page();
        // The handler lives for many requests: a change shows on the next one.
        self::assertSame([12500, 12500, 'plus'], [$plus['price_minor'], $plus['price_shown_minor'], $plus['price_tax']]);
        self::assertSame([12500, 'plus'], [$plus['staff'][0]['price_shown_minor'], $plus['staff'][0]['price_tax']]);

        $this->settings->setTenant(1, 'accounting.customer_prices', 'include_tax');
        $included = $page();
        self::assertSame([12500, 14500, 'included'], [$included['price_minor'], $included['price_shown_minor'], $included['price_tax']]);

        $response = $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']);
        $booking = self::data($response)['data'];
        self::assertSame([12500, 14500, 'included'], [$booking['price_minor'], $booking['price_shown_minor'], $booking['price_tax']]);
        self::assertSame(12500, (int) $this->scalar('SELECT price_minor FROM calendar_bookings'), 'display only');
    }

    public function testABookingIsMadeConfirmedAndEmailedWithItsLink(): void
    {
        $response = $this->handler->book(self::request('POST', '/api/v1/public/booking/example-bakery/bookings', $this->bookingBody()), ['workspace' => 'example-bakery']);
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
        $booking = self::data($response)['data'];
        self::assertSame('confirmed', $booking['status']);
        self::assertSame('2026-11-16T07:00:00Z', $booking['starts_at']);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', (string) $booking['manage_token']);

        self::assertCount(1, $this->sent);
        self::assertSame('lina@example.com', $this->sent[0]['to']);
        self::assertStringContainsString('Booked: Cake tasting', $this->sent[0]['subject']);
        // 3.4 `booking-confirmed`: the short date in the workspace's zone (10:00 in Amman).
        self::assertMatchesRegularExpression('/When: Mon 16 Nov( 2026)?, 10:00/', $this->sent[0]['text']);
        self::assertStringContainsString('Hello Lina Haddad, see you soon.', $this->sent[0]['text']);
        self::assertStringContainsString('https://app.example.com/booking/' . $booking['manage_token'], $this->sent[0]['text']);
    }

    public function testTheHiddenFieldAndAHastyFormAreRefused(): void
    {
        foreach ([['website' => 'http://spam.example'], ['elapsed_ms' => 800], ['elapsed_ms' => null]] as $spam) {
            $response = $this->handler->book(self::request('POST', '/x', $this->bookingBody($spam)), ['workspace' => 'example-bakery']);
            self::assertSame(422, $response->getStatusCode());
        }
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM calendar_bookings'));
    }

    /**
     * #2174: the booking page marks the field from `details.field`, which stays;
     * every field's problem follows it, and nothing is booked.
     */
    public function testFieldProblemsKeepTheFieldTheBookingPageReads(): void
    {
        $response = $this->handler->book(
            self::request('POST', '/x', $this->bookingBody(['email' => 'not-an-email', 'phone' => 'call me'])),
            ['workspace' => 'example-bakery']
        );

        self::assertSame(422, $response->getStatusCode());
        $body = json_decode((string) $response->getBody(), true);
        self::assertSame('Your email address does not look right', $body['error']);
        self::assertSame('email', $body['details']['field']);
        self::assertSame('field', array_key_first($body['details']));
        self::assertSame(['email' => 'invalid_email', 'phone' => 'invalid_phone'], $body['details']['field_codes']);
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM calendar_bookings'));
    }

    /** WHIT-2356: a phone number is enough, and the page says which language it opens in. */
    public function testAPhoneNumberIsEnoughAndHoldsAtMostThreeOpenBookings(): void
    {
        $page = ['workspace' => 'example-bakery'];
        self::assertSame('en', self::data($this->handler->page(self::request('GET', '/x'), $page))['data']['workspace']['language']);
        $this->settings->setTenant(1, 'locale', 'ar-JO');
        self::assertSame('ar', self::data($this->handler->page(self::request('GET', '/x'), $page))['data']['workspace']['language']);

        $neither = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => '', 'phone' => ' '])), $page);
        self::assertSame(422, $neither->getStatusCode());

        foreach (['10:00' => '079 555 0142', '11:00' => '+962 79 555 0142', '12:00' => '0795550142'] as $time => $phone) {
            $ok = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => '', 'phone' => $phone, 'starts_at' => '2026-11-16T' . $time . ':00+03:00'])), $page);
            self::assertSame(201, $ok->getStatusCode(), $ok->getBody());
            self::assertSame('', self::data($ok)['data']['customer']['email']);
            $token = (string) self::data($ok)['data']['manage_token'];
            self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);
        }
        // No message brings a new link, so a move keeps the one they were shown, good until the new time.
        $moved = $this->handler->move(self::request('POST', '/x', ['starts_at' => '2026-11-16T14:00:00+03:00']), ['token' => $token]);
        self::assertSame(200, $moved->getStatusCode(), $moved->getBody());
        self::assertNull(self::data($moved)['data']['manage_token']);
        $kept = $this->handler->showBooking(self::request('GET', '/x'), ['token' => $token]);
        self::assertSame(200, $kept->getStatusCode(), $kept->getBody());
        $fourth = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => '', 'phone' => '0795550142', 'starts_at' => '2026-11-16T13:00:00+03:00'])), $page);
        self::assertSame(422, $fourth->getStatusCode());
        self::assertSame('phone', json_decode((string) $fourth->getBody(), true)['details']['field']);

        $other = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => '', 'phone' => '0785550199', 'starts_at' => '2026-11-16T13:00:00+03:00'])), $page);
        self::assertSame(201, $other->getStatusCode(), $other->getBody());
    }

    public function testOneAddressHoldsAtMostThreeOpenBookingsAndOneIpTenAttempts(): void
    {
        foreach (['10:00', '11:00', '12:00'] as $time) {
            $ok = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['starts_at' => '2026-11-16T' . $time . ':00+03:00'])), ['workspace' => 'example-bakery']);
            self::assertSame(201, $ok->getStatusCode(), $ok->getBody());
        }
        $fourth = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['starts_at' => '2026-11-16T13:00:00+03:00'])), ['workspace' => 'example-bakery']);
        self::assertSame(422, $fourth->getStatusCode());

        for ($i = 0; $i < 6; $i++) {
            $this->handler->book(self::request('POST', '/x', $this->bookingBody(['website' => 'x'])), ['workspace' => 'example-bakery']);
        }
        $limited = $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']);
        self::assertSame(429, $limited->getStatusCode());
        self::assertContains('retry-after', array_map('strtolower', array_keys($limited->getHeaders())));
    }

    public function testOpeningBookingPagesDoesNotUseUpTheEmbedPolicysOwnAllowance(): void
    {
        $page = ['workspace' => 'example-bakery'];
        for ($i = 0; $i < 120; $i++) {
            self::assertSame(200, $this->handler->page(self::request('GET', '/x'), $page)->getStatusCode());
        }
        self::assertSame(429, $this->handler->page(self::request('GET', '/x'), $page)->getStatusCode());

        $policy = $this->handler->embedPolicy(self::request('GET', '/x'), $page);
        self::assertSame(200, $policy->getStatusCode(), $policy->getBody());
        self::assertSame("'none'", self::data($policy)['data']['frame_ancestors']);
    }

    public function testOneNetworksAddressesAndUnknownOnesEachShareOneAllowance(): void
    {
        $try = fn (?string $ip): int => $this->handler->book(
            $ip === null
                ? new Request('POST', '/x', ['Host' => 'app.example.com'], (string) json_encode($this->bookingBody(['website' => 'x'])))
                : self::request('POST', '/x', $this->bookingBody(['website' => 'x']), $ip),
            ['workspace' => 'example-bakery'],
        )->getStatusCode();

        for ($i = 1; $i <= 10; $i++) {
            self::assertSame(422, $try('2001:db8:1:1::' . $i));
        }
        self::assertSame(429, $try('2001:db8:1:1:ffff::11'), 'the same network');
        self::assertSame(422, $try('2001:db8:1:2::1'), 'another network');

        for ($i = 1; $i <= 10; $i++) {
            self::assertSame(422, $try(null));
        }
        self::assertSame(429, $try(null), 'no address known');
    }

    public function testTheSameBookingSentTwiceIsBookedOnce(): void
    {
        $page = ['workspace' => 'example-bakery'];
        // AP.17: a retry with the same key books nothing more.
        $first = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['idempotency_key' => 'press-0001-abcd'])), $page);
        self::assertSame(201, $first->getStatusCode(), $first->getBody());
        $again = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['starts_at' => '2026-11-16T11:00:00+03:00', 'idempotency_key' => 'press-0001-abcd'])), $page);
        self::assertSame(409, $again->getStatusCode(), $again->getBody());
        self::assertSame('already_sent', self::data($again)['details']['code'] ?? self::data($again)['error']['details']['code'] ?? null, $again->getBody());
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM calendar_bookings WHERE tenant_id = 1 AND status <> 'cancelled'"));

        // A key whose booking failed is given back, so the customer can try again.
        $taken = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => 'other@example.com', 'idempotency_key' => 'press-0002-abcd'])), $page);
        self::assertSame(409, $taken->getStatusCode(), 'The time is taken.');
        $retry = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => 'other@example.com', 'starts_at' => '2026-11-16T12:00:00+03:00', 'idempotency_key' => 'press-0002-abcd'])), $page);
        self::assertSame(201, $retry->getStatusCode(), $retry->getBody());

        // Without a key, or with one that isn't a key, nothing changes.
        $plain = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['email' => 'third@example.com', 'starts_at' => '2026-11-16T13:00:00+03:00', 'idempotency_key' => 'short'])), $page);
        self::assertSame(201, $plain->getStatusCode(), $plain->getBody());
    }

    public function testTheLinkShowsMovesAndCancelsAndAnOldLinkStopsWorking(): void
    {
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        $token = (string) $made['manage_token'];

        $shown = $this->handler->showBooking(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $token]);
        self::assertSame(200, $shown->getStatusCode());
        self::assertSame('Example Bakery', self::data($shown)['data']['workspace']['name']);
        self::assertSame(1, TenantContext::getTenantId(), 'the token names its own workspace');

        $moved = $this->handler->move(self::request('POST', '/x', ['starts_at' => '2026-11-16T14:00:00+03:00'], '198.51.100.1'), ['token' => $token]);
        self::assertSame(200, $moved->getStatusCode(), $moved->getBody());
        $newToken = (string) self::data($moved)['data']['manage_token'];
        self::assertNotSame($token, $newToken);
        self::assertSame(404, $this->handler->showBooking(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $token])->getStatusCode());

        $ics = $this->handler->ics(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $newToken]);
        self::assertSame(200, $ics->getStatusCode());
        self::assertStringContainsString("DTSTART:20261116T110000Z\r\n", $ics->getBody());

        $cancelled = $this->handler->cancel(self::request('POST', '/x', ['reason' => 'Travelling'], '198.51.100.1'), ['token' => $newToken]);
        self::assertSame('cancelled', self::data($cancelled)['data']['status']);
        self::assertSame(404, $this->handler->showBooking(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $newToken])->getStatusCode());
        self::assertStringContainsString('Cancelled: Cake tasting', $this->sent[count($this->sent) - 1]['subject']);
    }

    /** WHIT-2113: whoever has the booking is suspended. It stands, can be cancelled, and moves only through the workspace. */
    public function testABookingWithSomebodySuspendedIsNotMovedOnline(): void
    {
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        $token = (string) $made['manage_token'];
        $who = (int) $this->scalar('SELECT profile_id FROM calendar_bookings ORDER BY id DESC LIMIT 1');
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$who}");
        $move = fn (): Response => $this->handler->move(self::request('POST', '/x', ['starts_at' => '2026-11-16T14:00:00+03:00'], '198.51.100.1'), ['token' => $token]);

        $refused = $move();
        self::assertSame([422, 'call_to_move'], [$refused->getStatusCode(), self::data($refused)['details']['code'] ?? null], $refused->getBody());
        self::assertSame(200, $this->handler->showBooking(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $token])->getStatusCode());
        $page = self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data'];
        self::assertNotContains($who, array_merge([], ...array_column($page['services'], 'staff_profile_ids')));

        $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = {$who}");
        self::assertSame(200, $move()->getStatusCode());
    }

    public function testMovingOneServiceShowsTheCustomersOwnTimeAsFree(): void
    {
        // #2207: a single-service booking's own time no longer blocks its own move.
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        $token = (string) $made['manage_token'];

        $_GET = ['service_id' => (string) $this->cake, 'from' => '2026-11-16T10:00:00+03:00', 'to' => '2026-11-16T11:00:00+03:00'];
        try {
            $others = self::data($this->handler->slots(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data'];
        } finally {
            $_GET = [];
        }
        self::assertSame(['2026-11-16T07:30:00Z'], array_column($others, 'starts_at'), 'anyone else still sees 10:00 taken');

        $_GET = ['from' => '2026-11-16T10:00:00+03:00', 'to' => '2026-11-16T11:00:00+03:00'];
        try {
            $free = self::data($this->handler->manageSlots(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $token]))['data'];
        } finally {
            $_GET = [];
        }
        self::assertSame(['2026-11-16T07:00:00Z', '2026-11-16T07:30:00Z'], array_column($free, 'starts_at'), 'the customer sees their own time as free');
    }

    public function testTheFeedListsBookingsAndAReplacedAddressStopsWorking(): void
    {
        $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']);
        $first = $this->feed->issue(1, 11);
        $feed = $this->handler->feed(self::request('GET', '/x'), ['token' => $first . '.ics']);
        self::assertSame(200, $feed->getStatusCode());
        self::assertStringContainsString('SUMMARY:Cake tasting · Lina Haddad', $feed->getBody());

        $second = $this->feed->issue(1, 11);
        self::assertSame(404, $this->handler->feed(self::request('GET', '/x'), ['token' => $first . '.ics'])->getStatusCode());
        self::assertSame(200, $this->handler->feed(self::request('GET', '/x'), ['token' => $second . '.ics'])->getStatusCode());
    }

    /**
     * WHIT-1286 (#2203): a chosen bot check missing its site key or secret is
     * never offered with an empty key, and booking refuses rather than skips.
     */
    public function testAHalfSetUpBotCheckRefusesBookingsAndShowsNoEmptyKey(): void
    {
        $globals = new GlobalSettingsRepository($this->pdo);
        $globals->set(BotCheck::SETTING_PROVIDER, 'turnstile');

        $page = self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data'];
        self::assertNull($page['bot_check']);
        $booked = $this->handler->book(self::request('POST', '/x', $this->bookingBody() + ['bot_token' => 'anything']), ['workspace' => 'example-bakery']);
        self::assertSame(503, $booked->getStatusCode(), $booked->getBody());

        $globals->set(BotCheck::SETTING_SITE_KEY, '0x4AAA-site');
        self::assertNull(self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data']['bot_check'], 'a site key but no secret');
        self::assertSame(503, $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery'])->getStatusCode());
    }

    /**
     * WHIT-1298 (#2203, owner 2026-11-19): no provider and "allow without a
     * bot check" off refuses booking until an admin sets one or the other, and
     * the page says so up front.
     */
    public function testNoBotCheckAndNotAllowedWithoutOneRefusesBookings(): void
    {
        $globals = new GlobalSettingsRepository($this->pdo);
        $page = fn (): array => self::data($this->handler->page(self::request('GET', '/x'), ['workspace' => 'example-bakery']))['data'];
        self::assertTrue($page()['bot_check_ready']);

        $globals->set(BotCheck::SETTING_ALLOW_NONE, '0');
        self::assertFalse($page()['bot_check_ready']);
        self::assertNull($page()['bot_check']);
        $booked = $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']);
        self::assertSame(503, $booked->getStatusCode(), $booked->getBody());
        self::assertSame([], $this->sent, 'nothing booked, nothing sent');

        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        self::assertSame(201, $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery'])->getStatusCode());
    }

    /**
     * WHIT-1535: Calendar settings say when the booking page is shut for want
     * of a bot check, and only whether it is ready, never the provider's keys.
     * A half set up check still counts as not ready (WHIT-1286).
     */
    public function testCalendarSettingsSayWhenNoBotCheckKeepsThePageShut(): void
    {
        $globals = new GlobalSettingsRepository($this->pdo);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $calendar = new CalendarRepository($this->pdo);
        $handler = new CalendarApiHandler(
            $calendar,
            new ServiceRepository($this->pdo),
            new BookingRepository($this->pdo),
            $this->service,
            $this->settings,
            $roles,
            bot: new BotCheck($globals, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
        );
        TenantContext::setTenantId(1);
        $settings = fn (): array => self::data($handler->getSettings(self::request('GET', '/api/calendar/settings')))['data'];

        self::assertTrue($settings()['bot_check_ready']);

        $globals->set(BotCheck::SETTING_ALLOW_NONE, '0');
        self::assertFalse($settings()['bot_check_ready']);

        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $globals->set(BotCheck::SETTING_PROVIDER, 'turnstile');
        $globals->set(BotCheck::SETTING_SITE_KEY, '0x4AAA-site');
        $shown = $settings();
        self::assertFalse($shown['bot_check_ready'], 'a provider with no secret is not ready, whatever "allow without" says');
        self::assertStringNotContainsString('0x4AAA-site', (string) json_encode($shown));
    }

    /**
     * WHIT-1285 (#2215): someone removed or suspended stops getting the feed,
     * and coming back doesn't bring the old address back.
     */
    public function testTheFeedStopsForGoodWhenThePersonIsNoLongerActiveStaff(): void
    {
        $this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']);
        $token = $this->feed->issue(1, 11);
        self::assertSame(200, $this->handler->feed(self::request('GET', '/x'), ['token' => $token . '.ics'])->getStatusCode());

        $this->mayReadCalendar = false;
        self::assertSame(404, $this->handler->feed(self::request('GET', '/x'), ['token' => $token . '.ics'])->getStatusCode(), 'the calendar right was taken away');
        $this->mayReadCalendar = true;

        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = 11");
        self::assertSame(404, $this->handler->feed(self::request('GET', '/x'), ['token' => $token . '.ics'])->getStatusCode(), 'the account is switched off');
        $this->pdo->exec("UPDATE profiles SET status = 'active' WHERE id = 11");
        self::assertSame(200, $this->handler->feed(self::request('GET', '/x'), ['token' => $token . '.ics'])->getStatusCode());

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE tenant_id = 1 AND profile_id = 11");
        self::assertSame(404, $this->handler->feed(self::request('GET', '/x'), ['token' => $token . '.ics'])->getStatusCode());

        $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE tenant_id = 1 AND profile_id = 11");
        self::assertSame(404, $this->handler->feed(self::request('GET', '/x'), ['token' => $token . '.ics'])->getStatusCode(), 'the old address is forgotten');
    }

    public function testTheConfirmationCarriesTheBookingAsAnIcsAttachment(): void
    {
        $captured = [];
        $mailer = new class (static function (OutgoingEmail $email) use (&$captured): void {
            $captured[] = $email;
        }) implements Mailer, ThreadedMailer {
            public function __construct(private readonly \Closure $record)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->record)(new OutgoingEmail($toEmail, $subject, $textBody, $htmlBody));
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                ($this->record)($email);
            }
        };
        $this->service->setMessenger(new EmailBookingMessenger(new \Whity\Core\Mail\BrandedEmailSender($mailer, new EmailLayout(), $this->settings), $this->settings, new TenantHostRepository($this->pdo), 'https://app.example.com/booking'));

        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        self::assertCount(1, $captured);
        self::assertCount(1, $captured[0]->attachments);
        $ics = $captured[0]->attachments[0];
        self::assertSame('booking.ics', $ics->filename);
        self::assertStringContainsString('DTSTART:20261116T070000Z', $ics->content);
        self::assertStringContainsString('UID:booking-' . $made['id'] . '-1@whity', $ics->content);

        self::assertStringContainsString('METHOD:REQUEST', $ics->content);
        self::assertStringContainsString('method=REQUEST', $ics->contentType);
        self::assertStringContainsString('SEQUENCE:0', $ics->content);
        self::assertStringContainsString('ATTENDEE;CN="Lina Haddad"', $ics->content);

        // A move updates the same entry: same UID, a higher SEQUENCE.
        $this->service->move(1, (int) $made['id'], new DateTimeImmutable('2026-11-16 08:00:00', new DateTimeZone('UTC')), null, false);
        $moved = $captured[1]->attachments[0];
        self::assertStringContainsString('METHOD:REQUEST', $moved->content);
        self::assertStringContainsString('UID:booking-' . $made['id'] . '-1@whity', $moved->content);
        self::assertStringContainsString('SEQUENCE:1', $moved->content);
        self::assertStringContainsString('DTSTART:20261116T080000Z', $moved->content);

        // The cancel removes it: METHOD:CANCEL, same UID, higher again.
        $this->service->cancel(1, (int) $made['id'], 'staff', '');
        $cancel = $captured[2]->attachments[0];
        self::assertStringContainsString('METHOD:CANCEL', $cancel->content);
        self::assertStringContainsString('method=CANCEL', $cancel->contentType);
        self::assertStringContainsString('STATUS:CANCELLED', $cancel->content);
        self::assertStringContainsString('UID:booking-' . $made['id'] . '-1@whity', $cancel->content);
        self::assertStringContainsString('SEQUENCE:2', $cancel->content);
    }

    public function testTheReminderIsQueuedSentOnceAndSkippedAfterAMove(): void
    {
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        $job = $this->scalar("SELECT payload FROM jobs WHERE name = '" . BookingReminderJob::NAME . "'");
        self::assertIsString($job, 'a reminder was queued');
        $payload = json_decode($job, true);
        self::assertIsArray($payload);

        $reminders = new BookingReminderJob($this->service, $this->queue);
        // Due 24 hours before 10:00 Amman (07:00 UTC), three hours after "now".
        self::assertSame(['requeued' => true], $reminders->handle($payload), 'not due yet: queued again');

        // WHIT-1417 (AP.15): by default two reminders, 24 and 2 hours before.
        $this->now = '2026-11-15 07:00:00';
        $before = count($this->sent);
        self::assertSame(['result' => 'sent'], $reminders->handle($payload));
        self::assertStringContainsString('Tomorrow: Cake tasting', $this->sent[$before]['subject']);
        self::assertSame(['requeued' => true], $reminders->handle($payload), 'a second run sends nothing: the next one is 2 hours before');
        self::assertCount($before + 1, $this->sent);
        self::assertSame('2026-11-16 05:00:00', substr((string) $this->scalar('SELECT reminder_due_at FROM calendar_bookings WHERE id = ' . (int) $made['id']), 0, 19));

        $this->now = '2026-11-16 05:00:00';
        self::assertSame(['result' => 'sent'], $reminders->handle($payload));
        self::assertStringContainsString('Today: Cake tasting', $this->sent[$before + 1]['subject']);
        self::assertSame(['result' => 'nothing due'], $reminders->handle($payload), 'both went; nothing more is due');
        self::assertCount($before + 2, $this->sent);
        self::assertSame(
            [[24, 'email', 'sent'], [2, 'email', 'sent']],
            array_map(static fn (array $r): array => [$r['hours_before'], $r['channel'], $r['outcome']], $this->service->bookingOrFail(1, (int) $made['id'])['reminders']),
            'each reminder is kept with its channel and outcome (AP.14)',
        );

        $this->service->move(1, (int) $made['id'], new DateTimeImmutable('2026-11-16 12:00:00', new DateTimeZone('UTC')), null, false);
        self::assertSame(['result' => 'moved'], $reminders->handle($payload));
    }

    public function testTheSweepSendsAReminderTheQueueLostAndOnlyOnce(): void
    {
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        $delayed = json_decode((string) $this->scalar("SELECT payload FROM jobs WHERE name = '" . BookingReminderJob::NAME . "'"), true);
        self::assertIsArray($delayed);
        // The queue loses the delayed job (Redis flushed, a deploy cleared it).
        $this->pdo->exec('DELETE FROM jobs');

        $sweep = new BookingReminderSweepJob($this->service, $this->queue);
        self::assertSame(['queued' => 0, 'failed' => 0], $sweep->handle([]), 'nothing is due yet');

        $this->now = '2026-11-15 07:05:00';
        self::assertSame(['queued' => 1, 'failed' => 0], $sweep->handle([]));
        $found = $this->pdo->query("SELECT payload, tenant_id FROM jobs WHERE name = '" . BookingReminderJob::NAME . "'");
        self::assertNotFalse($found);
        $rows = $found->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows);
        self::assertSame(1, (int) $rows[0]['tenant_id'], 'the reminder job is bound to its workspace');
        $payload = json_decode((string) $rows[0]['payload'], true);
        self::assertIsArray($payload);

        $reminders = new BookingReminderJob($this->service, $this->queue);
        $before = count($this->sent);
        self::assertSame(['result' => 'sent'], $reminders->handle($payload));
        // The delayed job turns up after all: the reminder is already claimed.
        self::assertSame(['requeued' => true], $reminders->handle($delayed), 'the next one is not due yet');
        self::assertSame(['queued' => 0, 'failed' => 0], $sweep->handle([]), 'the sweep finds nothing more');
        self::assertCount($before + 1, $this->sent, 'one reminder, once');

        // Once the booking has started nothing is sent.
        $this->now = '2026-11-16 07:10:00';
        self::assertSame(['queued' => 0, 'failed' => 0], $sweep->handle([]));
        self::assertSame(['result' => 'too late'], $reminders->handle($payload));
        self::assertNull($this->scalar('SELECT reminder_due_at FROM calendar_bookings WHERE id = ' . (int) $made['id']));
    }

    public function testTheReminderAsksImComingAndICantComeOnTheCustomersPage(): void
    {
        $made = self::data($this->handler->book(self::request('POST', '/x', $this->bookingBody()), ['workspace' => 'example-bakery']))['data'];
        $this->now = '2026-11-15 07:00:00';
        $before = count($this->sent);
        self::assertSame('sent', $this->service->sendReminder(1, (int) $made['id'], (string) $made['starts_at']));
        $text = $this->sent[$before]['text'];
        self::assertStringContainsString("I'm coming", $text);
        self::assertSame(1, preg_match('#/booking/([a-f0-9]{64})\?answer=coming#', $text, $m), 'I\'m coming links to the page');
        $token = $m[1] ?? '';
        self::assertStringContainsString('/booking/' . $token . '?answer=cancel', $text, 'and so does I can\'t come');

        // The reminder carries a fresh link; the confirmation's no longer works.
        self::assertSame(404, $this->handler->showBooking(self::request('GET', '/x'), ['token' => (string) $made['manage_token']])->getStatusCode());
        $shown = self::data($this->handler->showBooking(self::request('GET', '/x'), ['token' => $token]))['data'];
        self::assertFalse($shown['coming']);

        $coming = $this->handler->coming(self::request('POST', '/x'), ['token' => $token]);
        self::assertSame(200, $coming->getStatusCode());
        self::assertTrue(self::data($coming)['data']['coming']);
        $at = $this->scalar('SELECT confirmed_by_customer_at FROM calendar_bookings WHERE id = ' . (int) $made['id']);
        self::assertSame('2026-11-15 07:00:00', substr((string) $at, 0, 19));
        $this->now = '2026-11-15 08:00:00';
        self::assertSame(200, $this->handler->coming(self::request('POST', '/x'), ['token' => $token])->getStatusCode(), 'pressing it again is fine');
        self::assertSame('2026-11-15 07:00:00', substr((string) $this->scalar('SELECT confirmed_by_customer_at FROM calendar_bookings WHERE id = ' . (int) $made['id']), 0, 19), 'and changes nothing');
        self::assertNotNull($this->service->bookingOrFail(1, (int) $made['id'])['confirmed_by_customer_at'], 'the desk sees it');

        // I can't come is the page's cancel; afterwards the link is gone.
        self::assertSame(200, $this->handler->cancel(self::request('POST', '/x', ['reason' => 'Ill']), ['token' => $token])->getStatusCode());
        self::assertSame(404, $this->handler->coming(self::request('POST', '/x'), ['token' => $token])->getStatusCode());
    }

    public function testSeveralServicesAreBookedTogetherWhenTheWorkspaceAllowsIt(): void
    {
        $services = new ServiceRepository($this->pdo);
        $icing = $services->insert(1, [
            'name' => ['en' => 'Icing class', 'ar' => 'درس التزيين'], 'description' => [],
            'duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'price_minor' => 20000, 'currency' => 'JOD', 'bookable_online' => true, 'active' => true, 'sort_order' => 1,
        ]);
        $services->replaceStaff(1, $icing, [11]);
        $page = ['workspace' => 'example-bakery'];
        $both = [['service_id' => $this->cake], ['service_id' => $icing]];

        // Off by default: the page says so, and asking for two is refused.
        self::assertFalse(self::data($this->handler->page(self::request('GET', '/x'), $page))['data']['settings']['multi_service_booking']);
        $off = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['services' => $both])), $page);
        self::assertSame(422, $off->getStatusCode());

        $this->settings->setTenant(1, 'calendar.multi_service_booking', 'true');
        self::assertTrue(self::data($this->handler->page(self::request('GET', '/x'), $page))['data']['settings']['multi_service_booking']);

        $_GET = ['service_ids' => $this->cake . ',' . $icing, 'from' => '2026-11-16T10:00:00+03:00', 'to' => '2026-11-16T11:00:00+03:00'];
        try {
            $slots = self::data($this->handler->slots(self::request('GET', '/x'), $page))['data'];
        } finally {
            $_GET = [];
        }
        self::assertSame(['2026-11-16T07:00:00Z', '2026-11-16T07:30:00Z'], array_column($slots, 'starts_at'));
        self::assertSame('2026-11-16T08:30:00Z', $slots[0]['ends_at'], '30 + 60 minutes');

        $response = $this->handler->book(self::request('POST', '/x', $this->bookingBody(['services' => $both])), $page);
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
        $booking = self::data($response)['data'];
        self::assertSame('2026-11-16T08:30:00Z', $booking['ends_at']);
        self::assertSame(32500, $booking['price_minor']);
        self::assertSame(['ar' => 'تذوق الكعك + درس التزيين', 'en' => 'Cake tasting + Icing class'], $booking['service']['name']);
        self::assertSame(90, $booking['service']['duration_minutes']);
        self::assertSame([30, 60], array_column($booking['services'], 'duration_minutes'));
        self::assertStringContainsString('Booked: Cake tasting + Icing class', $this->sent[count($this->sent) - 1]['subject']);

        // The customer's link moves both together.
        $token = (string) $booking['manage_token'];
        $_GET = ['from' => '2026-11-16T13:00:00+03:00', 'to' => '2026-11-16T14:00:00+03:00'];
        try {
            $free = self::data($this->handler->manageSlots(self::request('GET', '/x', [], '198.51.100.1'), ['token' => $token]))['data'];
        } finally {
            $_GET = [];
        }
        self::assertSame(['2026-11-16T10:00:00Z', '2026-11-16T10:30:00Z'], array_column($free, 'starts_at'));
        $moved = self::data($this->handler->move(self::request('POST', '/x', ['starts_at' => '2026-11-16T13:00:00+03:00'], '198.51.100.1'), ['token' => $token]))['data'];
        self::assertSame('2026-11-16T11:30:00Z', $moved['ends_at']);
        self::assertSame(['2026-11-16T10:00:00Z', '2026-11-16T10:30:00Z'], array_column($moved['services'], 'starts_at'));
    }

    // ── WHIT-1179: a signed-in visitor's own details ───────────────────

    private function visitor(string $workspace = 'example-bakery'): Response
    {
        return $this->handler->visitor(self::request('GET', '/api/v1/public/booking/' . $workspace . '/me'), ['workspace' => $workspace]);
    }

    private static function assertNeverCached(Response $response): void
    {
        $headers = array_change_key_case($response->getHeaders());
        self::assertSame('private, no-store', $headers['cache-control'] ?? null, 'the details of a person are never kept by a cache');
        self::assertSame('Cookie, Authorization', $headers['vary'] ?? null);
    }

    public function testASuggestedTimeIsTakenOnlyWhenItIsTheOneShown(): void
    {
        $this->settings->setTenant(1, 'calendar.instant_booking', 'false');
        $id = (int) $this->service->book(1, [
            'service_id' => $this->cake,
            'profile_id' => 11,
            'starts_at' => new DateTimeImmutable('2026-11-16T07:00:00Z'),
            'customer_profile_id' => null,
            'customer_name' => 'Lina Haddad',
            'customer_email' => 'lina@example.com',
            'customer_phone' => '',
            'customer_note' => '',
            'source' => BookingRepository::SOURCE_PUBLIC,
            'created_by_profile_id' => null,
            'enforce_hours' => true,
            'public' => true,
        ])['id'];
        $token = (string) $this->service->suggest(1, $id, new DateTimeImmutable('2026-11-16T08:00:00Z'), null)['manage_token'];
        $accept = fn (array $body): Response => $this->handler->acceptSuggestion(self::request('POST', '/api/v1/public/bookings/' . $token . '/accept', $body), ['token' => $token]);

        $other = $accept(['starts_at' => '2026-11-16T10:00:00+03:00']);
        self::assertSame(409, $other->getStatusCode(), $other->getBody());
        self::assertStringContainsString('The time changed. Look at it again.', $other->getBody());
        self::assertSame(422, $accept(['starts_at' => 'eleven'])->getStatusCode());

        $taken = $accept(['starts_at' => '2026-11-16T11:00:00+03:00']);
        self::assertSame(200, $taken->getStatusCode(), $taken->getBody());
    }

    public function testASignedOutVisitorGetsNothingToFill(): void
    {
        $response = $this->visitor();
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['data' => null], self::data($response));
        self::assertNeverCached($response);
    }

    public function testASignedInPersonWithNoTiesHereGetsOnlyTheirOwnAccount(): void
    {
        // Baker 21 belongs only to Other Bakery, which has them as a contact
        // with another name and a phone. None of that may reach this page.
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, email, mobile, phone, profile_id) VALUES (2, 'Contact Name At Other', 'other@example.com', '+962 79 000 0000', '+962 6 000 0000', 21)");
        $this->claims = ['type' => 'access', 'profile_id' => 21, 'active_tenant_id' => 2, 'email' => 'Ahmad.Khalil@Example.com'];

        $response = $this->visitor();
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['name' => 'Baker 21', 'email' => 'ahmad.khalil@example.com', 'phone' => null], self::data($response)['data']);
        self::assertNeverCached($response);
        self::assertStringNotContainsString('Other', $response->getBody());
        self::assertStringNotContainsString('000 0000', $response->getBody());
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM contacts WHERE tenant_id = 1'), 'looking adds nothing to the workspace');
    }

    /** WHIT-1834: a phone app sends its session in the header. */
    public function testAPersonSignedInOnAnAppGetsTheirOwnAccountToo(): void
    {
        $jwt = new \Whity\Auth\JwtParser(str_repeat('booking-visitor-', 3));
        $this->sessions = new \Whity\Auth\RequestSession(new \Whity\Auth\TokenValidator($jwt, $this->pdo));
        $ask = fn (string $type): mixed => self::data($this->handler->visitor(
            new Request('GET', '/api/v1/public/booking/example-bakery/me', ['Authorization' => 'Bearer ' . $jwt->create(['profile_id' => 21, 'active_tenant_id' => 2, 'token_epoch' => 0, 'email' => 'ahmad@example.com'], 900, $type)], ''),
            ['workspace' => 'example-bakery'],
        ))['data'];

        self::assertSame('ahmad@example.com', $ask('access')['email'] ?? null);
        self::assertNull($ask('refresh'));
    }

    public function testTheirOwnPhoneComesFromTheirProfileNeverFromAContact(): void
    {
        // WHIT-1181: the profile's own phone, not the one Other Bakery saved.
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, email, phone, profile_id) VALUES (2, 'Contact Name At Other', 'other@example.com', '+962 6 000 0000', 21)");
        $this->claims = ['type' => 'access', 'profile_id' => 21, 'active_tenant_id' => 2, 'email' => 'ahmad@example.com'];
        self::assertNull(self::data($this->visitor())['data']['phone']);

        (new \Whity\Core\Identity\PersonalPhone($this->pdo))->setByPerson(21, '+962791234567');
        self::assertSame(['name' => 'Baker 21', 'email' => 'ahmad@example.com', 'phone' => '+962791234567'], self::data($this->visitor())['data']);
    }

    public function testAMemberOrContactOfTheWorkspaceGetsTheSameAnswerFromTheirOwnAccount(): void
    {
        $this->pdo->exec("INSERT INTO contacts (tenant_id, name, email, phone, profile_id) VALUES (1, 'Saved As Something Else', 'saved@example.com', '+962 6 111 1111', 11)");
        $this->claims = ['type' => 'access', 'profile_id' => 11, 'active_tenant_id' => 1, 'email' => 'baker11@example.com'];

        self::assertSame(['name' => 'Baker 11', 'email' => 'baker11@example.com', 'phone' => null], self::data($this->visitor())['data']);
    }

    public function testNoAnswerForAPageThatIsOffOrATokenWithoutAPerson(): void
    {
        $this->claims = ['type' => 'access', 'profile_id' => 21, 'active_tenant_id' => 2, 'email' => 'ahmad@example.com'];
        $off = $this->visitor('other-bakery');
        self::assertSame(404, $off->getStatusCode());
        self::assertNeverCached($off);

        $this->claims = ['type' => 'access', 'profile_id' => 0, 'email' => 'nobody@example.com'];
        self::assertSame(['data' => null], self::data($this->visitor()));
    }

    public function testWhatThePersonSendsIsWhatSeveralServicesAreBookedWith(): void
    {
        $services = new ServiceRepository($this->pdo);
        $icing = $services->insert(1, [
            'name' => ['en' => 'Icing class', 'ar' => 'درس التزيين'], 'description' => [],
            'duration_minutes' => 60, 'buffer_before_minutes' => 0, 'buffer_after_minutes' => 0,
            'price_minor' => 20000, 'currency' => 'JOD', 'bookable_online' => true, 'active' => true, 'sort_order' => 1,
        ]);
        $services->replaceStaff(1, $icing, [11]);
        $this->settings->setTenant(1, 'calendar.multi_service_booking', 'true');
        $this->claims = ['type' => 'access', 'profile_id' => 21, 'active_tenant_id' => 2, 'email' => 'ahmad@example.com'];
        self::assertSame('Baker 21', self::data($this->visitor())['data']['name']);

        // The person changed the filled-in name and email before booking.
        $response = $this->handler->book(self::request('POST', '/x', $this->bookingBody([
            'services' => [['service_id' => $this->cake], ['service_id' => $icing]],
            'name' => 'Ahmad Khalil',
            'email' => 'ahmad.k@example.com',
            'phone' => '+962 79 555 0142',
        ])), ['workspace' => 'example-bakery']);
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
        self::assertSame('Ahmad Khalil', $this->scalar('SELECT customer_name FROM calendar_bookings WHERE tenant_id = 1'));
        self::assertSame('ahmad.k@example.com', $this->scalar('SELECT customer_email FROM calendar_bookings WHERE tenant_id = 1'));
        self::assertSame('+962 79 555 0142', $this->scalar('SELECT customer_phone FROM calendar_bookings WHERE tenant_id = 1'));
    }
}
