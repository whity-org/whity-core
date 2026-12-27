<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Integration\Notification\Push\FakeBrowser;
use Tests\Integration\Notification\Push\FakePushService;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\ActiveTenantMembershipGuard;
use Whity\Auth\DeviceCredentialService;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\ApiKeys\ApiKeyGate;
use Whity\Core\ApiKeys\ApiKeys;
use Whity\Core\Calendar\BookingRepository;
use Whity\Core\Calendar\CalendarFeed;
use Whity\Core\Calendar\CalendarRepository;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Keys\KeyLockout;
use Whity\Core\Keys\KeySecret;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\Push\Base64Url;
use Whity\Core\Notification\Push\PushBranding;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Core\Notification\Push\VapidKeys;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Report\Feed\Keys\FeedAccess;
use Whity\Core\Report\Feed\Keys\FeedCaller;
use Whity\Core\Report\Feed\Keys\FeedGate;
use Whity\Core\Report\Feed\Keys\FeedKeys;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\MemberDeparture;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\Auth\McpTokenService;
use Whity\Mcp\Auth\OAuth\OAuthAccessTokenVerifier;
use Whity\Mcp\Auth\OAuth\OAuthTokenRefusedException;
use Whity\Sdk\Http\Response;

/**
 * Every way a person reaches a workspace, or it reaches them, against
 * everything that can end or pause that (WHIT-2045). One person, all the ways
 * at once: a new way in belongs in {@see self::open()}.
 *
 * Live updates have no door of their own: their five-minute token is given out
 * by a route behind the session.
 */
final class EveryWayInRealEngineTest extends TestCase
{
    private const LINA = 12;
    private const SECRET = 'test-secret-for-every-way-in-0123456789abcdef';

    private const SIGNED_IN = ['session', 'renewal', 'device'];
    private const ISSUER = 'https://id.whity.test';
    private const RESOURCE = 'https://app.whity.test/mcp';
    private const KEPT_OPEN = ['ai app', 'signed-in ai app', 'api key', 'feed key'];
    private const WRITTEN_TO = ['email', 'phone message'];
    private const ALL = [...self::SIGNED_IN, ...self::KEPT_OPEN, 'calendar link', ...self::WRITTEN_TO];

    private PDO $pdo;
    private JwtParser $jwt;
    private TokenValidator $tokens;
    private RoleChecker $roles;
    private NotificationDispatcher $dispatcher;
    private CalendarFeed $calendar;
    private OAuthAccessTokenVerifier $signedInApps;
    /** @var array<string, string> */
    private array $held = [];

