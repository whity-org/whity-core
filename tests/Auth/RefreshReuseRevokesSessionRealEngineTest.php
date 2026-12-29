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
 * #2264 / #2191 (owner 2026-11-19: 30-second grace): a refresh token that was
 * already rotated away and comes back ends the whole session, unless it is the
 * token the last rotation replaced and that rotation was under 30 seconds ago
 * (two tabs racing), which gets a 409 asking the browser to retry.
 *
 * Before this, reuse was audited and nothing else: whoever held the newest
 * token of a stolen family kept the session for as long as they kept refreshing.
 */
final class RefreshReuseRevokesSessionRealEngineTest extends TestCase
{
    private const SECRET = 'test-secret-key-for-refresh-reuse-family-min-32-bytes';
    private const PROFILE_ID = 900_264;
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
             VALUES (?, 'Awss Haddad', 'x', false, 0, 0, datetime('now'), datetime('now'))"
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

    public function testEveryRefreshTokenOfASessionNamesItsFamily(): void
    {
        $first = $this->refresh($this->signIn());
        self::assertSame(200, $first['status']);
        $family = $this->claims($first['refresh_token'])['fam'] ?? null;
        self::assertIsString($family);
        self::assertSame($family, $this->sessionRow()['family']);

        $second = $this->refresh($first['refresh_token']);
        self::assertSame(200, $second['status']);
        self::assertSame($family, $this->claims($second['refresh_token'])['fam'] ?? null);
    }

    public function testAReuseWithinThirtySecondsOfItsRotationAsksTheBrowserToRetry(): void
    {
        $t1 = $this->signIn();
        $t2 = $this->refresh($t1);
        self::assertSame(200, $t2['status']);

        self::assertSame(409, $this->refresh($t1)['status'], 'the replaced token never works again, and the browser retries with the new one');
        self::assertSame('grace', $this->lastReuseOutcome());
        self::assertNull($this->sessionRow()['revoked_at'], 'the session carries on');

        self::assertSame(200, $this->refresh($t2['refresh_token'])['status'], 'the newest token still refreshes');
    }

    public function testALaterReuseRevokesTheWholeSession(): void
    {
        $t1 = $this->signIn();
        $t2 = $this->refresh($t1);
        self::assertSame(200, $t2['status']);
        $this->ageLastRotation(31);

        // From a browser: a phone's lost answer gets a new pair instead
        // (WHIT-1981, RefreshLostAnswerRealEngineTest).
        self::assertSame(401, $this->refreshWithCookie($t1));
        self::assertSame('revoked', $this->lastReuseOutcome());

        $row = $this->sessionRow();
        self::assertNotNull($row['revoked_at'], 'the session row is stamped');
        self::assertTrue($this->isRevoked((string) $this->claims($t2['access_token'])['jti']), 'the live access token dies now');
        self::assertSame(401, $this->refresh($t2['refresh_token'])['status'], 'the newest refresh token is dead too');
    }

    public function testFromAPhoneTheOldTokenAfterItsSuccessorRefreshedEndsEverything(): void
    {
        // Token mode keeps this rule (WHIT-1981 only covers a successor that
        // was never used).
        $t1 = $this->signIn(bin2hex(random_bytes(16)));
        $t2 = $this->refresh($t1);
        $t3 = $this->refresh($t2['refresh_token']);
        self::assertSame(200, $t3['status']);
        $this->ageLastRotation(31);

        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertNotNull($this->sessionRow()['revoked_at']);
        self::assertTrue($this->isRevoked((string) $this->claims($t3['access_token'])['jti']));
        self::assertSame(401, $this->refresh($t3['refresh_token'])['status']);
    }

    public function testFromAPhoneASecondUseOfTheOldTokenWithinThirtySecondsStillAsksToRetry(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        self::assertSame(409, $this->refresh($t1)['status'], 'two requests at once, not a lost answer');
        self::assertNull($this->sessionRow()['revoked_at']);
    }

