<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ApiKeysApiHandler;
use Whity\Auth\ActiveTenantMembershipGuard;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\ApiKeys\ApiKeys;
use Whity\Core\ApiKeys\ServiceAccounts;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Entitlement\EntitlementService;
use Whity\Core\Entitlement\TenantEntitlementRepository;
use Whity\Core\Keys\KeyLockout;
use Whity\Core\Keys\KeySecret;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\RBAC\RoleGrantGuard;
use Whity\Core\Request;
use Whity\Core\Seat\SeatService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Usage\UsageLedger;
use Whity\Core\Usage\UsageMeters;
use Whity\Database\Database;
use Whity\Http\Middleware\ApiKeyCalls;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\RbacMiddleware;
use Whity\Mcp\Tools\McpCallKeys;
use Whity\Sdk\Http\Response;

/**
 * API keys against the real schema, through the middleware a real call goes
 * through (WHIT-1497, design section 46 §3): what a key reaches, when it stops,
 * the Idempotency-Key, counting, and who may make and see keys.
 */
final class ApiKeysRealEngineTest extends TestCase
{
    private const OWNER = 11;
    private const AWSS = 12;
    private const HELPER = 13;
    private const DAY = '2026-12-03';

    private PDO $pdo;
    private ApiKeys $keys;
    private ServiceAccounts $accounts;
    private RoleChecker $roles;
    private KeyLockout $lockout;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $audited = [];
    /** How many calls reached a handler. */
    private int $ran = 0;

    protected function setUp(): void
    {
        $this->clear();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Example Cafe', 'example-cafe')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Awss Haddad', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (13, 'Ahmad Khalil', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->role(101, 'Runs the workspace', [
            CorePermissions::API_KEYS_USE, CorePermissions::API_KEYS_MANAGE, CorePermissions::SETTINGS_WRITE,
            CorePermissions::CONTACTS_READ, CorePermissions::CONTACTS_WRITE, CorePermissions::INVENTORY_READ,
        ]);
        $this->role(102, 'Sales', [CorePermissions::API_KEYS_USE, CorePermissions::CONTACTS_READ, CorePermissions::CONTACTS_WRITE]);
        $this->role(103, 'Helper', [CorePermissions::CONTACTS_READ]);
        $this->role(104, 'Accountant', [CorePermissions::INVOICES_READ, CorePermissions::INVOICES_WRITE]);
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
             (11, 1, 101, 'active', 'member', CURRENT_TIMESTAMP), (12, 1, 102, 'active', 'member', CURRENT_TIMESTAMP),
             (13, 1, 103, 'active', 'member', CURRENT_TIMESTAMP), (12, 2, 102, 'active', 'member', CURRENT_TIMESTAMP)"
        );
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $this->roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $this->keys = new ApiKeys($this->pdo);
        $this->accounts = new ServiceAccounts($this->pdo);
        $this->lockout = new KeyLockout(new ArraySharedStore(), str_repeat('p', 32), 'apikey');
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    public function testAKeyIsShownOnceAndOnlyItsHashIsKept(): void
    {
        $made = $this->keys->create(1, self::AWSS, ApiKeys::PERSONAL, self::AWSS, 'Website', ['contacts' => 'read'], KeySecret::EXPIRY_1_YEAR);

        self::assertMatchesRegularExpression('/^wak_[a-z2-7]{40}$/', $made['secret']);
        $stored = $this->one('SELECT * FROM api_keys');
        self::assertSame(hash('sha256', $made['secret']), $stored['key_hash']);
        self::assertStringNotContainsString(substr($made['secret'], 8), (string) json_encode($stored));
        self::assertNotNull($stored['expires_at']);
    }

    public function testAKeyDoesWhatItsScopesAndItsPersonAllow(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write']);

        self::assertSame(200, $this->call($secret, 'GET', '/api/v1/contacts', CorePermissions::CONTACTS_READ)->getStatusCode());
        self::assertSame(200, $this->call($secret, 'POST', '/api/v1/contacts', CorePermissions::CONTACTS_WRITE)->getStatusCode());
        self::assertSame('scope_missing', $this->refusal(403, $this->call($secret, 'GET', '/api/v1/inventory/items', CorePermissions::INVENTORY_READ)));
        self::assertSame('not_for_keys', $this->refusal(403, $this->call($secret, 'GET', '/api/v1/users', null)));
        self::assertSame('not_for_keys', $this->refusal(403, $this->call($secret, 'POST', '/api/v1/connections/keys', null)));

        $readOnly = $this->personal(self::AWSS, ['contacts' => 'read']);
        self::assertSame(200, $this->call($readOnly, 'GET', '/api/v1/contacts', CorePermissions::CONTACTS_READ)->getStatusCode());
        self::assertSame('scope_missing', $this->refusal(403, $this->call($readOnly, 'POST', '/api/v1/contacts', CorePermissions::CONTACTS_WRITE)));

        // A scope never adds: the person's permissions are read on every call.
        $this->role(102, 'Sales', [CorePermissions::API_KEYS_USE, CorePermissions::CONTACTS_READ]);
        self::assertSame(200, $this->call($secret, 'GET', '/api/v1/contacts', CorePermissions::CONTACTS_READ)->getStatusCode());
        self::assertSame(403, $this->call($secret, 'POST', '/api/v1/contacts', CorePermissions::CONTACTS_WRITE)->getStatusCode(), 'its person lost the permission to change contacts');
        self::assertSame(3 + 1, $this->ran);
    }

    public function testAHandlersOwnChecksSeeOnlyTheKeysScopes(): void
    {
        $secret = $this->personal(self::OWNER, ['contacts' => 'read']);
        $seen = [];
        $this->call($secret, 'GET', '/api/v1/contacts', null, then: function () use (&$seen): void {
            $seen = $this->roles->getEffectivePermissionsForProfile(self::OWNER, 1);
        });

        self::assertSame([CorePermissions::CONTACTS_READ], $seen);
        $this->clear();
        self::assertContains(CorePermissions::SETTINGS_WRITE, $this->roles->getEffectivePermissionsForProfile(self::OWNER, 1), 'and all of them again once the call is over');
    }

    public function testAKeyIsForOneWorkspace(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'read']);

