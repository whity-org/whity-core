<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\SessionService;
use Whity\Auth\TokenValidator;
use Whity\Core\Identity\ProfileProvisioner;
use Whity\Api\EmailVerificationHandler;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Http\AfterResponse;
use Whity\Core\Identity\AssignableRole;
use Whity\Core\Identity\EmailVerificationService;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\TenantEmailDomainPolicyService;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Identity\TokenEmailVerificationProvider;
use Whity\Core\Mail\Mailer;
use Whity\Core\Request;
use Whity\Core\Store\DatabaseSharedStore;

/**
 * Real-engine tests for the public email-verification endpoints (WC-235).
 *
 * Drives the REAL {@see EmailVerificationHandler} (with the real service,
 * provider, shared-store throttle and audit logger) against the migration-built
 * schema. Proves: request (re)issues + delivers only for a known unverified
 * address, is generic (no enumeration) and rate-limited; confirm consumes a
 * valid token and rejects bad ones; both write audit records.
 */
final class EmailVerificationHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private EmailVerificationService $service;
    private ProfileEmailRepository $emails;
    /** @var Mailer&object{sent: list<array{to: string, subject: string, body: string}>} */
    private Mailer $mailer;
    private EmailVerificationHandler $handler;

    protected function setUp(): void
    {
        AfterResponse::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->service = new EmailVerificationService($this->pdo);
        $this->emails = new ProfileEmailRepository($this->pdo);

        $this->mailer = new class implements Mailer {
            /** @var list<array{to: string, subject: string, body: string, html: ?string}> */
            public array $sent = [];

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->sent[] = ['to' => $toEmail, 'subject' => $subject, 'body' => $textBody, 'html' => $htmlBody];
            }
        };

        $provider = new TokenEmailVerificationProvider(
            $this->service,
            $this->emails,
            new \Whity\Core\Mail\BrandedEmailSender(
                $this->mailer,
                new \Whity\Core\Mail\EmailLayout(),
                new \Whity\Core\Settings\SettingsService(
                    new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo),
                    new \Whity\Core\Settings\TenantSettingsRepository($this->pdo),
                ),
            ),
            'https://app.test/verify-email'
        );

        $this->handler = new EmailVerificationHandler(
            $this->service,
            $this->emails,
            $provider,
            new DatabaseSharedStore($this->pdo),
            new AuditLogger($this->pdo, new NullLogger()),
            new TenantEmailDomainPolicyService(
                new TenantEmailDomainsRepository($this->pdo),
                new MembershipRepository($this->pdo),
                new AssignableRole($this->pdo)
            )
        );
    }

    /** Insert a profile + one profile_email; return its profile_emails.id. */
    private function seedEmail(string $email, bool $verified): int
    {
        $this->pdo->prepare(
            'INSERT INTO profiles
                (display_name, password_hash, two_factor_enabled, two_factor_secret,
                 two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (:dn, :ph, false, NULL, 0, 0, NOW(), NOW())'
        )->execute([':dn' => 'User', ':ph' => password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])]);
        $profileId = (int) $this->pdo->lastInsertId();

        return $this->emails->insert($profileId, $email, $verified, true);
    }

    /**
     * The first proven address on an account whose own was typed ends every session;
     * whoever confirms it in the browser they are signed in with goes on there.
     */
    public function testTheBrowserTheLinkIsOpenedInStaysSignedIn(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (7, 'Northwind', 'northwind')");
        $jwt = new JwtParser('test-secret-key-for-a-kept-session-padded-to-32-bytes');
        foreach (['here' => 1, 'another browser' => 0] as $where => $left) {
            $person = (new ProfileProvisioner($this->pdo))->findOrCreate("typed{$left}@example.test", 'typed-hash', 'Emad Nasser', 7);
            (new MembershipRepository($this->pdo))->insert($person, 7, 2);
            $claims = ['profile_id' => $person, 'active_tenant_id' => 7, 'email' => "typed{$left}@example.test", 'role' => 'user', 'token_epoch' => 0];
            $access = $jwt->create($claims, 900, 'access');
            $jti = (string) ($jwt->parse($access)['jti'] ?? '');
            (new SessionService($this->pdo))->start($person, 7, $jti, 'refresh-' . $left, '2099-01-01 00:00:00', 'Test browser', '127.0.0.1');
            (new SessionService($this->pdo))->start($person, 7, 'elsewhere-' . $left, 'elsewhere-refresh-' . $left, '2099-01-01 00:00:00', 'Test browser', '127.0.0.1');
            $handler = new EmailVerificationHandler(
                $this->service,
                $this->emails,
                $this->createStub(\Whity\Core\Identity\EmailVerificationProvider::class),
                new DatabaseSharedStore($this->pdo),
                new AuditLogger($this->pdo, new NullLogger()),
                new TenantEmailDomainPolicyService(new TenantEmailDomainsRepository($this->pdo), new MembershipRepository($this->pdo), new AssignableRole($this->pdo)),
                new AuthHandler($this->pdo, $jwt, new TokenValidator($jwt, $this->pdo)),
            );
            $token = $this->service->issue($this->emails->insert($person, "added{$left}@example.test"));

            if ($where === 'here') {
                $_COOKIE['access_token'] = $access;
            }
            try {
                $answer = $handler->confirm(new Request('POST', '/api/email/verify', [], (string) json_encode(['token' => $token])));
                self::assertSame(200, $answer->getStatusCode());
                self::assertSame($where !== 'here', json_decode($answer->getBody(), true)['data']['sign_in_again'], $where);
            } finally {
                unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
            }

            $live = $this->pdo->query("SELECT access_jti FROM sessions WHERE revoked_at IS NULL AND profile_id = {$person}");
            self::assertNotFalse($live);
            $live = $live->fetchAll(PDO::FETCH_COLUMN);
            self::assertCount($left, $live, $where);
            self::assertNotContains($jti, $live, 'the old session itself ended');
        }
    }

    /** A sign-out everywhere made while the link is being confirmed ends the kept session too. */
    public function testASignOutInTheSameMomentStillCounts(): void
    {
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (7, 'Northwind', 'northwind')");
        $person = (new ProfileProvisioner($this->pdo))->findOrCreate('typed@example.test', 'typed-hash', 'Emad Nasser', 7);
        (new MembershipRepository($this->pdo))->insert($person, 7, 2);
        $jwt = new JwtParser('test-secret-key-for-a-kept-session-padded-to-32-bytes');
        $auth = new AuthHandler($this->pdo, $jwt, new TokenValidator($jwt, $this->pdo));
        // The fresh start added one, the sign-out another.
        $this->pdo->exec("UPDATE profiles SET token_epoch = 2 WHERE id = {$person}");
        try {
            $auth->keepBrowserSession(
                new Request('POST', '/api/email/verify', [], ''),
                ['profile_id' => $person, 'active_tenant_id' => 7, 'email' => 'typed@example.test', 'token_epoch' => 0]
            );
        } finally {
            unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
        }
        $kept = $this->pdo->query("SELECT token_epoch FROM sessions WHERE profile_id = {$person}");
        self::assertNotFalse($kept);
        self::assertSame([1], array_map('intval', $kept->fetchAll(PDO::FETCH_COLUMN)), 'an epoch that has ended');
    }

    /**
     * #2174 part 2: a token that is not a string is missing (it was read as
     * "Array" or its digits before); the sentences and statuses are unchanged.
     */
    public function testFieldProblemsAreListedAndTheSentencesAreUnchanged(): void
    {
        $bad = $this->handler->request(new Request('POST', '/api/email/request-verification', [], (string) json_encode(['email' => 'not-an-email'])));
        self::assertSame(422, $bad->getStatusCode());
        $json = json_decode($bad->getBody(), true);
        self::assertSame('A valid email address is required', $json['error']);
        self::assertSame(['email' => 'invalid_email'], $json['details']['field_codes']);

        foreach ([['token' => ['x']], ['token' => 123456], ['token' => '  ']] as $body) {
            $res = $this->handler->confirm(new Request('POST', '/api/email/verify', [], (string) json_encode($body)));
            self::assertSame(422, $res->getStatusCode());
            $json = json_decode($res->getBody(), true);
            self::assertSame('A verification token is required', $json['error']);
            self::assertSame(['token' => 'required'], $json['details']['field_codes']);
        }
    }

    private function request(string $email): \Whity\Sdk\Http\Response
    {
        $answer = $this->handler->request(
            new Request('POST', '/api/email/request-verification', [], (string) json_encode(['email' => $email]))
        );
        AfterResponse::run(false);

        return $answer;
    }

    private function confirm(string $token): \Whity\Sdk\Http\Response
    {
        return $this->handler->confirm(
            new Request('POST', '/api/email/verify', [], (string) json_encode(['token' => $token]))
        );
    }

    private function auditCount(string $action): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM audit_log WHERE action = :a');
        if ($stmt === false) {
            self::fail('prepare failed');
        }
        $stmt->execute([':a' => $action]);
        return (int) $stmt->fetchColumn();
    }

    /** Run a scalar query with the result type narrowed away from `false`. */
    private function col(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            self::fail("query failed: {$sql}");
        }
        return $stmt->fetchColumn();
    }

    // ── request-verification ──────────────────────────────────────────────────

    public function testRequestForKnownUnverifiedEmailSendsLinkAndAudits(): void
    {
        $peid = $this->seedEmail('known@acme.test', false);

        $res = $this->request('known@acme.test');
        self::assertSame(202, $res->getStatusCode(), $res->getBody());

        // A link was delivered, carrying a token query param.
        self::assertCount(1, $this->mailer->sent);
        self::assertSame('known@acme.test', $this->mailer->sent[0]['to']);
        self::assertStringContainsString('https://app.test/verify-email?token=', $this->mailer->sent[0]['body']);

        // A verification token row now exists for the email.
        self::assertSame(1, (int) $this->col(
            "SELECT COUNT(*) FROM email_verifications WHERE profile_email_id = {$peid}"
        ));

        self::assertSame(1, $this->auditCount('email.verification.requested'));
    }

    /** The email leaves after the answer, so the time an answer takes is the same for every address. */
    public function testTheEmailIsSentOnlyOnceTheAnswerHasGoneOut(): void
    {
        $this->seedEmail('later@acme.test', false);

        $answer = $this->handler->request(
            new Request('POST', '/api/email/request-verification', [], (string) json_encode(['email' => 'later@acme.test']))
        );
        self::assertSame(202, $answer->getStatusCode());
        self::assertSame([], $this->mailer->sent, 'nothing is sent while the person waits');

        AfterResponse::run(false);
        self::assertSame(['later@acme.test'], array_column($this->mailer->sent, 'to'));
    }

    public function testRequestForUnknownEmailIsGeneric202AndSendsNothing(): void
    {
        $known = $this->request('nobody@acme.test');
        self::assertSame(202, $known->getStatusCode());
        self::assertSame([], $this->mailer->sent, 'no email is sent for an unknown address');
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM email_verifications'));
        // No audit "requested" event either (nothing was dispatched).
        self::assertSame(0, $this->auditCount('email.verification.requested'));
    }

    public function testRequestBodyIsIdenticalForKnownAndUnknownAddresses(): void
    {
        $this->seedEmail('exists@acme.test', false);

        $existing = $this->request('exists@acme.test');
        $missing  = $this->request('missing@acme.test');

        self::assertSame($existing->getStatusCode(), $missing->getStatusCode());
        self::assertSame($existing->getBody(), $missing->getBody(), 'response must not reveal whether the address exists');
    }

    public function testRequestForAlreadyVerifiedEmailSendsNothing(): void
    {
        $this->seedEmail('done@acme.test', true);

        $res = $this->request('done@acme.test');
        self::assertSame(202, $res->getStatusCode());
        self::assertSame([], $this->mailer->sent);
    }

    public function testRequestWithMalformedEmailIs422(): void
    {
        self::assertSame(422, $this->request('not-an-email')->getStatusCode());
        self::assertSame(422, $this->request('')->getStatusCode());
    }

    public function testRequestIsRateLimitedPerEmail(): void
    {
        // EMAIL_MAX (5) requests are allowed in the window; the 6th is throttled.
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(202, $this->request('flood@acme.test')->getStatusCode(), "request {$i}");
        }

        $throttled = $this->request('flood@acme.test');
        self::assertSame(429, $throttled->getStatusCode());
        self::assertArrayHasKey('retry-after', array_change_key_case($throttled->getHeaders()));
    }

    // ── verify ──────────────────────────────────────────────────────────────

    public function testConfirmValidTokenVerifiesAndAudits(): void
    {
        $peid = $this->seedEmail('verify@acme.test', false);
        $raw = $this->service->issue($peid);

        $res = $this->confirm($raw);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $data = json_decode($res->getBody(), true);
        self::assertTrue($data['data']['verified']);
        self::assertSame('verify@acme.test', $data['data']['email']);

        self::assertContains(
            (string) $this->col("SELECT verified FROM profile_emails WHERE id = {$peid}"),
            ['1', 't', 'true']
        );
        self::assertSame(1, $this->auditCount('email.verification.confirmed'));
    }

    public function testConfirmInvalidTokenIs400AndAudits(): void
    {
        $res = $this->confirm('deadbeef-not-a-real-token');
        self::assertSame(400, $res->getStatusCode());
        self::assertSame(1, $this->auditCount('email.verification.failed'));
    }

    /**
     * #2190: every failed try writes an audit row, so one address gets 30
     * tries an hour; the 31st is refused before the token is read or audited.
     */
    public function testFailedConfirmsAreLimitedPerAddress(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::assertSame(400, $this->confirmFrom('bad-token-' . $i, '203.0.113.9')->getStatusCode(), "try {$i}");
        }

        $refused = $this->confirmFrom('bad-token-30', '203.0.113.9');
        self::assertSame(429, $refused->getStatusCode());
        self::assertSame(30, $this->auditCount('email.verification.failed'));

        // Another address is not affected.
        self::assertSame(400, $this->confirmFrom('bad-token-31', '203.0.113.10')->getStatusCode());
    }

    private function confirmFrom(string $token, string $ip): \Whity\Sdk\Http\Response
    {
        return $this->handler->confirm(new Request(
            'POST',
            '/api/email/verify',
            [\Whity\Core\RateLimit\ClientIp::HEADER => $ip],
            (string) json_encode(['token' => $token])
        ));
    }

    public function testConfirmEmptyTokenIs422(): void
    {
        self::assertSame(422, $this->confirm('')->getStatusCode());
    }

    // ── WC-9b87: domain policy applied on a successful confirm ────────────────

    public function testConfirmAppliesDomainPolicyAutoJoin(): void
    {
        // A tenant claims the email's domain with auto-provision enabled AND has
        // proven ownership (WC-628738f5) — the precondition for auto-join.
        $tenantId = $this->seedTenant('Acme');
        $roleId   = $this->baseRoleId();
        $domains  = new TenantEmailDomainsRepository($this->pdo);
        $domainId = $domains->insert($tenantId, 'acme.test', $roleId, true);
        $domains->markVerified($domainId, $tenantId);

        $peid      = $this->seedEmail('newhire@acme.test', false);
        $profileId = (int) $this->col("SELECT profile_id FROM profile_emails WHERE id = {$peid}");

        // Before verification there is no membership in the claiming tenant —
        // an UNVERIFIED address must never grant membership by domain.
        self::assertSame(0, (int) $this->col(
            "SELECT COUNT(*) FROM memberships WHERE profile_id = {$profileId} AND tenant_id = {$tenantId}"
        ));

        $raw = $this->service->issue($peid);
        self::assertSame(200, $this->confirm($raw)->getStatusCode());

        // Verifying the email auto-provisioned an ACTIVE membership in the tenant.
        self::assertSame('active', (string) $this->col(
            "SELECT status FROM memberships WHERE profile_id = {$profileId} AND tenant_id = {$tenantId}"
        ));
    }

    public function testConfirmDoesNotAutoJoinUnownedDomain(): void
    {
        // The harvesting guard end-to-end: a tenant that claims a domain WITHOUT
        // proving ownership must not gain a membership when a user on that domain
        // verifies their email.
        $tenantId = $this->seedTenant('Squatter');
        $roleId   = $this->baseRoleId();
        (new TenantEmailDomainsRepository($this->pdo))->insert($tenantId, 'unowned.test', $roleId, true); // unverified

        $peid      = $this->seedEmail('victim@unowned.test', false);
        $profileId = (int) $this->col("SELECT profile_id FROM profile_emails WHERE id = {$peid}");

        $raw = $this->service->issue($peid);
        self::assertSame(200, $this->confirm($raw)->getStatusCode());

        self::assertSame(0, (int) $this->col(
            "SELECT COUNT(*) FROM memberships WHERE profile_id = {$profileId} AND tenant_id = {$tenantId}"
        ), 'an unverified domain claim must not harvest a membership on email confirmation');
    }

    private function seedTenant(string $name): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO tenants (name, slug, created_at) VALUES (:n, :s, NOW())');
        if ($stmt === false) {
            self::fail('prepare failed');
        }
        $stmt->execute([':n' => $name, ':s' => strtolower($name)]);
        return (int) $this->pdo->lastInsertId();
    }

    private function baseRoleId(): int
    {
        return (int) $this->col('SELECT id FROM roles ORDER BY id ASC LIMIT 1');
    }
}