    public function testAnOlderTokenFindsItsSessionByFamilyEvenRightAfterARotation(): void
    {
        $t1 = $this->signIn(bin2hex(random_bytes(16)));
        $t2 = $this->refresh($t1);
        $t3 = $this->refresh($t2['refresh_token']);
        self::assertSame(200, $t3['status']);

        // T1 is not the token the last rotation replaced, so the grace does
        // not cover it, however recent that rotation was.
        self::assertSame(409, $this->refresh($t2['refresh_token'])['status']);
        self::assertSame('grace', $this->lastReuseOutcome());
        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertNotNull($this->sessionRow()['revoked_at']);
        self::assertSame(401, $this->refresh($t3['refresh_token'])['status']);
    }

    public function testATokenFromBeforeFamiliesIsFoundAsThePreviousRefreshToken(): void
    {
        $t1 = $this->signIn();
        self::assertArrayNotHasKey('fam', $this->claims($t1), 'minted as before this change');
        $t2 = $this->refresh($t1);
        self::assertSame(200, $t2['status']);
        $this->ageLastRotation(60);

        self::assertSame(401, $this->refreshWithCookie($t1));
        self::assertSame('revoked', $this->lastReuseOutcome());
        self::assertSame(401, $this->refresh($t2['refresh_token'])['status']);
    }

    public function testOfTwoRotationsOfOneTokenOnlyTheFirstWins(): void
    {
        $t1 = $this->signIn();
        $jti = (string) $this->claims($t1)['jti'];
        $sessions = new SessionService($this->pdo);
        $expires = date('Y-m-d H:i:s', time() + 604800);

        self::assertTrue($sessions->rotate($jti, 'a-1', 'r-1', $expires, null, 'fam-x'));
        self::assertFalse($sessions->rotate($jti, 'a-2', 'r-2', $expires, null, 'fam-x'), 'the racing request gets nothing');
        $row = $this->sessionRow();
        self::assertSame('r-1', $row['refresh_jti']);
        self::assertSame($jti, $row['previous_refresh_jti']);
    }

    /** A refresh that is under way while the password changes does not outlive the change. */
    public function testARefreshDuringAPasswordChangeEndsWithIt(): void
    {
        $token = $this->signIn();
        $this->changePasswordAfterTheCheck();
        $during = $this->refresh($token);

        self::assertNull((new TokenValidator($this->jwt, $this->pdo))->validateAccessTokenFromBearer($during['access_token']));
        self::assertSame(401, $this->refresh($during['refresh_token'])['status']);
    }

    /** Switching workspace moves a listed session on; it is not a way to a new one. */
    public function testAnAccessTokenWithoutALiveSessionDoesNotSwitch(): void
    {
        $access = $this->refresh($this->signIn())['access_token'];
        $next = $this->switchTo($access);
        self::assertSame(200, $next['status']);
        self::assertSame(401, $this->switchTo($access)['status'], 'the session has moved on to the new token');

        $this->pdo->exec("UPDATE sessions SET revoked_at = datetime('now')");
        self::assertSame(401, $this->switchTo($next['access_token'])['status'], 'the session was ended');
    }

    /** A tab still holding the old token is answered 401, renews as it does for any page, and switches. */
    public function testASecondTabSwitchesRightAfterTheFirstRenewed(): void
    {
        $before = $this->refresh($this->signIn());
        $first = $this->refresh($before['refresh_token']);
        self::assertSame(200, $first['status']);

        self::assertSame(401, $this->switchTo($before['access_token'])['status'], 'the old token had ended before this change too');
        self::assertSame(409, $this->refresh($before['refresh_token'])['status'], 'the browser waits and reads the shared cookie again');
        self::assertSame(200, $this->switchTo($first['access_token'])['status']);
    }

