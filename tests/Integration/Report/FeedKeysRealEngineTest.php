<?php

declare(strict_types=1);

namespace Tests\Integration\Report;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\FeedKeysApiHandler;
use Whity\Api\ODataFeedHandler;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Report\Feed\FeedCursor;
use Whity\Core\Report\Feed\FeedDatasetRegistry;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Core\Report\Feed\Keys\FeedCaller;
use Whity\Core\Report\Feed\Keys\FeedGate;
use Whity\Core\Report\Feed\Keys\FeedKeys;
use Whity\Core\Report\Feed\Keys\FeedRefusal;
use Whity\Core\Request;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * Feed keys against the real schema (WHIT-1470, design section 43 §6, §7,
 * DF.11–DF.15): the key's shape and what is stored, Basic and Bearer, no key
 * in the address, HTTPS only, the lock-out, the rate and volume limits, a key
 * that follows its person's permissions, the daily usage and its audit, and
 * the Connect a tool API.
 */
final class FeedKeysRealEngineTest extends TestCase
{
    private const AMRO = 11;
    private const AWSS = 12;
    private const OWNER = 13;

    private PDO $pdo;
    private FeedKeys $keys;
    private ArraySharedStore $store;
    /** @var array<int, list<string>> */
    private array $granted = [];
    private bool $feedOn = true;
    /** @var array{used: int, limit: int, resets_at: string|null}|null */
    private ?array $volume = null;
    private int $rowsCounted = 0;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $audited = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other Bakery', 'other-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, CURRENT_TIMESTAMP)");
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
             (11, 1, 1, 'active', 'member', CURRENT_TIMESTAMP), (12, 1, 1, 'active', 'member', CURRENT_TIMESTAMP), (13, 1, 1, 'active', 'member', CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec('INSERT INTO workspace_owners (tenant_id, profile_id) VALUES (1, 13)');
        SchemaFromMigrations::syncSequences($this->pdo);

        $this->keys = new FeedKeys($this->pdo);
        $this->store = new ArraySharedStore();
        $base = [CorePermissions::FEED_USE, CorePermissions::INVOICES_READ, CorePermissions::CONTACTS_READ];
        $this->granted = [
            self::AMRO => $base,
            self::AWSS => $base,
            self::OWNER => [...$base, CorePermissions::SETTINGS_WRITE, CorePermissions::PAYMENTS_READ],
        ];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAKeyIsShownOnceAndOnlyItsHashIsKept(): void
    {
        $made = $this->keys->create(1, self::AMRO, 'Finance Power BI', null, FeedKeys::EXPIRY_1_YEAR);

        self::assertMatchesRegularExpression('/^wfk_[a-z2-7]{40}$/', $made['secret']);
        self::assertSame(substr($made['secret'], 0, 8), $made['key']['prefix']);
        $stored = $this->one('SELECT * FROM feed_keys');
        self::assertIsArray($stored);
        self::assertSame(hash('sha256', $made['secret']), $stored['key_hash']);
        self::assertStringNotContainsString(substr($made['secret'], 8), (string) json_encode($stored), 'the key itself is never stored');
        self::assertNotNull($stored['expires_at']);

        self::assertSame($made['key']['id'], $this->keys->findBySecret($made['secret'])['id'] ?? null);
        self::assertNull($this->keys->findBySecret('wfk_' . str_repeat('a', 40)));
        $this->keys->revoke(1, $made['key']['id'], self::AMRO);
        self::assertNull($this->keys->findBySecret($made['secret']), 'a revoked key stops working');

        $expired = $this->keys->create(1, self::AMRO, 'Old', null, FeedKeys::EXPIRY_90_DAYS);
        $this->pdo->exec("UPDATE feed_keys SET expires_at = '2000-01-01 00:00:00' WHERE id = " . (int) $expired['key']['id']);
        self::assertNull($this->keys->findBySecret($expired['secret']), 'an expired key stops working');
        self::assertNull($this->keys->create(1, self::AMRO, 'Forever', null, FeedKeys::EXPIRY_NEVER)['key']['expires_at']);
    }

    public function testBasicAndBearerAreTheOnlyWaysIn(): void
    {
        $secret = $this->secret(self::AMRO);
        $gate = $this->gate();

        self::assertInstanceOf(FeedCaller::class, $gate->admit($this->request(['Authorization' => 'Basic ' . base64_encode('key:' . $secret)]), []));
        $this->release();
        self::assertInstanceOf(FeedCaller::class, $gate->admit($this->request(['Authorization' => 'Bearer ' . $secret]), []));
        $this->release();
        self::assertSame(1, TenantContext::getTenantId(), 'the workspace comes from the key');

        $this->assertRefused(401, $gate->admit($this->request([]), []), 'no key');
        $this->assertRefused(401, $gate->admit($this->request(['Authorization' => 'Basic ' . base64_encode('amro:' . $secret)]), []), 'a user name other than key');
        $this->assertRefused(400, $gate->admit($this->request(['Authorization' => 'Bearer ' . $secret]), ['key' => $secret]), 'a key in the address');
        $this->assertRefused(400, $gate->admit($this->request(['Authorization' => 'Bearer ' . $secret]), ['$filter' => "name eq '" . $secret . "'"]), 'a key anywhere in the address');
        $this->assertRefused(403, $gate->admit($this->request(['Authorization' => 'Bearer ' . $secret, 'X-Forwarded-Proto' => 'http']), []), 'plain HTTP');
    }

    public function testFiveWrongKeysLockTheAddressOut(): void
    {
        $gate = $this->gate();
        $wrong = ['Authorization' => 'Bearer wfk_' . str_repeat('b', 40)];
        for ($i = 0; $i < FeedAccess::FAILURES_BEFORE_LOCK; $i++) {
            $this->assertRefused(401, $gate->admit($this->request($wrong), []), 'a wrong key');
        }
        $locked = $gate->admit($this->request(['Authorization' => 'Bearer ' . $this->secret(self::AMRO)]), []);
        $this->assertRefused(429, $locked, 'even the right key, from a locked-out address');
        self::assertInstanceOf(FeedRefusal::class, $locked);
        self::assertGreaterThan(0, $locked->retryAfter);
        self::assertInstanceOf(FeedCaller::class, $gate->admit($this->request(['Authorization' => 'Bearer ' . $this->secret(self::AMRO)], '203.0.113.9'), []), 'another address is not locked');
    }

    public function testAKeyFollowsItsPersonNow(): void
    {
        $secret = $this->secret(self::AMRO);
        $gate = $this->gate();
        $auth = ['Authorization' => 'Bearer ' . $secret];

        $this->granted[self::AMRO] = [CorePermissions::INVOICES_READ];
        $this->assertRefused(403, $gate->admit($this->request($auth), []), 'its person lost feed:use');

        $this->granted[self::AMRO] = [CorePermissions::FEED_USE, CorePermissions::INVOICES_READ];
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = 11 AND tenant_id = 1");
        $this->assertRefused(401, $gate->admit($this->request($auth), []), 'its person was suspended');

        $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = 11 AND tenant_id = 1");
        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = 11");
        $this->assertRefused(401, $gate->admit($this->request($auth), []), 'its person\'s account was switched off');

        $this->pdo->exec("UPDATE profiles SET status = 'active' WHERE id = 11");
        $this->feedOn = false;
        $this->assertRefused(403, $gate->admit($this->request($auth), []), 'the workspace turned its feed off');
    }

    public function testRateAndVolumeLimits(): void
    {
        $secret = $this->secret(self::AMRO);
        $gate = $this->gate();
        $auth = ['Authorization' => 'Bearer ' . $secret];

        $first = $gate->admit($this->request($auth), []);
        $second = $gate->admit($this->request($auth), []);
        self::assertInstanceOf(FeedCaller::class, $first);
        self::assertInstanceOf(FeedCaller::class, $second);
        $this->assertRefused(429, $gate->admit($this->request($auth), []), 'a third at once');
        $gate->release($first);
        $gate->release($second);

        for ($i = 2; $i < FeedAccess::KEY_PER_MINUTE; $i++) {
            $caller = $gate->admit($this->request($auth), []);
            if ($caller instanceof FeedCaller) {
                $gate->release($caller);
            }
        }
        // The minute may roll over during the loop; only a full window refuses.
        $over = $gate->admit($this->request($auth), []);
        if ($over instanceof FeedCaller) {
            $gate->release($over);
        } else {
            $this->assertRefused(429, $over, 'the 61st request in a minute');
        }

        $gate = $this->gate(new ArraySharedStore());
        $this->volume = ['used' => 2_000_000, 'limit' => 2_000_000, 'resets_at' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)];
        $full = $gate->admit($this->request($auth), []);
        $this->assertRefused(429, $full, 'the day\'s rows are read');
        self::assertInstanceOf(FeedRefusal::class, $full);
        self::assertStringContainsString('2,000,000', $full->message);
        self::assertGreaterThan(3000, $full->retryAfter);
    }

    public function testUseIsCountedAndItsFirstUseEachDayAudited(): void
    {
        $gate = $this->gate();
        $request = $this->request(['Authorization' => 'Bearer ' . $this->secret(self::AMRO), 'User-Agent' => 'Microsoft.Data.Mashup (https://go.microsoft.com/fwlink/?LinkID=304225)']);
        foreach ([120, 30] as $rows) {
            $caller = $gate->admit($request, []);
            self::assertInstanceOf(FeedCaller::class, $caller);
            $gate->finish($request, $caller, $rows);
        }

        $usage = $this->one('SELECT requests, row_count FROM feed_usage_daily');
        self::assertSame(['requests' => 2, 'row_count' => 150], array_map('intval', (array) $usage));
        self::assertSame(150, $this->rowsCounted, 'rows count against the workspace\'s day');
        self::assertSame(['feed.key.used'], array_column($this->audited, 0), 'audited once a day');
        $key = $this->one('SELECT last_used_at, last_used_ip_hash, last_used_agent FROM feed_keys');
        self::assertIsArray($key);
        self::assertNotNull($key['last_used_at']);
        self::assertNotSame('198.51.100.7', $key['last_used_ip_hash'], 'the address is kept hashed');
        self::assertSame('Power BI or Excel', FeedKeysApiHandler::tool((string) $key['last_used_agent']));
    }

    public function testAKeyMadeForSomeDatasetsReadsOnlyThose(): void
    {
        $made = $this->keys->create(1, self::OWNER, 'Contacts only', ['Contacts'], FeedKeys::EXPIRY_90_DAYS);
        $handler = new ODataFeedHandler(
            FeedDatasetRegistry::core($this->pdo),
            new FeedCursor(str_repeat('k', 40)),
            $this->gate(),
            static fn (int $t, int $p): callable => static fn (int $o): bool => true,
        );
        $request = $this->request(['Authorization' => 'Bearer ' . $made['secret']]);
        $service = json_decode($handler->service($request)->getBody(), true);

        self::assertSame(['Contacts'], array_column($service['value'], 'name'));
        self::assertSame(404, $handler->entitySet($this->request(['Authorization' => 'Bearer ' . $made['secret']], path: '/odata/v1/Invoices'), ['set' => 'Invoices'])->getStatusCode());
        self::assertSame(200, $handler->entitySet($this->request(['Authorization' => 'Bearer ' . $made['secret']], path: '/odata/v1/Contacts'), ['set' => 'Contacts'])->getStatusCode());
    }

    public function testConnectAToolLetsAPersonManageTheirOwnKeysAndAnOwnerAll(): void
    {
        $api = $this->api();
        TenantContext::setTenantId(1);

        $never = $api->create($this->session(self::AMRO, 'POST', '/api/feed/keys', ['name' => 'Forever', 'expiry' => 'never']));
        self::assertSame(422, $never->getStatusCode(), 'never expires is for owners and admins');
        self::assertSame('key_forever', json_decode($never->getBody(), true)['details']['code']);
        $made = $api->create($this->session(self::AMRO, 'POST', '/api/feed/keys', ['name' => 'Finance Power BI', 'datasets' => ['Invoices']]));
        self::assertSame(201, $made->getStatusCode());
        $key = json_decode($made->getBody(), true)['data'];
        self::assertMatchesRegularExpression('/^wfk_/', $key['secret']);
        self::assertSame('https://localhost/odata/v1', $key['address']);
        self::assertSame(['Invoices'], $key['datasets']);
        self::assertSame('Amro Saleh', $key['made_by']['name']);
        self::assertSame(['feed.key.created'], array_column($this->audited, 0));
        self::assertSame(422, $api->create($this->session(self::AMRO, 'POST', '/api/feed/keys', ['name' => 'Payments', 'datasets' => ['Payments']]))->getStatusCode(), 'a dataset its person cannot read');

        $listed = json_decode($api->list($this->session(self::AMRO, 'GET', '/api/feed/keys'))->getBody(), true)['data'];
        self::assertSame([$key['id']], array_column($listed, 'id'));
        self::assertArrayNotHasKey('secret', $listed[0], 'the key is never shown again');
        self::assertSame([], json_decode($api->list($this->session(self::AWSS, 'GET', '/api/feed/keys'))->getBody(), true)['data']);
        self::assertSame(404, $api->show($this->session(self::AWSS, 'GET', '/api/feed/keys/' . $key['id']), ['id' => (string) $key['id']])->getStatusCode());
        self::assertCount(1, json_decode($api->list($this->session(self::OWNER, 'GET', '/api/feed/keys'))->getBody(), true)['data'], 'an owner sees every key');

        $this->granted[self::AMRO] = [CorePermissions::FEED_USE];
        $shown = json_decode($api->show($this->session(self::AMRO, 'GET', '/api/feed/keys/' . $key['id']), ['id' => (string) $key['id']])->getBody(), true)['data'];
        self::assertCount(30, $shown['usage']);
        self::assertSame('2026-12-02', $shown['usage'][29]['day']);
        self::assertSame([['name' => 'Invoices', 'readable' => false]], array_map(static fn (array $d): array => ['name' => $d['name'], 'readable' => $d['readable']], $shown['datasets_now']), 'a lost permission shows on the key');

        self::assertSame('Finance Excel', json_decode($api->rename($this->session(self::AMRO, 'PATCH', '/api/feed/keys/' . $key['id'], ['name' => 'Finance Excel']), ['id' => (string) $key['id']])->getBody(), true)['data']['name']);
        $revoked = json_decode($api->revoke($this->session(self::OWNER, 'POST', '/api/feed/keys/' . $key['id'] . '/revoke'), ['id' => (string) $key['id']])->getBody(), true)['data'];
        self::assertSame('revoked', $revoked['status']);
        self::assertSame('Ahmad Khalil', $revoked['revoked_by']);
        self::assertSame(['feed.key.created', 'feed.key.revoked'], array_column($this->audited, 0));

        self::assertSame(403, $api->updateSettings($this->session(self::AMRO, 'PUT', '/api/feed/settings', ['enabled' => false]))->getStatusCode());
        $agent = $this->session(self::AMRO, 'GET', '/api/feed/keys');
        $agent->user = (object) ['profile_id' => self::AMRO, 'type' => 'mcp'];
        self::assertSame(403, $api->list($agent)->getStatusCode(), 'agents never see feed keys');
    }

    public function testAnotherWorkspaceCannotReachAKey(): void
    {
        $made = $this->keys->create(1, self::AMRO, 'Finance Power BI', null, FeedKeys::EXPIRY_1_YEAR);
        $id = (int) $made['key']['id'];

        self::assertNull($this->keys->get(2, $id));
        self::assertSame([], $this->keys->list(2, null, '2026-12-02'));
        self::assertFalse($this->keys->rename(2, $id, 'Taken'));
        self::assertFalse($this->keys->revoke(2, $id, self::AMRO));
        self::assertSame([], $this->keys->usage(2, $id, '2000-01-01'));
        self::assertSame('Finance Power BI', $this->keys->get(1, $id)['name'] ?? null);
        self::assertNull($this->keys->get(1, $id)['revoked_at'] ?? null);
    }

    // ── helpers ────────────────────────────────────────────────────────

    private function secret(int $profileId): string
    {
        return $this->keys->create(1, $profileId, 'Key', null, FeedKeys::EXPIRY_1_YEAR)['secret'];
    }

    private function gate(?ArraySharedStore $store = null): FeedGate
    {
        return new FeedGate(
            $this->pdo,
            $this->keys,
            new FeedAccess($store ?? $this->store, str_repeat('p', 32)),
            fn (int $profile, int $tenant): callable => $this->can($profile),
            fn (int $tenant): bool => $this->feedOn,
            static fn (int $tenant): string => '2026-12-02',
            fn (int $tenant): ?array => $this->volume,
            function (int $tenant, int $rows): void {
                $this->rowsCounted += $rows;
            },
            $this->audit(),
        );
    }

    private function api(): FeedKeysApiHandler
    {
        return new FeedKeysApiHandler(
            $this->keys,
            FeedDatasetRegistry::core($this->pdo),
            fn (int $tenant): bool => $this->feedOn,
            function (int $tenant, bool $on): void {
                $this->feedOn = $on;
            },
            fn (int $profile, int $tenant): callable => $this->can($profile),
            static fn (int $tenant, int $profile): bool => $profile === self::OWNER,
            static fn (int $tenant): string => '2026-12-02',
            $this->audit(),
        );
    }

    private function audit(): AuditLoggerInterface
    {
        $note = function (string $action, array $options): void {
            $this->audited[] = [$action, $options];
        };

        return new class ($note) implements AuditLoggerInterface {
            public function __construct(private readonly \Closure $note)
            {
            }

            public function record(string $action, array $options = []): void
            {
                ($this->note)($action, $options);
            }
        };
    }

    /** @return array<string, mixed>|null */
    private function one(string $sql): ?array
    {
        $stmt = $this->pdo->query($sql);
        $row = $stmt === false ? false : $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /** @return callable(string, int|null=): bool */
    private function can(int $profileId): callable
    {
        $granted = $this->granted[$profileId] ?? [];

        return static fn (string $permission, ?int $ou = null): bool => in_array($permission, $granted, true);
    }

    private function release(): void
    {
        $this->store = new ArraySharedStore();
    }

    /** @param array<string, string> $headers */
    private function request(array $headers, string $ip = '198.51.100.7', string $path = '/odata/v1/'): Request
    {
        $request = new Request('GET', $path, $headers + ['Host' => 'localhost', 'X-Forwarded-Proto' => 'https']);
        $request->setAttribute(\Whity\Core\RateLimit\ClientIp::ATTRIBUTE, $ip);

        return $request;
    }

    /** @param array<string, mixed>|null $body */
    private function session(int $profileId, string $method, string $path, ?array $body = null): Request
    {
        $request = new Request($method, $path, ['Host' => 'localhost', 'X-Forwarded-Proto' => 'https'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function assertRefused(int $status, FeedCaller|FeedRefusal $outcome, string $what): void
    {
        self::assertInstanceOf(FeedRefusal::class, $outcome, $what . ' was let in');
        self::assertSame($status, $outcome->status, $what);
        self::assertNotSame('', $outcome->message);
    }
}
