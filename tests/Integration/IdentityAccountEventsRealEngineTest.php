<?php

declare(strict_types=1);

namespace Tests\Integration;

use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\SessionService;
use Whity\Auth\SignedOutBefore;
use Whity\Auth\TokenValidator;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\AccountEventsHandler;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Mcp\Auth\OAuth\IssuerJwtVerifier;
use Whity\Mcp\Auth\OAuth\ProtectedResource;
use Whity\Sdk\Hooks\Events;

/**
 * POST /api/v1/identity/account-events (WHIT-1635): Whity ID pushes a signed
 * event when a person closes, reopens or deletes their account. Against the
 * migration-built schema and a real RSA key, so sign -> discover -> JWKS ->
 * verify -> link -> apply runs for real.
 */
final class IdentityAccountEventsRealEngineTest extends TestCase
{
    private const ISSUER   = 'https://auth.whity.test';
    private const APP_URL  = 'https://app.whity.test';
    private const AUDIENCE = 'https://app.whity.test/api/v1/identity/account-events';
    private const KID      = 'key-1';

    private PDO $pdo;
    private HookManager $hooks;
    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $fired = [];
    private string $privatePem;
    /** @var array<string, mixed> */
    private array $jwks;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->hooks = new HookManager();
        foreach ([Events::IDENTITY_ACCOUNT_CLOSED, Events::IDENTITY_ACCOUNT_DELETED, Events::WORKSPACE_OWNER_ADDED, Events::WORKSPACE_OWNER_REMOVED] as $name) {
            $this->hooks->listen($name, function (array $payload) use ($name): void {
                $this->fired[] = [$name, $payload];
            });
        }

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key);
        openssl_pkey_export($key, $pem);
        $this->privatePem = $pem;
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);
        $this->jwks = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => self::KID,
            'n' => self::b64url($details['rsa']['n']), 'e' => self::b64url($details['rsa']['e']),
        ]]];
    }

    public function testClosingEndsEverySessionAndTokenOfThatPersonOnly(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $amro = $this->linkedProfile('sub-amro');
        $this->session($rania, 'r1');
        $this->session($rania, 'r2');
        $this->session($amro, 'a1');
        $epoch = $this->epoch($rania);

        $response = $this->call($this->event('account.closed', 'sub-rania', ['deletes_on' => '2027-01-17']));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame(0, $this->liveSessions($rania));
        self::assertSame($epoch + 1, $this->epoch($rania), 'every access token she holds is refused from now');
        self::assertSame(1, $this->liveSessions($amro), 'nobody else is signed out');
        self::assertTrue($this->linked('sub-rania'), 'closing keeps the link: the account may be reopened');
        self::assertSame(1, $this->memberships($rania), 'memberships stay');
    }

    public function testClosingTellsPluginsWithTheirWorkspaces(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $this->member($rania, 5);

        $this->call($this->event('account.closed', 'sub-rania'));

        self::assertSame([[Events::IDENTITY_ACCOUNT_CLOSED, ['profile_id' => $rania, 'tenant_ids' => [3, 5]]]], $this->fired);
    }

    public function testDeletingAnonymisesTheProfileAndKeepsItsMemberships(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $amro = $this->linkedProfile('sub-amro');
        $this->pdo->prepare("UPDATE profiles SET phone = '+15550100', phone_source = 'whity_id' WHERE id = ?")->execute([$rania]);
        $this->pdo->prepare('UPDATE memberships SET contact_email = ? WHERE profile_id = ?')->execute(['awss@example.com', $rania]);
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')
            ->execute([$rania, 'awss@example.com']);
        $this->pdo->prepare('INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES (?, ?, true, true, NOW())')
            ->execute([$amro, 'amro@example.com']);
        $this->session($rania, 'r1');
        $epoch = $this->epoch($rania);

        self::assertSame(202, $this->call($this->event('account.deleted', 'sub-rania'))->getStatusCode());

        self::assertFalse($this->linked('sub-rania'), 'a new Whity ID with the same address is a new person');
        self::assertSame(1, $this->memberships($rania), 'memberships stay until they leave');
        $row = $this->pdo->prepare('SELECT display_name, phone, phone_source, status FROM profiles WHERE id = ?');
        $row->execute([$rania]);
        self::assertSame(
            ['display_name' => 'Deleted person', 'phone' => null, 'phone_source' => null, 'status' => 'inactive'],
            $row->fetch(PDO::FETCH_ASSOC),
        );
        self::assertSame($epoch + 1, $this->epoch($rania));
        self::assertSame(0, $this->liveSessions($rania));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM profile_emails WHERE profile_id = ?', $rania));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM memberships WHERE profile_id = ? AND contact_email IS NOT NULL', $rania));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM profile_emails WHERE profile_id = ?', $amro), 'nobody else changes');
        self::assertSame([[Events::IDENTITY_ACCOUNT_DELETED, ['profile_id' => $rania, 'tenant_ids' => [3]]]], $this->fired);
    }

    public function testDeletingTheOnlyOwnerPromotesTheLongestServingAdmin(): void
    {
        $owner = $this->linkedProfile('sub-owner');
        $this->makeAdmin($owner, 3, '2026-01-01 09:00:00');
        $older = $this->profile('Ahmad Khalil');
        $newer = $this->profile('Ibrahim Mansour');
        $this->member($newer, 3, 'admin', '2026-03-01 09:00:00');
        $this->member($older, 3, 'admin', '2026-02-01 09:00:00');
        $this->owns($owner, 3);
        $this->pdo->prepare(
            "INSERT INTO workspace_ownership_offers (tenant_id, kind, from_profile_id, to_profile_id, leave_after, status, expires_at, created_at)
             VALUES (3, 'transfer', ?, ?, false, 'open', ?, NOW())"
        )->execute([$owner, $newer, date('Y-m-d H:i:s', time() + 86400)]);

        $this->call($this->event('account.deleted', 'sub-owner'));

        self::assertSame([$older], $this->owners(3));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM workspace_ownership_offers WHERE from_profile_id = ? AND status = 'open'", $owner));
        self::assertContains([Events::WORKSPACE_OWNER_ADDED, ['tenant_id' => 3, 'profile_id' => $older, 'added_by' => null, 'offer_id' => null]], $this->fired);
        self::assertContains([Events::WORKSPACE_OWNER_REMOVED, ['tenant_id' => 3, 'profile_id' => $owner, 'removed_by' => null, 'via' => 'account_deleted']], $this->fired);
    }

    public function testDeletingACoOwnerLeavesTheOtherOwners(): void
    {
        $owner = $this->linkedProfile('sub-owner');
        $other = $this->profile('Emad Nasser');
        $admin = $this->profile('Ahmad Khalil');
        $this->member($other, 3, 'admin', '2026-05-01 09:00:00');
        $this->member($admin, 3, 'admin', '2025-01-01 09:00:00');
        $this->owns($owner, 3);
        $this->owns($other, 3);

        $this->call($this->event('account.deleted', 'sub-owner'));

        self::assertSame([$other], $this->owners(3), 'no one is promoted while another owner is left');
    }

    public function testWithNoAdminTheWorkspaceWaitsForTheOperator(): void
    {
        $owner = $this->linkedProfile('sub-owner');
        $staff = $this->profile('Ahmad Khalil');
        $this->member($staff, 3);
        $this->owns($owner, 3);

        $this->call($this->event('account.deleted', 'sub-owner'));

        self::assertSame([$owner], $this->owners(3), 'never a workspace with no owner row');
        self::assertFalse($this->linked('sub-owner'));
    }

    public function testReopeningChangesNothing(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $this->session($rania, 'r1');

        self::assertSame(202, $this->call($this->event('account.reopened', 'sub-rania'))->getStatusCode());

        self::assertSame(1, $this->liveSessions($rania));
        self::assertTrue($this->linked('sub-rania'));
    }

    public function testTheSameEventTwiceIsAppliedOnce(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $epoch = $this->epoch($rania);
        $jti = 'evt-' . bin2hex(random_bytes(6));

        self::assertSame(202, $this->call($this->event('account.closed', 'sub-rania', [], ['jti' => $jti]))->getStatusCode());
        // A retry of the same event, signed afresh.
        self::assertSame(202, $this->call($this->event('account.closed', 'sub-rania', [], ['jti' => $jti, 'iat' => time() + 1]))->getStatusCode());

        self::assertSame($epoch + 1, $this->epoch($rania));
    }

    public function testAPasswordChangeEndsWhatBeganBeforeItInEveryWorkspace(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $this->member($rania, 5);
        $amro = $this->linkedProfile('sub-amro');
        $this->session($rania, 'old', 3, 600);
        $this->session($rania, 'other-workspace', 5, 600);
        $this->session($rania, 'new', 3, 10);
        $this->session($amro, 'amro', 3, 600);
        $this->device($rania, 'old-device', 600);
        // Made by the old session after the change, before the event came.
        $this->device($rania, 'gap-device', 20);
        $this->mcpToken($rania, 'old-ai', 600);
        $this->mcpToken($rania, 'gap-ai', 20);
        $this->device($amro, 'amro-device', 600);
        $this->mcpToken($amro, 'amro-ai', 600);
        $epoch = $this->epoch($rania);

        // Late: she has signed in again since.
        self::assertSame(202, $this->call($this->ended('sub-rania', time() - 60))->getStatusCode());

        self::assertSame(['new-refresh'], $this->liveRefreshes($rania), 'the newer sign-in stays');
        self::assertSame(1, $this->liveSessions($amro), 'nobody else is signed out');
        self::assertSame(
            ['gap-ai', 'gap-device', 'old-access', 'old-ai', 'old-device', 'old-refresh', 'other-workspace-access', 'other-workspace-refresh'],
            $this->revoked(),
            'access tokens too, at once',
        );
        self::assertSame($epoch, $this->epoch($rania), 'a new epoch would end the newer sign-in');
        self::assertSame(2, $this->memberships($rania));
        self::assertTrue($this->linked('sub-rania'));
        self::assertSame([], $this->fired, 'the account is not closed: plugins hear nothing');
    }

    public function testATokenFromBeforeThePasswordChangeIsRefusedAndANewerOneIsNot(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $moment = time() - 60;
        $this->call($this->ended('sub-rania', $moment));
        $live = fn (int $iat): bool => (new TokenValidator(new JwtParser(str_repeat('s', 32)), $this->pdo))->isAccessTokenLive(
            ['jti' => 'j' . $iat, 'profile_id' => $rania, 'active_tenant_id' => 3, 'token_epoch' => 0, 'iat' => $iat],
        );

        self::assertFalse($live($moment - 100));
        self::assertFalse($live($moment), 'the same second counts as before');
        self::assertTrue($live($moment + 1));
    }

    public function testTheSamePasswordChangeTwiceIsAppliedOnce(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $token = fn (): string => $this->event('sessions.ended', 'sub-rania', [], ['jti' => 'evt-same', 'toe' => time() - 60]);
        self::assertSame(202, $this->call($token())->getStatusCode());
        $this->session($rania, 'new', 3, 10);

        self::assertSame(202, $this->call($token())->getStatusCode());

        self::assertSame(1, $this->liveSessions($rania));

    }

    public function testAnOlderPasswordChangeArrivingLastDoesNotMoveTheMomentBack(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $moment = time() - 60;
        $this->call($this->ended('sub-rania', $moment));
        self::assertSame(202, $this->call($this->ended('sub-rania', $moment - 3600))->getStatusCode());

        self::assertSame($moment, $this->rows('SELECT signed_out_before FROM profiles WHERE id = ?', $rania));
    }

    public function testAnOlderPasswordChangeArrivingLastLeavesWhatWasMadeSince(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $moment = time() - 60;
        $this->call($this->ended('sub-rania', $moment));
        $this->device($rania, 'paired-again', 0);

        self::assertSame(202, $this->call($this->ended('sub-rania', $moment - 3600))->getStatusCode());

        self::assertSame([], $this->revoked());
    }

    /** Whity ID's clock four minutes ahead: every time in the event is, not only its moment. */
    public function testAnEventFromAClockAheadIsAccepted(): void
    {
        $ahead = time() + 240;
        $claims = ['iat' => $ahead, 'exp' => $ahead + 300, 'toe' => $ahead];
        foreach (['account.closed', 'sessions.ended'] as $i => $name) {
            $person = $this->linkedProfile('sub-' . $i);
            $this->session($person, 'old' . $i, 3, 600);

            self::assertSame(202, $this->call($this->event($name, 'sub-' . $i, [], $claims))->getStatusCode(), $name);

            self::assertSame(0, $this->liveSessions($person), $name);
        }
        // What Whity ID made counts by its clock, what was made here by ours.
        self::assertLessThanOrEqual(time(), $this->rows('SELECT signed_out_before FROM profiles WHERE id = ?', $person));
        self::assertSame($ahead, $this->rows('SELECT signed_out_before_issuer FROM profiles WHERE id = ?', $person));
        self::assertTrue(SignedOutBefore::refusesIssuers($this->pdo, $person, $ahead - 5));
        self::assertFalse(SignedOutBefore::refusesIssuers($this->pdo, $person, $ahead + 1));
        self::assertFalse(SignedOutBefore::refuses($this->pdo, $person, time() + 1));
    }

    public function testAClockFurtherAheadIsRefusedAndNothingElseGetsTheRoom(): void
    {
        $this->linkedProfile('sub-rania');
        $far = time() + 400;
        $this->assertRefused($this->call($this->event('account.closed', 'sub-rania', [], ['iat' => $far, 'exp' => $far + 300])), 'authentication_failed');

        $near = time() + 240;
        $token = $this->event('account.closed', 'sub-rania', [], ['iat' => $near, 'exp' => $near + 300]);
        $shared = new IssuerJwtVerifier(self::ISSUER, $this->http(), $this->jwksProvider());
        self::assertNull($shared->verify($token, self::AUDIENCE), 'every other place keeps its 30 seconds');
    }

    public function testAPasswordChangeOfAnUnknownPersonGetsTheSameAnswer(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $this->session($rania, 'old', 3, 600);

        $response = $this->call($this->ended('sub-stranger', time()));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', $response->getBody());
        self::assertSame(1, $this->liveSessions($rania));
    }

    public function testAPasswordChangeSignedWithAnotherKeyOrWithoutAGoodMomentIsRefused(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $this->session($rania, 'old', 3, 600);
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($other);
        openssl_pkey_export($other, $otherPem);

        $this->assertRefused($this->call($this->event('sessions.ended', 'sub-rania', [], [], [], $otherPem)), 'authentication_failed');
        foreach (['none' => null, 'text' => (string) time(), 'zero' => 0, 'an hour ahead' => time() + 3600] as $why => $toe) {
            $this->assertRefused($this->call($this->event('sessions.ended', 'sub-rania', [], ['toe' => $toe])), 'invalid_request', $why);
        }

        self::assertSame(1, $this->liveSessions($rania));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM profiles WHERE id = ? AND signed_out_before IS NOT NULL', $rania));
    }

    public function testAMomentSlightlyAheadIsTakenAsNow(): void
    {
        $rania = $this->linkedProfile('sub-rania');

        self::assertSame(202, $this->call($this->ended('sub-rania', time() + 120))->getStatusCode());

        self::assertLessThanOrEqual(time(), $this->rows('SELECT signed_out_before FROM profiles WHERE id = ?', $rania));
    }

    public function testTheMomentIsRightWhenTheDatabaseIsNotOnUtc(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('SQLite knows only UTC.');
        }
        foreach (['Asia/Amman', 'America/New_York'] as $i => $zone) {
            $this->pdo->exec("SET TIME ZONE '" . $zone . "'");
            $person = $this->linkedProfile('sub-' . $i);
            $this->session($person, 'old' . $i, 3, 600);
            $this->session($person, 'new' . $i, 3, 10);

            $this->call($this->ended('sub-' . $i, time() - 60));

            self::assertSame(['new' . $i . '-refresh'], $this->liveRefreshes($person), $zone);
        }
    }

    public function testARefreshAtTheSameMomentCannotSlipThrough(): void
    {
        $dsn = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? (getenv('PHPUNIT_PG_DSN') ?: ''));
        if ($dsn === '') {
            self::markTestSkipped('Needs PostgreSQL: two connections that write at the same time.');
        }
        $rania = $this->linkedProfile('sub-rania');
        $this->session($rania, 'old', 3, 600);
        $place = $this->pdo->query('SELECT current_database() AS db, current_schema() AS schema');
        self::assertNotFalse($place);
        $at = $place->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($at);
        // The phone renews in a process of its own, and commits only while the event is waiting for it.
        $phone = proc_open(
            [PHP_BINARY, '-r', <<<'PHP'
                [, $dsn, $user, $password, $schema] = $argv;
                $db = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
                $db->exec('SET search_path TO "' . $schema . '", public');
                $db->beginTransaction();
                $db->exec("UPDATE sessions SET access_jti = 'renewed-access', refresh_jti = 'renewed-refresh' WHERE refresh_jti = 'old-refresh'");
                echo "renewed\n";
                for ($i = 0; $i < 100; $i++) {
                    usleep(100_000);
                    if ((int) $db->query('SELECT COUNT(*) FROM pg_locks WHERE NOT granted')->fetchColumn() > 0) {
                        break;
                    }
                }
                $db->commit();
                PHP,
                (string) preg_replace('/dbname=[^;]*/', 'dbname=' . $at['db'], $dsn),
                (string) ($_ENV['PHPUNIT_PG_USER'] ?? (getenv('PHPUNIT_PG_USER') ?: 'whity')),
                (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? (getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev')),
                (string) $at['schema'],
            ],
            [1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($phone);
        self::assertSame("renewed\n", fgets($pipes[1]));

        self::assertSame(202, $this->call($this->ended('sub-rania', time() - 60))->getStatusCode());
        fclose($pipes[1]);
        self::assertSame(0, proc_close($phone));

        self::assertSame(0, $this->liveSessions($rania));
        self::assertSame(['renewed-access', 'renewed-refresh'], $this->revoked(), 'the tokens it was just handed');

        // The other order: ended first, then the phone renews.
        self::assertFalse((new SessionService($this->pdo))->rotate('renewed-refresh', 'again-access', 'again-refresh', date('Y-m-d H:i:s', time() + 86400)));
    }

    public function testASubjectNobodyIsLinkedToGetsTheSameAnswer(): void
    {
        $response = $this->call($this->event('account.closed', 'sub-stranger'));

        self::assertSame(202, $response->getStatusCode());
        self::assertSame('', $response->getBody());
    }

    public function testAnAccessTokenCannotBeReplayedAsAnEvent(): void
    {
        $this->linkedProfile('sub-rania');

        $this->assertRefused($this->call($this->event('account.closed', 'sub-rania', [], [], ['typ' => 'at+jwt'])), 'authentication_failed');
    }

    public function testAnotherAudienceIssuerKeyOrClientIsRefused(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $epoch = $this->epoch($rania);
        $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($other);
        openssl_pkey_export($other, $otherPem);

        foreach ([
            'another core'     => $this->event('account.closed', 'sub-rania', [], ['aud' => 'https://other.whity.test/api/v1/identity/account-events']),
            'the whole API'    => $this->event('account.closed', 'sub-rania', [], ['aud' => self::APP_URL . '/api/v1']),
            'another issuer'   => $this->event('account.closed', 'sub-rania', [], ['iss' => 'https://evil.test']),
            'another key'      => $this->event('account.closed', 'sub-rania', [], [], [], $otherPem),
            'another client'   => $this->event('account.closed', 'sub-rania', [], ['client_id' => 'whity-pay']),
            'no client'        => $this->event('account.closed', 'sub-rania', [], ['client_id' => null]),
            'too long-lived'   => $this->event('account.closed', 'sub-rania', [], ['exp' => time() + 3600]),
            'expired'          => $this->event('account.closed', 'sub-rania', [], ['iat' => time() - 900, 'exp' => time() - 600]),
        ] as $why => $token) {
            $this->assertRefused($this->call($token), 'authentication_failed', $why);
        }

        self::assertSame($epoch, $this->epoch($rania));
    }

    public function testAMalformedEventIsRefused(): void
    {
        $this->linkedProfile('sub-rania');

        foreach ([
            'an unknown event'        => $this->event('account.renamed', 'sub-rania'),
            'another issuer\'s event' => $this->event('account.closed', 'sub-rania', [], ['events' => ['https://evil.test/events/account.closed' => new \stdClass()]]),
            'two events'              => $this->event('account.closed', 'sub-rania', [], ['events' => [
                self::ISSUER . '/events/account.closed' => new \stdClass(), self::ISSUER . '/events/account.deleted' => new \stdClass(),
            ]]),
            'no sub'                  => $this->event('account.closed', 'sub-rania', [], ['sub' => null]),
            'no jti'                  => $this->event('account.closed', 'sub-rania', [], ['jti' => null]),
        ] as $why => $token) {
            $this->assertRefused($this->call($token), 'invalid_request', $why);
        }
        self::assertTrue($this->linked('sub-rania'));
    }

    public function testNoBodyAndNoIssuer(): void
    {
        $this->assertRefused($this->call(''), 'authentication_failed');

        $off = AccountEventsHandler::fromEnv(
            new ProtectedResource(null, self::APP_URL . '/mcp'),
            self::APP_URL,
            $this->http(),
            $this->jwksProvider(),
            $this->pdo,
        );
        self::assertSame(404, $off->receive($this->request($this->event('account.closed', 'sub-rania')))->getStatusCode());
    }

    public function testFromEnvBuildsTheAudienceFromAppUrl(): void
    {
        $this->linkedProfile('sub-rania');
        $handler = AccountEventsHandler::fromEnv(
            new ProtectedResource(self::ISSUER, self::APP_URL . '/mcp'),
            self::APP_URL . '/',
            $this->http(),
            $this->jwksProvider(),
            $this->pdo,
        );

        self::assertSame(202, $handler->receive($this->request($this->event('account.closed', 'sub-rania', [], [
            'iat' => time() + 240, 'exp' => time() + 540,
        ])))->getStatusCode(), 'with the room for a clock that is ahead');
    }

    private function assertRefused(Response $response, string $err, string $why = ''): void
    {
        self::assertSame(400, $response->getStatusCode(), $why);
        self::assertSame($err, json_decode($response->getBody(), true)['err'] ?? null, $why);
    }

    private function call(string $token): Response
    {
        $handler = new AccountEventsHandler(
            new IssuerJwtVerifier(self::ISSUER, $this->http(), $this->jwksProvider(), null, AccountEventsHandler::CLOCK_SKEW_SECONDS),
            self::AUDIENCE,
            $this->pdo,
            AccountEventsHandler::DEFAULT_CLIENT,
            null,
            new WorkspaceOwnership($this->pdo, null, $this->hooks),
            $this->hooks,
        );

        return $handler->receive($this->request($token));
    }

    private function request(string $token): Request
    {
        return new Request('POST', AccountEventsHandler::VERSIONED_PATH, ['Content-Type' => 'application/secevent+jwt'], $token);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $overrides  null removes a claim
     * @param array<string, mixed> $header
     */
    private function event(string $name, string $sub, array $data = [], array $overrides = [], array $header = [], ?string $pem = null): string
    {
        $claims = array_merge([
            'iss'       => self::ISSUER,
            'aud'       => self::AUDIENCE,
            'iat'       => time(),
            'exp'       => time() + 300,
            'jti'       => 'evt-' . bin2hex(random_bytes(6)),
            'client_id' => 'whity-id',
            'sub'       => $sub,
            'toe'       => time(),
            'events'    => [self::ISSUER . '/events/' . $name => (object) $data],
        ], $overrides);
        $claims = array_filter($claims, static fn ($v): bool => $v !== null);

        return JWT::encode($claims, $pem ?? $this->privatePem, 'RS256', self::KID, $header + ['typ' => AccountEventsHandler::TOKEN_TYPE]);
    }

    private function ended(string $sub, int $moment): string
    {
        return $this->event('sessions.ended', $sub, [], ['toe' => $moment]);
    }

    private function http(): HttpClient
    {
        return new class () implements HttpClient {
            public function getJson(string $url): ?array
            {
                return $url === 'https://auth.whity.test/.well-known/oauth-authorization-server'
                    ? ['issuer' => 'https://auth.whity.test', 'jwks_uri' => 'https://auth.whity.test/jwks']
                    : null;
            }

            public function postForm(string $url, array $params): ?array
            {
                return null;
            }
        };
    }

    private function jwksProvider(): JwksProvider
    {
        return new JwksProvider(fn (string $uri): array => $this->jwks);
    }

    private function linkedProfile(string $subject): int
    {
        $profileId = $this->profile('Awss Haddad');
        (new ExternalIdentityRepository($this->pdo))->link($profileId, 'whity-auth', self::ISSUER, $subject);
        $this->member($profileId, 3);

        return $profileId;
    }

    private function profile(string $name): int
    {
        $this->pdo->prepare(
            'INSERT INTO profiles
                (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (:dn, :ph, false, NULL, 0, 0, NOW(), NOW())'
        )->execute([':dn' => $name, ':ph' => '']);

        return (int) $this->pdo->lastInsertId();
    }

    private function makeAdmin(int $profileId, int $tenantId, string $since): void
    {
        $this->pdo->prepare(
            "UPDATE memberships SET role_id = (SELECT id FROM roles WHERE name = 'admin' AND tenant_id IS NULL), created_at = ?
              WHERE profile_id = ? AND tenant_id = ?"
        )->execute([$since, $profileId, $tenantId]);
    }

    private function owns(int $profileId, int $tenantId): void
    {
        $this->pdo->prepare('INSERT INTO workspace_owners (tenant_id, profile_id, added_by_profile_id, created_at) VALUES (?, ?, NULL, NOW())')
            ->execute([$tenantId, $profileId]);
    }

    /** @return list<int> */
    private function owners(int $tenantId): array
    {
        $stmt = $this->pdo->prepare('SELECT profile_id FROM workspace_owners WHERE tenant_id = ? ORDER BY profile_id');
        $stmt->execute([$tenantId]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function rows(string $sql, int $profileId): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$profileId]);

        return (int) $stmt->fetchColumn();
    }

    private function member(int $profileId, int $tenantId, string $role = 'user', ?string $since = null): void
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) FROM tenants WHERE id = ?');
        $count->execute([$tenantId]);
        if ((int) $count->fetchColumn() === 0) {
            $this->pdo->prepare('INSERT INTO tenants (id, name, slug, created_at) VALUES (:id, :name, :slug, NOW())')
                ->execute([':id' => $tenantId, ':name' => $tenantId === 3 ? 'Example Bakery' : 'Example Florist', ':slug' => 'example-' . $tenantId]);
        }
        $roleId = $this->pdo->prepare('SELECT id FROM roles WHERE name = ? AND tenant_id IS NULL LIMIT 1');
        $roleId->execute([$role]);
        $this->pdo->prepare(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
             VALUES (:pid, :tid, :rid, NULL, 'active', :since)"
        )->execute([':pid' => $profileId, ':tid' => $tenantId, ':rid' => (int) $roleId->fetchColumn(), ':since' => $since ?? date('Y-m-d H:i:s')]);
    }

    private function session(int $profileId, string $name, int $tenantId = 3, int $age = 0): void
    {
        (new SessionService($this->pdo))->start($profileId, $tenantId, $name . '-access', $name . '-refresh', date('Y-m-d H:i:s', time() + 86400), null, null);
        $this->pdo->prepare('UPDATE sessions SET created_at = ' . $this->ago($age) . ' WHERE refresh_jti = ?')->execute([$name . '-refresh']);
    }

    private function device(int $profileId, string $jti, int $age): void
    {
        $this->pdo->prepare(
            'INSERT INTO devices (profile_id, tenant_id, name, platform, jti, expires_at, created_at)
             VALUES (?, 3, ?, ?, ?, ?, ' . $this->ago($age) . ')'
        )->execute([$profileId, 'Laptop', 'windows', $jti, date('Y-m-d H:i:s', time() + 86400)]);
    }

    private function mcpToken(int $profileId, string $jti, int $age): void
    {
        $this->pdo->prepare(
            'INSERT INTO mcp_tokens (jti, profile_id, tenant_id, name, expires_at, created_at)
             VALUES (?, ?, 3, ?, ?, ' . $this->ago($age) . ')'
        )->execute([$jti, $profileId, 'Assistant', date('Y-m-d H:i:s', time() + 86400)]);
    }

    /** SQL: the database's own time, $seconds ago. */
    private function ago(int $seconds): string
    {
        return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql'
            ? "NOW() - INTERVAL '" . $seconds . " seconds'"
            : "datetime('now', '-" . $seconds . " seconds')";
    }

    /** @return list<string> */
    private function liveRefreshes(int $profileId): array
    {
        $stmt = $this->pdo->prepare('SELECT refresh_jti FROM sessions WHERE profile_id = ? AND revoked_at IS NULL ORDER BY refresh_jti');
        $stmt->execute([$profileId]);

        return array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<string> */
    private function revoked(): array
    {
        $stmt = $this->pdo->query('SELECT jti FROM revoked_tokens');
        self::assertNotFalse($stmt);
        $jtis = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        sort($jtis);

        return $jtis;
    }

    private function liveSessions(int $profileId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM sessions WHERE profile_id = ? AND revoked_at IS NULL');
        $stmt->execute([$profileId]);

        return (int) $stmt->fetchColumn();
    }

    private function epoch(int $profileId): int
    {
        $stmt = $this->pdo->prepare('SELECT token_epoch FROM profiles WHERE id = ?');
        $stmt->execute([$profileId]);

        return (int) $stmt->fetchColumn();
    }

    private function memberships(int $profileId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM memberships WHERE profile_id = ?');
        $stmt->execute([$profileId]);

        return (int) $stmt->fetchColumn();
    }

    private function linked(string $subject): bool
    {
        return (new ExternalIdentityRepository($this->pdo))->findGlobalByIssuerSubject(self::ISSUER, $subject) !== null;
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }
}
