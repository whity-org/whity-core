<?php

declare(strict_types=1);

namespace Tests\Integration;

use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\SessionService;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\AccountEventsHandler;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\WorkspaceOwnership;
use Whity\Http\Middleware\CsrfGuard;
use Whity\Http\Middleware\RequestBodyValidator;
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

    /** As it arrives in production: through the checks every request passes, not straight to the handler. */
    public function testTheSignedMessageGetsThroughTheGeneralRequestChecks(): void
    {
        $rania = $this->linkedProfile('sub-rania');
        $this->session($rania, 'r1');
        $send = function (string $path, string $type, string $body): \Whity\Sdk\Http\Response {
            $request = new Request('POST', $path, ['Content-Type' => $type], $body);
            $handler = fn (Request $r): Response => $this->handler()->receive($r);

            return (new RequestBodyValidator())->handle($request, static fn (Request $r): \Whity\Sdk\Http\Response => (new CsrfGuard())->handle($r, $handler));
        };
        $token = $this->event('account.closed', 'sub-rania');

        self::assertSame(400, $send('/api/v1/users', 'application/secevent+jwt', $token)->getStatusCode(), 'only on its own path');
        self::assertSame(400, $send('/api/v1/identity/account-events', 'text/plain', $token)->getStatusCode(), 'only under its own type');
        self::assertSame(400, $send('/api/v1/identity/account-events', 'application/secevent+jwt', 'not-a-token')->getStatusCode());
        self::assertSame(1, $this->liveSessions($rania));

        self::assertSame(202, $send('/api/v1/identity/account-events', 'application/secevent+jwt', $token)->getStatusCode());
        self::assertSame(0, $this->liveSessions($rania));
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
        $this->unsentChanges($rania, $amro);
        $pictures = new \Whity\Core\Identity\PersonPicture($this->pdo);
        $pictures->usePhoto($rania, 'her photo');
        $pictures->usePhoto($amro, 'his photo');

        self::assertSame(202, $this->call($this->event('account.deleted', 'sub-rania'))->getStatusCode());

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM person_pictures WHERE profile_id = ?', $rania), 'a photo is of a person');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM person_pictures WHERE profile_id = ?', $amro));

        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM form_submission_changes WHERE profile_id = ?', $rania), 'what was never sent goes');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM form_submission_changes WHERE profile_id = ?', $amro));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM form_drafts WHERE profile_id = ?', $rania), 'a first draft too');
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM form_drafts WHERE profile_id = ?', $amro));
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM form_submissions WHERE submitted_by_profile_id = ?', $rania), 'what was sent stays');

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

    /** WHIT-2339: people sign in here without the provider, so it never ends their account. */
    public function testWithTheProviderForAiAppsOnlyDeletingRemovesTheLinkAlone(): void
    {
        $settings = new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo);
        $settings->set(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');
        $settings->set(\Whity\Core\Settings\SettingsRegistry::SSO_LINK_ONLY, 'true');
        $owner = $this->linkedProfile('sub-owner');
        $this->makeAdmin($owner, 3, '2026-01-01 09:00:00');
        $this->owns($owner, 3);
        $this->session($owner, 'o1');
        $epoch = $this->epoch($owner);

        self::assertSame(202, $this->call($this->event('account.closed', 'sub-owner'))->getStatusCode());
        self::assertSame(1, $this->liveSessions($owner), 'still signed in');
        self::assertTrue($this->linked('sub-owner'));

        self::assertSame(202, $this->call($this->event('account.deleted', 'sub-owner'))->getStatusCode());
        self::assertSame(1, $this->liveSessions($owner));
        self::assertSame($epoch, $this->epoch($owner));
        self::assertSame([$owner], $this->owners(3));
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM profiles WHERE id = ? AND (status = 'inactive' OR display_name = 'Deleted person')", $owner));
        self::assertSame([], $this->fired, 'nothing that holds their data is told to delete it');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM external_identities WHERE profile_id = ?', $owner), 'their AI apps stop');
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

        self::assertSame(202, $handler->receive($this->request($this->event('account.closed', 'sub-rania')))->getStatusCode());
    }

    private function assertRefused(Response $response, string $err, string $why = ''): void
    {
        self::assertSame(400, $response->getStatusCode(), $why);
        self::assertSame($err, json_decode($response->getBody(), true)['err'] ?? null, $why);
    }

    private function handler(): AccountEventsHandler
    {
        return new AccountEventsHandler(
            new IssuerJwtVerifier(self::ISSUER, $this->http(), $this->jwksProvider()),
            self::AUDIENCE,
            $this->pdo,
            AccountEventsHandler::DEFAULT_CLIENT,
            null,
            new WorkspaceOwnership($this->pdo, null, $this->hooks),
            $this->hooks,
        );
    }

    private function call(string $token): Response
    {
        return $this->handler()->receive($this->request($token));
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

    /** Two people with unsent changes to the same returned form, and a first draft each (WHIT-2110); the first one sent it. */
    private function unsentChanges(int $sender, int $other): void
    {
        $this->pdo->exec("INSERT INTO forms (id, tenant_id, form_key, name, status) VALUES (77, 3, 'leave', '{\"en\":\"Leave\"}', 'published')");
        $this->pdo->prepare("INSERT INTO form_submissions (id, tenant_id, form_id, form_version, submitted_by_profile_id, data, submitted_at, created_at) VALUES (78, 3, 77, 1, ?, '{}', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$sender]);
        foreach ([$sender, $other] as $n => $profileId) {
            $this->pdo->prepare(
                "INSERT INTO form_submission_changes (submission_id, tenant_id, profile_id, data, version, page) VALUES (78, 3, ?, '{\"reason\":\"private\"}', ?, 'a-page-1')"
            )->execute([$profileId, str_repeat((string) $n, 32)]);
            $this->pdo->prepare("INSERT INTO form_drafts (tenant_id, form_id, profile_id, data, updated_at) VALUES (3, 77, ?, '{\"reason\":\"private\"}', NOW())")->execute([$profileId]);
        }
    }

    private function session(int $profileId, string $name): void
    {
        (new SessionService($this->pdo))->start($profileId, 3, $name . '-access', $name . '-refresh', date('Y-m-d H:i:s', time() + 86400), null, null);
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
