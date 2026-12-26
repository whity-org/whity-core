<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\MailSettingsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Mail\OAuth\SmtpOAuthStore;
use Whity\Core\Mail\MailerFactory;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * Real-engine integration tests for the Email settings API (WC-email).
 *
 * Drives the REAL {@see MailSettingsApiHandler} + {@see SettingsService} +
 * repositories + a REAL {@see RoleChecker} + a REAL {@see EncryptedSecretStore}
 * against the migration-built schema on in-memory SQLite. Proves the
 * system-tenant + settings:manage gate, that the SMTP password is stored
 * encrypted and never returned, and the "not configured" test-send guard.
 */
final class MailSettingsApiRealEngineTest extends TestCase
{
    private const TENANT_A = 1;
    private const SYSTEM_TENANT = 0;

    // profile 10 = admin (settings:manage) in BOTH tenant 1 and system tenant 0;
    // profile 12 = no settings perms.
    private const USER_FULL = 10;
    private const USER_NONE = 12;

    private const KEY = 'unit-test-encryption-key-please-ignore-0123456789';

    private PDO $pdo;
    private GlobalSettingsRepository $globals;
    private MailSettingsApiHandler $handler;
    /** @var AuditLoggerInterface&object{entries: list<array{string, array<string, mixed>}>} */
    private AuditLoggerInterface $audit;

    protected function setUp(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
        $this->pdo = $this->makeSchema();
        $this->globals = new GlobalSettingsRepository($this->pdo);
        $this->handler = $this->makeHandler();
    }

    protected function tearDown(): void
    {
        RoleChecker::clearCache();
        TenantContext::reset();
    }

    // ==================== status ====================

