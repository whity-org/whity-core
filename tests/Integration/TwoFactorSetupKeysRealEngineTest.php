<?php

declare(strict_types=1);

namespace Tests\Integration;

use OTPHP\TOTP;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\TwoFactorHandler;
use Whity\Auth\BackupCodesService;
use Whity\Auth\JwtParser;
use Whity\Auth\TokenValidator;
use Whity\Auth\TotpService;
use Whity\Auth\TwoFactorSetupKeys;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * WHIT-2098: opening the two-step setup window again in one sign-in shows the same
 * unfinished key, and nobody else, no other sign-in and no log ever gets it.
 * Runs on real PostgreSQL in CI via PHPUNIT_PG_DSN.
 */
final class TwoFactorSetupKeysRealEngineTest extends TestCase
{
    private const KEY = 'two-factor-setup-keys-test-key-of-32-bytes-or-more';

    private PDO $pdo;
    private JwtParser $jwt;
    private int $reviewer;
    private int $colleague;

    protected function setUp(): void
    {
        $_COOKIE = [];
        $this->pdo = SchemaFromMigrations::make();
        $this->jwt = new JwtParser(self::KEY);
        $this->pdo->exec("INSERT INTO tenants (id, name, created_at) VALUES (1, 'tenant-a', CURRENT_TIMESTAMP) ON CONFLICT (id) DO NOTHING");
        $this->pdo->exec("INSERT INTO roles (id, name) VALUES (1, 'admin') ON CONFLICT (id) DO NOTHING");
        $this->reviewer = $this->person('reviewer@example.com');
        $this->colleague = $this->person('colleague@example.com');
        TenantContext::reset();
        TenantContext::setTenantId(1);
    }

    protected function tearDown(): void
    {
        $_COOKIE = [];
        TenantContext::reset();
    }

    public function testOpeningTheWindowAgainInTheSameSignInShowsTheSameKey(): void
    {
        $pass = $this->signIn($this->reviewer);

        $first = $this->unfinishedSetup($pass);
        $again = [$this->unfinishedSetup($pass), $this->unfinishedSetup($pass)];
        self::assertSame([$first, $first], $again);
        self::assertMatchesRegularExpression('/^[A-Z2-7]{103}$/', $first, 'as long as a random one');
    }

    public function testItWorksForSomebodyWhoIsSignedInToo(): void
    {
        $session = $this->signIn($this->reviewer, 'access');

        self::assertSame($this->unfinishedSetup($session), $this->unfinishedSetup($session));
    }

    public function testAnotherPersonOrAnotherSignInNeverGetsThatKey(): void
    {
        $mine = $this->unfinishedSetup($this->signIn($this->reviewer));
        $others = [
            'a new sign-in' => $this->unfinishedSetup($this->signIn($this->reviewer)),
            'an open session of the same person' => $this->unfinishedSetup($this->signIn($this->reviewer, 'access')),
            'another person' => $this->unfinishedSetup($this->signIn($this->colleague)),
        ];

        self::assertNotContains($mine, $others);
        self::assertCount(3, array_unique($others));
    }

    /** The token's id alone is not enough: the key belongs to the person as well. */
    public function testTheSameTokenIdWithAnotherPersonGivesAnotherKey(): void
    {
        $keys = $this->keys();

        self::assertNotSame($keys->current($this->reviewer, ['jti' => 'same']), $keys->current($this->colleague, ['jti' => 'same']));
    }

    /** Without the server's encryption key it can't be worked out from what is stored. */
    public function testAnotherServerKeyGivesAnotherSetupKey(): void
    {
        $here = new TotpService(self::KEY);
        $elsewhere = new TotpService(strrev(self::KEY));

        self::assertSame($here->setupSecret('x'), $here->setupSecret('x'));
        self::assertNotSame($here->setupSecret('x'), $elsewhere->setupSecret('x'));
    }

    public function testTenMinutesAfterTheFirstOpeningTheKeyIsANewOne(): void
    {
        $pass = $this->signIn($this->reviewer);
        $first = $this->unfinishedSetup($pass);
        self::assertSame(600, TwoFactorSetupKeys::TTL_SECONDS);

        // Opening again must not move the end: it counts from the first opening.
        $this->pdo->prepare("UPDATE shared_store SET expires_at = ? WHERE store_key LIKE '2fa_setup:open:%'")
            ->execute([date('Y-m-d H:i:s', time() + 30)]);
        self::assertSame($first, $this->unfinishedSetup($pass));
        $stmt = $this->pdo->query("SELECT expires_at FROM shared_store WHERE store_key LIKE '2fa_setup:open:%'");
        self::assertNotFalse($stmt);
        self::assertLessThanOrEqual(time() + 31, strtotime((string) $stmt->fetchColumn()));

        $this->pdo->exec("UPDATE shared_store SET expires_at = '2020-01-01 00:00:00' WHERE store_key LIKE '2fa_setup:open:%'");
        $later = $this->unfinishedSetup($pass);
        self::assertNotSame($first, $later);
        self::assertSame($later, $this->unfinishedSetup($pass));
    }

