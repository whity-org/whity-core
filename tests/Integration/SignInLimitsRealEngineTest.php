<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\LoginThrottleService;
use Whity\Auth\SignInLimits;
use Whity\Auth\SignInLimitsJob;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\DatabaseSharedStore;

/** A limit that stops sign-ins leaves one entry in the activity log, however many tries it refused (WHIT-2159). */
final class SignInLimitsRealEngineTest extends TestCase
{
    private const KNOWN = 'sami@example.com';
    private const PROFILE = 910;
    private const ADDRESS = '203.0.113.7';

    private PDO $pdo;
    private AuthHandler $handler;
    private LoginThrottleService $throttle;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->prepare(
            'INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch)
             VALUES (?, ?, ?, FALSE, 0, 0)'
        )->execute([self::PROFILE, 'Sami', password_hash('right', PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES (?, ?, TRUE, TRUE)')
            ->execute([self::PROFILE, self::KNOWN]);

        $this->throttle = new LoginThrottleService(new DatabaseSharedStore($this->pdo), 3, 6, 900, limits: new SignInLimits($this->pdo));
        $this->handler = new AuthHandler($this->pdo, new JwtParser(str_repeat('sign-in-limits-', 4)), null, null, null, null, null, $this->throttle);
    }

    public function testAnEmailLimitLeavesOneEntryWithItsCount(): void
    {
        for ($i = 0; $i < 3; $i++) {
            self::assertSame(401, $this->signIn(self::KNOWN)->getStatusCode());
        }
        self::assertSame(0, $this->counted(), 'a wrong password is not a limit');
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(429, $this->signIn(self::KNOWN)->getStatusCode());
        }

        self::assertSame(1, $this->counted());
        self::assertSame(['written' => 0], $this->job(), 'nothing is written while the limit lasts');
        self::assertSame([], $this->entries());

        $this->end();
        self::assertSame(['written' => 1], $this->job());
        self::assertSame(['written' => 0], $this->job(), 'and once only');
        self::assertSame(0, $this->counted());

        [$entry] = $this->entries();
        self::assertSame('auth.login.email_limited', $entry['action']);
        self::assertSame(0, (int) $entry['tenant_id']);
        self::assertNull($entry['actor_user_id']);
        self::assertNull($entry['target_id'], 'which account it is isn’t said: the limit is on what was typed');
        $metadata = (array) json_decode((string) $entry['metadata'], true);
        self::assertSame(5, $metadata['refused']);
        self::assertSame('s…@example.com', $metadata['email']);
        foreach (['first_refused_at', 'last_refused_at', 'limit_ended_at'] as $time) {
            self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $metadata[$time], $time);
        }
        self::assertStringNotContainsString(self::KNOWN, (string) $entry['metadata']);
    }

    public function testAKnownAndAnUnknownEmailGetTheSameAnswerAndTheSameWork(): void
    {
        $answers = [];
        foreach ([self::KNOWN => '198.51.100.1', 'nobody@example.com' => '198.51.100.2'] as $email => $address) {
            for ($i = 0; $i < 5; $i++) {
                $answer = $this->signIn($email, $address);
                $answers[$email][] = [$answer->getStatusCode(), $answer->getBody(), $answer->getHeaders()];
            }
        }

        self::assertSame($answers[self::KNOWN], $answers['nobody@example.com']);
        $rows = $this->rows('SELECT kind, refused, profile_id FROM sign_in_limits');
        self::assertCount(2, $rows);
        self::assertEquals($rows[0], $rows[1], 'the same row is kept for both, with nobody named');
    }

    public function testAnAddressLimitCountsEveryEmailTriedFromIt(): void
    {
        for ($i = 0; $i < 9; $i++) {
            $this->signIn("person{$i}@example.com");
        }
        $this->end();
        $this->job();

        [$entry] = $this->entries();
        self::assertSame('auth.login.address_limited', $entry['action']);
        self::assertSame(self::ADDRESS, $entry['ip_address']);
        $metadata = (array) json_decode((string) $entry['metadata'], true);
        self::assertSame([3, self::ADDRESS], [$metadata['refused'], $metadata['address']]);
        self::assertCount(1, $this->entries());
    }

    public function testAnAccountLimitNamesTheAccount(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->throttle->recordFailure(self::PROFILE, null);
        }
        self::assertTrue($this->throttle->isThrottled(self::PROFILE, self::ADDRESS));
        self::assertSame(429, $this->signIn(self::KNOWN)->getStatusCode());
        $this->end();
        $this->job();

        [$entry] = $this->entries();
        self::assertSame(['auth.login.profile_limited', 'user', self::PROFILE], [$entry['action'], $entry['target_type'], (int) $entry['target_id']]);
        self::assertSame(2, ((array) json_decode((string) $entry['metadata'], true))['refused']);
    }

    public function testTheNextLimitIsAnEntryOfItsOwn(): void
    {
        for ($round = 0; $round < 2; $round++) {
            for ($i = 0; $i < 4; $i++) {
                $this->signIn(self::KNOWN, "198.51.100.{$round}");
            }
            $this->end();
        }
        self::assertSame(['written' => 2], $this->job());
    }

    public function testACountThatFailsNeverChangesTheAnswer(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->signIn(self::KNOWN);
        }
        $this->pdo->exec('DROP TABLE sign_in_limits');

        self::assertSame(429, $this->signIn(self::KNOWN)->getStatusCode());
    }

    private function signIn(string $email, string $address = self::ADDRESS): Response
    {
        return $this->handler->handle(new Request('POST', '/api/login', [ClientIp::HEADER => $address], (string) json_encode(['email' => $email, 'password' => 'wrong'])));
    }

    /** Every limit ended an hour or more ago, and its counter with it. */
    private function end(): void
    {
        $keys = array_column($this->rows('SELECT DISTINCT ends_at FROM sign_in_limits ORDER BY ends_at DESC'), 'ends_at');
        foreach ($keys as $i => $ends) {
            $this->pdo->prepare('UPDATE sign_in_limits SET ends_at = ? WHERE ends_at = ?')->execute([date('Y-m-d H:i:s', time() - 3600 * ($i + 1 + count($keys))), $ends]);
        }
        $this->pdo->exec('DELETE FROM shared_store');
    }

    /** @return array<string, mixed> */
    private function job(): array
    {
        return (new SignInLimitsJob(new SignInLimits($this->pdo), new AuditLogger($this->pdo, null, AuditOrigin::job())))->handle([]);
    }

    private function counted(): int
    {
        return count($this->rows('SELECT limit_key FROM sign_in_limits'));
    }

    /** @return list<array<string, mixed>> */
    private function entries(): array
    {
        return $this->rows("SELECT * FROM audit_log WHERE action LIKE 'auth.login.%_limited' ORDER BY id");
    }

    /** @return list<array<string, mixed>> */
    private function rows(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }
}
