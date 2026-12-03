<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\BackupCodesService;
use Whity\Auth\JwtParser;
use Whity\Core\Identity\EmailVerificationPolicy;
use Whity\Core\Identity\TwoFactorRecoveryService;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Sdk\Http\Request as SdkRequest;

/**
 * Security regression tests for PR D:
 * - #2658: EmailVerificationPolicy defaults to enforced outside dev/testing
 * - #2659: ClientIp::resolve() fails closed outside dev/testing when unconfigured
 * - #2678: EnforceTenantIsolation catches /api/v1/tenants/{id}
 * - #2680: TwoFactorRecoveryService::clearTwoFactor() bumps token_epoch
 */
final class AuthOidcClientIpIsolationHardeningTest extends TestCase
{
    public function testEmailVerificationPolicyDefaultsToEnforcedOutsideDevAndTesting(): void
    {
        $prevFlag = $_ENV[EmailVerificationPolicy::ENV_FLAG] ?? null;
        $prevEnv = $_ENV['APP_ENV'] ?? null;
        $prevFlagGet = getenv(EmailVerificationPolicy::ENV_FLAG);
        $prevEnvGet = getenv('APP_ENV');

        try {
            unset($_ENV[EmailVerificationPolicy::ENV_FLAG]);
            putenv(EmailVerificationPolicy::ENV_FLAG);

            $_ENV['APP_ENV'] = 'production';
            putenv('APP_ENV=production');
            self::assertTrue(EmailVerificationPolicy::isEnforced(), 'Production must enforce email verification by default (#2658)');

            unset($_ENV['APP_ENV']);
            putenv('APP_ENV');
            self::assertTrue(EmailVerificationPolicy::isEnforced(), 'Unset APP_ENV must fail closed and enforce email verification (#2658)');

            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            self::assertFalse(EmailVerificationPolicy::isEnforced());

            $_ENV['APP_ENV'] = 'production';
            putenv('APP_ENV=production');
            $_ENV[EmailVerificationPolicy::ENV_FLAG] = '0';
            putenv(EmailVerificationPolicy::ENV_FLAG . '=0');
            self::assertFalse(EmailVerificationPolicy::isEnforced());
        } finally {
            if ($prevFlag === null) {
                unset($_ENV[EmailVerificationPolicy::ENV_FLAG]);
            } else {
                $_ENV[EmailVerificationPolicy::ENV_FLAG] = $prevFlag;
            }
            putenv($prevFlagGet === false ? EmailVerificationPolicy::ENV_FLAG : EmailVerificationPolicy::ENV_FLAG . '=' . $prevFlagGet);

            if ($prevEnv === null) {
                unset($_ENV['APP_ENV']);
            } else {
                $_ENV['APP_ENV'] = $prevEnv;
            }
            putenv($prevEnvGet === false ? 'APP_ENV' : 'APP_ENV=' . $prevEnvGet);
        }
    }

    public function testClientIpFailsClosedOutsideDevAndTestingWhenUnconfigured(): void
    {
        $req = new SdkRequest('POST', '/api/v1/auth/login', ['X-Whity-Client-Ip' => '203.0.113.7'], '');

        self::assertSame(
            '198.51.100.9',
            ClientIp::resolve($req, ['REMOTE_ADDR' => '198.51.100.9'], ['APP_ENV' => 'production']),
            'Production with no proxy trust must ignore spoofed X-Whity-Client-Ip (#2659)'
        );
        self::assertSame(
            '198.51.100.9',
            ClientIp::resolve($req, ['REMOTE_ADDR' => '198.51.100.9'], ['APP_ENV' => '']),
            'Unset APP_ENV with no proxy trust must ignore spoofed X-Whity-Client-Ip (#2659)'
        );
    }

    public function testEnforceTenantIsolationCatchesV1TenantResourcePath(): void
    {
        $middleware = new EnforceTenantIsolation($this->createStub(JwtParser::class));
        $ref = new \ReflectionMethod($middleware, 'resolveResourceTenantId');

        $req = new Request('GET', '/api/v1/tenants/2/settings', [], '');
        self::assertSame(
            2,
            $ref->invoke($middleware, $req, '/api/v1/tenants/2/settings'),
            '/api/v1/tenants/{id} must resolve to tenant id 2 (#2678)'
        );
        self::assertSame(
            42,
            $ref->invoke($middleware, $req, '/api/tenants/42'),
            '/api/tenants/{id} must continue to resolve to tenant id 42'
        );
    }

    public function testTwoFactorRecoveryClearBumpsTokenEpoch(): void
    {
        $pdo = SchemaFromMigrations::make(true);
        $pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Lost Phone', 'x', true, 'secret', 0, 5, NOW(), NOW())"
        )->execute();
        $profileId = (int) $pdo->lastInsertId();

        $service = new TwoFactorRecoveryService(
            $pdo,
            new \Whity\Core\Identity\PasswordResetService($pdo),
            new BackupCodesService($pdo)
        );
        $ref = new \ReflectionMethod($service, 'clearTwoFactor');
        $ref->invoke($service, $profileId, 0);

        $stmt = $pdo->prepare('SELECT two_factor_enabled, token_epoch FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame(6, (int) $row['token_epoch'], 'Clearing 2FA via recovery must bump token_epoch (#2680)');
    }
}
