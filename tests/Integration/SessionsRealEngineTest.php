<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SessionsApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Request;

/**
 * Real-engine (in-memory SQLite) tests for the interactive session registry
 * (WC-f-sessions-table). Drives the REAL AuthHandler (login/refresh) +
 * SessionService + SessionsApiHandler against the migration-built schema; the
 * same SQL runs on the postgres-integration CI job.
 *
 * Proves the lifecycle and the list/revoke contract:
 *   - login records ONE session row (family), exposed via GET /me/sessions;
 *   - refresh ROTATES that row in place (still one row, new current jtis);
 *   - revoking a session blacklists its current jtis so the live access token
 *     is rejected immediately;
 *   - "revoke all others" keeps the caller's current session and kills the rest;
 *   - list/revoke are ownership-scoped and require authentication.
 */
final class SessionsRealEngineTest extends TestCase
{
    private const SECRET = 'test-secret-key-for-sessions-table-padded-hs256-min-32-byte-key';

    private PDO $pdo;
    private JwtParser $jwtParser;

    protected function setUp(): void
    {
        $this->pdo = self::makeSqliteSchema();
        $this->jwtParser = new JwtParser(self::SECRET);
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
    }

    protected function tearDown(): void
    {
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
    }

    public function testLoginRecordsOneSessionExposedInTheList(): void
    {
        $this->seedProfile('a@example.com');
        [$access] = $this->login('a@example.com');

        $res = $this->sessionsHandler()->list($this->bearer('GET', '/api/me/sessions', $access));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $sessions = json_decode($res->getBody(), true)['sessions'];
        self::assertCount(1, $sessions);
        self::assertTrue($sessions[0]['current'], 'The caller\'s own session must be flagged current.');
    }

