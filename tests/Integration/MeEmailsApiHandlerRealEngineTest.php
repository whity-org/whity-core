<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Unit\Core\Mail\CapturingMailer;
use Whity\Api\MeEmailsApiHandler;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\EmailVerificationProvider;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Mail\AccountSecurityMailer;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Request;
use Whity\Core\Store\SharedStoreInterface;

/**
 * Real-engine tests for {@see MeEmailsApiHandler} (WC-54fb5c37): the caller
 * lists / adds / resends-verification-for / promotes / removes their own
 * profile_emails rows, scoped to their profile, with the "always at least one
 * email, never remove the primary while others exist" lockout guards.
 * TokenValidator is mocked to supply claims; the verification provider and
 * shared store are mocked/faked since delivery and rate-limiting are not this
 * handler's own concern to re-verify here.
 */
final class MeEmailsApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private ProfileEmailRepository $emails;
    private int $profileId;
    private int $otherProfileId;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->emails = new ProfileEmailRepository($this->pdo);
        $this->profileId = $this->seedProfile('me');
        $this->otherProfileId = $this->seedProfile('other');
    }

    private function seedProfile(string $name): int
    {
        $stmt = $this->pdo->prepare("INSERT INTO profiles
            (display_name, password_hash, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES (:dn, :ph, false, NULL, 0, 0, NOW(), NOW())");
        if ($stmt === false) {
            self::fail('prepare failed');
        }
        $stmt->execute([':dn' => $name, ':ph' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * A no-op provider that appends every call it received into `$calls` (passed
     * by reference so the caller can assert on it — the anonymous class itself
     * can't be usefully type-hinted past the EmailVerificationProvider interface,
     * so tracking calls via an external array avoids property access PHPStan
     * cannot see through).
     *
     * @param list<array{profileId: int, email: string}> $calls
     */
    private function fakeProvider(array &$calls = []): EmailVerificationProvider
    {
        return new class ($calls) implements EmailVerificationProvider {
            /**
             * @param list<array{profileId: int, email: string}> $calls
             */
            // Read externally through the reference by the test that passed
            // $calls in — PHPStan cannot trace reads across a by-ref alias.
            // @phpstan-ignore property.onlyWritten
            public function __construct(private array &$calls)
            {
            }

            public function sendVerification(int $profileId, string $email): void
            {
                $this->calls[] = ['profileId' => $profileId, 'email' => $email];
            }
        };
    }

    /** In-memory SharedStoreInterface fake — no external store dependency needed for these tests. */
    private function fakeStore(): SharedStoreInterface
    {
        return new class implements SharedStoreInterface {
            /** @var array<string, int> */
            private array $counts = [];

            public function increment(string $key, int $ttlSeconds, int $by = 1): int
            {
                $this->counts[$key] = ($this->counts[$key] ?? 0) + $by;
                return $this->counts[$key];
            }

            public function decrement(string $key, int $by = 1): int
            {
                $this->counts[$key] = max(0, ($this->counts[$key] ?? 0) - $by);
                return $this->counts[$key];
            }

            public function count(string $key): int
            {
                return $this->counts[$key] ?? 0;
            }

            public function ttl(string $key): int
            {
                return 60;
            }

            public function delete(string $key): void
            {
                unset($this->counts[$key]);
            }

            public function prune(): int
            {
                return 0;
            }
        };
    }

    private function handlerFor(?int $profileId, ?EmailVerificationProvider $provider = null, ?AccountSecurityMailer $mailer = null): MeEmailsApiHandler
    {
        $tv = $this->createMock(TokenValidator::class);
        $tv->method('validateAccessToken')->willReturn($profileId === null ? null : ['profile_id' => $profileId]);

        $unused = [];
        return new MeEmailsApiHandler(
            $tv,
            $this->emails,
            $provider ?? $this->fakeProvider($unused),
            $this->fakeStore(),
            new AuditLogger($this->pdo),
            $this->pdo,
            mailer: $mailer,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Whity\Sdk\Http\Response $res): array
    {
        $d = json_decode($res->getBody(), true);
        return is_array($d) ? $d : [];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonRequest(string $method, string $path, array $body): Request
    {
        return new Request($method, $path, ['Content-Type' => 'application/json'], (string) json_encode($body));
    }

    // ==================== list ====================

    public function testListReturnsOnlyCallersEmailsNewestFirstBySeedOrder(): void
    {
        $this->emails->insert($this->profileId, 'a@example.com', verified: true, isPrimary: true);
        $this->emails->insert($this->profileId, 'b@example.com', verified: false);
        $this->emails->insert($this->otherProfileId, 'x@example.com', verified: true, isPrimary: true);

        $res = $this->handlerFor($this->profileId)->list(new Request('GET', '/api/me/emails', [], ''));
        self::assertSame(200, $res->getStatusCode());
        $data = $this->decode($res)['data'];
        self::assertCount(2, $data);
        self::assertSame(['a@example.com', 'b@example.com'], array_column($data, 'email'));
        self::assertTrue($data[0]['isPrimary']);
        self::assertFalse($data[1]['verified']);
    }

    public function testUnauthenticatedIs401(): void
    {
        $res = $this->handlerFor(null)->list(new Request('GET', '/api/me/emails', [], ''));
        self::assertSame(401, $res->getStatusCode());
    }

    // ==================== add ====================

    public function testAddCreatesUnverifiedNonPrimaryAndTriggersVerification(): void
    {
        $calls = [];
        $res = $this->handlerFor($this->profileId, $this->fakeProvider($calls))->add(
            $this->jsonRequest('POST', '/api/me/emails', ['email' => 'New@Example.com', 'current_password' => 'x'])
        );

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $body = $this->decode($res)['data'];
        self::assertSame('new@example.com', $body['email'], 'normalized to lowercase');
        self::assertFalse($body['verified']);
        self::assertFalse($body['isPrimary']);

        self::assertCount(1, $calls);
        self::assertSame('new@example.com', $calls[0]['email']);
        self::assertSame($this->profileId, $calls[0]['profileId']);
    }

    public function testAddRejectsInvalidEmail(): void
    {
        $res = $this->handlerFor($this->profileId)->add(
            $this->jsonRequest('POST', '/api/me/emails', ['email' => 'not-an-email', 'current_password' => 'x'])
        );
        self::assertSame(422, $res->getStatusCode());
        self::assertSame(['code' => 'email_invalid'], $this->decode($res)['details']);
    }

    public function testAddRejectsAlreadyRegisteredEmailEvenForAnotherProfile(): void
    {
        $this->emails->insert($this->otherProfileId, 'taken@example.com', verified: true, isPrimary: true);

        $res = $this->handlerFor($this->profileId)->add(
            $this->jsonRequest('POST', '/api/me/emails', ['email' => 'taken@example.com', 'current_password' => 'x'])
        );
        self::assertSame(409, $res->getStatusCode());
        self::assertSame(['code' => 'email_taken'], $this->decode($res)['details']);
    }

    public function testAddEnforcesTheMaximumEmailsCap(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->emails->insert($this->profileId, "n{$i}@example.com", verified: true, isPrimary: $i === 0);
        }

        $res = $this->handlerFor($this->profileId)->add(
            $this->jsonRequest('POST', '/api/me/emails', ['email' => 'overflow@example.com', 'current_password' => 'x'])
        );
        self::assertSame(422, $res->getStatusCode());
        self::assertSame(['code' => 'too_many_emails', 'limit' => 10], $this->decode($res)['details']);
    }

    // ==================== resend-verification ====================

    public function testResendVerificationSendsAgainForUnverifiedOwnEmail(): void
    {
        $id = $this->emails->insert($this->profileId, 'pending@example.com', verified: false);
        $calls = [];

        $res = $this->handlerFor($this->profileId, $this->fakeProvider($calls))->resendVerification(
            new Request('POST', "/api/me/emails/{$id}/resend-verification", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(202, $res->getStatusCode());
        self::assertCount(1, $calls);
    }

    public function testResendVerificationRejectsAlreadyVerifiedEmail(): void
    {
        $id = $this->emails->insert($this->profileId, 'done@example.com', verified: true, isPrimary: true);

        $res = $this->handlerFor($this->profileId)->resendVerification(
            new Request('POST', "/api/me/emails/{$id}/resend-verification", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(400, $res->getStatusCode());
        self::assertSame(['code' => 'email_confirmed'], $this->decode($res)['details']);
    }

    public function testResendVerificationOnForeignEmailIs404(): void
    {
        $foreignId = $this->emails->insert($this->otherProfileId, 'foreign@example.com', verified: false);

        $res = $this->handlerFor($this->profileId)->resendVerification(
            new Request('POST', "/api/me/emails/{$foreignId}/resend-verification", [], ''),
            ['id' => (string) $foreignId]
        );
        self::assertSame(404, $res->getStatusCode());
    }

    public function testAddingAnAddressAsksForTheCurrentPassword(): void
    {
        $add = fn (array $more) => $this->handlerFor($this->profileId)->add(
            $this->jsonRequest('POST', '/api/me/emails', ['email' => 'new@example.com'] + $more)
        );

        $none = $add([]);
        self::assertSame([401, 'password_needed'], [$none->getStatusCode(), $this->decode($none)['details']['reason'] ?? null]);
        self::assertSame(\Whity\Http\CredentialRefusal::VALUE, $none->getHeaders()[strtolower(\Whity\Http\CredentialRefusal::HEADER)] ?? null, 'the page stays signed in');
        $wrong = $add(['current_password' => 'not it']);
        self::assertSame([401, 'password_wrong'], [$wrong->getStatusCode(), $this->decode($wrong)['details']['reason'] ?? null]);
        self::assertSame(0, $this->emails->countForProfile($this->profileId));

        self::assertSame(201, $add(['current_password' => 'x'])->getStatusCode());
    }

    public function testAnAccountWithoutAPasswordIsNotAskedForOne(): void
    {
        $this->pdo->exec("UPDATE profiles SET password_hash = '' WHERE id = {$this->profileId}");

        self::assertSame(201, $this->handlerFor($this->profileId)->add(
            new Request('POST', '/api/me/emails', ['Content-Type' => 'application/json'], '{"email":"new@example.com"}')
        )->getStatusCode());
    }

    public function testRemovingAnAddressEndsTheResetThatWentToIt(): void
    {
        $this->emails->insert($this->profileId, 'main@example.com', verified: true, isPrimary: true);
        $old = $this->emails->insert($this->profileId, 'old@example.com', verified: true);
        $this->waitingReset('OLD@example.com', 'a');
        $this->waitingReset('main@example.com', 'b');

        $res = $this->handlerFor($this->profileId)->remove(new Request('DELETE', "/api/me/emails/{$old}", [], ''), ['id' => (string) $old]);
        self::assertSame(204, $res->getStatusCode());
        self::assertSame(['main@example.com'], $this->resets('email'));
    }

    public function testChoosingAPasswordEndsTheResetsStillWaiting(): void
    {
        $this->waitingReset('main@example.com', 'a');
        $this->waitingReset('main@example.com', 'b', 'awaiting_approval', true);
        $this->waitingReset('main@example.com', 'c', 'applied', true);

        (new \Whity\Core\Identity\AuthMethod($this->pdo))->setPasswordHash($this->profileId, password_hash('y', PASSWORD_BCRYPT, ['cost' => 4]));
        self::assertSame(['applied'], $this->resets('status'));
    }

    /** @return list<mixed> */
    private function resets(string $column): array
    {
        $stmt = $this->pdo->prepare("SELECT {$column} FROM password_resets ORDER BY id");
        $stmt->execute();

        return array_values($stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    private function waitingReset(string $email, string $token, string $status = 'pending', bool $used = false): void
    {
        $this->pdo->prepare('INSERT INTO password_resets (profile_id, email, token_hash, status, expires_at, consumed_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW(), NOW())')
            ->execute([$this->profileId, $email, hash('sha256', $token), $status, '2099-01-01 00:00:00', $used ? '2026-01-01 00:00:00' : null]);
    }

    // ==================== set-primary ====================

    public function testSetPrimaryPromotesAVerifiedEmail(): void
    {
        $this->emails->insert($this->profileId, 'a@example.com', verified: true, isPrimary: true);
        $id = $this->emails->insert($this->profileId, 'b@example.com', verified: true);

        $res = $this->handlerFor($this->profileId)->setPrimary(
            new Request('POST', "/api/me/emails/{$id}/set-primary", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        self::assertTrue($this->decode($res)['data']['isPrimary']);

        $primary = $this->emails->findPrimaryForProfile($this->profileId);
        self::assertNotNull($primary);
        self::assertSame('b@example.com', $primary['email']);
    }

    /** The address it was before is the one place the owner still reads, so taking it away right after changes nothing. */
    public function testTheOldMainAddressIsToldEvenWhenItIsRemovedRightAfter(): void
    {
        $old = $this->emails->insert($this->profileId, 'before@example.com', verified: true, isPrimary: true);
        $new = $this->emails->insert($this->profileId, 'after@example.com', verified: true);
        $mail = new CapturingMailer();
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $handler = $this->handlerFor($this->profileId, mailer: new AccountSecurityMailer(
            new BrandedEmailSender($mail, new EmailLayout(), $settings),
            $this->emails,
            $this->pdo,
            'https://app.example.test/settings',
        ));

        self::assertSame(200, $handler->setPrimary(new Request('POST', "/api/me/emails/{$new}/set-primary", [], ''), ['id' => (string) $new])->getStatusCode());
        self::assertSame(204, $handler->remove(new Request('DELETE', "/api/me/emails/{$old}", [], ''), ['id' => (string) $old])->getStatusCode());

        self::assertSame(['before@example.com'], array_column($mail->sent, 0));
        self::assertStringContainsString('after@example.com', (string) $mail->sent[0][2]);
        self::assertNull($this->emails->findById($old));
    }

    public function testSetPrimaryRejectsUnverifiedEmail(): void
    {
        $this->emails->insert($this->profileId, 'a@example.com', verified: true, isPrimary: true);
        $id = $this->emails->insert($this->profileId, 'unverified@example.com', verified: false);

        $res = $this->handlerFor($this->profileId)->setPrimary(
            new Request('POST', "/api/me/emails/{$id}/set-primary", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(400, $res->getStatusCode());
        self::assertSame(['code' => 'email_unconfirmed'], $this->decode($res)['details']);
    }

    public function testCannotSetForeignEmailAsPrimary(): void
    {
        $foreignId = $this->emails->insert($this->otherProfileId, 'foreign@example.com', verified: true, isPrimary: true);

        $res = $this->handlerFor($this->profileId)->setPrimary(
            new Request('POST', "/api/me/emails/{$foreignId}/set-primary", [], ''),
            ['id' => (string) $foreignId]
        );
        self::assertSame(404, $res->getStatusCode());
        self::assertSame(['code' => 'email_gone'], $this->decode($res)['details']);
    }

    // ==================== remove ====================

    public function testRemoveDeletesANonPrimaryOwnEmail(): void
    {
        $this->emails->insert($this->profileId, 'a@example.com', verified: true, isPrimary: true);
        $id = $this->emails->insert($this->profileId, 'b@example.com', verified: false);

        $res = $this->handlerFor($this->profileId)->remove(
            new Request('DELETE', "/api/me/emails/{$id}", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(204, $res->getStatusCode());
        self::assertNull($this->emails->findById($id));
    }

    /** WHIT-1549: kept in the person's Whity ID, so removed here it would only come back. */
    public function testAnAddressFromWhityIdIsMarkedAndCannotBeRemovedHere(): void
    {
        $this->emails->insert($this->profileId, 'a@example.com', verified: true, isPrimary: true);
        $id = $this->emails->insert($this->profileId, 'b@example.com', verified: true);
        $this->pdo->exec("UPDATE profile_emails SET source = 'whity_id' WHERE id = {$id}");

        $list = $this->decode($this->handlerFor($this->profileId)->list(new Request('GET', '/api/me/emails', [], '')));
        self::assertSame([null, 'whity_id'], array_column($list['data'], 'managedBy'));

        $res = $this->handlerFor($this->profileId)->remove(
            new Request('DELETE', "/api/me/emails/{$id}", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(409, $res->getStatusCode());
        self::assertSame(['code' => 'email_managed'], $this->decode($res)['details']);
        self::assertNotNull($this->emails->findById($id));
    }

    public function testCannotRemoveTheOnlyEmail(): void
    {
        $id = $this->emails->insert($this->profileId, 'only@example.com', verified: true, isPrimary: true);

        $res = $this->handlerFor($this->profileId)->remove(
            new Request('DELETE', "/api/me/emails/{$id}", [], ''),
            ['id' => (string) $id]
        );
        self::assertSame(409, $res->getStatusCode());
        self::assertSame(['code' => 'email_only'], $this->decode($res)['details']);
        self::assertNotNull($this->emails->findById($id));
    }

    public function testCannotRemoveThePrimaryEmailWhileAnotherExists(): void
    {
        $primaryId = $this->emails->insert($this->profileId, 'primary@example.com', verified: true, isPrimary: true);
        $this->emails->insert($this->profileId, 'secondary@example.com', verified: true);

        $res = $this->handlerFor($this->profileId)->remove(
            new Request('DELETE', "/api/me/emails/{$primaryId}", [], ''),
            ['id' => (string) $primaryId]
        );
        self::assertSame(409, $res->getStatusCode());
        self::assertSame(['code' => 'email_primary'], $this->decode($res)['details']);
        self::assertNotNull($this->emails->findById($primaryId));
    }

    public function testCannotRemoveAnotherProfilesEmail(): void
    {
        $foreignId = $this->emails->insert($this->otherProfileId, 'foreign@example.com', verified: true, isPrimary: true);
        $this->emails->insert($this->otherProfileId, 'foreign2@example.com', verified: true);

        $res = $this->handlerFor($this->profileId)->remove(
            new Request('DELETE', "/api/me/emails/{$foreignId}", [], ''),
            ['id' => (string) $foreignId]
        );
        self::assertSame(404, $res->getStatusCode());
        self::assertNotNull($this->emails->findById($foreignId));
    }
}
