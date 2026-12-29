<?php

declare(strict_types=1);

namespace Tests\Auth;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\LoginThrottleService;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Request;
use Whity\Core\Store\ArraySharedStore;

/**
 * Real-engine tests for the WC-user-status login gate: a profile whose
 * `profiles.status` is 'inactive' must never authenticate, and the failure
 * must be INDISTINGUISHABLE from any other login failure (generic 401
 * "Invalid credentials") — a deactivation-specific error would be a
 * user-enumeration oracle (mirrors the unverified-email guard already in
 * {@see AuthHandler::handle()}).
 *
 * Drives the handler against a genuine SQL engine (in-memory SQLite by
 * default, or real PostgreSQL when PHPUNIT_PG_DSN is set) via
 * {@see SchemaFromMigrations}.
 */
final class AuthHandlerAccountStatusRealEngineTest extends TestCase
{
    private const PASSWORD = 'correct horse battery staple';

    private PDO $pdo;
    private JwtParser $jwtParser;
    private AuthHandler $authHandler;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (1, 'tenant-one')");

        $this->jwtParser = new JwtParser('test-secret-key-padded-for-hs256-min-32-byte-key');
        $this->authHandler = new AuthHandler($this->pdo, $this->jwtParser, null, null, null, new NullLogger(), new AuditLogger($this->pdo), new LoginThrottleService(new ArraySharedStore()));
    }

    public function testActiveProfileCanLogIn(): void
    {
        $this->seedProfile('active@example.com', 1, 'active');

        $response = $this->login('active@example.com');

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testInactiveProfileCannotLogInAndGetsGenericFailure(): void
    {
        $this->seedProfile('inactive@example.com', 1, 'inactive');

        $response = $this->login('inactive@example.com');

        $this->assertSame(401, $response->getStatusCode());
        $body = json_decode($response->getBody(), true);

        // Same generic wording as an unknown email / wrong password — a
        // deactivation-specific message would let an attacker enumerate
        // valid-but-deactivated accounts.
        $this->assertSame('Invalid credentials', $body['error'] ?? null);
    }

    /**
     * The inactive-account 401 must be textually IDENTICAL to the
     * wrong-password 401 for a known, active account — proving there is no
     * distinguishing message an attacker could use to tell "wrong password"
     * apart from "correct password, but the account is deactivated".
     */
    public function testInactiveProfileFailureMatchesWrongPasswordFailureVerbatim(): void
    {
        $this->seedProfile('inactive2@example.com', 1, 'inactive');
        $this->seedProfile('active2@example.com', 1, 'active');

        $inactiveResponse = $this->login('inactive2@example.com');
        $wrongPasswordResponse = $this->login('active2@example.com', 'totally-wrong-password');

        $this->assertSame(401, $inactiveResponse->getStatusCode());
        $this->assertSame(401, $wrongPasswordResponse->getStatusCode());

        $inactiveBody = json_decode($inactiveResponse->getBody(), true);
        $wrongPasswordBody = json_decode($wrongPasswordResponse->getBody(), true);

        $this->assertSame($wrongPasswordBody['error'] ?? null, $inactiveBody['error'] ?? null);
    }

    /**
     * WHIT-2106: somebody suspended everywhere hears it after the right password,
     * and only then. The first two stay word for word the same.
     */
    public function testAccessThatIsPausedIsSaidAfterTheRightPasswordOnly(): void
    {
        $lina = $this->seedProfile('lina@example.com', 1, 'active');
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$lina}");

        $paused = $this->login('lina@example.com');
        $this->assertSame([401, "Your access is paused. Ask your workspace's administrator.", ['reason' => 'access_paused']], $this->said($paused));
        $headers = array_change_key_case($paused->getHeaders());
        $this->assertSame('credentials', $headers['x-auth-refusal'] ?? null, 'the app shows it instead of trying again');
        $this->assertArrayNotHasKey('set-cookie', $headers);
        $this->assertSame(0, $this->howMany('SELECT COUNT(*) FROM sessions'), 'no session');

        $nobody = $this->login('nobody@example.com', 'wrong');
        $wrong = $this->login('lina@example.com', 'wrong');
        $this->assertSame([401, 'Invalid credentials', null], $this->said($wrong));
        $this->assertSame([$nobody->getBody(), $nobody->getHeaders()], [$wrong->getBody(), $wrong->getHeaders()], 'the wrong password says nothing');
        $this->assertSame(1, $this->howMany("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login.failure' AND CAST(metadata AS TEXT) LIKE '%access_paused%'"));
        $this->assertSame(0, $this->howMany("SELECT COUNT(*) FROM audit_log WHERE CAST(metadata AS TEXT) LIKE '%lina@%'"), 'the person is their id');
    }

    /** With a second step on, it isn't asked for: there is nothing behind it. */
    public function testNoSecondStepIsAskedForWhenAccessIsPaused(): void
    {
        $lina = $this->seedProfile('lina@example.com', 1, 'active');
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = 'x' WHERE id = {$lina}");
        $this->assertSame(202, $this->login('lina@example.com')->getStatusCode());

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$lina}");
        $this->assertSame([401, 'access_paused'], [$this->login('lina@example.com')->getStatusCode(), $this->said($this->login('lina@example.com'))[2]['reason'] ?? null]);
    }

    /** Every other way of having nowhere to go stays as quiet as a wrong password. */
    public function testNobodyElseWithoutAWorkspaceIsToldApart(): void
    {
        $changes = [
            'invited' => "UPDATE memberships SET status = 'invited' WHERE profile_id = %d",
            'turned-down' => "UPDATE memberships SET status = 'suspended', rejected_at = CURRENT_TIMESTAMP WHERE profile_id = %d",
            'left' => 'DELETE FROM memberships WHERE profile_id = %d',
            'switched-off' => "UPDATE memberships SET status = 'suspended' WHERE profile_id = %d",
            'unconfirmed' => "UPDATE memberships SET status = 'suspended' WHERE profile_id = %d",
        ];
        foreach ($changes as $who => $sql) {
            $id = $this->seedProfile($who . '@example.com', 1, $who === 'switched-off' ? 'inactive' : 'active');
            $this->pdo->exec(sprintf($sql, $id));
            if ($who === 'unconfirmed') {
                $this->pdo->exec("UPDATE profile_emails SET verified = FALSE WHERE profile_id = {$id}");
            }
            $this->assertSame([401, 'Invalid credentials', null], $this->said($this->login($who . '@example.com')), $who);
        }
    }

    public function testSuspendedInOneWorkspaceTheyComeInToTheOther(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (2, 'tenant-two')");
        $lina = $this->seedProfile('lina@example.com', 1, 'active');
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) SELECT profile_id, 2, role_id, 'suspended', created_at FROM memberships WHERE profile_id = {$lina}");

        $this->assertSame(200, $this->login('lina@example.com')->getStatusCode());
    }

    /** It counts as a wrong try: the right password neither gets more tries nor clears the ones before it. */
    public function testItCountsAsAWrongTry(): void
    {
        $lina = $this->seedProfile('lina@example.com', 1, 'active');
        $this->seedProfile('sara@example.com', 1, 'active');
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$lina}");

        $answers = [];
        for ($i = 0; $i < 11; $i++) {
            $answers['lina'][] = $this->login('lina@example.com', $i % 2 === 0 ? null : 'wrong')->getStatusCode();
            $answers['sara'][] = $this->login('sara@example.com', 'wrong')->getStatusCode();
        }

        $this->assertSame(array_merge(array_fill(0, 10, 401), [429]), $answers['lina']);
        $this->assertSame($answers['sara'], $answers['lina'], 'the same limits as for anybody');
    }

    /** The limit answers first, so guessing on never learns that the last guess was right. */
    public function testAfterTooManyWrongTriesTheRightPasswordSaysNothing(): void
    {
        $lina = $this->seedProfile('lina@example.com', 1, 'active');
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$lina}");
        for ($i = 0; $i < 10; $i++) {
            $this->assertSame(401, $this->login('lina@example.com', 'wrong')->getStatusCode());
        }

        $right = $this->login('lina@example.com');
        $this->assertSame(429, $right->getStatusCode());
        $this->assertStringNotContainsString('paused', $right->getBody());
        $this->assertSame($this->login('lina@example.com', 'wrong')->getBody(), $right->getBody());
    }

    /**
     * The sign-in page offers a new password after any 401 (WHIT-2094), so the
     * answer for an address with no account must be the very one a wrong
     * password gets: same status, body and headers.
     */
    public function testAnAddressWithoutAnAccountIsAnsweredLikeAWrongPassword(): void
    {
        $this->seedProfile('known@example.com', 1, 'active');

        $known = $this->login('known@example.com', 'totally-wrong-password');
        $unknown = $this->login('nobody@example.com', 'totally-wrong-password');

        $this->assertSame(401, $known->getStatusCode());
        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame($known->getBody(), $unknown->getBody());
        $this->assertSame($known->getHeaders(), $unknown->getHeaders());
    }

    // ==================== Helpers ====================

    /** @return array{0: int, 1: mixed, 2: mixed} */
    private function said(\Whity\Core\Response $answer): array
    {
        $body = json_decode($answer->getBody(), true);

        return [$answer->getStatusCode(), $body['error'] ?? null, $body['details'] ?? null];
    }

    private function howMany(string $sql): int
    {
        $rows = $this->pdo->query($sql);
        $this->assertNotFalse($rows);

        return (int) $rows->fetchColumn();
    }

    private function login(string $email, ?string $password = null): \Whity\Core\Response
    {
        $body = (string) json_encode(['email' => $email, 'password' => $password ?? self::PASSWORD]);
        $request = new Request('POST', '/api/login', [], $body);

        return $this->authHandler->handle($request);
    }

    private function seedProfile(string $email, int $tenantId, string $status): int
    {
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4]);

        $stmt = $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                 two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES (?, ?, false, 0, 0, ?, datetime('now'), datetime('now'))"
        );
        $stmt->execute([explode('@', $email)[0], $hash, $status]);
        $profileId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES (?, ?, true, true, datetime('now'))"
        )->execute([$profileId, $email]);

        $roleStmt = $this->pdo->query("SELECT id FROM roles WHERE name = 'user'");
        $this->assertNotFalse($roleStmt);
        $roleId = (int) $roleStmt->fetchColumn();

        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
             VALUES (?, ?, ?, 'active', datetime('now'))"
        )->execute([$profileId, $tenantId, $roleId]);

        return $profileId;
    }
}