    /** Leaving a workspace moves the session on with the state it was checked at. */
    public function testLeavingDuringAPasswordChangeEndsWithIt(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (77, 'Orbit', 'orbit-77')");
        (new \Whity\Core\Identity\MembershipRepository($this->pdo))->insert(self::PROFILE_ID, 77, 2);
        $_COOKIE['access_token'] = $this->refresh($this->signIn())['access_token'];
        try {
            $leaving = $this->auth->sessionWhenLeaving(new Request('POST', '/api/v1/workspaces/leave', []), self::TENANT_ID);
            self::assertTrue($leaving->isHere);
            $this->pdo->exec('UPDATE profiles SET token_epoch = token_epoch + 1');
            self::assertSame(77, $leaving->moveOn());
        } finally {
            unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
        }
        self::assertSame(0, (int) $this->sessionRow()['token_epoch'], 'the state from before the change');
    }

    public function testASwitchDuringAPasswordChangeEndsWithIt(): void
    {
        $access = $this->refresh($this->signIn())['access_token'];
        $this->changePasswordAfterTheCheck();
        $during = $this->switchTo($access);

        self::assertNull((new TokenValidator($this->jwt, $this->pdo))->validateAccessTokenFromBearer($during['access_token']));
    }

    public function testSignOutThenReuseChangesNothingFurther(): void
    {
        $t1 = $this->signIn();
        $t2 = $this->refresh($t1);
        $this->pdo->exec("UPDATE sessions SET revoked_at = datetime('now')");
        $this->ageLastRotation(60);

        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertSame('already_revoked', $this->lastReuseOutcome());
        self::assertFalse($this->isRevoked((string) $this->claims($t2['access_token'])['jti']));
    }

    /** @return array<string, array{?string}> */
    public static function families(): array
    {
        return ['today\'s token' => [bin2hex(random_bytes(16))], 'one from before families' => [null]];
    }

    /** WHIT-2131: the open browser of somebody who was suspended or signed out tries again. Nobody used its token before. */
    #[\PHPUnit\Framework\Attributes\DataProvider('families')]
    public function testTheTokenAClosedSessionStillHeldRaisesNoAlarm(?string $family): void
    {
        $token = $this->signIn($family);
        (new \Whity\Auth\SessionService($this->pdo))->revokeAllForProfile(self::PROFILE_ID);

        self::assertSame([401, 401], [$this->refreshWithCookie($token), $this->refreshWithCookie($token)]);
        self::assertNull($this->lastReuseOutcome());
        self::assertSame(['session_ended', 'session_ended'], $this->failures());
    }

    /** A password change retires the token first and writes the row next: a second tab in between ends nothing. */
    #[\PHPUnit\Framework\Attributes\DataProvider('families')]
    public function testALiveSessionsOwnTokenRetiredAMomentAgoEndsNothing(?string $family): void
    {
        $token = $this->signIn($family);
        $jti = (string) $this->claims($token)['jti'];
        $this->pdo->prepare('INSERT INTO revoked_tokens (jti, expires_at) VALUES (?, ?)')->execute([$jti, gmdate('Y-m-d H:i:s', time() + 3600)]);

        self::assertSame(401, $this->refreshWithCookie($token));
        self::assertNull($this->sessionRow()['revoked_at'], 'the session goes on');
        self::assertSame('unknown', $this->lastReuseOutcome());
    }

    /** Its second tab, a moment behind the first, is no thief either. */
    public function testASecondTabOfAClosedSessionRaisesNoAlarm(): void
    {
        $t1 = $this->signIn(bin2hex(random_bytes(16)));
        self::assertSame(200, $this->refresh($t1)['status']);
        (new \Whity\Auth\SessionService($this->pdo))->revokeAllForProfile(self::PROFILE_ID);

        self::assertSame(401, $this->refreshWithCookie($t1));
        self::assertNull($this->lastReuseOutcome());
        self::assertSame(['session_ended'], $this->failures());
    }

