<?php

declare(strict_types=1);

namespace Tests\Integration\Notification\Push;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PushSubscriptionsApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\AuthMethod;
use Whity\Core\Notification\Push\Base64Url;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Notification\Push\VapidKeys;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;

/**
 * A device stops getting push when the session that turned it on ends, however
 * it ends (WHIT-1521, #2477). Real sign-in, refresh, sign-out and device
 * endpoints on a real database; `listForProfile()` is what every sender reads.
 */
final class PushAfterSignOutRealEngineTest extends TestCase
{
    private const PASSWORD = 'secret-123';

    private PDO $pdo;
    private JwtParser $jwt;
    private int $person;

    protected function setUp(): void
    {
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other', 'other')");
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name) VALUES (1, 'admin'), (2, 'user')");
        $this->jwt = new JwtParser('test-secret-key-for-push-after-sign-out-padded-to-32-bytes');
        $this->person = $this->seedPerson('a@example.com');
    }

    public function testSigningOutStopsThisDeviceAndKeepsTheOthers(): void
    {
        [$phone] = $this->login();
        [$laptop] = $this->login();
        $this->turnOn($phone, 'phone');
        $this->turnOn($laptop, 'laptop');
        self::assertSame(['laptop', 'phone'], $this->devices());

        $this->signOut($phone);

        self::assertSame(['laptop'], $this->devices());
        self::assertSame(1, $this->rows(), 'the row itself is gone');
    }

    public function testTheDeviceStaysThroughARefresh(): void
    {
        [$access, $refresh] = $this->login();
        $this->turnOn($access, 'phone');

        $response = (new AuthHandler($this->pdo, $this->jwt, $this->validator()))->handleRefresh(
            new Request('POST', '/api/auth/refresh', ['Authorization' => 'Bearer ' . $refresh, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        self::assertSame(['phone'], $this->devices());

        $this->signOut((string) json_decode($response->getBody(), true)['access_token']);
        self::assertSame([], $this->devices(), 'and goes with the renewed session');
    }

    public function testSigningOutStopsTheDeviceInEveryWorkspace(): void
    {
        [$access] = $this->login();
        $this->turnOn($access, 'phone');
        // The same browser turned on in a second workspace it switched to.
        $claims = $this->jwt->parse($access);
        self::assertIsArray($claims);
        $this->repo()->upsert(2, $this->person, 'https://fcm.googleapis.com/fcm/send/phone', 'k', 'a', '', (string) $claims['jti']);
        self::assertSame(['phone'], $this->devices(2));

        $this->signOut($access);

        self::assertSame([], $this->devices(1));
        self::assertSame([], $this->devices(2));
    }

    public function testEndingAnotherSessionFromTheListStopsItsDevice(): void
    {
        [$phone] = $this->login();
        [$laptop] = $this->login();
        $this->turnOn($phone, 'phone');
        $this->turnOn($laptop, 'laptop');
        $claims = $this->jwt->parse($laptop);
        self::assertIsArray($claims);

        (new SessionService($this->pdo))->revokeAllExcept($this->person, 1, (string) $claims['jti']);

        self::assertSame(['laptop'], $this->devices());
    }

    public function testLoggingOutOthersKeepsOnlyTheCallersDevice(): void
    {
        [$phone] = $this->login();
        [$laptop] = $this->login();
        $this->turnOn($phone, 'phone');
        $this->turnOn($laptop, 'laptop');
        // The phone moved to another workspace, so the list of this one's
        // sessions does not hold it: only the raised epoch ends it.
        $this->pdo->exec("UPDATE sessions SET tenant_id = 2 WHERE id = (SELECT session_id FROM push_subscriptions WHERE endpoint LIKE '%phone')");

        $response = (new AuthHandler($this->pdo, $this->jwt, $this->validator()))->handleLogoutOthers(new Request(
            'POST',
            '/api/me/logout-others',
            ['Authorization' => 'Bearer ' . $laptop, 'X-Auth-Mode' => 'token'],
            (string) json_encode(['current_password' => self::PASSWORD])
        ));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        self::assertSame(['laptop'], $this->devices());
    }

    /** An administrator's reset, the reset link and 2FA recovery raise the epoch and touch no session row. */
    public function testAPasswordResetStopsEveryDevice(): void
    {
        [$phone] = $this->login();
        $this->turnOn($phone, 'phone');

        (new AuthMethod($this->pdo))->setPasswordHash($this->person, password_hash('another-1234', PASSWORD_BCRYPT, ['cost' => 4]));

        self::assertSame([], $this->devices());
        self::assertSame([], $this->repo()->profilesWithDevice(1), 'and chat no longer counts them as reachable');
    }

    public function testChangingYourOwnPasswordKeepsThisDeviceOnly(): void
    {
        [$phone] = $this->login();
        [$laptop] = $this->login();
        $this->turnOn($phone, 'phone');
        $this->turnOn($laptop, 'laptop');

        $response = (new AuthHandler($this->pdo, $this->jwt, $this->validator()))->handleUpdateMe(new Request(
            'PATCH',
            '/api/me',
            ['Authorization' => 'Bearer ' . $laptop, 'X-Auth-Mode' => 'token'],
            (string) json_encode(['password' => 'Another-secret-1234', 'current_password' => self::PASSWORD])
        ));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        self::assertSame(['laptop'], $this->devices());
    }

    public function testAnExpiredSessionStopsItsDeviceAndTheNextSignInSweepsIt(): void
    {
        [$phone] = $this->login();
        $this->turnOn($phone, 'phone');
        $this->pdo->exec("UPDATE sessions SET expires_at = '2020-01-01 00:00:00'");
        self::assertSame([], $this->devices());
        self::assertSame([], $this->repo()->profilesWithDevice(1));

        [$again] = $this->login();
        $this->turnOn($again, 'laptop');

        self::assertSame(['laptop'], $this->devices());
        self::assertSame(1, $this->rows());
    }

    public function testADeviceFromBeforeSessionsWereRecordedGoesAtTheNextSignOut(): void
    {
        $other = $this->seedPerson('b@example.com');
        $this->repo()->upsert(1, $this->person, 'https://fcm.googleapis.com/fcm/send/old', 'k', 'a', '');
        $this->repo()->upsert(1, $other, 'https://fcm.googleapis.com/fcm/send/theirs', 'k', 'a', '');
        [$access] = $this->login();
        self::assertSame(['old'], $this->devices(), 'it keeps working until then');

        $this->signOut($access);

        self::assertSame([], $this->devices());
        self::assertCount(1, $this->repo()->listForProfile(1, $other), 'nobody else is touched');
    }

    public function testTurningItOnAgainAfterSigningBackInWorks(): void
    {
        [$first] = $this->login();
        $this->turnOn($first, 'phone');
        $this->signOut($first);
        [$second] = $this->login();
        $this->turnOn($second, 'phone');

        self::assertSame(['phone'], $this->devices());
    }

    // --- helpers ---------------------------------------------------------------

    private function repo(): PushSubscriptionRepository
    {
        return new PushSubscriptionRepository($this->pdo);
    }

    private function validator(): TokenValidator
    {
        return new TokenValidator($this->jwt, $this->pdo);
    }

    /** @return list<string> the names of the devices that would get a push */
    private function devices(int $tenantId = 1): array
    {
        $names = array_map(static fn (array $row): string => basename($row['endpoint']), $this->repo()->listForProfile($tenantId, $this->person));
        sort($names);

        return $names;
    }

    private function rows(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM push_subscriptions');
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function turnOn(string $access, string $name): void
    {
        $secrets = new EncryptedSecretStore(['v1' => 'push_test_key_0123456789abcdef0123456789'], 'v1');
        $handler = new PushSubscriptionsApiHandler(
            $this->validator(),
            $this->repo(),
            fn (): VapidKeys => new VapidKeys(new GlobalSettingsRepository($this->pdo), $secrets),
        );
        $response = $handler->subscribe(new Request('POST', '/api/me/push-subscriptions', ['Authorization' => 'Bearer ' . $access], (string) json_encode([
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/' . $name,
            'keys' => ['p256dh' => VapidKeys::generate()['public'], 'auth' => Base64Url::encode(random_bytes(16))],
        ])));
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
    }

    private function signOut(string $access): void
    {
        $response = (new AuthHandler($this->pdo, $this->jwt, $this->validator()))->handleLogout(
            new Request('POST', '/api/auth/logout', ['Authorization' => 'Bearer ' . $access, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(200, $response->getStatusCode());
    }

    /** @return array{0: string, 1: string} access and refresh token */
    private function login(): array
    {
        $response = (new AuthHandler($this->pdo, $this->jwt, $this->validator()))->handle(new Request(
            'POST',
            '/api/login',
            ['X-Auth-Mode' => 'token'],
            (string) json_encode(['email' => 'a@example.com', 'password' => self::PASSWORD])
        ));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);

        return [(string) $body['access_token'], (string) $body['refresh_token']];
    }

    private function seedPerson(string $email): int
    {
        $this->pdo->prepare(
            'INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, ?, false, 0, 0, NOW(), NOW())'
        )->execute([$email, password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')->execute([$id, $email]);
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, 1, 2, 'active', NOW())")->execute([$id]);

        return $id;
    }
}
