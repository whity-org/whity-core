<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\RegisterApiHandler;
use Whity\Core\Identity\AccountActivationPolicy;
use Whity\Core\Identity\EmailVerificationPolicy;
use Whity\Core\Identity\EmailVerificationProvider;
use Whity\Core\Request;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;

/**
 * Real-engine tests for public self-service registration (WC-235).
 *
 * Drives the REAL {@see RegisterApiHandler} against the full migration-built
 * schema (in-memory SQLite locally; the same handler SQL runs on the
 * postgres-integration CI job). Proves: (1) a successful signup provisions a
 * tenant + global profile + primary verified email + ACTIVE admin membership;
 * (2) the created owner account is usable (password verifies, membership is
 * active with the admin role); (3) duplicate email / duplicate workspace name
 * are rejected AND leave nothing behind (the transaction rolls back);
 * (4) invalid email, weak password, and missing workspace name are rejected.
 */
final class RegisterApiHandlerRealEngineTest extends TestCase
{
    private PDO $pdo;
    private RegisterApiHandler $handler;
    private \Whity\Core\Settings\SettingsService $settings;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->settings = new \Whity\Core\Settings\SettingsService(
            new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo),
            new \Whity\Core\Settings\TenantSettingsRepository($this->pdo)
        );
        // Instance defaults are secure-CLOSED; the existing suite exercises the
        // open MVP posture, so enable self-registration and disable approval here.
        // The governance-specific tests below flip these explicitly.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SELF_REGISTRATION_ENABLED, 'true');
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::REGISTRATION_APPROVAL_REQUIRED, 'false');
        $this->handler = new RegisterApiHandler($this->pdo, $this->settings);
    }

    protected function tearDown(): void
    {
        // Never leak the enforcement flags into other tests.
        unset($_ENV[EmailVerificationPolicy::ENV_FLAG]);
        unset($_ENV[AccountActivationPolicy::ENV_FLAG]);
    }

    // ── the payment gate ────────────────────────────────────────────────────

    /**
     * A SELF-PROVISIONED WORKSPACE NOBODY HAS PAID FOR DOES NOTHING.
     *
     * Asserted through the WALL, not on the column, because the column is an
     * implementation detail and being let in is the actual harm. The wall treats
     * a tenant with no recorded status as "not billed, never block" — which is
     * what keeps free-tier and self-hosted tenants working — so a workspace
     * created without this row would be a workspace that signed up for free.
     */
    public function testAnUnpaidSelfEnrolledWorkspaceIsBlockedByTheWall(): void
    {
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_PAYMENT_REQUIRED, 'true');
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_APPROVAL_REQUIRED, 'false');

        $res = $this->register([
            'email' => 'payer@example.test',
            'password' => 'Sufficiently-Long-Passw0rd!',
            'tenant_name' => 'Paid Workspace',
            'display_name' => 'Payer',
        ]);
        self::assertSame(201, $res->getStatusCode());

        $tenantId = $this->tenantIdBySlugLike('paid-workspace');
        $decision = $this->subscriptions()->decide($tenantId, false);

        self::assertFalse($decision->allowed, 'an unpaid workspace must not be usable');
    }

    /**
     * AND THE GATE IS OFF BY DEFAULT. Every deployment that upgrades keeps the
     * behaviour it had; turning this on is a commercial decision, and a
     * sovereign instance that sells nothing has no billing service to pay.
     */
    public function testRegistrationIsUngatedUnlessTheOperatorTurnsThePaymentGateOn(): void
    {
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_APPROVAL_REQUIRED, 'false');

        $res = $this->register([
            'email' => 'free@example.test',
            'password' => 'Sufficiently-Long-Passw0rd!',
            'tenant_name' => 'Free Workspace',
            'display_name' => 'Free',
        ]);
        self::assertSame(201, $res->getStatusCode());

        $tenantId = $this->tenantIdBySlugLike('free-workspace');

        self::assertTrue(
            $this->subscriptions()->decide($tenantId, true)->allowed,
            'without the gate a self-provisioned workspace works as it always has'
        );
    }

    /**
     * THE GATE AND THE WORKSPACE ARE ONE ACT OR NEITHER. If the billing row were
     * written after the commit, a crash between them would leave a workspace
     * that exists and is not gated — free for whoever created it, and invisible
     * because nothing failed.
     */
    public function testTheGateIsWrittenInTheSameTransactionAsTheWorkspace(): void
    {
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_PAYMENT_REQUIRED, 'true');
        $this->settings->setGlobal(SettingsRegistry::REGISTRATION_APPROVAL_REQUIRED, 'false');

        $this->register([
            'email' => 'atomic@example.test',
            'password' => 'Sufficiently-Long-Passw0rd!',
            'tenant_name' => 'Atomic Workspace',
            'display_name' => 'Atomic',
        ]);

        $tenantId = $this->tenantIdBySlugLike('atomic-workspace');
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM tenant_plan WHERE tenant_id = :t');
        $statement->execute([':t' => $tenantId]);

        self::assertSame(1, (int) $statement->fetchColumn(), 'every gated workspace has its gate');
    }

    private function subscriptions(): SubscriptionService
    {
        return new SubscriptionService(new SubscriptionRepository($this->pdo), $this->settings);
    }

    /** WHIT-1890: the account starts in the language of the page it was made on. */
    #[\PHPUnit\Framework\Attributes\DataProvider('signUpLanguages')]
    public function testTheAccountStartsInTheLanguageOfTheSignUpPage(mixed $sent, ?string $kept): void
    {
        $res = $this->register([
            'email' => 'reader@example.test',
            'password' => 'Sufficiently-Long-Passw0rd!',
            'tenant_name' => 'Example Bakery',
            'language' => $sent,
        ]);
        self::assertSame(201, $res->getStatusCode());

        $statement = $this->pdo->prepare(
            'SELECT p.language_code FROM profiles p JOIN profile_emails e ON e.profile_id = p.id
              WHERE e.email = :email'
        );
        $statement->execute([':email' => 'reader@example.test']);
        $language = $statement->fetchColumn();
        self::assertSame($kept, is_string($language) ? $language : null);

        // The workspace speaks it too, so its first chat channel and papers do (WHIT-1973).
        $tenantId = $this->tenantIdBySlugLike('example-bakery');
        $own = (new \Whity\Core\Settings\TenantSettingsRepository($this->pdo))->allForTenant($tenantId);
        self::assertSame($kept, $own[\Whity\Core\Settings\SettingsRegistry::LOCALE] ?? null);
    }

    /** WHIT-1890: a stranger who knows the address can't set that account's language. */
    public function testSigningUpAgainWithTheSameAddressChangesNothingOnTheAccount(): void
    {
        $body = [
            'email' => 'reader@example.test',
            'password' => 'Sufficiently-Long-Passw0rd!',
            'tenant_name' => 'Example Bakery',
            'display_name' => 'Reader',
        ];
        self::assertSame(201, $this->register($body)->getStatusCode());
        $profiles = $this->pdo->prepare('SELECT * FROM profiles ORDER BY id');
        $profiles->execute();
        $before = $profiles->fetchAll(PDO::FETCH_ASSOC);

        $again = $this->register([
            'password' => 'Another-Long-Passw0rd!',
            'tenant_name' => 'Example Salon',
            'display_name' => 'Somebody Else',
            'language' => 'ar',
        ] + $body);

        self::assertSame(409, $again->getStatusCode());
        $profiles->execute();
        self::assertSame($before, $profiles->fetchAll(PDO::FETCH_ASSOC));
    }

    /** @return array<string, array{mixed, ?string}> */
    public static function signUpLanguages(): array
    {
        return [
            'one on offer'     => ['ar', 'ar'],
            'none'             => [null, null],
            'not on offer'     => ['zz', null],
            'not a code'       => ["ar\0", null],
            'far too long'     => [str_repeat('a', 5000), null],
            'not even a text'  => [['ar'], null],
        ];
    }

    private function tenantIdBySlugLike(string $slug): int
    {
        $statement = $this->pdo->prepare('SELECT id FROM tenants WHERE slug LIKE :slug ORDER BY id DESC LIMIT 1');
        $statement->execute([':slug' => $slug . '%']);
        $id = $statement->fetchColumn();
        self::assertNotFalse($id, "no tenant created for slug {$slug}");

        return (int) $id;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function register(array $body): \Whity\Sdk\Http\Response
    {
        return $this->handler->register(
            new Request('POST', '/api/register', [], (string) json_encode($body))
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(\Whity\Sdk\Http\Response $res): array
    {
        $decoded = json_decode($res->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** Run a scalar query with a false-guard (PHPStan-clean). */
    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    public function testRegisterProvisionsTenantProfileAndOwnerMembership(): void
    {
        $res = $this->register([
            'email'        => 'owner@acme.test',
            'password'     => 'a-strong-password',
            'tenant_name'  => 'Acme Inc',
            'display_name' => 'Acme Owner',
        ]);

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $data = $this->decode($res)['data'];
        $profileId = (int) $data['profile_id'];
        $tenantId = (int) $data['tenant_id'];
        self::assertGreaterThan(0, $profileId);
        self::assertGreaterThan(0, $tenantId);

        // Tenant created with a URL-safe slug.
        $tenant = $this->pdo->query("SELECT name, slug FROM tenants WHERE id = {$tenantId}")
            ->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($tenant);
        self::assertSame('Acme Inc', $tenant['name']);
        self::assertSame('acme-inc', $tenant['slug']);

        // Primary, verified profile email. (Compare the raw value as a string to
        // stay correct across SQLite '1'/'0' and Postgres 't'/'f' boolean fetches
        // — (bool)'f' === true, so a (bool) cast would be a false-positive trap.)
        $emailRow = $this->pdo->query(
            "SELECT email, verified, is_primary FROM profile_emails WHERE profile_id = {$profileId}"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($emailRow);
        self::assertSame('owner@acme.test', $emailRow['email']);
        // #2658: self-registered emails start unverified by default outside dev/testing.
        self::assertContains((string) $emailRow['verified'], ['0', 'f', 'false', '']);
        self::assertContains((string) $emailRow['is_primary'], ['1', 't', 'true']);

        // ACTIVE owner membership in the new tenant, carrying the admin role.
        $membership = $this->pdo->query(
            "SELECT m.status, r.name AS role
             FROM memberships m JOIN roles r ON r.id = m.role_id
             WHERE m.profile_id = {$profileId} AND m.tenant_id = {$tenantId}"
        )->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($membership);
        self::assertSame('active', $membership['status']);
        self::assertSame('admin', $membership['role']);

        // The stored password hash verifies (the owner can actually log in).
        $hash = (string) $this->pdo->query("SELECT password_hash FROM profiles WHERE id = {$profileId}")
            ->fetchColumn();
        self::assertTrue(password_verify('a-strong-password', $hash));
        self::assertSame('Acme Owner', (string) $this->pdo->query(
            "SELECT display_name FROM profiles WHERE id = {$profileId}"
        )->fetchColumn());
    }

    public function testDisplayNameDefaultsToEmailLocalPart(): void
    {
        $res = $this->register([
            'email'       => 'jane@acme.test',
            'password'    => 'a-strong-password',
            'tenant_name' => 'Jane WS',
        ]);
        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        $profileId = (int) $this->decode($res)['data']['profile_id'];
        self::assertSame('jane', (string) $this->pdo->query(
            "SELECT display_name FROM profiles WHERE id = {$profileId}"
        )->fetchColumn());
    }

    public function testDuplicateEmailIsRejectedAndNothingIsCreated(): void
    {
        self::assertSame(201, $this->register([
            'email' => 'dup@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'First Workspace',
        ])->getStatusCode());

        $tenantsBefore = (int) $this->pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn();

        $res = $this->register([
            'email' => 'dup@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Second Workspace',
        ]);
        self::assertSame(409, $res->getStatusCode());

        // The rejected registration must NOT have created a partial tenant.
        $tenantsAfter = (int) $this->pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn();
        self::assertSame($tenantsBefore, $tenantsAfter, 'a rejected duplicate-email signup must leave no tenant behind');
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM tenants WHERE name = 'Second Workspace'")->fetchColumn());
    }

    /**
     * WHIT-1590: an address stored in another case (an older release, or an
     * administrator who typed it so) is the same address. Registering it again
     * in lower case must be refused, not make a second account.
     */
    public function testAnAddressStoredInAnotherCaseIsStillADuplicate(): void
    {
        $this->pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Existing', 'x', false, 0, 0, NOW(), NOW())"
        );
        $profileId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec(
            "INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
             VALUES ({$profileId}, 'Mixed.Case@Acme.test', true, true, NOW())"
        );

        $res = $this->register([
            'email' => 'mixed.case@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Case Workspace',
        ]);

        self::assertSame(409, $res->getStatusCode());
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE LOWER(email) = 'mixed.case@acme.test'"));
    }

    public function testDuplicateWorkspaceNameIsRejectedAndNoProfileCreated(): void
    {
        self::assertSame(201, $this->register([
            'email' => 'a@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Shared Workspace',
        ])->getStatusCode());

        $res = $this->register([
            'email' => 'b@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Shared Workspace',
        ]);
        self::assertSame(409, $res->getStatusCode());
        // The second registrant's profile must not be created (transaction rollback).
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM profile_emails WHERE email = 'b@acme.test'")->fetchColumn());
    }

    public function testOneAddressCanTryOnlySoOftenAnHour(): void
    {
        // READINESS CE-8: every attempt counts, valid or not.
        $handler = new RegisterApiHandler($this->pdo, $this->settings, store: new \Whity\Core\Store\ArraySharedStore());
        $attempt = static fn (): \Whity\Sdk\Http\Response => $handler->register(new Request(
            'POST',
            '/api/register',
            ['X-Whity-Client-Ip' => '203.0.113.9'],
            (string) json_encode(['email' => 'not-an-address', 'password' => 'x', 'tenant_name' => 'X'])
        ));

        for ($i = 0; $i < 10; $i++) {
            self::assertSame(422, $attempt()->getStatusCode());
        }
        self::assertSame(429, $attempt()->getStatusCode());
    }

    public function testOneEmailCanBeTriedOnlySoOftenAnHour(): void
    {
        $handler = new RegisterApiHandler($this->pdo, $this->settings, store: new \Whity\Core\Store\ArraySharedStore());
        $codes = [];
        for ($i = 0; $i < 4; $i++) {
            $codes[] = $handler->register(new Request('POST', '/api/register', ['X-Whity-Client-Ip' => '198.51.100.' . $i], (string) json_encode([
                'email' => 'Owner@Bakery.test', 'password' => 'correct-horse-battery', 'tenant_name' => 'Example Bakery ' . $i,
            ])))->getStatusCode();
        }

        self::assertSame(429, $codes[3], 'statuses: ' . implode(',', $codes));
    }

    public function testWeakPasswordIsRejected(): void
    {
        $res = $this->register([
            'email' => 'weak@acme.test', 'password' => 'short', 'tenant_name' => 'Weak Workspace',
        ]);
        self::assertSame(422, $res->getStatusCode());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM profile_emails WHERE email = 'weak@acme.test'")->fetchColumn());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM tenants WHERE name = 'Weak Workspace'")->fetchColumn());
    }

    public function testInvalidEmailIsRejected(): void
    {
        $res = $this->register([
            'email' => 'not-an-email', 'password' => 'a-strong-password', 'tenant_name' => 'X Workspace',
        ]);
        self::assertSame(422, $res->getStatusCode());
    }

    /**
     * #2174: the shared field validator. The sentence the register page shows
     * is unchanged, and every field's problem now comes with it in English and
     * Arabic, with a code.
     */
    public function testEveryFieldProblemIsListedAndTheSentenceIsUnchanged(): void
    {
        $res = $this->register(['email' => 'not-an-email', 'password' => 'short', 'tenant_name' => '']);

        self::assertSame(422, $res->getStatusCode());
        $body = json_decode((string) $res->getBody(), true);
        self::assertSame('A valid email address is required', $body['error']);
        self::assertSame(
            ['email' => 'invalid_email', 'tenant_name' => 'required', 'password' => 'too_short'],
            $body['details']['field_codes']
        );
        self::assertSame(array_keys($body['details']['fields']), array_keys($body['details']['fields_ar']));

        $res = $this->register(['email' => 'e@acme.test', 'password' => 'a-strong-password', 'tenant_name' => '!!!']);
        $body = json_decode((string) $res->getBody(), true);
        self::assertSame('Workspace name must contain letters or numbers', $body['error']);
        self::assertSame(['tenant_name' => 'invalid'], $body['details']['field_codes']);
    }

    public function testMissingWorkspaceNameIsRejected(): void
    {
        $res = $this->register([
            'email' => 'c@acme.test', 'password' => 'a-strong-password', 'tenant_name' => '',
        ]);
        self::assertSame(422, $res->getStatusCode());
    }

    public function testWorkspaceNameWithNoAlphanumericsIsRejected(): void
    {
        $res = $this->register([
            'email' => 'd@acme.test', 'password' => 'a-strong-password', 'tenant_name' => '!!!',
        ]);
        self::assertSame(422, $res->getStatusCode());
    }

    public function testOverLongWorkspaceNameIsRejectedWith422NotA500(): void
    {
        // A value longer than the backing VARCHAR(255) must be caught by
        // validation (422), not blow up as a Postgres 22001 → generic 500.
        $res = $this->register([
            'email'       => 'long@acme.test',
            'password'    => 'a-strong-password',
            'tenant_name' => str_repeat('a', 256),
        ]);
        self::assertSame(422, $res->getStatusCode());
        self::assertSame(0, (int) $this->pdo->query("SELECT COUNT(*) FROM profile_emails WHERE email = 'long@acme.test'")->fetchColumn());
    }

    // ── WC-235: email-verification seam (default OFF; enforce via env flag) ────

    public function testVerificationDisabledByDefaultMarksEmailVerifiedAndSendsNothing(): void
    {
        // Inline anon spy so PHPStan sees the concrete type (and its $calls).
        $_ENV[EmailVerificationPolicy::ENV_FLAG] = '0';
        $spy = new class implements EmailVerificationProvider {
            /** @var list<array{profileId: int, email: string}> */
            public array $calls = [];

            public function sendVerification(int $profileId, string $email): void
            {
                $this->calls[] = ['profileId' => $profileId, 'email' => $email];
            }
        };
        $handler = new RegisterApiHandler($this->pdo, $this->settings, $spy);

        $res = $handler->register(new Request('POST', '/api/register', [], (string) json_encode([
            'email' => 'mvp@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'MVP WS',
        ])));

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertFalse($this->decode($res)['data']['verification_required']);
        self::assertContains(
            (string) $this->pdo->query("SELECT verified FROM profile_emails WHERE email = 'mvp@acme.test'")->fetchColumn(),
            ['1', 't', 'true'],
            'When explicitly disabled, the owner email is self-attested verified'
        );
        self::assertSame([], $spy->calls, 'no verification is dispatched when the flag is off');
    }

    public function testVerificationEnforcedMarksEmailUnverifiedAndHandsOffToProvider(): void
    {
        $_ENV[EmailVerificationPolicy::ENV_FLAG] = '1';
        $spy = new class implements EmailVerificationProvider {
            /** @var list<array{profileId: int, email: string}> */
            public array $calls = [];

            public function sendVerification(int $profileId, string $email): void
            {
                $this->calls[] = ['profileId' => $profileId, 'email' => $email];
            }
        };
        $handler = new RegisterApiHandler($this->pdo, $this->settings, $spy);

        $res = $handler->register(new Request('POST', '/api/register', [], (string) json_encode([
            'email' => 'verify@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Verify WS',
        ])));

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertTrue($this->decode($res)['data']['verification_required']);
        $profileId = (int) $this->decode($res)['data']['profile_id'];
        // "not verified": assert it is NOT the verified-true representation
        // rather than guessing the false one (SQLite '0'; Postgres stringifies
        // boolean false to '' and true to '1').
        self::assertNotContains(
            (string) $this->pdo->query("SELECT verified FROM profile_emails WHERE email = 'verify@acme.test'")->fetchColumn(),
            ['1', 't', 'true'],
            'enforced: the owner email starts unverified'
        );
        // The provider was handed off to exactly once, with the new profile + email.
        self::assertCount(1, $spy->calls);
        self::assertSame($profileId, $spy->calls[0]['profileId']);
        self::assertSame('verify@acme.test', $spy->calls[0]['email']);
    }

    // ── WC-235: admin-approval seam (default OFF; enforce via env flag) ────────

    public function testApprovalDisabledByDefaultProvisionsActiveOwnerAndNoApprovalFlag(): void
    {
        $res = $this->register([
            'email' => 'auto@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Auto WS',
        ]);

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertFalse($this->decode($res)['data']['approval_required']);
        $profileId = (int) $this->decode($res)['data']['profile_id'];
        self::assertSame('active', (string) $this->pdo->query(
            "SELECT status FROM memberships WHERE profile_id = {$profileId}"
        )->fetchColumn());
    }

    public function testApprovalEnforcedProvisionsInvitedOwnerAndSetsApprovalFlag(): void
    {
        $_ENV[AccountActivationPolicy::ENV_FLAG] = '1';

        $res = $this->register([
            'email' => 'pending@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Pending WS',
        ]);

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertTrue($this->decode($res)['data']['approval_required']);
        $profileId = (int) $this->decode($res)['data']['profile_id'];
        // The owner membership starts 'invited' (pending) — login is refused
        // until a system-tenant admin approves it. The tenant + profile + email
        // are still fully provisioned so approval only needs a status flip.
        self::assertSame('invited', (string) $this->pdo->query(
            "SELECT status FROM memberships WHERE profile_id = {$profileId}"
        )->fetchColumn());
        self::assertSame(1, (int) $this->pdo->query(
            "SELECT COUNT(*) FROM profile_emails WHERE email = 'pending@acme.test'"
        )->fetchColumn());
    }

    public function testProviderFailureUnderEnforcementStillReturns201(): void
    {
        // A verification-delivery failure must NOT undo the created account.
        $_ENV[EmailVerificationPolicy::ENV_FLAG] = '1';
        $throwing = new class implements EmailVerificationProvider {
            public function sendVerification(int $profileId, string $email): void
            {
                throw new \RuntimeException('smtp down');
            }
        };
        $handler = new RegisterApiHandler($this->pdo, $this->settings, $throwing);

        $res = $handler->register(new Request('POST', '/api/register', [], (string) json_encode([
            'email' => 'resilient@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Resilient WS',
        ])));

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertSame(1, (int) $this->pdo->query("SELECT COUNT(*) FROM profile_emails WHERE email = 'resilient@acme.test'")->fetchColumn());
    }

    // ── Instance governance (WC-696206d8) ───────────────────────────────────────

    public function testSelfRegistrationDisabledIsRejectedAndNothingIsCreated(): void
    {
        // Closed instance: the operator has NOT opened self-service signup.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SELF_REGISTRATION_ENABLED, 'false');
        $tenantsBefore = (int) $this->scalar('SELECT COUNT(*) FROM tenants');

        $res = $this->register([
            'email' => 'blocked@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Blocked WS',
        ]);

        self::assertSame(403, $res->getStatusCode());
        // No tenant / profile / email created — the gate fires before any write.
        self::assertSame($tenantsBefore, (int) $this->scalar('SELECT COUNT(*) FROM tenants'));
        self::assertSame(0, (int) $this->scalar(
            "SELECT COUNT(*) FROM profile_emails WHERE email = 'blocked@acme.test'"
        ));
    }

    public function testApprovalRequiredByGlobalSettingProvisionsInvitedOwner(): void
    {
        // Approval required via the INSTANCE SETTING (no env flag) → pending owner.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::REGISTRATION_APPROVAL_REQUIRED, 'true');

        $res = $this->register([
            'email' => 'setting-pending@acme.test', 'password' => 'a-strong-password', 'tenant_name' => 'Setting Pending WS',
        ]);

        self::assertSame(201, $res->getStatusCode(), $res->getBody());
        self::assertTrue($this->decode($res)['data']['approval_required']);
        $profileId = (int) $this->decode($res)['data']['profile_id'];
        self::assertSame('invited', (string) $this->scalar(
            "SELECT status FROM memberships WHERE profile_id = {$profileId}"
        ));
    }
}