    /** A token that really was used before still does, whether the session is closed or not. */
    public function testAUsedTokenStillRaisesTheAlarmAfterTheSessionWasClosed(): void
    {
        $t1 = $this->signIn(bin2hex(random_bytes(16)));
        $t2 = $this->refresh($t1);
        self::assertSame(200, $t2['status']);
        self::assertSame(200, $this->refresh($t2['refresh_token'])['status']);
        (new \Whity\Auth\SessionService($this->pdo))->revokeAllForProfile(self::PROFILE_ID);

        self::assertSame(401, $this->refreshWithCookie($t1), 'used two renewals ago, so the 30 seconds do not count');
        self::assertSame('already_revoked', $this->lastReuseOutcome());
        self::assertSame([], $this->failures());
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /** @return list<string> why sessions could not go on, oldest first */
    private function failures(): array
    {
        $stmt = $this->pdo->query("SELECT metadata FROM audit_log WHERE action = 'auth.refresh.failure' ORDER BY id");
        self::assertNotFalse($stmt);

        return array_values(array_map(static fn (mixed $m): string => (string) (json_decode((string) $m, true)['reason'] ?? ''), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** A sign-in; with $family, as one made after this change records it. */
    private function signIn(?string $family = null): string
    {
        $claims = [
            'profile_id'       => self::PROFILE_ID,
            'active_tenant_id' => self::TENANT_ID,
            'email'            => 'awss@example.com',
            'role'             => 'admin',
            'token_epoch'      => 0,
        ];
        if ($family !== null) {
            $claims['fam'] = $family;
        }
        $token = LiveSession::forRefresh($this->pdo, $this->jwt, $this->jwt->create($claims, 604800, 'refresh'));
        if ($family !== null) {
            $this->pdo->prepare('UPDATE sessions SET family = ?')->execute([$family]);
        }

        return $token;
    }

    /** The password changes right after a token was found good, as a request beside this one would do it. */
    private function changePasswordAfterTheCheck(): void
    {
        $validator = new class ($this->jwt, $this->pdo) extends TokenValidator {
            public function __construct(JwtParser $jwt, private readonly PDO $pdo)
            {
                parent::__construct($jwt, $pdo);
            }

            public function validateRefreshTokenFromString(string $token): ?array
            {
                return $this->change(parent::validateRefreshTokenFromString($token));
            }

            public function validateAccessTokenFromBearer(string $token): ?array
            {
                return $this->change(parent::validateAccessTokenFromBearer($token));
            }

            /**
             * @param array<string, mixed>|null $claims
             * @return array<string, mixed>|null
             */
            private function change(?array $claims): ?array
            {
                $this->pdo->exec('UPDATE profiles SET token_epoch = token_epoch + 1');

                return $claims;
            }
        };
        $this->auth = new AuthHandler($this->pdo, $this->jwt, $validator);
    }

    /** @return array{status: int, access_token: string, refresh_token: string} */
    private function switchTo(string $accessToken): array
    {
        return self::tokens($this->auth->handleSwitchTenant(new Request(
            'POST',
            '/api/v1/auth/switch-tenant',
            ['X-Auth-Mode' => 'token', 'Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . $accessToken],
            (string) json_encode(['tenant_id' => self::TENANT_ID])
        )));
    }

    /** @return array{status: int, access_token: string, refresh_token: string} */
    private function refresh(string $refreshToken): array
    {
        return self::tokens($this->auth->handleRefresh(new Request(
            'POST',
            '/api/v1/auth/refresh',
            ['X-Auth-Mode' => 'token', 'Content-Type' => 'application/json'],
            (string) json_encode(['refresh_token' => $refreshToken])
        )));
    }

    /** @return array{status: int, access_token: string, refresh_token: string} */
    private static function tokens(\Whity\Core\Response $response): array
    {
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

    private function lastReuseOutcome(): ?string
    {
        $stmt = $this->pdo->query(
            "SELECT metadata FROM audit_log WHERE action = 'auth.refresh_token_reuse_detected' ORDER BY id DESC LIMIT 1"
        );
        self::assertNotFalse($stmt);
        $metadata = $stmt->fetchColumn();
        $decoded = is_string($metadata) ? json_decode($metadata, true) : null;

        return is_array($decoded) && is_string($decoded['outcome'] ?? null) ? $decoded['outcome'] : null;
    }
}