    protected function setUp(): void
    {
        $this->clear();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (12, 'Lina Odeh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->role(101, [CorePermissions::API_KEYS_USE, CorePermissions::FEED_USE, CorePermissions::CALENDAR_READ, CorePermissions::CONTACTS_READ]);
        $this->role(102, [CorePermissions::CONTACTS_READ]);
        $this->join();
        SchemaFromMigrations::syncSequences($this->pdo);

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $pdo = $this->pdo;
        $this->roles = new RoleChecker(Database::withFactory(static fn (): PDO => $pdo), $registry);
        $this->jwt = new JwtParser(self::SECRET);
        $this->tokens = new TokenValidator($this->jwt, $this->pdo);
        $this->calendar = new CalendarFeed(
            $this->pdo,
            new CalendarRepository($this->pdo),
            new BookingRepository($this->pdo),
            fn (int $profile, string $permission, int $tenant): bool => $this->roles->hasPermissionForProfile($profile, $permission, $tenant),
        );
        $this->dispatcher = $this->dispatcher();

        $who = ['profile_id' => self::LINA, 'active_tenant_id' => 1, 'email' => 'lina@example.test', 'token_epoch' => 0];
        $this->held = [
            'session' => $this->jwt->create($who),
            'renewal' => $this->jwt->create($who, 3600, 'refresh'),
            'device' => (new DeviceCredentialService($this->pdo, $this->jwt))->issue(self::LINA, 1, 'lina@example.test', 'Laptop', 'windows', null)['token'],
            'ai app' => (new McpTokenService($this->pdo, $this->jwt))->issue(self::LINA, 1, 'Assistant', McpScope::CAPABILITIES),
            'signed-in ai app' => $this->connectApp(),
            'api key' => (new ApiKeys($this->pdo))->create(1, self::LINA, ApiKeys::PERSONAL, self::LINA, 'Website', ['contacts' => 'read'], KeySecret::EXPIRY_1_YEAR)['secret'],
            'feed key' => (new FeedKeys($this->pdo))->create(1, self::LINA, 'Reports', null, FeedKeys::EXPIRY_1_YEAR)['secret'],
            'calendar link' => $this->calendar->issue(1, self::LINA),
        ];
        $browser = new FakeBrowser('https://fcm.googleapis.com/fcm/send/phone');
        (new PushSubscriptionRepository($this->pdo))->upsert(1, self::LINA, $browser->endpoint, $browser->p256dh(), Base64Url::encode($browser->auth), 'Chrome');
    }

    protected function tearDown(): void
    {
        $this->clear();
    }

    /**
     * What happens, what still works then, and what works again once it is
     * put right.
     *
     * @return iterable<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function changes(): iterable
    {
        // Added again, they make new keys and connect their AI apps anew.
        yield 'removed' => ['removed', [], [...self::SIGNED_IN, ...self::WRITTEN_TO]];
        // A pause is a pause; only the calendar's address has to be made again.
        yield 'suspended' => ['suspended', [], [...self::SIGNED_IN, ...self::KEPT_OPEN, ...self::WRITTEN_TO]];
        yield 'switched off' => ['switched off', [], self::ALL];
        // Still a member: what each call may do follows the new role.
        yield 'given a smaller role' => ['smaller role', [...self::SIGNED_IN, 'ai app', 'signed-in ai app', ...self::WRITTEN_TO], self::ALL];
    }

    /**
     * @param list<string> $then
     * @param list<string> $after
     */
    #[DataProvider('changes')]
    public function testEveryWayInFollowsThePerson(string $change, array $then, array $after): void
    {
        self::assertSame(self::ALL, $this->open(), 'all of them work to begin with');

        match ($change) {
            'removed' => $this->remove(),
            'suspended' => $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = 12"),
            'switched off' => $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = 12"),
            default => $this->pdo->exec('UPDATE memberships SET role_id = 102 WHERE profile_id = 12'),
        };
        self::assertSame($then, $this->open(), $change);

        match ($change) {
            'removed' => $this->join(),
            'suspended' => $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = 12"),
            'switched off' => $this->pdo->exec("UPDATE profiles SET status = 'active' WHERE id = 12"),
            default => $this->pdo->exec('UPDATE memberships SET role_id = 101 WHERE profile_id = 12'),
        };
        self::assertSame($after, $this->open(), $change . ', and put right');
    }

    /** @return list<string> the ways that work now */
    private function open(): array
    {
        $channels = $this->channels();
        $works = [
            'session' => $this->tokens->validateAccessTokenFromBearer($this->held['session']) !== null,
            'renewal' => $this->tokens->validateRefreshTokenFromString($this->held['renewal']) !== null,
            'device' => $this->tokens->validateDeviceToken($this->held['device']) !== null,
            'ai app' => $this->tokens->validateMcpToken($this->held['ai app']) !== null,
            'signed-in ai app' => $this->signedInAppWorks(),
            'api key' => $this->apiKeyWorks(),
            'feed key' => $this->feedKeyWorks(),
            'calendar link' => $this->calendar->find($this->held['calendar link']) !== null,
            'email' => in_array('email', $channels, true),
            'phone message' => in_array('push', $channels, true),
        ];

        return array_keys(array_filter($works));
    }

    /** An AI app the person signed in to with their Whity ID: its token comes from there. */
    private function connectApp(): string
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $jwks = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => 'k1',
            'n' => Base64Url::encode($details['rsa']['n']), 'e' => Base64Url::encode($details['rsa']['e']),
        ]]];
        $http = $this->createStub(HttpClient::class);
        $http->method('getJson')->willReturn(['issuer' => self::ISSUER, 'jwks_uri' => self::ISSUER . '/jwks']);
        $this->signedInApps = new OAuthAccessTokenVerifier(self::ISSUER, self::RESOURCE, $http, new JwksProvider(static fn (string $uri): array => $jwks), $this->pdo);
        (new ExternalIdentityRepository($this->pdo))->link(self::LINA, 'whity-auth', self::ISSUER, 'sub-lina');

        return \Firebase\JWT\JWT::encode([
            'iss' => self::ISSUER, 'sub' => 'sub-lina', 'aud' => self::RESOURCE, 'client_id' => 'https://client.test/app.json',
            'scope' => 'tools:call', 'tenant_id' => 1, 'iat' => time(), 'exp' => time() + 3600, 'jti' => 'signed-in-app',
        ], $pem, 'RS256', 'k1');
    }

    private function signedInAppWorks(): bool
    {
        try {
            $principal = $this->signedInApps->verify($this->held['signed-in ai app']);
        } catch (OAuthTokenRefusedException) {
            return false;
        }

        return $principal !== null && (new ConnectedApps($this->pdo))->admit($principal, 'Assistant', null);
    }

    private function apiKeyWorks(): bool
    {
        $this->clear();
        $isolation = new EnforceTenantIsolation(
            $this->jwt,
            null,
            new ActiveTenantMembershipGuard($this->pdo),
            null,
            null,
            new ApiKeyGate(new ApiKeys($this->pdo), new KeyLockout(new ArraySharedStore(), str_repeat('p', 32), 'apikey'), $this->roles),
        );
        $answer = $isolation->handle($this->request('/api/v1/contacts', 'api key'), static fn (Request $r): Response => Response::json(['data' => []]));
        $this->clear();

        return $answer->getStatusCode() === 200;
    }

    private function feedKeyWorks(): bool
    {
        $this->clear();
        $gate = new FeedGate(
            $this->pdo,
            new FeedKeys($this->pdo),
            new FeedAccess(new ArraySharedStore(), str_repeat('p', 32)),
            fn (int $profile, int $tenant): callable => fn (string $permission): bool => $this->roles->hasPermissionForProfile($profile, $permission, $tenant),
            static fn (int $tenant): bool => true,
            static fn (int $tenant): string => '2026-12-02',
            static fn (int $tenant): ?array => null,
            static function (int $tenant, int $rows): void {
            },
            null,
        );
        $caller = $gate->admit($this->request('/odata/v1/', 'feed key'), []);
        $this->clear();

        return $caller instanceof FeedCaller;
    }

    /** @return list<string> where a notice about their work goes, besides Whity itself */
    private function channels(): array
    {
        $id = $this->dispatcher->dispatch(1, self::LINA, 'document.routing.awaiting', [
            'channels' => ['in_app', 'email'], 'subject' => 'Leave request is waiting for you', 'body' => 'Open it to approve or decline.', 'data' => ['document_id' => 42],
        ]);

        return array_map(static fn (array $d): string => (string) $d['channel'], (new NotificationRepository($this->pdo))->listDeliveries(1, $id));
    }

    private function dispatcher(): NotificationDispatcher
    {
        $keys = new VapidKeys(new GlobalSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => 'push_test_key_0123456789abcdef0123456789'], 'v1'));
        $queue = new QueueService(new JobRepository($this->pdo));
        $transports = CoreTransports::make();
        $transports->register(new PushTransport(
            $this->pdo,
            new PushSubscriptionRepository($this->pdo),
            static fn (): VapidKeys => $keys,
            new FakePushService($keys->publicKey()),
            new DatabaseSharedStore($this->pdo),
            $queue,
            'https://app.example.test',
            null,
            PushBranding::fromPdo($this->pdo),
        ));
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));

        return new NotificationDispatcher(new NotificationRepository($this->pdo), $transports, $queue, emailGate: new EmailGate($settings, $this->pdo));
    }

    private function request(string $path, string $key): Request
    {
        $request = new Request('GET', $path, ['Host' => 'bakery.test', 'X-Forwarded-Proto' => 'https', 'Authorization' => 'Bearer ' . $this->held[$key]]);
        $request->setAttribute(\Whity\Core\RateLimit\ClientIp::ATTRIBUTE, '198.51.100.7');

        return $request;
    }

    private function remove(): void
    {
        (new MemberDeparture($this->pdo))->letGo(1, self::LINA);
        $members = new MembershipRepository($this->pdo);
        $membership = $members->findByProfile(self::LINA, 1);
        self::assertNotNull($membership);
        $members->delete((int) $membership['id'], 1);
    }

    private function join(): void
    {
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES (12, 1, 101, 'active', 'member', CURRENT_TIMESTAMP)");
    }

    /** @param list<string> $permissions */
    private function role(int $id, array $permissions): void
    {
        $this->pdo->prepare("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (?, ?, '', 1, CURRENT_TIMESTAMP) ON CONFLICT (id) DO NOTHING")->execute([$id, 'Role ' . $id]);
        foreach ($permissions as $permission) {
            $this->pdo->prepare("INSERT INTO permissions (name, description, created_at) VALUES (?, '', CURRENT_TIMESTAMP) ON CONFLICT (name) DO NOTHING")->execute([$permission]);
            $this->pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ?, id, CURRENT_TIMESTAMP FROM permissions WHERE name = ?')->execute([$id, $permission]);
        }
    }

    /** What is kept for one call only, as between two calls on a worker. */
    private function clear(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
        ActiveApiKey::reset();
    }
}