    public function testStatusRejectsCallerWithoutManage(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_NONE, self::SYSTEM_TENANT)
        );
        self::assertSame(403, $response->getStatusCode());
    }

    public function testStatusRejectsNonSystemTenantEvenWithManage(): void
    {
        // settings:manage in a regular tenant must NOT reach instance-wide mail.
        TenantContext::setTenantId(self::TENANT_A);
        $response = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::TENANT_A)
        );
        self::assertSame(403, $response->getStatusCode());
    }

    public function testStatusReportsTransportAndNoPasswordByDefault(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::SYSTEM_TENANT)
        );

        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $data = $this->decode($response)['data'];
        self::assertSame('none', $data['transport']);
        self::assertFalse($data['has_smtp_password']);
    }

    /**
     * @phpstan-impure it is asked again after each email
     * @return array<string, mixed>|null
     */
    private function failures(): ?array
    {
        return $this->decode($this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::SYSTEM_TENANT)
        ))['data']['failures'];
    }

    /** WHIT-2074: a count and a time, for a day; never who it was for. */
    public function testStatusSaysHowManyEmailsCouldNotBeSent(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $works = new \ArrayObject();
        $transport = $this->createStub(\Whity\Core\Mail\Mailer::class);
        $transport->method('send')->willReturnCallback(static function () use ($works): void {
            if (count($works) === 0) {
                throw new \Whity\Core\Mail\MailException('refused someone@example.com');
            }
        });
        $now = time() - 3600;
        $mailer = new \Whity\Core\Mail\LazyMailer(
            static fn (): \Whity\Core\Mail\Mailer => $transport,
            new \Whity\Core\Mail\MailFailures($this->globals, static function () use (&$now): int {
                return $now;
            })
        );
        self::assertNull($this->failures());

        foreach ([1, 2] as $count) {
            $now += 60;
            try {
                $mailer->send('someone@example.com', 'Your code', 'text');
                self::fail('the caller still hears of it');
            } catch (\Whity\Core\Mail\MailException) {
            }
            self::assertSame(['count' => $count, 'last_at' => gmdate('Y-m-d\TH:i:s\Z', $now)], $this->failures());
        }
        self::assertStringNotContainsString('@', (string) $this->globals->get(\Whity\Core\Mail\MailFailures::KEY));

        $works->append(true);
        $mailer->send('someone@example.com', 'Your code', 'text');
        self::assertSame(2, $this->failures()['count'] ?? null, 'one that goes out hides none');
        self::assertNull((new \Whity\Core\Mail\MailFailures($this->globals, static fn (): int => $now + 86400))->recent(), 'a day later it is gone');
    }

    // ==================== oauth-credentials (WHIT-901) ====================

    public function testOAuthCredentialsRejectACallerWithoutManage(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->setOAuthCredentials(
            $this->req('PUT', '/api/settings/mail/oauth-credentials', ['refresh_token' => 'x'], self::USER_NONE, self::SYSTEM_TENANT)
        );

        self::assertSame(403, $response->getStatusCode());
        self::assertNull($this->globals->get(SmtpOAuthStore::REFRESH_TOKEN_KEY));
    }

    public function testATenantAdminCannotReachOAuthCredentialsOrTheirStatus(): void
    {
        // A workspace administrator holding settings:manage is still not the operator.
        TenantContext::setTenantId(self::TENANT_A);

        $write = $this->handler->setOAuthCredentials(
            $this->req('PUT', '/api/settings/mail/oauth-credentials', ['refresh_token' => 'x'], self::USER_FULL, self::TENANT_A)
        );
        $read = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::TENANT_A)
        );

        self::assertSame(403, $write->getStatusCode());
        self::assertSame(403, $read->getStatusCode());
        self::assertNull($this->globals->get(SmtpOAuthStore::REFRESH_TOKEN_KEY));
    }

    public function testOAuthCredentialsAreEncryptedWriteOnlyAndAuditedByNameOnly(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->setOAuthCredentials($this->req(
            'PUT',
            '/api/settings/mail/oauth-credentials',
            ['client_secret' => 'the-client-secret', 'refresh_token' => 'the-refresh-token'],
            self::USER_FULL,
            self::SYSTEM_TENANT,
        ));
        self::assertSame(204, $response->getStatusCode(), $response->getBody());

        $secret = (string) $this->globals->get(SmtpOAuthStore::CLIENT_SECRET_KEY);
        $refresh = (string) $this->globals->get(SmtpOAuthStore::REFRESH_TOKEN_KEY);
        self::assertStringNotContainsString('the-client-secret', $secret);
        self::assertStringNotContainsString('the-refresh-token', $refresh);
        $store = new EncryptedSecretStore(['v1' => self::KEY], 'v1');
        self::assertSame('the-client-secret', $store->decrypt($secret));
        self::assertSame('the-refresh-token', $store->decrypt($refresh));

        $status = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::SYSTEM_TENANT)
        );
        $body = $status->getBody();
        self::assertStringNotContainsString('the-client-secret', $body);
        self::assertStringNotContainsString('the-refresh-token', $body);
        $oauth = $this->decode($status)['data']['oauth'];
        self::assertTrue($oauth['has_client_secret']);
        self::assertTrue($oauth['has_refresh_token']);
        self::assertSame('password', $this->decode($status)['data']['auth_mode']);

        self::assertCount(1, $this->audit->entries);
        [$action, $options] = $this->audit->entries[0];
        self::assertSame('settings.mail_oauth_credentials_changed', $action);
        self::assertSame(['changed' => 'client secret set, refresh token set'], $options['metadata']);
    }

    public function testAFieldLeftOutStaysAndNullClearsAndCachedTokenGoes(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $put = fn(array $body) => $this->handler->setOAuthCredentials(
            $this->req('PUT', '/api/settings/mail/oauth-credentials', $body, self::USER_FULL, self::SYSTEM_TENANT)
        );

        $put(['client_secret' => 'one', 'refresh_token' => 'two']);
        $this->globals->set(SmtpOAuthStore::ACCESS_TOKEN_KEY, 'cached');
        $keptSecret = $this->globals->get(SmtpOAuthStore::CLIENT_SECRET_KEY);

        self::assertSame(204, $put(['refresh_token' => null])->getStatusCode());

        self::assertSame($keptSecret, $this->globals->get(SmtpOAuthStore::CLIENT_SECRET_KEY));
        self::assertNull($this->globals->get(SmtpOAuthStore::REFRESH_TOKEN_KEY));
        self::assertNull($this->globals->get(SmtpOAuthStore::ACCESS_TOKEN_KEY), 'A token from the old credentials goes too');
    }

    public function testBadOAuthCredentialsAreRefusedWithoutEchoingThem(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $put = fn(array $body) => $this->handler->setOAuthCredentials(
            $this->req('PUT', '/api/settings/mail/oauth-credentials', $body, self::USER_FULL, self::SYSTEM_TENANT)
        );

        self::assertSame(400, $put([])->getStatusCode());
        self::assertSame(422, $put(['refresh_token' => 123])->getStatusCode());
        self::assertSame(422, $put(['client_secret' => str_repeat('x', 8193)])->getStatusCode());

        $response = $put(['refresh_token' => "bad-token-value\r\nInjected: yes"]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringNotContainsString('bad-token-value', $response->getBody());
        self::assertNull($this->globals->get(SmtpOAuthStore::REFRESH_TOKEN_KEY));
    }

    public function testATestSendInOAuthModeReportsTheStateInPlainWords(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $settings = new SettingsService($this->globals, new TenantSettingsRepository($this->pdo));
        $settings->setGlobal('mail.transport', 'smtp');
        $settings->setGlobal('mail.smtp.host', 'smtp.gmail.com');
        $settings->setGlobal('mail.from_address', 'mail@example-bakery.test');
        $settings->setGlobal('mail.smtp.auth_mode', 'oauth2');

        $response = $this->handler->test(
            $this->req('POST', '/api/settings/mail/test', ['to' => 'friend@example-bakery.test'], self::USER_FULL, self::SYSTEM_TENANT)
        );

        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('finish connecting the mail account', $response->getBody());
    }

    // ==================== smtp-password ====================

    public function testSetPasswordStoresEncryptedAndNeverReturnsIt(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->setPassword(
            $this->req('PUT', '/api/settings/mail/smtp-password', ['password' => 'hunter2'], self::USER_FULL, self::SYSTEM_TENANT)
        );

        // 204 No Content — the write-only password is never echoed back.
        self::assertSame(204, $response->getStatusCode(), $response->getBody());
        self::assertStringNotContainsString('hunter2', $response->getBody());
        // Status now reports the password is set.
        $status = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::SYSTEM_TENANT)
        );
        self::assertTrue($this->decode($status)['data']['has_smtp_password']);

        // Stored value is ciphertext (prefixed keyId), not the plaintext.
        $stored = (string) $this->scalar(
            "SELECT value FROM app_settings WHERE setting_key = '" . MailerFactory::SMTP_PASSWORD_SETTING_KEY . "'"
        );
        self::assertNotSame('', $stored);
        self::assertStringNotContainsString('hunter2', $stored);
        // Round-trips through the same store.
        $secrets = new EncryptedSecretStore(['v1' => self::KEY], 'v1');
        self::assertSame('hunter2', $secrets->decrypt($stored));
    }

    public function testSetPasswordNullClearsIt(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        // First set, then clear.
        $this->handler->setPassword(
            $this->req('PUT', '/api/settings/mail/smtp-password', ['password' => 'x'], self::USER_FULL, self::SYSTEM_TENANT)
        );
        $response = $this->handler->setPassword(
            $this->req('PUT', '/api/settings/mail/smtp-password', ['password' => null], self::USER_FULL, self::SYSTEM_TENANT)
        );

        self::assertSame(204, $response->getStatusCode());
        // The stored password row is gone.
        self::assertSame(
            0,
            (int) $this->scalar(
                "SELECT COUNT(*) FROM app_settings WHERE setting_key = '" . MailerFactory::SMTP_PASSWORD_SETTING_KEY . "'"
            )
        );
        // And status reflects it.
        $status = $this->handler->status(
            $this->req('GET', '/api/settings/mail/status', null, self::USER_FULL, self::SYSTEM_TENANT)
        );
        self::assertFalse($this->decode($status)['data']['has_smtp_password']);
    }

    public function testSetPasswordRequiresPasswordField(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->setPassword(
            $this->req('PUT', '/api/settings/mail/smtp-password', ['nope' => 'x'], self::USER_FULL, self::SYSTEM_TENANT)
        );
        self::assertSame(400, $response->getStatusCode());
    }

    // ==================== test-send ====================

    public function testTestSendRejectsInvalidEmail(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->test(
            $this->req('POST', '/api/settings/mail/test', ['to' => 'not-an-email'], self::USER_FULL, self::SYSTEM_TENANT)
        );
        self::assertSame(422, $response->getStatusCode());
    }

    public function testTestSendReturns422WhenEmailNotConfigured(): void
    {
        // transport defaults to 'none' → NullMailer → "not configured" guard.
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $response = $this->handler->test(
            $this->req('POST', '/api/settings/mail/test', ['to' => 'ops@example.com'], self::USER_FULL, self::SYSTEM_TENANT)
        );
        self::assertSame(422, $response->getStatusCode(), $response->getBody());
    }

    public function testATestSendSaysThatThePasswordIsMissing(): void
    {
        TenantContext::setTenantId(self::SYSTEM_TENANT);
        $settings = new SettingsService($this->globals, new TenantSettingsRepository($this->pdo));
        $settings->setGlobal('mail.transport', 'smtp');
        $settings->setGlobal('mail.smtp.host', '127.0.0.1');
        $settings->setGlobal('mail.smtp.port', '1');
        $settings->setGlobal('mail.smtp.username', 'mail@example-bakery.test');
        $settings->setGlobal('mail.from_address', 'mail@example-bakery.test');

        $response = $this->handler->test(
            $this->req('POST', '/api/settings/mail/test', ['to' => 'friend@example-bakery.test'], self::USER_FULL, self::SYSTEM_TENANT)
        );

        self::assertSame(502, $response->getStatusCode());
        self::assertStringContainsString('the password for this mail server is missing', $response->getBody());
    }

    // ==================== helpers ====================

    private function makeHandler(): MailSettingsApiHandler
    {
        $service = new SettingsService($this->globals, new TenantSettingsRepository($this->pdo));

        $registry = new PermissionRegistry();
        $registry->registerCorePermissions();
        $roleChecker = new RoleChecker($this->databaseFor($this->pdo), $registry);

        return new MailSettingsApiHandler(
            $service,
            $this->globals,
            new EncryptedSecretStore(['v1' => self::KEY], 'v1'),
            $roleChecker,
            new NullLogger(),
            $this->audit = new class () implements AuditLoggerInterface {
                /** @var list<array{string, array<string, mixed>}> */
                public array $entries = [];

                public function record(string $action, array $options = []): void
                {
                    $this->entries[] = [$action, $options];
                }
            },
        );
    }

    private function databaseFor(PDO $pdo): Database
    {
        $db = Database::withFactory(static fn (): PDO => $pdo, 86400, 86400);
        $db->forceConnect();

        return $db;
    }

    /**
     * @param array<string, mixed>|null $body
     */
    private function req(string $method, string $path, ?array $body, int $userId, int $tenantId): Request
    {
        $request = new Request($method, $path, [], $body !== null ? (string) json_encode($body) : '');
        $request->user = (object) ['profile_id' => $userId, 'active_tenant_id' => $tenantId];

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Whity\Sdk\Http\Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    /**
     * In-memory SQLite with the production schema; profile 10 is admin in both the
     * system tenant (0) and tenant 1, profile 12 holds no settings perms.
     */
    private function makeSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make(true);

        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'tenant-a')");

        // admin role (1) holds settings:manage via migration 026.
        $pdo->exec("INSERT OR IGNORE INTO roles (id, name, description, tenant_id, created_at) VALUES (1, 'admin', '', NULL, datetime('now'))");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (101, 'no-settings', '', 1, datetime('now'))");

        $pdo->exec("
            INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
                (10, 'admin', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
                (12, 'none',  'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)
        ");
        // profile 10 is admin in BOTH the system tenant (0) and tenant 1, so the
        // system-tenant gate can be proven from a genuinely privileged caller.
        $pdo->exec("
            INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES
                (10, 0, 1,   'active', datetime('now')),
                (10, 1, 1,   'active', datetime('now')),
                (12, 0, 101, 'active', datetime('now'))
        ");

        return $pdo;
    }
}
