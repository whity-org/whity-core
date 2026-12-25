<?php

declare(strict_types=1);

namespace Tests\Auth;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\LiveSession;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Request;

/**
 * WHIT-1981: a phone with a weak signal is no longer signed out.
 *
 * A phone (token mode) whose refresh reached core but whose answer was lost
 * still holds the token core just rotated away. While that token's direct
 * successor has never been used, it is an answer that got lost, not a theft:
 * core gives a new pair and revokes the unused successor. Once the successor
 * was used, the old token coming back is a real reuse and the whole session
 * ends, as before. Browsers (cookies) keep the 30-second grace and its 409.
 */
final class RefreshLostAnswerRealEngineTest extends TestCase
{
    private const SECRET = 'test-secret-key-for-refresh-lost-answer-min-32-bytes';
    private const PROFILE_ID = 901_981;
    private const TENANT_ID = 1;

    private PDO $pdo;
    private JwtParser $jwt;
    private AuthHandler $auth;

    protected function setUp(): void
    {
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
        $this->jwt = new JwtParser(self::SECRET);
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, created_at) VALUES (1, 'Example Bakery', datetime('now'))");
        $this->pdo->exec("INSERT OR IGNORE INTO roles (id, name) VALUES (1, 'admin')");
        $this->pdo->prepare(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, 'Ahmad Khalil', 'x', false, 0, 0, datetime('now'), datetime('now'))"
        )->execute([self::PROFILE_ID]);
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
             VALUES (?, ?, 1, 'active', datetime('now'))"
        )->execute([self::PROFILE_ID, self::TENANT_ID]);

        $this->auth = new AuthHandler(
            $this->pdo,
            $this->jwt,
            new TokenValidator($this->jwt, $this->pdo),
            null,
            null,
            null,
            new AuditLogger($this->pdo)
        );
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
    }

    /** @return iterable<string, array{int}> */
    public static function backAfter(): iterable
    {
        yield '5 seconds' => [5];
        yield '60 seconds' => [60];
        yield '2 hours' => [7200];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('backAfter')]
    public function testALostAnswerGivesTheSameTokenANewPair(int $seconds): void
    {
        $t1 = $this->signIn();
        $lost = $this->refresh($t1);           // core rotated; the phone never heard
        self::assertSame(200, $lost['status']);
        $this->ageLastRotation($seconds);

        $back = $this->refresh($t1);
        self::assertSame(200, $back['status'], 'the phone is not signed out');
        self::assertNotSame('', $back['refresh_token']);
        self::assertSame('recovered', $this->lastLostAnswerOutcome());
        self::assertNull($this->sessionRow()['revoked_at']);

        // The successor nobody received is dead, both halves.
        self::assertTrue($this->isRevoked($this->jti($lost['access_token'])));
        self::assertTrue($this->isRevoked($this->jti($lost['refresh_token'])));

        // The new pair carries on as usual, and one family stays one row.
        self::assertSame(200, $this->refresh($back['refresh_token'])['status']);
        self::assertSame($this->claims($t1)['fam'], $this->claims($back['refresh_token'])['fam']);
    }

    public function testAThiefFirstKillsTheRealPhonesSuccessorAndItsNextUseEndsTheSession(): void
    {
        $t1 = $this->signIn();
        $phone = $this->refresh($t1);           // the phone holds T2, not used yet
        $this->ageLastRotation(60);

        $thief = $this->refresh($t1);           // a copy of T1 comes back first
        self::assertSame(200, $thief['status']);

        // The real phone's next refresh shows the theft: the whole session ends.
        self::assertSame(401, $this->refresh($phone['refresh_token'])['status']);
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertNotNull($this->sessionRow()['revoked_at']);
        self::assertSame(401, $this->refresh($thief['refresh_token'])['status'], 'the thief\'s pair dies too');
        self::assertTrue($this->isRevoked($this->jti($thief['access_token'])));
    }

    public function testAThiefSecondAfterTheSuccessorWasUsedEndsTheSession(): void
    {
        $t1 = $this->signIn();
        $t2 = $this->refresh($t1);
        $t3 = $this->refresh($t2['refresh_token']);  // the successor was used
        self::assertSame(200, $t3['status']);
        $this->ageLastRotation(60);

        self::assertSame(401, $this->refresh($t1)['status'], 'not the direct predecessor: a real reuse');
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertNotNull($this->sessionRow()['revoked_at']);
        self::assertSame(401, $this->refresh($t3['refresh_token'])['status']);
    }

    public function testTwoRequestsWithTheSameOldTokenAtOnceLeaveExactlyOneLivePair(): void
    {
        $t1 = $this->signIn();
        $lost = $this->refresh($t1);
        $successor = $this->jti($lost['refresh_token']);
        $old = $this->jti($t1);
        $sessions = new SessionService($this->pdo);
        $expires = date('Y-m-d H:i:s', time() + 604800);

        self::assertTrue($sessions->recoverLostAnswer($old, 'a-1', 'r-1', $expires, 0));
        self::assertFalse($sessions->recoverLostAnswer($old, 'a-2', 'r-2', $expires, 0), 'the racing request gets nothing');
        $row = $this->sessionRow();
        self::assertSame('r-1', $row['refresh_jti']);
        self::assertSame($old, $row['previous_refresh_jti']);
        self::assertTrue($this->isRevoked($successor));
    }

    public function testAtMostThreeTimesInARowThenItIsAReuse(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        for ($i = 1; $i <= 3; $i++) {
            $this->ageLastRotation(60);
            self::assertSame(200, $this->refresh($t1)['status'], "recovery $i");
        }
        $this->ageLastRotation(60);
        self::assertSame(401, $this->refresh($t1)['status'], 'the fourth time is a reuse');
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertNotNull($this->sessionRow()['revoked_at']);
    }

    public function testANormalRefreshStartsTheCountAgain(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->ageLastRotation(60);
        $this->refresh($t1);
        $this->ageLastRotation(60);
        $this->refresh($t1);
        $this->ageLastRotation(60);
        $got = $this->refresh($t1);             // three recoveries
        $t5 = $this->refresh($got['refresh_token']);  // this answer arrived and was used
        self::assertSame(200, $t5['status']);
        $this->refresh($t5['refresh_token']);   // and this one was lost
        $this->ageLastRotation(60);
        self::assertSame(200, $this->refresh($t5['refresh_token'])['status'], 'a new run of lost answers');
    }

    public function testNotAfterASignOut(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->pdo->exec("UPDATE sessions SET revoked_at = datetime('now')");
        $this->ageLastRotation(60);
        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testNotAfterAPasswordChangeRaisedTheEpoch(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->pdo->prepare('UPDATE profiles SET token_epoch = 1 WHERE id = ?')->execute([self::PROFILE_ID]);
        $this->ageLastRotation(60);
        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testNotForAMemberWhoWasRemoved(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->pdo->prepare("UPDATE memberships SET status = 'removed' WHERE profile_id = ?")->execute([self::PROFILE_ID]);
        $this->ageLastRotation(60);
        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testNotAfterTheSessionsOwnEnd(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->pdo->exec("UPDATE sessions SET expires_at = datetime('now', '-1 minute')");
        $this->ageLastRotation(60);
        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testABrowserKeepsTheThirtySecondGraceAndItsRetry(): void
    {
        $t1 = $this->signIn();
        $t2 = $this->refreshWithCookie($t1);
        self::assertSame(200, $t2);
        self::assertSame(409, $this->refreshWithCookie($t1), 'two tabs racing: try again');
        self::assertSame('grace', $this->lastReuseOutcome());
        self::assertNull($this->lastLostAnswerOutcome());

        $this->ageLastRotation(31);
        self::assertSame(401, $this->refreshWithCookie($t1));
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertNotNull($this->sessionRow()['revoked_at']);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    private function signIn(): string
    {
        $family = bin2hex(random_bytes(16));
        $token = LiveSession::forRefresh($this->pdo, $this->jwt, $this->jwt->create([
            'profile_id'       => self::PROFILE_ID,
            'active_tenant_id' => self::TENANT_ID,
            'email'            => 'ahmad@example.com',
            'role'             => 'admin',
            'token_epoch'      => 0,
            'fam'              => $family,
        ], 604800, 'refresh'));
        $this->pdo->prepare('UPDATE sessions SET family = ?')->execute([$family]);

        return $token;
    }

    /** @return array{status: int, access_token: string, refresh_token: string} */
    private function refresh(string $refreshToken): array
    {
        $response = $this->auth->handleRefresh(new Request(
            'POST',
            '/api/v1/auth/refresh',
            ['X-Auth-Mode' => 'token', 'Content-Type' => 'application/json'],
            (string) json_encode(['refresh_token' => $refreshToken])
        ));
        $body = json_decode($response->getBody(), true);

        return [
            'status'        => $response->getStatusCode(),
            'access_token'  => is_array($body) && is_string($body['access_token'] ?? null) ? $body['access_token'] : '',
            'refresh_token' => is_array($body) && is_string($body['refresh_token'] ?? null) ? $body['refresh_token'] : '',
        ];
    }

    private function refreshWithCookie(string $refreshToken): int
    {
        $_COOKIE['refresh_token'] = $refreshToken;
        try {
            return $this->auth->handleRefresh(new Request('POST', '/api/auth/refresh', []))->getStatusCode();
        } finally {
            unset($_COOKIE['refresh_token']);
        }
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        $claims = $this->jwt->parse($token);
        self::assertIsArray($claims);

        return $claims;
    }

    private function jti(string $token): string
    {
        return (string) $this->claims($token)['jti'];
    }

    /** @return array<string, mixed> */
    private function sessionRow(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM sessions');
        self::assertNotFalse($stmt);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(1, $rows, 'one sign-in is one session row');

        return $rows[0];
    }

    private function ageLastRotation(int $seconds): void
    {
        $this->pdo->prepare('UPDATE sessions SET rotated_at = ?')
            ->execute([date('Y-m-d H:i:s', time() - $seconds)]);
    }

    private function isRevoked(string $jti): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM revoked_tokens WHERE jti = ?');
        $stmt->execute([$jti]);

        return $stmt->fetchColumn() !== false;
    }

    private function lastOutcome(string $action): ?string
    {
        $stmt = $this->pdo->prepare('SELECT metadata FROM audit_log WHERE action = ? ORDER BY id DESC LIMIT 1');
        $stmt->execute([$action]);
        $metadata = $stmt->fetchColumn();
        $decoded = is_string($metadata) ? json_decode($metadata, true) : null;

        return is_array($decoded) && is_string($decoded['outcome'] ?? null) ? $decoded['outcome'] : null;
    }

    private function lastReuseOutcome(): ?string
    {
        return $this->lastOutcome('auth.refresh_token_reuse_detected');
    }

    private function lastLostAnswerOutcome(): ?string
    {
        return $this->lastOutcome('auth.refresh_answer_lost');
    }
}