    public function testRefreshRotatesTheSameSessionRowInPlace(): void
    {
        $this->seedProfile('a@example.com');
        [, $refresh] = $this->login('a@example.com');

        $refreshRes = $this->authHandler()->handleRefresh(
            new Request('POST', '/api/auth/refresh', ['Authorization' => 'Bearer ' . $refresh, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(200, $refreshRes->getStatusCode(), $refreshRes->getBody());
        $newAccess = (string) json_decode($refreshRes->getBody(), true)['access_token'];

        // Still ONE session row (rotated in place, not a new family).
        self::assertSame(1, (int) $this->pdo->query('SELECT COUNT(*) FROM sessions')->fetchColumn());
        // And the rotated session is the caller's current one under the new token.
        $sessions = json_decode($this->sessionsHandler()->list($this->bearer('GET', '/api/me/sessions', $newAccess))->getBody(), true)['sessions'];
        self::assertCount(1, $sessions);
        self::assertTrue($sessions[0]['current']);
    }

    /** WHIT-905: a refresh retires the access token it replaces. */
    public function testRefreshRevokesTheAccessTokenItReplaces(): void
    {
        $this->seedProfile('a@example.com');
        [$oldAccess, $refresh] = $this->login('a@example.com');
        self::assertNotNull($this->validator()->validateAccessTokenFromBearer($oldAccess));

        $refreshRes = $this->authHandler()->handleRefresh(
            new Request('POST', '/api/auth/refresh', ['Authorization' => 'Bearer ' . $refresh, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(200, $refreshRes->getStatusCode(), $refreshRes->getBody());
        $newAccess = (string) json_decode($refreshRes->getBody(), true)['access_token'];

        self::assertNull($this->validator()->validateAccessTokenFromBearer($oldAccess), 'The replaced access token must stop working.');
        self::assertNotNull($this->validator()->validateAccessTokenFromBearer($newAccess), 'The new access token must work.');
    }

    /** WHIT-905: after a refresh, signing out leaves no access token alive. */
    public function testSigningOutAfterARefreshEndsEveryAccessToken(): void
    {
        $this->seedProfile('a@example.com');
        [$oldAccess, $refresh] = $this->login('a@example.com');
        $refreshRes = $this->authHandler()->handleRefresh(
            new Request('POST', '/api/auth/refresh', ['Authorization' => 'Bearer ' . $refresh, 'X-Auth-Mode' => 'token'])
        );
        $newAccess = (string) json_decode($refreshRes->getBody(), true)['access_token'];

        $logout = $this->authHandler()->handleLogout(
            new Request('POST', '/api/auth/logout', ['Authorization' => 'Bearer ' . $newAccess, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(200, $logout->getStatusCode());

        self::assertNull($this->validator()->validateAccessTokenFromBearer($oldAccess));
        self::assertNull($this->validator()->validateAccessTokenFromBearer($newAccess));
    }

    /**
     * #2264: signing out with only the access token (what a token-mode client
     * or a browser without its refresh cookie sends) ends the whole session:
     * the paired 7-day refresh token stops rotating and the row leaves the list.
     */
    public function testSigningOutWithOnlyTheAccessTokenEndsTheRefreshTokenToo(): void
    {
        $this->seedProfile('a@example.com');
        [$access, $refresh] = $this->login('a@example.com');

        $logout = $this->authHandler()->handleLogout(
            new Request('POST', '/api/auth/logout', ['Authorization' => 'Bearer ' . $access, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(200, $logout->getStatusCode());

        self::assertNull($this->validator()->validateRefreshTokenFromString($refresh), 'the paired refresh token is revoked');
        $refreshRes = $this->authHandler()->handleRefresh(
            new Request('POST', '/api/auth/refresh', ['Authorization' => 'Bearer ' . $refresh, 'X-Auth-Mode' => 'token'])
        );
        self::assertSame(401, $refreshRes->getStatusCode());
        $open = $this->pdo->query('SELECT COUNT(*) FROM sessions WHERE revoked_at IS NULL');
        self::assertNotFalse($open);
        self::assertSame(0, (int) $open->fetchColumn(), 'the session is no longer listed');
    }

    public function testRevokingASessionRejectsItsLiveAccessToken(): void
    {
        $this->seedProfile('a@example.com');
        [$access] = $this->login('a@example.com');
        self::assertNotNull($this->validator()->validateAccessTokenFromBearer($access), 'Valid before revoke.');

        $id = json_decode($this->sessionsHandler()->list($this->bearer('GET', '/api/me/sessions', $access))->getBody(), true)['sessions'][0]['id'];
        $revoke = $this->sessionsHandler()->revoke($this->bearer('DELETE', "/api/me/sessions/{$id}", $access), ['id' => (string) $id]);
        self::assertSame(204, $revoke->getStatusCode());

        // The live access token is now rejected (its jti was blacklisted).
        self::assertNull(
            $this->validator()->validateAccessTokenFromBearer($access),
            'Revoking a session must reject its live access token immediately.'
        );
    }

    public function testEndingOtherSessionsIsAudited(): void
    {
        // READINESS CO-8.
        $this->seedProfile('audited@example.com');
        [$accessA] = $this->login('audited@example.com');
        $this->login('audited@example.com');

        $handler = new SessionsApiHandler($this->validator(), new SessionService($this->pdo), new \Whity\Core\Audit\AuditLogger($this->pdo));
        self::assertSame(200, $handler->revokeOthers($this->bearer('DELETE', '/api/me/sessions', $accessA))->getStatusCode());

        $meta = $this->pdo->query("SELECT metadata FROM audit_log WHERE action = 'auth.session.revoked_others'")->fetchColumn();
        self::assertIsString($meta);
        self::assertSame(1, json_decode($meta, true)['revoked']);
    }

    public function testRevokeOthersKeepsCurrentAndKillsTheRest(): void
    {
        $this->seedProfile('a@example.com');
        [$accessA] = $this->login('a@example.com'); // session A
        [$accessB] = $this->login('a@example.com'); // session B (another browser)

        $stmt = $this->pdo->query('SELECT COUNT(*) FROM sessions');
        self::assertNotFalse($stmt);
        self::assertSame(2, (int) $stmt->fetchColumn());

        // From session A, revoke all OTHERS.
        $res = $this->sessionsHandler()->revokeOthers($this->bearer('DELETE', '/api/me/sessions', $accessA));
        self::assertSame(200, $res->getStatusCode());
        self::assertSame(1, json_decode($res->getBody(), true)['revoked']);

        // A survives; B is dead.
        self::assertNotNull($this->validator()->validateAccessTokenFromBearer($accessA), 'Current session must survive.');
        self::assertNull($this->validator()->validateAccessTokenFromBearer($accessB), 'Other sessions must be revoked.');
    }

    public function testRotateMatchesByAccessJtiNotOnlyRefreshJti(): void
    {
        // Regression (adversarial review): the re-mint flows (switch-tenant /
        // password-change / logout-others) authenticate with an ACCESS token, so
        // rotate() must match on access_jti — not only refresh_jti — or those
        // flows silently orphan the row and leave an unrevocable token family.
        $pid = $this->seedProfile('rot@example.com');
        $svc = new SessionService($this->pdo);
        $svc->start($pid, 1, 'ACCESS-1', 'REFRESH-1', '2099-01-01 00:00:00', 'UA', '1.1.1.1');

        self::assertTrue(
            $svc->rotate('ACCESS-1', 'ACCESS-2', 'REFRESH-2', '2099-01-01 00:00:00'),
            'rotate() must match by the current access jti.'
        );
        $rows = $svc->listForProfile($pid, 1, 'ACCESS-2');
        self::assertCount(1, $rows, 'rotation stays a single row (family).');
        self::assertTrue($rows[0]['current'], 'the row now carries the new access jti.');

        self::assertTrue(
            $svc->rotate('REFRESH-2', 'ACCESS-3', 'REFRESH-3', '2099-01-01 00:00:00'),
            'rotate() must also still match by the current refresh jti (the refresh flow).'
        );
    }

    /**
     * #2218: switching workspace moves the session row with it. It kept the
     * sign-in workspace, so in the new one the person's own session was not
     * listed and could not be revoked.
     */
    public function testSwitchingWorkspaceMovesTheSessionRow(): void
    {
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, created_at) VALUES (2, 'Tenant B', datetime('now'))");
        $pid = $this->seedProfile('switch@example.com');
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, 2, 2, 'active', datetime('now'))"
        )->execute([$pid]);
        $svc = new SessionService($this->pdo);
        $access = $this->jwtParser->create([
            'profile_id' => $pid, 'active_tenant_id' => 1, 'email' => 'switch@example.com', 'role' => 'user', 'token_epoch' => 0,
        ], 900, 'access');
        $claims = $this->jwtParser->parse($access);
        self::assertIsArray($claims);
        $svc->start($pid, 1, (string) $claims['jti'], 'REFRESH-SW', '2099-01-01 00:00:00', 'UA', '1.1.1.1');

        $res = $this->authHandler()->handleSwitchTenant(new Request(
            'POST',
            '/api/auth/switch-tenant',
            ['Authorization' => 'Bearer ' . $access, 'X-Auth-Mode' => 'token'],
            (string) json_encode(['tenant_id' => 2])
        ));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $newAccess = json_decode($res->getBody(), true)['access_token'] ?? null;
        self::assertIsString($newAccess);
        $newJti = $this->jwtParser->parse($newAccess)['jti'] ?? null;
        self::assertIsString($newJti);

        $inB = $svc->listForProfile($pid, 2, $newJti);
        self::assertCount(1, $inB, 'the session is listed in the workspace it now acts in');
        self::assertTrue($inB[0]['current']);
        self::assertSame([], $svc->listForProfile($pid, 1, null));
        self::assertTrue($svc->revokeById($inB[0]['id'], $pid, 2), 'and can be revoked there');
    }

    public function testEmailChangeRotatesTheSessionSoRevokeKillsTheNewToken(): void
    {
        // End-to-end proof of the rotate fix through a real re-mint flow
        // (handleUpdateMe presents the access token). Before the fix this
        // orphaned the row; now the row rotates and stays revocable.
        $this->seedProfile('a@example.com');
        [$access] = $this->login('a@example.com');

        $res = $this->authHandler()->handleUpdateMe(new Request(
            'PATCH',
            '/api/me',
            ['Authorization' => 'Bearer ' . $access, 'X-Auth-Mode' => 'token'],
            (string) json_encode(['email' => 'a2@example.com', 'current_password' => 'secret-123'])
        ));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $newAccess = (string) json_decode($res->getBody(), true)['access_token'];

        // Same family rotated (not orphaned): still one session, flagged current.
        $sessions = json_decode(
            $this->sessionsHandler()->list($this->bearer('GET', '/api/me/sessions', $newAccess))->getBody(),
            true
        )['sessions'];
        self::assertCount(1, $sessions);
        self::assertTrue($sessions[0]['current']);

        // Revoking it kills the NEW (live) token — proving the row tracks it.
        $id = $sessions[0]['id'];
        self::assertSame(
            204,
            $this->sessionsHandler()->revoke($this->bearer('DELETE', "/api/me/sessions/{$id}", $newAccess), ['id' => (string) $id])->getStatusCode()
        );
        self::assertNull(
            $this->validator()->validateAccessTokenFromBearer($newAccess),
            'Revoking the rotated session must kill the current token.'
        );
    }

    public function testListExposesAFriendlyDeviceLabelNotJustTheRawUserAgent(): void
    {
        // Regression: the Settings "Sessions & devices" page used to render the
        // raw User-Agent string verbatim ("very generic large strings" — user
        // complaint). SessionService::listForProfile computes a friendly
        // `device` label via DeviceLabel::fromUserAgent; this proves it reaches
        // callers of the API handler (SessionsSettings.tsx consumes it as the
        // primary display string).
        $pid = $this->seedProfile('ua@example.com');
        $svc = new SessionService($this->pdo);
        $svc->start(
            $pid,
            1,
            'ACCESS-UA',
            'REFRESH-UA',
            '2099-01-01 00:00:00',
            'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            '1.2.3.4'
        );

        // listForProfile() is what SessionsApiHandler::list() returns verbatim
        // as the API's `sessions` payload, so proving it here proves the API
        // contract SessionsSettings.tsx consumes.
        $sessions = $svc->listForProfile($pid, 1, null);

        self::assertCount(1, $sessions);
        self::assertSame('Chrome on Windows', $sessions[0]['device']);
        self::assertStringContainsString(
            'AppleWebKit',
            (string) $sessions[0]['user_agent'],
            'raw UA is still available (secondary/tooltip use), just not the primary label.'
        );
    }

    public function testSessionEndpointsRequireAuthentication(): void
    {
        self::assertSame(401, $this->sessionsHandler()->list(new Request('GET', '/api/me/sessions'))->getStatusCode());
        self::assertSame(401, $this->sessionsHandler()->revokeOthers(new Request('DELETE', '/api/me/sessions'))->getStatusCode());
        self::assertSame(
            401,
            $this->sessionsHandler()->revoke(new Request('DELETE', '/api/me/sessions/1'), ['id' => '1'])->getStatusCode()
        );
    }

    /** WHIT-1798: one thing may open after a sign-in, and a renewed session is the same sign-in. */
    public function testTheMomentAfterSignInIsTakenOnce(): void
    {
        $this->seedProfile('a@example.com');
        [$access, $refresh] = $this->login('a@example.com');

        self::assertTrue($this->turn($access, 'home'));
        self::assertFalse($this->turn($access, 'home'), 'A reload or another tab.');

        $refreshed = $this->authHandler()->handleRefresh(
            new Request('POST', '/api/auth/refresh', ['Authorization' => 'Bearer ' . $refresh, 'X-Auth-Mode' => 'token'])
        );
        $renewed = (string) json_decode($refreshed->getBody(), true)['access_token'];
        self::assertFalse($this->turn($renewed, 'home'), 'The same sign-in, renewed.');

        [$next] = $this->login('a@example.com');
        self::assertTrue($this->turn($next, 'home'), 'A new sign-in.');
    }

    public function testALinkSpendsTheMomentAfterSignIn(): void
    {
        $this->seedProfile('a@example.com');
        [$access] = $this->login('a@example.com');

        self::assertFalse($this->turn($access, 'elsewhere'));
        self::assertFalse($this->turn($access, 'home'));
    }

    public function testAnOldSignInHasNoMomentAfterIt(): void
    {
        $this->seedProfile('a@example.com');
        [$access] = $this->login('a@example.com');
        $this->pdo->prepare('UPDATE sessions SET created_at = ?')->execute([date('Y-m-d H:i:s', time() - 3600)]);

        self::assertFalse($this->turn($access, 'home'));
    }

    public function testTheMomentAfterSignInNeedsASessionAndAPlace(): void
    {
        $this->seedProfile('a@example.com');
        [$access] = $this->login('a@example.com');

        self::assertSame(401, $this->sessionsHandler()->afterSignIn(new Request('POST', '/api/me/after-sign-in'))->getStatusCode());
        self::assertSame(422, $this->sessionsHandler()->afterSignIn($this->bearer('POST', '/api/me/after-sign-in', $access, ['landed' => 'x']))->getStatusCode());
        self::assertTrue($this->turn($access, 'home'), 'A refused call spends nothing.');
    }

    private function turn(string $access, string $landed): bool
    {
        $res = $this->sessionsHandler()->afterSignIn($this->bearer('POST', '/api/me/after-sign-in', $access, ['landed' => $landed]));
        self::assertSame(200, $res->getStatusCode(), $res->getBody());

        return json_decode($res->getBody(), true)['data']['turn'] === true;
    }

    // ==================== helpers ====================

    /**
     * Log in (token mode) and return [accessToken, refreshToken].
     *
     * @return array{0: string, 1: string}
     */
    private function login(string $email, string $password = 'secret-123'): array
    {
        $res = $this->authHandler()->handle(new Request(
            'POST',
            '/api/login',
            ['X-Auth-Mode' => 'token'],
            (string) json_encode(['email' => $email, 'password' => $password])
        ));
        self::assertSame(200, $res->getStatusCode(), 'login failed: ' . $res->getBody());
        $body = json_decode($res->getBody(), true);
        self::assertIsArray($body);
        return [(string) $body['access_token'], (string) $body['refresh_token']];
    }

    private function authHandler(): AuthHandler
    {
        return new AuthHandler($this->pdo, $this->jwtParser, $this->validator());
    }

    private function validator(): TokenValidator
    {
        return new TokenValidator($this->jwtParser, $this->pdo);
    }

    private function sessionsHandler(): SessionsApiHandler
    {
        return new SessionsApiHandler($this->validator(), new SessionService($this->pdo));
    }

    /** @param array<string, mixed>|null $body */
    private function bearer(string $method, string $path, string $token, ?array $body = null): Request
    {
        return new Request($method, $path, ['Authorization' => 'Bearer ' . $token], $body !== null ? (string) json_encode($body) : '');
    }

    private function seedProfile(string $email, int $tenantId = 1, int $roleId = 2): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled,
                two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (?, ?, false, 0, 0, datetime('now'), datetime('now'))"
        );
        $stmt->execute([$email, password_hash('secret-123', PASSWORD_BCRYPT, ['cost' => 4])]);
        $profileId = (int) $this->pdo->lastInsertId();

        $this->pdo->prepare(
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES (?, ?, true, true, datetime('now'))"
        )->execute([$profileId, $email]);

        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at)
             VALUES (?, ?, ?, 'active', datetime('now'))"
        )->execute([$profileId, $tenantId, $roleId]);

        return $profileId;
    }

    private static function makeSqliteSchema(): PDO
    {
        $pdo = SchemaFromMigrations::make();
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, created_at) VALUES (1, 'Tenant A', datetime('now'))");
        $pdo->exec("INSERT OR IGNORE INTO roles (id, name) VALUES (1, 'admin'), (2, 'user')");
        return $pdo;
    }
}