    public function testAFinishedSetupNeverShowsItsKeyAgain(): void
    {
        $pass = $this->signIn($this->reviewer);
        $key = $this->unfinishedSetup($pass);
        self::assertSame(200, $this->confirm($pass, $key)->getStatusCode());

        $again = $this->handler()->setup($this->request('setup', $pass));
        self::assertSame(400, $again->getStatusCode());
        self::assertStringNotContainsString($key, $again->getBody());

        // Even with two-step turned off again while that sign-in still stands.
        $this->pdo->prepare('UPDATE profiles SET two_factor_enabled = false, two_factor_secret = NULL WHERE id = ?')->execute([$this->reviewer]);
        self::assertNotSame($key, $this->unfinishedSetup($pass));
    }

    /** WHIT-2136: a sign-in through a provider brings its set-up pass in a cookie, with no header. */
    public function testComingFromAProviderSignInTheKeyStaysUntilItIsFinished(): void
    {
        $pass = $_COOKIE['two_factor_enrollment_token'] = $this->signIn($this->reviewer);
        $key = $this->unfinishedSetup(null);
        self::assertSame($key, $this->unfinishedSetup(null));
        self::assertSame(200, $this->confirm(null, $key)->getStatusCode());

        self::assertSame(401, $this->handler()->setup($this->request('setup', null))->getStatusCode(), 'finishing clears the cookie');

        // Even a kept copy never shows that key again.
        $_COOKIE['two_factor_enrollment_token'] = $pass;
        $this->pdo->prepare('UPDATE profiles SET two_factor_enabled = false, two_factor_secret = NULL WHERE id = ?')->execute([$this->reviewer]);
        self::assertNotSame($key, $this->unfinishedSetup(null));
    }

    public function testAWrongCodeKeepsTheKey(): void
    {
        $pass = $this->signIn($this->reviewer);
        $key = $this->unfinishedSetup($pass);
        $right = TOTP::create($key !== '' ? $key : null)->now();

        self::assertSame(401, $this->confirm($pass, $key, $right === '000000' ? '111111' : '000000')->getStatusCode());
        self::assertSame($key, $this->unfinishedSetup($pass));
        self::assertSame(200, $this->confirm($pass, $key)->getStatusCode());
    }

    public function testTheKeyIsInNoLogAndNoTable(): void
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'log');
        $before = ini_set('error_log', $file);
        try {
            $pass = $this->signIn($this->reviewer);
            $key = $this->unfinishedSetup($pass);
            $this->confirm($pass, $key, 'nonsense');
            $this->unfinishedSetup($pass);
            self::assertSame(200, $this->confirm($pass, $key)->getStatusCode());
        } finally {
            ini_set('error_log', $before === false ? '' : $before);
            $written = (string) file_get_contents($file);
            unlink($file);
        }

        foreach (['shared_store', 'audit_log', 'profiles'] as $table) {
            $stmt = $this->pdo->query('SELECT * FROM ' . $table);
            self::assertNotFalse($stmt);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            self::assertNotSame([], $rows, $table . ' was written, so this looks at something');
            $written .= json_encode($rows, JSON_THROW_ON_ERROR);
        }
        self::assertStringNotContainsString($key, $written);
    }

    // ==================== Helpers ====================

    private function keys(): TwoFactorSetupKeys
    {
        return new TwoFactorSetupKeys(new TotpService(self::KEY), new DatabaseSharedStore($this->pdo));
    }

    /** A new handler each time, as another worker would answer the next request. */
    private function handler(): TwoFactorHandler
    {
        $handler = new TwoFactorHandler(
            $this->pdo,
            new TotpService(self::KEY),
            new BackupCodesService(new \Whity\Auth\DatabaseQueryWrapper($this->pdo)),
            new TokenValidator($this->jwt, $this->pdo),
            new AuditLogger($this->pdo),
        );
        $handler->setSetupKeys($this->keys());

        return $handler;
    }

    private function unfinishedSetup(?string $token): string
    {
        $response = $this->handler()->setup($this->request('setup', $token));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);
        self::assertIsString($body['secret'] ?? null);
        self::assertStringContainsString($body['secret'], (string) ($body['qrCodeUrl'] ?? ''));

        return $body['secret'];
    }

    private function confirm(?string $token, string $key, ?string $code = null): Response
    {
        return $this->handler()->confirm($this->request('confirm', $token, [
            'secret' => $key,
            'code' => $code ?? TOTP::create($key !== '' ? $key : null)->now(),
        ]));
    }

    /** @param array<string, string> $body */
    private function request(string $step, ?string $token, array $body = []): Request
    {
        return new Request(
            'POST',
            '/api/v1/auth/2fa/' . $step,
            ($token === null ? [] : ['Authorization' => 'Bearer ' . $token]) + ['Content-Type' => 'application/json'],
            $body === [] ? '' : (string) json_encode($body)
        );
    }

    private function signIn(int $profileId, string $type = 'two_factor_enrollment'): string
    {
        return $this->jwt->create([
            'profile_id' => $profileId, 'active_tenant_id' => 1, 'email' => 'x@example.com', 'token_epoch' => 0,
        ], 600, $type);
    }

    private function person(string $email): int
    {
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, auth_method, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, 'x', 'local', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        )->execute([$email]);
        $id = (int) $this->pdo->lastInsertId();
        $this->pdo->prepare(
            'INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, CURRENT_TIMESTAMP)'
        )->execute([$id, $email]);
        (new MembershipRepository($this->pdo))->insert($id, 1, 1);

        return $id;
    }
}
