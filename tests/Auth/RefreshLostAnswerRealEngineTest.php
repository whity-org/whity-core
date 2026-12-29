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

    public function testWhatThePhoneClientDoesStaysSignedIn(): void
    {
        // The whity-mobile client: its answer is lost, it tries again at once
        // (409 keeps its token, "can't reach"), then again later.
        $t1 = $this->signIn();
        self::assertSame(200, $this->refresh($t1)['status']);   // answer lost
        self::assertSame(409, $this->refresh($t1)['status'], 'at once: two requests, try again');
        self::assertNull($this->sessionRow()['revoked_at']);
        $this->ageLastRotation(20);
        $later = $this->refresh($t1);
        self::assertSame(200, $later['status'], 'later: a lost answer, a new pair');
        $next = $this->refresh($later['refresh_token']);
        self::assertSame(200, $next['status'], 'and it carries on signed in');
        self::assertNull($this->sessionRow()['revoked_at']);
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
        $this->ageLastRotation(10);

        self::assertTrue($sessions->recoverLostAnswer($old, 'a-1', 'r-1', self::TENANT_ID, 0));
        self::assertFalse($sessions->recoverLostAnswer($old, 'a-2', 'r-2', self::TENANT_ID, 0), 'the racing request gets nothing');
        $row = $this->sessionRow();
        self::assertSame('r-1', $row['refresh_jti']);
        self::assertSame($old, $row['previous_refresh_jti']);
        self::assertTrue($this->isRevoked($successor));
    }

    public function testOnPostgresEightProcessesWithOneOldTokenAtOnceGiveExactlyOneLivePair(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs separate Postgres connections.');
        }
        $t1 = $this->signIn();
        $lost = $this->refresh($t1);
        self::assertSame(200, $lost['status']);
        $this->ageLastRotation(10);
        [$dsn, $user, $password, $schema] = $this->connectionParts();
        $script = __DIR__ . '/fixtures/recover-lost-answer-once.php';
        $procs = [];
        $pipes = [];
        for ($i = 0; $i < 8; $i++) {
            $procs[] = proc_open(
                [PHP_BINARY, $script, $dsn, $user, $password, $schema, $this->jti($t1), (string) $i, (string) self::TENANT_ID],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$i],
            );
        }
        $outcomes = [];
        foreach ($procs as $i => $proc) {
            $outcomes[] = trim((string) stream_get_contents($pipes[$i][1])) . trim((string) stream_get_contents($pipes[$i][2]));
            if (is_resource($proc)) {
                proc_close($proc);
            }
        }
        $all = implode(' | ', $outcomes);
        self::assertSame(1, count(array_filter($outcomes, static fn (string $o): bool => $o === 'recovered')), $all);
        self::assertSame(7, count(array_filter($outcomes, static fn (string $o): bool => $o === 'taken')), $all);

        $live = (string) $this->sessionRow()['refresh_jti'];
        self::assertStringStartsWith('race-refresh-', $live);
        self::assertSame(1, (int) $this->scalar('SELECT lost_answers FROM sessions'));
        self::assertTrue($this->isRevoked($this->jti($lost['refresh_token'])));
        self::assertFalse($this->isRevoked($live));
        // A line in CI's log, so a reader can see the race really ran there.
        fwrite(STDERR, "\n[WHIT-1981] 8 processes on PostgreSQL with one old token: 1 recovered, 7 taken.\n");
    }

    public function testATokenFromBeforeFamiliesKeepsItsSessionsFamily(): void
    {
        $t1 = LiveSession::forRefresh($this->pdo, $this->jwt, $this->jwt->create([
            'profile_id'       => self::PROFILE_ID,
            'active_tenant_id' => self::TENANT_ID,
            'email'            => 'ahmad@example.com',
            'role'             => 'admin',
            'token_epoch'      => 0,
        ], 604800, 'refresh'));
        $lost = $this->refresh($t1);
        $family = $this->claims($lost['refresh_token'])['fam'];
        $this->ageLastRotation(60);

        $back = $this->refresh($t1);
        self::assertSame(200, $back['status']);
        self::assertSame($family, $this->claims($back['refresh_token'])['fam']);
    }

    public function testARecoveryNeverMakesTheSessionLiveLonger(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->pdo->prepare('UPDATE sessions SET expires_at = ?')->execute([date('Y-m-d H:i:s', time() + 3600)]);
        $ends = (string) $this->sessionRow()['expires_at'];
        $this->ageLastRotation(60);

        $back = $this->refresh($t1);
        self::assertSame(200, $back['status']);
        self::assertSame($ends, (string) $this->sessionRow()['expires_at'], 'the session ends when it would have');
        self::assertLessThanOrEqual(strtotime($ends) + 5, (int) $this->claims($back['refresh_token'])['exp']);
        self::assertLessThanOrEqual(strtotime($ends) + 5, (int) $this->claims($back['access_token'])['exp']);
    }

    public function testAnExpiredOldTokenNeverRecovers(): void
    {
        $t1 = LiveSession::forRefresh($this->pdo, $this->jwt, $this->jwt->create([
            'profile_id'       => self::PROFILE_ID,
            'active_tenant_id' => self::TENANT_ID,
            'email'            => 'ahmad@example.com',
            'role'             => 'admin',
            'token_epoch'      => 0,
        ], 3, 'refresh'));
        $this->refresh($t1);
        $this->ageLastRotation(60);
        // The token's own end has passed, with the parser's leeway.
        \Firebase\JWT\JWT::$timestamp = time() + 3 + 120;
        try {
            self::assertSame(401, $this->refresh($t1)['status']);
        } finally {
            \Firebase\JWT\JWT::$timestamp = null;
        }
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testEveryRecoveryIsLoggedWithItsSessionAppAndTodaysCount(): void
    {
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->ageLastRotation(60);
        $got = $this->refresh($t1);                      // recovery 1
        $t3 = $this->refresh($got['refresh_token']);     // a normal refresh: in a row starts again
        $this->refresh($t3['refresh_token']);            // lost again
        $this->ageLastRotation(60);
        self::assertSame(200, $this->refresh($t3['refresh_token'])['status']);  // recovery 2

        $stmt = $this->pdo->query(
            "SELECT metadata, ip_address FROM audit_log WHERE action = 'auth.refresh_answer_lost' ORDER BY id"
        );
        self::assertNotFalse($stmt);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        self::assertCount(2, $rows);
        $last = json_decode((string) $rows[1]['metadata'], true);
        self::assertIsArray($last);
        self::assertSame(1, $last['in_a_row'], 'the normal refresh started the count again');
        self::assertSame(2, $last['today'], 'but the day shows both');
        self::assertSame((int) $this->sessionRow()['id'], $last['session']);
        self::assertArrayHasKey('app', $last);
    }

    public function testTheDaysCountReadsOnlyTheNewestEntriesAndSaysSoWhenItStopped(): void
    {
        // Many other phones of the workspace lost answers today (WHIT-2026).
        $insert = $this->pdo->prepare(
            "INSERT INTO audit_log (tenant_id, action, metadata, created_at) VALUES (?, 'auth.refresh_answer_lost', ?, ?)"
        );
        for ($i = 0; $i < AuthHandler::LOST_ANSWERS_SCANNED; $i++) {
            $insert->execute([self::TENANT_ID, json_encode(['outcome' => 'recovered', 'family' => 'another-phone-' . $i]), date('Y-m-d H:i:s')]);
        }
        $t1 = $this->signIn();
        $this->refresh($t1);
        $this->ageLastRotation(60);
        self::assertSame(200, $this->refresh($t1)['status']);

        $stmt = $this->pdo->query(
            "SELECT metadata FROM audit_log WHERE action = 'auth.refresh_answer_lost' ORDER BY id DESC LIMIT 1"
        );
        self::assertNotFalse($stmt);
        $last = json_decode((string) $stmt->fetchColumn(), true);
        self::assertIsArray($last);
        self::assertSame('recovered', $last['outcome']);
        self::assertSame(1, $last['today'], 'only this phone\'s own recoveries count');
        self::assertTrue($last['today_at_least'], 'the count stopped at the newest entries, and says so');
    }

    public function testTheDaysCountIsLeftOutWhenItCouldNotBeRead(): void
    {
        self::assertSame([], AuthHandler::todayFields(null), 'no number nobody counted');
        self::assertSame(['today' => 1], AuthHandler::todayFields(['count' => 0, 'capped' => false]));
        self::assertSame(['today' => 3, 'today_at_least' => true], AuthHandler::todayFields(['count' => 2, 'capped' => true]));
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
        $this->pdo->prepare('UPDATE sessions SET expires_at = ?')->execute([gmdate('Y-m-d H:i:s', time() - 60)]);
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

    public function testABrowsersReplacedTokenSentInTokenModeIsAReuseNotALostAnswer(): void
    {
        // The caller picks the mode, not the session: a cookie session's old
        // token sent in token mode must not recover (core audit, PR 3220).
        $t1 = $this->signIn();
        self::assertSame(200, $this->refreshWithCookie($t1));
        $this->ageLastRotation(60);
        self::assertSame(401, $this->refresh($t1)['status']);
        self::assertNotNull($this->sessionRow()['revoked_at'], 'the whole session ends, as before');
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testASessionBecomesAnAppsOnlyThroughItsLiveTokenInTokenMode(): void
    {
        $t1 = $this->signIn();
        self::assertFalse($this->isApp(), 'a session from a cookie sign-in is not an app\'s');
        $t2 = $this->refresh($t1);
        self::assertSame(200, $t2['status']);
        self::assertTrue($this->isApp(), 'renewed with its live token from the body');
    }

    public function testASignInInTokenModeStartsAnAppsSession(): void
    {
        $this->pdo->exec('DELETE FROM sessions');
        (new SessionService($this->pdo))->start(self::PROFILE_ID, self::TENANT_ID, 'a-app', 'r-app', gmdate('Y-m-d H:i:s', time() + 3600), 'app', '127.0.0.1', null, 0, true);
        self::assertTrue($this->isApp());
        $this->pdo->exec('DELETE FROM sessions');
        (new SessionService($this->pdo))->start(self::PROFILE_ID, self::TENANT_ID, 'a-web', 'r-web', gmdate('Y-m-d H:i:s', time() + 3600), 'web', '127.0.0.1');
        self::assertFalse($this->isApp());
    }

    public function testNotForASessionInAnotherWorkspaceThanItsToken(): void
    {
        $t1 = $this->signIn();
        self::assertSame(200, $this->refresh($t1)['status']);
        $this->ageLastRotation(60);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, created_at) VALUES (2, 'Example Florist', datetime('now'))");
        $this->pdo->prepare('UPDATE sessions SET tenant_id = ?')->execute([self::TENANT_ID + 1]);
        self::assertNotSame(200, $this->refresh($t1)['status']);
        self::assertNull($this->lastLostAnswerOutcome());
    }

    public function testIfRevokingTheUnusedPairFailsNothingChangesAndThePhoneCanTryAgain(): void
    {
        $t1 = $this->signIn();
        $lost = $this->refresh($t1);
        self::assertSame(200, $lost['status']);
        $this->ageLastRotation(60);
        $before = $this->sessionRow();
        // The failure is expected here, so its log line is read, not printed: Infection
        // stops the whole mutation run at the first byte on STDERR.
        $log = tempnam(sys_get_temp_dir(), 'whity-errorlog-');
        self::assertIsString($log);
        $previousLog = ini_set('error_log', $log);
        $this->pdo->exec('ALTER TABLE revoked_tokens RENAME TO revoked_tokens_away');
        try {
            self::assertSame(409, $this->refresh($t1)['status'], 'nothing could be finished: try again');
            self::assertStringContainsString('lost-answer recovery failed', (string) file_get_contents($log));
        } finally {
            $this->pdo->exec('ALTER TABLE revoked_tokens_away RENAME TO revoked_tokens');
            ini_set('error_log', $previousLog === false ? '' : $previousLog);
            @unlink($log);
        }
        $after = $this->sessionRow();
        self::assertSame($before['refresh_jti'], $after['refresh_jti'], 'the claim was rolled back');
        self::assertSame((int) $before['lost_answers'], (int) $after['lost_answers']);
        $again = $this->refresh($t1);
        self::assertSame(200, $again['status']);
        self::assertTrue($this->isRevoked($this->jti($lost['refresh_token'])));
        self::assertTrue($this->isRevoked($this->jti($lost['access_token'])));
    }

    private function isApp(): bool
    {
        return in_array($this->scalar('SELECT issued_to_app FROM sessions'), [true, 1, '1', 't', 'true'], true);
    }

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

    /** @return array{string, string, string, string} */
    private function connectionParts(): array
    {
        $base = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'));
        $db = (string) $this->scalar('SELECT current_database()');
        $schema = (string) $this->scalar('SELECT current_schema()');
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $db, $base) ?? $base;
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity');
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev');

        return [$dsn, $user, $password, $schema];
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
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
