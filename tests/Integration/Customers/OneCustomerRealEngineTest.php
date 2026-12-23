<?php

declare(strict_types=1);

namespace Tests\Integration\Customers;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\MeCustomerApiHandler;
use Whity\Api\PlatformCustomersApiHandler;
use Whity\Core\CustomerArea\CustomerRecords;
use Whity\Core\Customers\ConsentPurposes;
use Whity\Core\Customers\ConsentRejectedException;
use Whity\Core\Customers\CustomerConsents;
use Whity\Core\Customers\CustomerExport;
use Whity\Core\Customers\CustomerReach;
use Whity\Core\Customers\Host\HostConsents;
use Whity\Core\Customers\MyOrders;
use Whity\Core\Customers\PlatformCustomerJoiner;
use Whity\Core\Customers\PlatformCustomers;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Platform\Platforms;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Customers\ConsentPurpose;
use Whity\Sdk\Customers\Consents;
use Whity\Sdk\Hooks\Events;

/**
 * One customer across workspaces on the real schema (WHIT-1593, design section
 * 45 §5): joining a platform through a vendor, My orders across vendors, the
 * consents and who may read them, the export, and the owner's list.
 *
 * Example Market (1) runs a platform. Example Bakery (2) and Example Café (3)
 * sell on it. Example Florist (4) is on no platform. Amro Saleh is a customer
 * of the Bakery and the Florist; Awss Haddad of the Café. Ibrahim Mansour is
 * staff who takes the bookings.
 */
final class OneCustomerRealEngineTest extends TestCase
{
    private const MARKET = 1;
    private const BAKERY = 2;
    private const CAFE = 3;
    private const FLORIST = 4;
    private const AMRO = 11;
    private const AWSS = 12;
    private const IBRAHIM = 13;
    private const NOW = '2026-12-11 09:00:00';

    private PDO $pdo;
    private InventoryDb $db;
    private HookManager $hooks;
    private PlatformCustomers $platformCustomers;
    private CustomerConsents $consents;
    private CustomerReach $reach;
    private PlatformCustomerJoiner $joiner;
    private int $platformId;

    /** @var list<array{event: string, in: ?int, payload: array<string, mixed>}> */
    private array $heard = [];