        self::assertSame(403, $this->call($secret, 'GET', '/api/v1/contacts', null, ['X-Tenant-Id' => '2'])->getStatusCode(), 'though its person is in that workspace too');
        self::assertSame(0, $this->ran);

        $id = (int) $this->one('SELECT id FROM api_keys')['id'];
        self::assertNull($this->keys->get(2, $id));
        self::assertSame([], $this->keys->list(2, null, self::DAY));
        self::assertFalse($this->keys->rename(2, $id, 'Taken'));
        self::assertFalse($this->keys->revoke(2, $id, self::AWSS));
        self::assertSame([], $this->keys->usage(2, $id, '2000-01-01'));
    }

    public function testAKeyStopsAtOnce(): void
    {
        $stops = [
            'revoked' => [401, 'UPDATE api_keys SET revoked_at = CURRENT_TIMESTAMP'],
            'expired' => [401, "UPDATE api_keys SET expires_at = '2000-01-01 00:00:00'"],
            'its person was suspended' => [403, "UPDATE memberships SET status = 'suspended' WHERE profile_id = 12 AND tenant_id = 1"],
            'its person left' => [403, 'DELETE FROM memberships WHERE profile_id = 12 AND tenant_id = 1'],
        ];
        foreach ($stops as $what => [$status, $sql]) {
            $secret = $this->personal(self::AWSS, ['contacts' => 'read']);
            self::assertSame(200, $this->call($secret, 'GET', '/api/v1/contacts', null)->getStatusCode(), $what);
            $this->pdo->exec($sql);
            self::assertSame($status, $this->call($secret, 'GET', '/api/v1/contacts', null)->getStatusCode(), $what);
            $this->pdo->exec('DELETE FROM api_keys');
            $this->pdo->exec("DELETE FROM memberships WHERE profile_id = 12 AND tenant_id = 1");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (12, 1, 102, 'active', 'member', CURRENT_TIMESTAMP)");
        }

        $secret = $this->personal(self::AWSS, ['contacts' => 'read']);
        $this->role(102, 'Sales', [CorePermissions::CONTACTS_READ]);
        self::assertSame('key_owner_lost_access', $this->refusal(403, $this->call($secret, 'GET', '/api/v1/contacts', null)));
    }

    public function testAServiceAccountsKeyOutlivesItsMakerAndFollowsItsRole(): void
    {
        $account = $this->accounts->create(1, 'Website', 102);
        $secret = $this->keys->create(1, $account, ApiKeys::SERVICE, self::OWNER, 'Forms', ['contacts' => 'write'], KeySecret::EXPIRY_NEVER)['secret'];

        $this->pdo->exec('DELETE FROM memberships WHERE profile_id = 11');
        self::assertSame(200, $this->call($secret, 'POST', '/api/v1/contacts', CorePermissions::CONTACTS_WRITE)->getStatusCode());

        self::assertTrue($this->accounts->setRole(1, $account, 103));
        self::assertSame(403, $this->call($secret, 'POST', '/api/v1/contacts', CorePermissions::CONTACTS_WRITE)->getStatusCode(), 'its role can only read now');
        self::assertSame(200, $this->call($secret, 'GET', '/api/v1/contacts', CorePermissions::CONTACTS_READ)->getStatusCode());

        self::assertNull($this->accounts->get(2, $account), 'a service account is in one workspace');
        self::assertFalse($this->accounts->setRole(1, self::AWSS, 101), 'and setRole never touches a person');
        self::assertSame(2, (int) $this->one("SELECT COUNT(*) AS n FROM memberships WHERE tenant_id = 1 AND status = 'active'")['n'], 'it is not counted as a person');
    }

    public function testOnlyTheHeaderOverHttpsAndFiveWrongKeysLockTheAddress(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'read']);

        self::assertSame('https_required', $this->refusal(403, $this->call($secret, 'GET', '/api/v1/contacts', null, ['X-Forwarded-Proto' => 'http'])));
        self::assertSame('key_in_address', $this->refusal(400, $this->call($secret, 'GET', '/api/v1/contacts/' . $secret, null)));
        for ($i = 0; $i < KeyLockout::FAILURES_BEFORE_LOCK; $i++) {
            self::assertSame('invalid_key', $this->refusal(401, $this->call('wak_' . str_repeat('b', 40), 'GET', '/api/v1/contacts', null)));
        }
        $locked = $this->call($secret, 'GET', '/api/v1/contacts', null);
        self::assertSame(429, $locked->getStatusCode(), 'even the right key, from a locked-out address');
        self::assertGreaterThan(0, (int) $locked->getHeaders()['retry-after']);
        self::assertSame(200, $this->call($secret, 'GET', '/api/v1/contacts', null, ip: '203.0.113.9')->getStatusCode());
    }

    public function testARepeatedIdempotencyKeyActsOnce(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write']);
        $once = ['Idempotency-Key' => 'order-17'];
        $post = fn (string $body, array $headers, int $status = 201): Response => $this->call($secret, 'POST', '/api/v1/contacts', null, $headers, $body, status: $status);

        $first = $post('{"name":"Lina"}', $once);
        $again = $post('{"name":"Lina"}', $once);
        self::assertSame(1, $this->ran, 'the second call did not run');
        self::assertSame([201, $first->getBody()], [$again->getStatusCode(), $again->getBody()]);
        self::assertSame('true', $again->getHeaders()['idempotency-replayed'] ?? null);
        self::assertArrayNotHasKey('idempotency-replayed', $first->getHeaders());

        self::assertSame('idempotency_key_reused', $this->refusal(422, $post('{"name":"Omar"}', $once)));
        self::assertSame('idempotency_key_invalid', $this->refusal(400, $post('{}', ['Idempotency-Key' => 'has a space'])));
        self::assertSame(1, $this->ran);

        $other = $this->personal(self::AWSS, ['contacts' => 'write']);
        self::assertSame(201, $this->call($other, 'POST', '/api/v1/contacts', null, $once, '{"name":"Omar"}', status: 201)->getStatusCode(), 'another key has its own');
        self::assertSame(2, $this->ran);

        self::assertSame(422, $post('{"name":""}', ['Idempotency-Key' => 'order-18'], 422)->getStatusCode());
        self::assertSame(201, $post('{"name":"Sara"}', ['Idempotency-Key' => 'order-18'])->getStatusCode(), 'a refused call frees its key');

        self::assertSame(500, $post('{}', ['Idempotency-Key' => 'order-19'], 500)->getStatusCode());
        self::assertSame(500, $post('{}', ['Idempotency-Key' => 'order-19'])->getStatusCode(), 'what a 500 did is not known, so it does not run again');
    }

    public function testAReplayedFileIsTheSameFile(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write']);
        $file = new Response(200, "\x89PNG\xff\x00", ['Content-Type' => 'image/png', 'Content-Disposition' => 'attachment; filename="qr.png"', 'Set-Cookie' => 'x=1']);
        $this->call($secret, 'POST', '/api/v1/contacts/7/qr', null, ['Idempotency-Key' => 'qr'], answer: $file);
        $again = $this->call($secret, 'POST', '/api/v1/contacts/7/qr', null, ['Idempotency-Key' => 'qr']);

        self::assertSame($file->getBody(), $again->getBody());
        self::assertSame(
            ['idempotency-replayed' => 'true', 'content-type' => 'image/png', 'content-disposition' => 'attachment; filename="qr.png"'],
            $again->getHeaders()
        );
        self::assertSame(1, $this->ran);
    }

    public function testAPrivateAnswerIsNotReplayed(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write']);
        $answer = new Response(200, '{"private":"only-for-the-caller"}', ['Cache-Control' => 'private, no-store', 'Location' => '/x']);
        $this->call($secret, 'POST', '/api/v1/contacts', null, ['Idempotency-Key' => 'p'], '{}', answer: $answer);
        $again = $this->call($secret, 'POST', '/api/v1/contacts', null, ['Idempotency-Key' => 'p'], '{}');

        self::assertSame(1, $this->ran);
        self::assertSame(409, $again->getStatusCode());
        self::assertStringContainsString('idempotency_answer_not_kept', $again->getBody());
        self::assertStringContainsString('private', $again->getBody());
        $kept = $this->pdo->query("SELECT result FROM mcp_call_keys WHERE idempotency_key = 'p'");
        self::assertNotFalse($kept);
        self::assertStringNotContainsString('only-for-the-caller', (string) $kept->fetchColumn());
    }

    public function testASecondCallWhileTheFirstRunsWaits(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write']);
        $during = null;
        $this->call($secret, 'POST', '/api/v1/contacts', null, ['Idempotency-Key' => 'k'], '{}', then: function () use ($secret, &$during): void {
            $during = $this->call($secret, 'POST', '/api/v1/contacts', null, ['Idempotency-Key' => 'k'], '{}');
        });

        self::assertInstanceOf(Response::class, $during);
        self::assertSame('idempotency_key_running', $this->refusal(409, $during));
        self::assertSame(1, $this->ran);
    }

    public function testCallsAreCountedAndTheFirstOfADayAudited(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write']);
        $this->call($secret, 'GET', '/api/v1/contacts', null, ['User-Agent' => 'Website/1']);
        $this->call($secret, 'POST', '/api/v1/contacts', null, ['Idempotency-Key' => 'a', 'User-Agent' => 'Website/1']);
        $this->call($secret, 'POST', '/api/v1/contacts', null, ['Idempotency-Key' => 'a', 'User-Agent' => 'Website/1']);

        self::assertSame(3, (int) $this->one('SELECT calls FROM api_key_usage_daily')['calls']);
        $ledger = UsageLedger::forDatabase($this->pdo);
        self::assertStringContainsString('"' . UsageMeters::API_CALLS . '"', (string) json_encode($ledger->month(1, $ledger->period(1))));
        self::assertSame(2, (int) $this->one("SELECT SUM(quantity) AS n FROM usage_ledger WHERE meter = 'api.calls' AND dimension = 'api'")['n'], 'a replay is not a call of the plan');
        self::assertSame(['api_key.used'], array_column($this->audited, 0));
        $key = $this->one('SELECT last_used_at, last_used_ip_hash, last_used_agent FROM api_keys');
        self::assertNotNull($key['last_used_at']);
        self::assertNotSame('198.51.100.7', $key['last_used_ip_hash']);
        self::assertSame('Website/1', $key['last_used_agent']);
    }

    public function testThisKeySaysWhatTheKeyIsFor(): void
    {
        $secret = $this->personal(self::AWSS, ['contacts' => 'write', 'stock' => 'read']);
        $answer = null;
        $this->call($secret, 'GET', '/api/v1/connections/this-key', null, then: function (Request $request) use (&$answer): void {
            $answer = $this->api()->thisKey($request);
        });

        self::assertInstanceOf(Response::class, $answer);
        $data = json_decode($answer->getBody(), true)['data'];
        self::assertSame('Example Bakery', $data['workspace']['name']);
        self::assertSame(['contacts' => 'write', 'stock' => null], $data['can_now'], 'its person cannot see stock');
        $this->clear();
        self::assertSame(404, $this->api()->thisKey($this->session(self::OWNER, 'GET'))->getStatusCode());
    }

    public function testAPersonMakesKeysWithinTheirOwnPermissions(): void
    {
        TenantContext::setTenantId(1);
        $api = $this->api();

        $made = $api->create($this->session(self::AWSS, 'POST', ['name' => 'Website', 'scopes' => ['contacts' => 'write']]));
        self::assertSame(201, $made->getStatusCode(), $made->getBody());
        $key = json_decode($made->getBody(), true)['data'];
        self::assertMatchesRegularExpression('/^wak_/', $key['secret']);
        self::assertSame('https://bakery.test/api/v1', $key['address']);
        self::assertSame('Awss Haddad', $key['acts_as']['name']);
        self::assertSame(['api_key.created'], array_column($this->audited, 0));
        self::assertStringNotContainsString($key['secret'], (string) json_encode($this->audited));

        foreach ([
            'no name' => ['scopes' => ['contacts' => 'read']],
            'no scopes' => ['name' => 'X'],
            'something they cannot do' => ['name' => 'X', 'scopes' => ['stock' => 'read']],
            'never expires, without managing keys' => ['name' => 'X', 'scopes' => ['contacts' => 'read'], 'expiry' => 'never'],
        ] as $what => $body) {
            self::assertSame(422, $api->create($this->session(self::AWSS, 'POST', $body))->getStatusCode(), $what);
        }
        $service = ['name' => 'X', 'kind' => 'service', 'scopes' => ['contacts' => 'read'], 'service_account' => ['name' => 'Website', 'role_id' => 103]];
        self::assertSame(403, $api->create($this->session(self::AWSS, 'POST', $service))->getStatusCode());
        self::assertSame(403, $api->create($this->session(self::HELPER, 'POST', ['name' => 'X', 'scopes' => ['contacts' => 'read']]))->getStatusCode(), 'without api_keys:use');
        self::assertSame(1, (int) $this->one('SELECT COUNT(*) AS n FROM api_keys')['n']);
    }

    public function testManagingKeysCoversServiceAccountsAndEveryKey(): void
    {
        TenantContext::setTenantId(1);
        $api = $this->api();
        $body = static fn (int $role, array $scopes): array => [
            'name' => 'Forms', 'kind' => 'service', 'expiry' => 'never', 'scopes' => $scopes, 'service_account' => ['name' => 'Website', 'role_id' => $role],
        ];

        self::assertContains($api->create($this->session(self::OWNER, 'POST', $body(104, ['money' => 'read'])))->getStatusCode(), [403, 422], 'a role with permissions they do not hold');
        self::assertSame(422, $api->create($this->session(self::OWNER, 'POST', $body(103, ['contacts' => 'write'])))->getStatusCode(), 'more than its role can');
        self::assertSame([], $this->accounts->list(1), 'a refused key leaves no service account behind');

        $seats = new SeatService(
            $this->pdo,
            new EntitlementService(new TenantEntitlementRepository($this->pdo)),
            new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)),
        );
        $used = $seats->used(1);
        $made = $api->create($this->session(self::OWNER, 'POST', $body(102, ['contacts' => 'write'])));
        self::assertSame(201, $made->getStatusCode(), $made->getBody());
        self::assertSame($used, $seats->used(1), 'a service account takes no seat');
        $key = json_decode($made->getBody(), true)['data'];
        self::assertSame(['Website', 'Sales', null], [$key['acts_as']['name'], $key['role']['name'], $key['expires_at']]);
        $id = ['id' => (string) $key['id']];

        $mine = $this->keys->create(1, self::AWSS, ApiKeys::PERSONAL, self::AWSS, 'Mine', ['contacts' => 'read'], KeySecret::EXPIRY_1_YEAR)['key'];
        self::assertCount(2, $this->listed($api, self::OWNER));
        self::assertSame(['Mine'], array_column($this->listed($api, self::AWSS), 'name'));
        self::assertArrayNotHasKey('secret', $this->listed($api, self::OWNER)[0]);
        self::assertSame(404, $api->show($this->session(self::AWSS, 'GET'), $id)->getStatusCode());
        self::assertSame(404, $api->revoke($this->session(self::AWSS, 'POST'), $id)->getStatusCode());

        $changed = $api->update($this->session(self::OWNER, 'PATCH', ['name' => 'Website forms', 'role_id' => 103]), $id);
        self::assertSame(200, $changed->getStatusCode(), $changed->getBody());
        $changed = json_decode($changed->getBody(), true)['data'];
        self::assertSame(['Website forms', 'Helper', ['contacts' => 'read']], [$changed['name'], $changed['role']['name'], $changed['can_now']]);
        self::assertSame(422, $api->update($this->session(self::OWNER, 'PATCH', ['role_id' => 103]), ['id' => (string) $mine['id']])->getStatusCode(), 'never a person’s role');

        $shown = json_decode($api->show($this->session(self::OWNER, 'GET'), $id)->getBody(), true)['data'];
        self::assertCount(30, $shown['usage']);
        self::assertSame(self::DAY, $shown['usage'][29]['day']);

        $revoked = json_decode($api->revoke($this->session(self::OWNER, 'POST'), ['id' => (string) $mine['id']])->getBody(), true)['data'];
        self::assertSame(['revoked', 'Amro Saleh'], [$revoked['status'], $revoked['revoked_by']]);
        self::assertSame(['api_key.created', 'api_key.changed', 'api_key.revoked'], array_column($this->audited, 0));
    }

    public function testAgentsAndKeysNeverSeeKeys(): void
    {
        TenantContext::setTenantId(1);
        foreach (['mcp', ApiKeyGate::CLAIM_TYPE] as $type) {
            $request = $this->session(self::OWNER, 'GET');
            $request->user = (object) ['profile_id' => self::OWNER, 'type' => $type];
            self::assertSame(403, $this->api()->list($request)->getStatusCode(), $type);
        }
    }

    // ── helpers ────────────────────────────────────────────────────────

    /** @param array<string, string> $scopes */
    private function personal(int $profileId, array $scopes): string
    {
        return $this->keys->create(1, $profileId, ApiKeys::PERSONAL, $profileId, 'Key', $scopes, KeySecret::EXPIRY_1_YEAR)['secret'];
    }

    /**
     * One call with a key: the tenant boundary, the key's own middleware, the
     * route's permission, and a handler that answers `$status`.
     *
     * @param array<string, string> $headers
     * @param (\Closure(Request): void)|null $then runs inside the handler
     */
    private function call(
        string $secret,
        string $method,
        string $path,
        ?string $permission,
        array $headers = [],
        string $body = '',
        ?\Closure $then = null,
        int $status = 200,
        string $ip = '198.51.100.7',
        ?Response $answer = null,
    ): Response {
        // What the kernel does between two calls, on whichever worker.
        $outer = ActiveApiKey::current();
        $this->clear();
        $parser = $this->createStub(JwtParser::class);
        $isolation = new EnforceTenantIsolation(
            $parser,
            null,
            new ActiveTenantMembershipGuard($this->pdo),
            null,
            null,
            new ApiKeyGate($this->keys, $this->lockout, $this->roles),
        );
        $calls = new ApiKeyCalls(
            new McpCallKeys($this->pdo),
            $this->keys,
            UsageLedger::forDatabase($this->pdo),
            $this->lockout,
            static fn (int $tenant): string => self::DAY,
            $this->audit(),
        );
        $rbac = new RbacMiddleware($parser, $this->roles);
        $handler = function (Request $request) use ($then, $status, $answer): Response {
            $this->ran++;
            if ($then !== null) {
                $then($request);
            }

            return $answer ?? Response::json(['data' => ['number' => $this->ran]], $status);
        };
        $request = new Request($method, $path, $headers + ['Host' => 'bakery.test', 'X-Forwarded-Proto' => 'https', 'Authorization' => 'Bearer ' . $secret], $body);
        $request->setAttribute(\Whity\Core\RateLimit\ClientIp::ATTRIBUTE, $ip);

        $response = $isolation->handle($request, static fn (Request $r): Response => $calls->handle(
            $r,
            static fn (Request $r): Response => $permission === null ? $handler($r) : $rbac->handle($r, $handler, null, $permission),
        ));
        if ($outer !== null) {
            ActiveApiKey::set($outer);
        }

        return $response;
    }

    private function refusal(int $status, Response $response): ?string
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);

        return $body['code'] ?? $body['details']['code'] ?? null;
    }

    private function clear(): void
    {
        ActiveApiKey::reset();
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    /** @param list<string> $permissions */
    private function role(int $id, string $name, array $permissions): void
    {
        $this->pdo->prepare('INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (?, ?, \'\', 1, CURRENT_TIMESTAMP) ON CONFLICT (id) DO NOTHING')
            ->execute([$id, $name]);
        $this->pdo->prepare('DELETE FROM role_permissions WHERE role_id = ?')->execute([$id]);
        foreach ($permissions as $permission) {
            $this->pdo->prepare('INSERT INTO permissions (name, description, created_at) VALUES (?, \'\', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING')->execute([$permission]);
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ?, id, CURRENT_TIMESTAMP FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }
    }

    private function api(): ApiKeysApiHandler
    {
        return new ApiKeysApiHandler(
            $this->pdo,
            $this->keys,
            $this->accounts,
            $this->roles,
            new RoleGrantGuard($this->roles),
            static fn (int $tenant): string => self::DAY,
            $this->audit(),
        );
    }

    /** @return list<array<string, mixed>> */
    private function listed(ApiKeysApiHandler $api, int $profileId): array
    {
        return json_decode($api->list($this->session($profileId, 'GET'))->getBody(), true)['data'];
    }

    /** @param array<string, mixed>|null $body */
    private function session(int $profileId, string $method, ?array $body = null): Request
    {
        $request = new Request($method, '/api/v1/connections/keys', ['Host' => 'bakery.test', 'X-Forwarded-Proto' => 'https'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId, 'type' => 'access'];

        return $request;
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

    /** @return array<string, mixed> */
    private function one(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        $row = $stmt === false ? false : $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }
}