    /** @var array<string, mixed>|null */
    private ?array $claims = null;
    private ?\Whity\Auth\RequestSession $sessions = null;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->db = new InventoryDb($this->pdo);
        $this->pdo->exec(
            "INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Market', 'example-market'), (2, 'Example Bakery', 'example-bakery'),
             (3, 'Example Café', 'example-cafe'), (4, 'Example Florist', 'example-florist')"
        );
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ibrahim Mansour', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES (11, 'amro@example.com', true, true), (12, 'awss@example.com', true, true)");
        foreach ([self::BAKERY => [self::AMRO], self::CAFE => [self::AWSS], self::FLORIST => [self::AMRO]] as $tenant => $people) {
            $role = (int) $this->scalar("INSERT INTO roles (tenant_id, name, created_at) VALUES ({$tenant}, 'Customer', CURRENT_TIMESTAMP) RETURNING id");
            foreach ($people as $person) {
                $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES ({$person}, {$tenant}, {$role}, 'active', CURRENT_TIMESTAMP)");
            }
        }
        $this->platformId = (int) $this->scalar("INSERT INTO platforms (owner_tenant_id, name, status, join_mode, currency) VALUES (1, 'Example Market', 'live', 'approval', 'USD') RETURNING id");
        $this->pdo->exec("INSERT INTO platform_vendors (platform_id, tenant_id, status) VALUES ({$this->platformId}, 2, 'approved'), ({$this->platformId}, 3, 'approved')");
        $service = 9001;
        foreach ([self::BAKERY, self::CAFE, self::FLORIST] as $tenant) {
            $this->pdo->exec("INSERT INTO calendar_services (id, tenant_id, name, description, duration_minutes, buffer_before_minutes, buffer_after_minutes, currency, bookable_online, active, sort_order, created_at, updated_at)
                VALUES ({$service}, {$tenant}, '{\"en\":\"Visit\"}', '[]', 30, 0, 0, 'USD', true, true, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $service++;
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->hooks = new HookManager();
        foreach ([Events::CUSTOMER_JOINED_PLATFORM, Events::CUSTOMER_CONSENT_CHANGED] as $event) {
            $this->hooks->listen($event, function (array $payload) use ($event): array {
                $this->heard[] = ['event' => $event, 'in' => TenantContext::getTenantId(), 'payload' => $payload];

                return $payload;
            });
        }
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->platformCustomers = new PlatformCustomers($this->db);
        $this->reach = new CustomerReach($this->pdo, $this->platformCustomers, $settings);
        $this->consents = new CustomerConsents(
            $this->db,
            $this->platformCustomers,
            new ConsentPurposes(static fn (int $tenantId): array => $tenantId === self::MARKET ? [new ConsentPurpose(
                'loyalty.offers',
                ['en' => 'Offers from the loyalty programme', 'ar' => 'عروض برنامج الولاء'],
                ['en' => 'We send you offers that use your points.', 'ar' => 'نرسل لك عروضًا تستخدم نقاطك.'],
                '2027-01',
                ConsentPurpose::PLATFORM,
            )] : []),
            new CustomerRecords($this->pdo),
            $this->hooks,
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')),
        );
        $this->joiner = new PlatformCustomerJoiner($this->platformCustomers, $this->hooks);
        TenantContext::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testACustomerOfAVendorJoinsThePlatformOnceAndTheOwnerHearsIt(): void
    {
        $this->joiner->register();
        $this->hooks->dispatch(Events::MEMBERSHIP_CUSTOMER_JOINED, ['tenant_id' => self::BAKERY, 'profile_id' => self::AMRO]);
        $this->hooks->dispatch(Events::MEMBERSHIP_CUSTOMER_JOINED, ['tenant_id' => self::CAFE, 'profile_id' => self::AMRO]);
        $this->hooks->dispatch(Events::MEMBERSHIP_CUSTOMER_JOINED, ['tenant_id' => self::FLORIST, 'profile_id' => self::AWSS]);

        $mine = $this->platformCustomers->forProfile(self::AMRO);
        self::assertSame([[$this->platformId, 'Example Market', 'example-market', 'active']], array_map(static fn (array $p): array => [$p['platform_id'], $p['name'], $p['handle'], $p['status']], $mine));
        self::assertSame([], $this->platformCustomers->forProfile(self::AWSS), 'the Florist is on no platform');
        $joined = array_values(array_filter($this->heard, static fn (array $h): bool => $h['event'] === Events::CUSTOMER_JOINED_PLATFORM));
        self::assertCount(1, $joined, 'told once, though Amro joined a second vendor');
        self::assertSame(self::MARKET, $joined[0]['in'], 'told in the owner\'s workspace');
        self::assertSame(['tenant_id' => self::MARKET, 'platform_id' => $this->platformId, 'profile_id' => self::AMRO], $joined[0]['payload']);
    }

    public function testAVendorThatIsNotApprovedBringsNobodyToThePlatform(): void
    {
        $this->pdo->exec("UPDATE platform_vendors SET status = 'suspended' WHERE tenant_id = 3");
        $this->joiner->join(self::CAFE, self::AWSS);

        self::assertSame([], $this->platformCustomers->forProfile(self::AWSS));
    }

    public function testMyOrdersListsEveryWorkspaceOfThePersonAndNothingOfAnyoneElse(): void
    {
        $this->joiner->join(self::BAKERY, self::AMRO);
        $this->booking(self::BAKERY, 9001, self::AMRO, '2026-12-20 08:00:00');
        $this->booking(self::FLORIST, 9003, self::AMRO, '2026-12-15 08:00:00');
        $this->booking(self::CAFE, 9002, self::AWSS, '2026-12-14 08:00:00');
        $orders = new MyOrders($this->reach, new CustomerRecords($this->pdo));

        $all = $orders->list(self::AMRO, null, 'upcoming', null, self::NOW);
        self::assertSame([self::FLORIST, self::BAKERY], array_map(static fn (array $b): int => $b['workspace']['id'], $all['bookings']), 'soonest first, from both');
        self::assertEqualsCanonicalizing([self::BAKERY, self::FLORIST], array_column($all['workspaces'], 'id'));

        $onMarket = $orders->list(self::AMRO, null, 'upcoming', $this->platformId, self::NOW);
        self::assertSame([self::BAKERY], array_map(static fn (array $b): int => $b['workspace']['id'], $onMarket['bookings']));

        $confined = $orders->list(self::AMRO, self::FLORIST, 'upcoming', null, self::NOW);
        self::assertSame([self::FLORIST], array_column($confined['workspaces'], 'id'), 'a confined session sees its own workspace alone');

        $this->expectException(ConsentRejectedException::class);
        $orders->list(self::AWSS, null, 'upcoming', $this->platformId, self::NOW);
    }

    public function testAConsentToOneVendorIsReadByThatVendorAlone(): void
    {
        $given = $this->consents->answerWorkspace(self::AMRO, self::BAKERY, Consents::MARKETING, true);
        self::assertTrue($given['changed']);
        self::assertFalse($this->consents->answerWorkspace(self::AMRO, self::BAKERY, Consents::MARKETING, true)['changed'], 'the same again changes nothing');

        self::assertTrue($this->hostIn(self::BAKERY)->allows(self::AMRO, Consents::MARKETING));
        self::assertFalse($this->hostIn(self::FLORIST)->allows(self::AMRO, Consents::MARKETING), 'the Florist was never asked');
        self::assertFalse($this->hostIn(self::CAFE)->allows(self::AMRO, Consents::MARKETING), 'not a customer there');

        $this->consents->answerWorkspace(self::AMRO, self::BAKERY, Consents::MARKETING, false);
        self::assertFalse($this->hostIn(self::BAKERY)->allows(self::AMRO, Consents::MARKETING), 'withdrawn');
        self::assertSame([false, true], array_column($this->consents->history(self::AMRO), 'granted'), 'every answer kept, newest first');

        $told = array_values(array_filter($this->heard, static fn (array $h): bool => $h['event'] === Events::CUSTOMER_CONSENT_CHANGED));
        self::assertCount(2, $told);
        self::assertSame([self::BAKERY, 'workspace', null, 'marketing', true, ConsentPurposes::CORE_VERSION], [
            $told[0]['in'], $told[0]['payload']['scope'], $told[0]['payload']['platform_id'], $told[0]['payload']['purpose'], $told[0]['payload']['granted'], $told[0]['payload']['text_version'],
        ]);
    }

    public function testNobodyAnswersForAWorkspaceTheyAreNotACustomerOf(): void
    {
        try {
            $this->consents->answerWorkspace(self::AMRO, self::CAFE, Consents::MARKETING, true);
            self::fail('Amro is no customer of the Café');
        } catch (ConsentRejectedException $e) {
            self::assertSame(404, $e->status);
        }
        try {
            $this->consents->answerWorkspace(self::AMRO, self::BAKERY, Consents::FULFIL, false);
            self::fail('fulfil is not a choice');
        } catch (ConsentRejectedException $e) {
            self::assertSame(['not_a_choice', 422], [$e->reason, $e->status]);
        }
        try {
            $this->consents->answerWorkspace(self::AMRO, self::BAKERY, Consents::PROFILE_SHARE, true);
            self::fail('profile sharing is asked by a platform only');
        } catch (ConsentRejectedException $e) {
            self::assertSame('unknown_purpose', $e->reason);
        }
        self::assertSame([], $this->consents->history(self::AMRO));
    }

    public function testAConsentNeverChanges(): void
    {
        $this->consents->answerWorkspace(self::AMRO, self::BAKERY, Consents::MARKETING, true);

        $this->expectException(\PDOException::class);
        $this->pdo->exec('UPDATE customer_consents SET granted = false');
    }

    public function testThePlatformReadsWhatWasSaidToItAndItsVendorsCannot(): void
    {
        $this->joiner->join(self::BAKERY, self::AMRO);
        $this->consents->answerPlatform(self::AMRO, $this->platformId, self::MARKET, Consents::MARKETING, true);
        $this->consents->answerPlatform(self::AMRO, $this->platformId, self::MARKET, 'loyalty.offers', true);
        $this->consents->answerPlatform(self::AMRO, $this->platformId, self::MARKET, Consents::PROFILE_SHARE, true);

        self::assertTrue($this->hostIn(self::MARKET)->allowsOnPlatform(self::AMRO, Consents::MARKETING));
        self::assertTrue($this->hostIn(self::MARKET)->allowsOnPlatform(self::AMRO, 'loyalty.offers'), 'a plugin\'s purpose');
        self::assertTrue($this->hostIn(self::MARKET)->allowsOnPlatform(self::AMRO, Consents::FULFIL), 'the owner, for support');
        self::assertFalse($this->hostIn(self::BAKERY)->allowsOnPlatform(self::AMRO, Consents::MARKETING), 'a vendor is not the platform');
        self::assertFalse($this->hostIn(self::BAKERY)->allows(self::AMRO, Consents::MARKETING), 'yes to the platform is not yes to a vendor');

        $mine = $this->platformCustomers->forProfile(self::AMRO)[0];
        self::assertSame([true, '2026-12-11T09:00:00Z', true], [$mine['marketing'], $mine['marketing_since'], $mine['share']], 'mirrored on the row');

        $this->consents->answerPlatform(self::AMRO, $this->platformId, self::MARKET, Consents::MARKETING, false);
        self::assertFalse($this->platformCustomers->forProfile(self::AMRO)[0]['marketing']);

        $this->expectException(ConsentRejectedException::class);
        $this->consents->answerPlatform(self::AWSS, $this->platformId, self::MARKET, Consents::MARKETING, true);
    }

    public function testAVendorFulfilsUntilThirtyDaysAfterTheBookingEnds(): void
    {
        $this->booking(self::BAKERY, 9001, self::AMRO, '2026-11-30 08:00:00');
        self::assertTrue($this->consents->allowsInWorkspace(self::BAKERY, self::AMRO, Consents::FULFIL), '11 days after');
        self::assertFalse($this->consents->allowsInWorkspace(self::FLORIST, self::AMRO, Consents::FULFIL), 'nothing ordered there');

        $this->pdo->exec("UPDATE calendar_bookings SET starts_at = '2026-11-01 08:00:00', ends_at = '2026-11-01 08:30:00', blocks_from = '2026-11-01 08:00:00', blocks_until = '2026-11-01 08:30:00'");
        self::assertFalse($this->consents->allowsInWorkspace(self::BAKERY, self::AMRO, Consents::FULFIL), '40 days after');
    }

    public function testTheApiAnswersForThePersonOnly(): void
    {
        $this->joiner->join(self::BAKERY, self::AMRO);
        $this->joiner->join(self::CAFE, self::AWSS);
        $this->booking(self::BAKERY, 9001, self::AMRO, '2026-12-20 08:00:00');
        $this->booking(self::CAFE, 9002, self::AWSS, '2026-12-14 08:00:00');
        $api = $this->api();

        $this->claims = null;
        self::assertSame(401, $api->orders($this->get('/api/v1/me/orders'))->getStatusCode());

        $this->claims = ['profile_id' => self::AMRO];
        $platforms = $this->json($api->platforms($this->get('/api/v1/me/platforms')));
        self::assertSame([$this->platformId], array_column($platforms['data'], 'id'));

        $consents = $this->json($api->consents($this->get('/api/v1/me/consents')));
        self::assertSame([self::FLORIST, self::BAKERY], array_column($consents['data']['workspaces'], 'id'), 'newest membership first');
        self::assertSame([Consents::MARKETING, Consents::PROFILE_SHARE, 'loyalty.offers'], array_column($consents['data']['platforms'][0]['consents'], 'key'));

        $refused = $api->answer($this->post('/api/v1/me/consents', ['scope' => 'workspace', 'id' => self::CAFE, 'purpose' => 'marketing', 'granted' => true]));
        self::assertSame(404, $refused->getStatusCode(), 'another vendor: not even that it exists');
        $given = $api->answer($this->post('/api/v1/me/consents', ['scope' => 'platform', 'id' => $this->platformId, 'purpose' => 'marketing', 'granted' => true]));
        self::assertSame(200, $given->getStatusCode());
        self::assertSame(422, $api->answer($this->post('/api/v1/me/consents', ['scope' => 'workspace', 'id' => self::BAKERY, 'purpose' => 'marketing', 'granted' => 'yes']))->getStatusCode());

        $export = $api->export($this->get('/api/v1/me/export'));
        self::assertSame(200, $export->getStatusCode());
        $headers = array_change_key_case($export->getHeaders());
        self::assertStringStartsWith('attachment; filename="whity-my-data-2026-12-11.json"', $headers['content-disposition'] ?? '');
        self::assertSame('private, no-store', $headers['cache-control'] ?? null);
        $file = json_decode($export->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(CustomerExport::FORMAT, $file['format']);
        self::assertSame('amro@example.com', $file['account']['emails'][0]['email']);
        self::assertSame([self::FLORIST, self::BAKERY], array_column($file['workspaces'], 'id'));
        self::assertCount(1, $file['workspaces'][1]['bookings']);
        self::assertCount(1, $file['consents']);
        self::assertStringNotContainsString('awss', strtolower($export->getBody()), 'nothing of anyone else');
    }

    public function testTheOwnerListsItsCustomersAndAVendorCannot(): void
    {
        $this->joiner->join(self::BAKERY, self::AMRO);
        $this->joiner->join(self::CAFE, self::AWSS);
        $platforms = new Platforms($this->db, static fn (int $t): string => 'USD', static fn (int $t, int $form): bool => false);
        $handler = new PlatformCustomersApiHandler($platforms, $this->platformCustomers);

        TenantContext::setTenantId(self::MARKET);
        $list = $this->json($handler->list($this->get('/api/v1/platform/customers')));
        self::assertEqualsCanonicalizing(['Amro Saleh', 'Awss Haddad'], array_column($list['data'], 'name'));
        self::assertSame(2, $list['meta']['total']);
        self::assertContains('amro@example.com', array_column($list['data'], 'email'));

        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);
        self::assertSame(404, $handler->list($this->get('/api/v1/platform/customers'))->getStatusCode(), 'a vendor has no platform of its own');
    }

    /** WHIT-1834: a phone app sends its session in the header. */
    public function testAnAppsTokenReachesThePersonsOwnPages(): void
    {
        $this->joiner->join(self::BAKERY, self::AMRO);
        $this->booking(self::BAKERY, 9001, self::AMRO, '2026-12-20 08:00:00');
        $jwt = new \Whity\Auth\JwtParser(str_repeat('one-customer-', 3));
        $this->sessions = new \Whity\Auth\RequestSession(new \Whity\Auth\TokenValidator($jwt, $this->pdo));
        $token = static fn (int $person, string $type): array => ['Authorization' => 'Bearer ' . $jwt->create(['profile_id' => $person, 'active_tenant_id' => self::BAKERY, 'token_epoch' => 0], 900, $type)];
        $api = $this->api();

        foreach (['platforms', 'orders', 'consents', 'export'] as $page) {
            $path = '/api/v1/me/' . $page;
            self::assertSame(200, $api->{$page}(new Request('GET', $path, $token(self::AMRO, 'access'), ''))->getStatusCode(), $page);
            self::assertSame(401, $api->{$page}(new Request('GET', $path, $token(self::AMRO, 'refresh'), ''))->getStatusCode(), $page);
            self::assertSame(401, $api->{$page}($this->get($path))->getStatusCode(), $page);
        }
    }

    private function api(): MeCustomerApiHandler
    {
        $records = new CustomerRecords($this->pdo);

        return new MeCustomerApiHandler(
            fn (Request $r): ?array => $this->sessions !== null ? $this->sessions->claims($r) : $this->claims,
            $this->reach,
            new MyOrders($this->reach, $records),
            $this->consents,
            new CustomerExport($this->db, $this->reach, $records, $this->consents),
            new ArraySharedStore(),
            static fn (): \DateTimeImmutable => new \DateTimeImmutable(self::NOW, new \DateTimeZone('UTC')),
        );
    }

    private function hostIn(int $tenantId): HostConsents
    {
        return new HostConsents($this->consents, $this->platformCustomers, static fn (): int => $tenantId);
    }

    private function booking(int $tenantId, int $serviceId, int $customer, string $starts): void
    {
        $ends = (new \DateTimeImmutable($starts))->modify('+30 minutes')->format('Y-m-d H:i:s');
        $this->pdo->exec("INSERT INTO calendar_bookings (tenant_id, service_id, profile_id, customer_profile_id, customer_name, customer_email, customer_phone, customer_note,
                starts_at, ends_at, blocks_from, blocks_until, status, source, currency, created_at, updated_at)
            VALUES ({$tenantId}, {$serviceId}, " . self::IBRAHIM . ", {$customer}, 'Customer', '', '', '', '{$starts}', '{$ends}', '{$starts}', '{$ends}', 'confirmed', 'staff', 'USD', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
    }

    private function get(string $path): Request
    {
        return new Request('GET', $path, [], '');
    }

    /** @param array<string, mixed> $body */
    private function post(string $path, array $body): Request
    {
        return new Request('POST', $path, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $out = json_decode($response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($out);

        return $out;
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
