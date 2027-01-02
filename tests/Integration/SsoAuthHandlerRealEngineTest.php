<?php

declare(strict_types=1);

namespace Tests\Integration;

use Firebase\JWT\JWT;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SsoAuthHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\JwtParser;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\Oidc\OidcEngine;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Http\HttpClient;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\FederatedIdentityLinker;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;

/**
 * Real-engine tests for the federated sign-in flow (WC-ae16, A5c). Exercises
 * start() (authorize redirect) and callback() end-to-end with a stubbed HTTP
 * client + a real RSA-signed ID token, against the migration-built schema.
 *
 * Focus: the security-critical callback behaviour — state (CSRF) validation,
 * flow-cookie requirement, login only for an already-LINKED identity, and the
 * happy-path session mint → dashboard redirect.
 */
final class SsoAuthHandlerRealEngineTest extends TestCase
{
    private const APP_URL = 'https://app.test';
    private const ISSUER = 'https://accounts.google.com';
    private const CLIENT_ID = 'client-abc.apps.googleusercontent.com';
    private const SUBJECT = 'google-sub-777';

    private PDO $pdo;
    private JwtParser $jwtParser;
    /** @var \ArrayObject<string, mixed> what the last signed flow cookie carries */
    private \ArrayObject $signedFlow;
    private SsoAuthHandler $handler;

    /** @var \Closure(?\Whity\Core\Http\FrontendUrls): SsoAuthHandler */
    private \Closure $makeHandler;
    private string $privatePem;
    /** @var array<string, mixed> */
    private array $jwks;
    private string $kid = 'kid-a';
    private StubOidcHttp $http;
    private int $tenantId;
    private int $profileId;
    private int $providerId;        // GLOBAL-TRUST provider (system tenant 0) — default flow
    private int $tenantProviderId;  // TENANT-TRUST provider (Acme's own IdP)
    private \Whity\Core\Settings\SettingsService $settings;
    private \Whity\Core\Hooks\HookManager $hooks;
    /** The native sign-in codes' clock (WHIT-1406); tests move it. */
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->jwtParser = new class('internal_hs256_secret_min_32_chars_xxxx', $this->signedFlow = new \ArrayObject()) extends JwtParser {
            /** @param \ArrayObject<string, mixed> $flow */
            public function __construct(string $secret, private readonly \ArrayObject $flow)
            {
                parent::__construct($secret);
            }

            public function create(array $payload, int $expiresIn = 3600, string $type = 'access'): string
            {
                if ($type === 'oidc_flow') {
                    $this->flow->exchangeArray($payload);
                }

                return parent::create($payload, $expiresIn, $type);
            }
        };

        // RSA keypair + JWKS.
        $res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if ($res === false) {
            self::fail('key gen failed');
        }
        openssl_pkey_export($res, $priv);
        $this->privatePem = $priv;
        $d = openssl_pkey_get_details($res);
        if ($d === false) {
            self::fail('key details failed');
        }
        $this->jwks = ['keys' => [[
            'kty' => 'RSA', 'use' => 'sig', 'alg' => 'RS256', 'kid' => $this->kid,
            'n' => self::b64url($d['rsa']['n']), 'e' => self::b64url($d['rsa']['e']),
        ]]];

        $this->http = new StubOidcHttp();
        $this->http->discovery = [
            'issuer' => self::ISSUER,
            'authorization_endpoint' => 'https://accounts.google.com/o/oauth2/v2/auth',
            'token_endpoint' => 'https://oauth2.googleapis.com/token',
            'jwks_uri' => 'https://www.googleapis.com/oauth2/v3/certs',
        ];

        $engine = new OidcEngine(
            $this->http,
            new JwksProvider(fn(string $uri): array => $this->jwks, 3600),
            $this->jwtParser
        );

        $auth = new AuthHandler(
            $this->pdo,
            $this->jwtParser,
            null,
            null,
            null,
            new NullLogger(),
            new AuditLogger($this->pdo, new NullLogger()),
            null,
            // As public/index.php wires it (WHIT-2136); no rule exists until a test adds one.
            new \Whity\Auth\TwoFactorPolicyResolver(\Whity\Database\Database::withFactory(fn (): PDO => $this->pdo), new NullLogger()),
        );

        $extRepo = new ExternalIdentityRepository($this->pdo);
        $emailRepo = new ProfileEmailRepository($this->pdo);
        $this->settings = new \Whity\Core\Settings\SettingsService(
            new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo),
            new \Whity\Core\Settings\TenantSettingsRepository($this->pdo)
        );
        $this->hooks = new \Whity\Core\Hooks\HookManager();
        $this->makeHandler = fn (?\Whity\Core\Http\FrontendUrls $frontendUrls = null): SsoAuthHandler => new SsoAuthHandler(
            $engine,
            new IdentityProviderRepository($this->pdo),
            $emailRepo,
            new HostResolver(new TenantHostRepository($this->pdo), 'example.test'),
            $this->jwtParser,
            new EncryptedSecretStore(['v1' => 'sso_test_key_0123456789abcdef0123456789'], 'v1'),
            $auth,
            new FederatedIdentityLinker($this->pdo, $extRepo, $emailRepo, new MembershipRepository($this->pdo), new \Whity\Core\Identity\TenantEmailDomainsRepository($this->pdo)),
            $this->settings,
            self::APP_URL,
            // Present but switched OFF (the default), so every test below that
            // does not turn it on sees the pre-existing behaviour.
            new \Whity\Core\Tenant\FederatedWorkspaceProvisioner($this->pdo, $this->settings),
            $this->hooks,
            $frontendUrls,
            invitations: new \Whity\Core\Identity\InvitationService($this->pdo, new \Whity\Core\Identity\ProfileProvisioner($this->pdo)),
            phones: new \Whity\Core\Identity\PersonalPhone($this->pdo),
            audit: new AuditLogger($this->pdo, new NullLogger()),
            nativeCodes: new \Whity\Auth\NativeSignInCodes($this->pdo, fn (): int => $this->now),
            appSignIn: $this->appSignIn = new \Whity\Api\AppSignInHandler(
                $this->pdo,
                $this->jwtParser,
                new \Whity\Auth\NativeSignInCodes($this->pdo, fn (): int => $this->now),
                self::APP_URL,
                fn (): string => $this->reads,
                new AuditLogger($this->pdo, new NullLogger()),
                static function (string $token): void {
                    $_COOKIE['app_sign_in_token'] = $token;
                },
            ),
        );
        $this->handler = ($this->makeHandler)();

        $this->seed();
        $_GET = [];
        $_COOKIE = [];
    }

    private \Whity\Api\AppSignInHandler $appSignIn;
    private string $reads = 'en';

    /** Puts error_log back after a test that captured it. */
    private ?\Closure $restoreErrorLog = null;

    protected function tearDown(): void
    {
        $_GET = [];
        $_COOKIE = [];
        if ($this->restoreErrorLog !== null) {
            ($this->restoreErrorLog)();
            $this->restoreErrorLog = null;
        }
    }

    private function seed(): void
    {
        // Tenant (id 0 exists from migration 010; create tenant 1 as the SSO tenant).
        $this->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Acme', 'acme', NOW())");
        $this->tenantId = (int) $this->pdo->lastInsertId();

        $roleId = (int) $this->col('SELECT id FROM roles ORDER BY id ASC LIMIT 1');

        // Profile + primary verified email.
        $this->exec("INSERT INTO profiles
            (display_name, password_hash, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES ('Alice', '" . password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]) . "', false, NULL, 0, 0, NOW(), NOW())");
        $this->profileId = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($this->profileId, 'alice@acme.test', true, true);

        // Active membership so completeFederatedLogin can mint a session.
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
            VALUES (:p, :t, :r, NULL, 'active', NOW())")
            ->execute([':p' => $this->profileId, ':t' => $this->tenantId, ':r' => $roleId]);

        // GLOBAL-TRUST provider: operator-configured at the system tenant (0). The
        // default flow uses this, so the person-centric behaviours (verified-email
        // link, provisioning) are exercised on the tier that permits them.
        $providers = new IdentityProviderRepository($this->pdo);
        $this->providerId = $providers->insert(0, [
            'provider_key' => 'google',
            'display_name' => 'Google',
            'client_id' => self::CLIENT_ID,
            'client_secret_encrypted' => null,
            'issuer' => self::ISSUER,
            'discovery_url' => 'https://accounts.google.com/.well-known/openid-configuration',
            'scopes' => 'openid email profile',
            'enabled' => true,
        ]);

        // TENANT-TRUST provider: Acme's own bring-your-own IdP.
        $this->tenantProviderId = $providers->insert($this->tenantId, [
            'provider_key' => 'google',
            'display_name' => 'Acme Google',
            'client_id' => self::CLIENT_ID,
            'client_secret_encrypted' => null,
            'issuer' => self::ISSUER,
            'discovery_url' => 'https://accounts.google.com/.well-known/openid-configuration',
            'scopes' => 'openid email profile',
            'enabled' => true,
        ]);
    }

    private function exec(string $sql): void
    {
        if ($this->pdo->exec($sql) === false) {
            self::fail("exec failed: {$sql}");
        }
    }

    private function col(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            self::fail("query failed: {$sql}");
        }
        return $stmt->fetchColumn();
    }

    private static function b64url(string $bin): string
    {
        return rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');
    }

    private function linkIdentity(): void
    {
        (new ExternalIdentityRepository($this->pdo))->link($this->profileId, 'google', self::ISSUER, self::SUBJECT, 'alice@acme.test');
    }

    /**
     * Build a valid oidc_flow cookie + matching $_GET, and a signed id_token in
     * the stubbed token response.
     *
     * @param array<string, mixed> $extraClaims more claims in the id_token (WHIT-1181: phone_number)
     */
    private function primeFlow(
        string $state = 'state-1',
        string $nonce = 'nonce-1',
        string $sub = self::SUBJECT,
        string $email = 'alice@acme.test',
        bool $emailVerified = true,
        ?int $providerId = null,
        ?int $tenantId = null,
        ?string $invite = null,
        array $extraClaims = [],
        ?string $inviteLanguage = null,
        mixed $returnTo = null,
    ): void {
        // Default flow is GLOBAL-TRUST (operator provider @ system tenant 0).
        $flow = $this->jwtParser->create([
            'state' => $state,
            'nonce' => $nonce,
            'code_verifier' => 'verifier-1',
            'provider_id' => $providerId ?? $this->providerId,
            'tenant_id' => $tenantId ?? 0,
            'provider_key' => 'google',
            'invite_token' => $invite,
            'invite_language' => $inviteLanguage,
            'return_to' => $returnTo,
        ], 600, 'oidc_flow');
        $_COOKIE['sso_flow_token'] = $flow;

        $now = time();
        $idToken = JWT::encode([
            'iss' => self::ISSUER, 'aud' => self::CLIENT_ID, 'sub' => $sub,
            'email' => $email, 'email_verified' => $emailVerified, 'name' => 'Alice',
            'nonce' => $nonce, 'iat' => $now, 'exp' => $now + 3600,
        ] + $extraClaims, $this->privatePem, 'RS256', $this->kid);
        $this->http->tokenResponse = ['id_token' => $idToken, 'access_token' => 'at'];
    }

    private function runCallback(): \Whity\Sdk\Http\Response
    {
        return $this->handler->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
    }

    private function location(\Whity\Sdk\Http\Response $res): string
    {
        return (string) ($res->getHeaders()['location'] ?? $res->getHeaders()['Location'] ?? '');
    }

    // ── start ─────────────────────────────────────────────────────────────────

    public function testStartRedirectsToAuthorizeEndpointWithPkceAndState(): void
    {
        // No Host header → tenant 0; the seeded GLOBAL-TRUST provider resolves.
        $res = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertSame(302, $res->getStatusCode());
        $loc = $this->location($res);
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $loc);
        self::assertStringContainsString('code_challenge_method=S256', $loc);
        self::assertStringContainsString('state=', $loc);
        self::assertStringContainsString('access_type=offline', $loc);
    }

    public function testProvidersListsEnabledForTenantWithoutSecrets(): void
    {
        // No Host → tenant 0; the seeded GLOBAL google provider (enabled) is listed.
        $res = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        self::assertSame(200, $res->getStatusCode());
        $data = json_decode($res->getBody(), true)['data'];
        self::assertNotSame([], $data);
        self::assertSame('google', $data[0]['provider_key']);
        self::assertSame('Google', $data[0]['display_name']);
        // Display-safe only — never client_id/secret/issuer/has_secret.
        self::assertArrayNotHasKey('client_id', $data[0]);
        self::assertArrayNotHasKey('client_secret', $data[0]);
        self::assertArrayNotHasKey('has_secret', $data[0]);
        self::assertArrayNotHasKey('issuer', $data[0]);
    }

    public function testProvidersCarryTheirOwnBrandPerLanguage(): void
    {
        // WHIT-1595: a white-labelled Whity ID says its own name in each
        // language, with its own icon; display_name stays for older clients.
        (new IdentityProviderRepository($this->pdo))->update($this->providerId, 0, [
            'display_name' => 'Orbit',
            'display_names' => '{"ar":"مدار","en":"Orbit"}',
            'icon_url' => '/brand/orbit.svg',
        ]);
        $res = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        $body = json_decode($res->getBody(), true);
        self::assertSame('Orbit', $body['data'][0]['display_name']);
        self::assertSame(['ar' => 'مدار', 'en' => 'Orbit'], $body['data'][0]['display_names']);
        self::assertSame('/brand/orbit.svg', $body['data'][0]['icon_url']);
    }

    public function testAProviderWithoutABrandStillListsTheFieldsEmpty(): void
    {
        $res = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        // An object, never a list, so a client reading a map gets one.
        self::assertStringContainsString('"display_names":{}', $res->getBody());
        self::assertNull(json_decode($res->getBody(), true)['data'][0]['icon_url']);
    }

    public function testProvidersEmptyWhenSsoDisabledGlobally(): void
    {
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');
        $res = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        self::assertSame([], json_decode($res->getBody(), true)['data']);
    }

    public function testProvidersSayWhetherPasswordSignInIsOn(): void
    {
        $on = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        self::assertTrue(json_decode($on->getBody(), true)['password_sign_in']);

        // WHIT-1168: off, the pages show the provider and nothing else.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::PASSWORD_SIGN_IN, 'false');
        $off = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        self::assertFalse(json_decode($off->getBody(), true)['password_sign_in']);
    }

    public function testProvidersOmitsDisabledProviders(): void
    {
        (new IdentityProviderRepository($this->pdo))->update($this->providerId, 0, ['enabled' => false]);
        $res = $this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''));
        self::assertSame([], json_decode($res->getBody(), true)['data']);
    }

    public function testStartBouncesWhenSsoDisabledGlobally(): void
    {
        // Operator kill-switch (WC-28fb2e19): SSO off instance-wide.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');

        $res = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('/login?sso_error=sso_disabled', $this->location($res));
    }

    public function testCallbackBouncesWhenSsoDisabledGlobally(): void
    {
        $this->linkIdentity();
        $this->primeFlow();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');

        $res = $this->runCallback();
        // Even a valid linked flow is refused when SSO is globally disabled, and no
        // session is minted.
        self::assertStringContainsString('/login?sso_error=sso_disabled', $this->location($res));
    }

    public function testStartUnknownProviderBounces(): void
    {
        $res = $this->handler->start(new Request('GET', '/x', [], ''), ['provider' => 'nope']);
        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('/login?sso_error=provider_unavailable', $this->location($res));
    }

    /**
     * Signing in again to confirm a gated approval (WHIT-1147) needs a signed-in person and the
     * wiring that checks the answer; without them it is refused, never started as a plain sign-in.
     */
    public function testAGateReauthWithoutASessionIsRefused(): void
    {
        $_GET = ['reauth' => 'gate', 'purpose' => 'password-reset:7', 'return_to' => '/admin/approval-gating/password-resets'];
        try {
            $res = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        } finally {
            $_GET = [];
        }

        self::assertSame(302, $res->getStatusCode());
        self::assertStringContainsString('sso_error=reauth_unavailable', $this->location($res));
    }

    /**
     * #2194: re-authentication starts from a REAL session token, which carries
     * `active_tenant_id`, not the retired `tenant_id`. Reading the old claim
     * refused every signer and approver. Workspace-ownership approvals use the
     * same fresh sign-in.
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function reauthRequests(): iterable
    {
        yield 'sign' => [['reauth' => 'sign', 'route_id' => '5', 'return_to' => '/documents/5']];
        yield 'gate: password reset' => [['reauth' => 'gate', 'purpose' => 'password-reset:7', 'return_to' => '/admin/approval-gating/password-resets']];
        yield 'gate: deleting a workspace' => [['reauth' => 'gate', 'purpose' => 'workspace-deletion:operator-7', 'return_to' => '/admin/tenants']];
        yield 'gate: workspace ownership' => [['reauth' => 'gate', 'purpose' => 'workspace-ownership:offer-1-2-transfer', 'return_to' => '/settings/workspace']];
        yield 'gate: visit records' => [['reauth' => 'gate', 'purpose' => 'role-permission:12-calendar-visit_notes', 'return_to' => '/admin/roles/12']];
    }

    /**
     * @param array<string, string> $query
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('reauthRequests')]
    public function testReauthStartsFromARealSessionToken(array $query): void
    {
        $handler = new SsoAuthHandler(
            ...$this->handlerArgsWithReauth(),
        );
        foreach ([$this->tenantId, 0] as $activeTenant) {
            if ($activeTenant === 0) {
                $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
                    VALUES (?, 0, (SELECT id FROM roles ORDER BY id ASC LIMIT 1), NULL, 'active', NOW())")
                    ->execute([$this->profileId]);
            }
            $_COOKIE = ['access_token' => $this->jwtParser->create([
                'profile_id'       => $this->profileId,
                'active_tenant_id' => $activeTenant,
                'email'            => 'alice@acme.test',
                'role'             => 'admin',
                'token_epoch'      => 0,
            ], 900, 'access')];
            $_GET = $query;
            try {
                $res = $handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
            } finally {
                $_GET = [];
                $_COOKIE = [];
            }

            self::assertSame(302, $res->getStatusCode());
            self::assertStringNotContainsString('sso_error', $this->location($res), 'refused in tenant ' . $activeTenant);
            self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth', $this->location($res));
        }
    }

    /**
     * The whole fresh-sign-in round trip for a gated approval (WHIT-1147, found on
     * app.whity.dev 2026-11-22): an owner who signs in only through the provider starts
     * the check, signs in again there, comes back, and the approval goes through.
     */
    public function testAnOwnerWhoSignsInAgainCanApproveWithinFiveMinutes(): void
    {
        $purpose = 'workspace-ownership:offer-' . $this->tenantId . '-9-co_owner';
        $result = $this->gateRoundTrip($purpose, ['auth_time' => time()]);

        self::assertStringEndsWith('/admin/settings/owners?identity_check=signed_in', $result['location']);
        self::assertSame('fresh_sign_in', $result['verify']($purpose));
        self::assertNull($result['verify']($purpose), 'used once');
    }

    /**
     * Accepting an ownership offer is checked in the OFFER's workspace, while the sign-in comes
     * back under whichever workspace the person has open. Both must find the same record.
     */
    public function testAFreshSignInCountsWhicheverWorkspaceIsOpen(): void
    {
        $this->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Learnco IRB', 'learnco-irb', NOW())");
        $offerTenant = (int) $this->pdo->lastInsertId();
        $purpose = 'workspace-ownership:accept-1';
        $result = $this->gateRoundTrip($purpose, ['auth_time' => time()]);

        self::assertStringEndsWith('?identity_check=signed_in', $result['location']);
        $check = new \Whity\Core\Security\IdentityCheck($this->pdo, new \Whity\Core\Document\Signing\SigningChallengeRepository($this->pdo));
        self::assertSame('fresh_sign_in', $check->verify($offerTenant, $this->profileId, $purpose, null));
    }

    /**
     * A sign-in the provider did not make just now (an old session it answered from, or one
     * with no `auth_time` at all) confirms nothing, and the page is told why.
     *
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function staleSignIns(): iterable
    {
        yield 'ten minutes old' => [['auth_time' => time() - 600]];
        yield 'no auth_time' => [[]];
        yield 'in the future' => [['auth_time' => time() + 3600]];
    }

    /** @param array<string, mixed> $claims */
    #[\PHPUnit\Framework\Attributes\DataProvider('staleSignIns')]
    public function testAStaleSignInConfirmsNothing(array $claims): void
    {
        $purpose = 'workspace-ownership:offer-' . $this->tenantId . '-9-co_owner';
        $result = $this->gateRoundTrip($purpose, $claims);

        self::assertStringEndsWith('?identity_check=sign_in_not_fresh', $result['location']);
        self::assertNull($result['verify']($purpose));
    }

    /**
     * When the provider refuses or the callback fails, a person signing in AGAIN goes back to the
     * page they came from, told it didn't work, never to the login page, where "Continue with
     * Whity ID" signed them in afresh and recorded nothing (WHIT-1371). The log says why.
     */
    public function testAFailedReauthCallbackGoesBackToThePageAndIsLogged(): void
    {
        $log = $this->captureErrorLog();
        $_COOKIE = ['sso_flow_token' => $this->jwtParser->create([
            'state' => 's', 'nonce' => 'n', 'code_verifier' => 'v',
            'provider_id' => $this->providerId, 'tenant_id' => 0, 'provider_key' => 'google',
            'reauth_profile_id' => $this->profileId, 'reauth_tenant_id' => $this->tenantId,
            'reauth_return_to' => '/admin/settings/owners', 'reauth_route_id' => null,
            'reauth_purpose' => 'workspace-ownership:offer-1-9-co_owner',
        ], 600, 'oidc_flow')];
        $_GET = ['error' => 'login_required', 'state' => 's'];
        $handler = new SsoAuthHandler(...$this->handlerArgsWithReauth());

        $res = $handler->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

        self::assertSame(self::APP_URL . '/admin/settings/owners?identity_check=sign_in_failed', $this->location($res));
        $line = $this->lastReauthLog($log);
        self::assertSame('sign_in_failed', $line['outcome']);
        self::assertSame('denied:login_required', $line['detail']);
        self::assertSame('workspace-ownership', $line['kind'], 'the kind, never the subject');
        self::assertSame($this->profileId, $line['profile_id']);

        // The next, ordinary sign-in on the same worker still lands on the login page.
        $_COOKIE = [];
        $_GET = ['code' => 'c', 'state' => 's'];
        self::assertStringContainsString('sso_error=expired', $this->location($handler->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google'])));
    }

    public function testEveryReauthOutcomeIsLoggedWithoutSecrets(): void
    {
        $log = $this->captureErrorLog();
        $this->gateRoundTrip('workspace-ownership:offer-' . $this->tenantId . '-9-co_owner', ['auth_time' => time() - 900]);

        $text = (string) file_get_contents($log);
        self::assertStringContainsString('"outcome":"started"', $text);
        $line = $this->lastReauthLog($log);
        self::assertSame('sign_in_not_fresh', $line['outcome']);
        self::assertMatchesRegularExpression('/^auth_time_age=9\d\d$/', (string) $line['detail']);
        self::assertStringNotContainsString(self::SUBJECT, $text);
        self::assertStringNotContainsString('alice@acme.test', $text);
        self::assertStringNotContainsString('offer-', $text);
    }

    private function captureErrorLog(): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'reauth-log');
        $previous = ini_set('error_log', $file);
        $this->restoreErrorLog = static function () use ($previous, $file): void {
            ini_set('error_log', $previous === false ? '' : $previous);
            @unlink($file);
        };

        return $file;
    }

    /** @return array<string, mixed> */
    private function lastReauthLog(string $file): array
    {
        $lines = array_values(array_filter(
            explode("\n", (string) file_get_contents($file)),
            static fn (string $l): bool => str_contains($l, '[sso.reauth] '),
        ));
        self::assertNotSame([], $lines, 'a reauth outcome is logged');
        $json = substr((string) end($lines), (int) strpos((string) end($lines), '[sso.reauth] ') + 13);

        return (array) json_decode(trim($json), true);
    }

    /**
     * A provider a workspace set up itself confirms its staff's everyday
     * approvals, never who owns, exports or deletes a workspace.
     */
    public function testAWorkspacesOwnProviderDoesNotConfirmAnOwnersAct(): void
    {
        $everyday = 'password-reset:12';
        $result = $this->gateRoundTrip($everyday, ['auth_time' => time()], self::SUBJECT, $this->tenantProviderId);
        self::assertStringEndsWith('?identity_check=signed_in', $result['location']);
        self::assertNotNull($result['verify']($everyday));

        foreach (['workspace-ownership:offer-' . $this->tenantId . '-9-co_owner', 'workspace-export:' . $this->tenantId, 'workspace-deletion:77'] as $purpose) {
            $result = $this->gateRoundTrip($purpose, ['auth_time' => time()], self::SUBJECT, $this->tenantProviderId);
            self::assertStringEndsWith('?identity_check=sign_in_mismatch', $result['location'], $purpose);
            self::assertNull($result['verify']($purpose), $purpose);
        }
    }

    /** Someone else signing in at the provider never confirms this approver. */
    public function testADifferentPersonsSignInConfirmsNothing(): void
    {
        $this->exec("INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES ('Mallory', 'x', false, 0, 0, NOW(), NOW())");
        $other = (int) $this->pdo->lastInsertId();
        (new ExternalIdentityRepository($this->pdo))->link($other, 'google', self::ISSUER, 'google-sub-mallory', 'mallory@acme.test');

        $purpose = 'workspace-ownership:offer-' . $this->tenantId . '-9-co_owner';
        $result = $this->gateRoundTrip($purpose, ['auth_time' => time()], 'google-sub-mallory');

        self::assertStringEndsWith('?identity_check=sign_in_mismatch', $result['location']);
        self::assertNull($result['verify']($purpose));
    }

    /** A fresh sign-in for one approval does not approve another, and runs out after five minutes. */
    public function testAFreshSignInCountsForThatApprovalOnlyAndForFiveMinutes(): void
    {
        $purpose = 'workspace-ownership:remove-' . $this->tenantId . '-9';
        $result = $this->gateRoundTrip($purpose, ['auth_time' => time()]);

        self::assertNull($result['verify']('workspace-ownership:remove-' . $this->tenantId . '-10'), 'another approval');
        $this->exec("UPDATE signing_challenges SET expires_at = '2000-01-01 00:00:00'");
        self::assertNull($result['verify']($purpose), 'after five minutes');
    }

    /**
     * @param array<string, mixed> $claims
     * @return array{location: string, verify: \Closure(string): ?string}
     */
    private function gateRoundTrip(string $purpose, array $claims, string $sub = self::SUBJECT, ?int $workspaceProviderId = null): array
    {
        $this->exec('DELETE FROM external_identities WHERE profile_id = ' . $this->profileId);
        $this->linkIdentity();
        if ($workspaceProviderId !== null) {
            (new ExternalIdentityRepository($this->pdo))->link($this->profileId, 'google', self::ISSUER, self::SUBJECT, 'alice@acme.test', $workspaceProviderId);
        }
        $this->exec("UPDATE profiles SET auth_method = 'idp' WHERE id = " . $this->profileId);
        $handler = new SsoAuthHandler(...$this->handlerArgsWithReauth());
        $challenges = new \Whity\Core\Document\Signing\SigningChallengeRepository($this->pdo);
        $check = new \Whity\Core\Security\IdentityCheck($this->pdo, $challenges);

        $started = $check->start($this->tenantId, $this->profileId, $purpose, 'changing who owns a workspace');
        self::assertSame('fresh_sign_in', $started['method'] ?? null);
        self::assertSame($purpose, $started['purpose'] ?? null, 'the page is told which approval to sign in again for');

        $_COOKIE = ['access_token' => $this->jwtParser->create([
            'profile_id' => $this->profileId, 'active_tenant_id' => $this->tenantId,
            'email' => 'alice@acme.test', 'role' => 'admin', 'token_epoch' => 0,
        ], 900, 'access')];
        $_GET = ['reauth' => 'gate', 'purpose' => $purpose, 'return_to' => '/admin/settings/owners'];
        $start = $handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        $authorize = $this->location($start);
        self::assertStringStartsWith('https://accounts.google.com/', $authorize, $authorize);
        parse_str((string) parse_url($authorize, PHP_URL_QUERY), $q);
        self::assertSame('login', $q['prompt'] ?? null);

        // The flow cookie start() set (headers can't be read back under the CLI).
        $_COOKIE['sso_flow_token'] = $this->jwtParser->create([
            'state' => $q['state'], 'nonce' => $q['nonce'], 'code_verifier' => 'v',
            'provider_id' => $workspaceProviderId ?? $this->providerId, 'tenant_id' => $workspaceProviderId === null ? 0 : $this->tenantId, 'provider_key' => 'google',
            'reauth_profile_id' => $this->profileId, 'reauth_tenant_id' => $this->tenantId,
            'reauth_return_to' => '/admin/settings/owners', 'reauth_route_id' => null,
            'reauth_purpose' => $purpose,
        ], 600, 'oidc_flow');
        $now = time();
        $this->http->tokenResponse = ['id_token' => JWT::encode([
            'iss' => self::ISSUER, 'aud' => self::CLIENT_ID, 'sub' => $sub, 'email' => 'alice@acme.test',
            'email_verified' => true, 'nonce' => $q['nonce'], 'iat' => $now, 'exp' => $now + 3600,
        ] + $claims, $this->privatePem, 'RS256', $this->kid), 'access_token' => 'at'];
        $_GET = ['code' => 'c', 'state' => $q['state']];
        $back = $handler->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
        $_GET = [];
        $_COOKIE = [];

        return [
            'location' => $this->location($back),
            'verify' => fn (string $p): ?string => $check->verify($this->tenantId, $this->profileId, $p, null),
        ];
    }

    /** @return array<string, mixed> */
    private function handlerArgsWithReauth(): array
    {
        $prop = new \ReflectionProperty(SsoAuthHandler::class, 'engine');
        $engine = $prop->getValue($this->handler);
        $authProp = new \ReflectionProperty(SsoAuthHandler::class, 'auth');
        $emailRepo = new ProfileEmailRepository($this->pdo);

        return [
            'engine' => $engine,
            'providers' => new IdentityProviderRepository($this->pdo),
            'emails' => $emailRepo,
            'hostResolver' => new HostResolver(new TenantHostRepository($this->pdo), 'example.test'),
            'jwtParser' => $this->jwtParser,
            'secrets' => new EncryptedSecretStore(['v1' => 'sso_test_key_0123456789abcdef0123456789'], 'v1'),
            'auth' => $authProp->getValue($this->handler),
            'linker' => new FederatedIdentityLinker($this->pdo, new ExternalIdentityRepository($this->pdo), $emailRepo, new MembershipRepository($this->pdo), new \Whity\Core\Identity\TenantEmailDomainsRepository($this->pdo)),
            'settings' => $this->settings,
            'appUrl' => self::APP_URL,
            'sessions' => new \Whity\Auth\TokenValidator($this->jwtParser, $this->pdo),
            'identities' => new ExternalIdentityRepository($this->pdo),
            'signingChallenges' => new \Whity\Core\Document\Signing\SigningChallengeRepository($this->pdo),
        ];
    }

    // ── linking from Settings › Security (WHIT-1350) ─────────────────────────

    private function linkHandler(): SsoAuthHandler
    {
        return new SsoAuthHandler(...$this->handlerArgsWithReauth() + ['audit' => new AuditLogger($this->pdo, new NullLogger())]);
    }

    /** @param array<string, mixed> $extra */
    private function sessionCookie(array $extra = []): string
    {
        return $this->jwtParser->create([
            'profile_id'       => $this->profileId,
            'active_tenant_id' => $this->tenantId,
            'email'            => 'alice@acme.test',
            'role'             => 'admin',
            'token_epoch'      => 0,
        ] + $extra, 900, 'access');
    }

    /** A link flow whose provider account is a DIFFERENT address from the core account. */
    private function primeLinkFlow(string $sub = 'wid-sub-1', ?int $linkProfileId = null): void
    {
        $this->primeFlow(sub: $sub, email: 'amro@personal.test');
        $flow = $this->jwtParser->parse($_COOKIE['sso_flow_token']);
        self::assertIsArray($flow);
        $_COOKIE['sso_flow_token'] = $this->jwtParser->create([
            'state' => 'state-1', 'nonce' => 'nonce-1', 'code_verifier' => 'verifier-1',
            'provider_id' => $this->providerId, 'tenant_id' => 0, 'provider_key' => 'google',
            'link_profile_id' => $linkProfileId ?? $this->profileId,
        ], 600, 'oidc_flow');
        $_COOKIE['access_token'] = $this->sessionCookie();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
    }

    public function testLinkingStartsOnlyFromASessionAndAlwaysUsesTheOperatorsProvider(): void
    {
        $handler = $this->linkHandler();
        $_GET = ['link' => '1'];
        $refused = $handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertStringContainsString('/settings/security?identity_link=sign_in_first', $this->location($refused));

        $_COOKIE = ['access_token' => $this->sessionCookie()];
        $_GET = ['link' => '1'];
        $res = $handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth', $this->location($res));
        self::assertStringContainsString('prompt=login', $this->location($res));
    }

    public function testASessionConfinedByAWorkspaceProviderCannotLink(): void
    {
        $_COOKIE = ['access_token' => $this->sessionCookie([\Whity\Auth\TenantConfinement::CLAIM => $this->tenantId])];
        $_GET = ['link' => '1'];
        $res = $this->linkHandler()->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);

        self::assertStringContainsString('identity_link=sign_in_first', $this->location($res));
    }

    /**
     * Reads the session cookie, so the same call can answer differently.
     *
     * @phpstan-impure
     * @return list<string> the names offered
     */
    private function offered(string $host, ?string $link = '1'): array
    {
        $_GET = $link === null ? [] : ['link' => $link];
        $res = $this->linkHandler()->providers(new Request('GET', '/api/v1/auth/sso/providers', ['Host' => $host], ''));

        return array_column(json_decode($res->getBody(), true)['data'], 'display_name');
    }

    public function testWhatMayBeLinkedIsTheOperatorsProviderOnAWorkspacesOwnAddressToo(): void
    {
        // WHIT-2339: the server's address belongs to a workspace, which has its
        // own provider under the same key.
        $this->exec("UPDATE tenants SET branding_host = 'app.test' WHERE id = {$this->tenantId}");
        $_COOKIE = ['access_token' => $this->sessionCookie()];

        self::assertSame(['Google'], $this->offered('app.test'));
        self::assertSame(['Google'], $this->offered('app.test:443'));
        self::assertSame(['Google'], $this->offered('elsewhere.test'), 'an address no workspace owns');

        // The sign-in page at that address is as before, signed in or not.
        self::assertSame(['Acme Google'], $this->offered('app.test', null));
        $_COOKIE = [];
        self::assertSame(['Acme Google'], $this->offered('app.test', null));
    }

    public function testNothingIsOfferedForLinkingWhereLinkingWouldBeRefused(): void
    {
        $this->exec("UPDATE tenants SET branding_host = 'app.test' WHERE id = {$this->tenantId}");
        self::assertSame([], $this->offered('app.test'), 'nobody signed in');

        $_COOKIE = ['access_token' => $this->sessionCookie([\Whity\Auth\TenantConfinement::CLAIM => $this->tenantId])];
        self::assertSame([], $this->offered('app.test'), 'a session from the workspace\'s own provider');

        $_COOKIE = ['access_token' => $this->sessionCookie()];
        self::assertSame(['Google'], $this->offered('app.test'));
        self::assertSame([], $this->offered('acme.example.test'), 'the provider never comes back to this address');

        (new IdentityProviderRepository($this->pdo))->update($this->providerId, 0, ['enabled' => false]);
        self::assertSame([], $this->offered('app.test'), 'the operator switched it off');

        (new IdentityProviderRepository($this->pdo))->update($this->providerId, 0, ['enabled' => true]);
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');
        self::assertSame([], $this->offered('app.test'), 'sign-in providers are off');
    }

    // ── the provider for AI apps only (WHIT-2339) ────────────────────────────

    private function forAiAppsOnly(): void
    {
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_LINK_ONLY, 'true');
    }

    /** @param array<string, string> $query */
    private function startWith(array $query): string
    {
        $_COOKIE = ['access_token' => $this->sessionCookie()];
        $_GET = $query;

        return $this->location($this->linkHandler()->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']));
    }

    public function testWithSingleSignOnOffNothingIsLinkedUnlessTheOperatorChoseIt(): void
    {
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_ENABLED, 'false');
        self::assertStringContainsString('sso_error=sso_disabled', $this->startWith(['link' => '1']));

        $this->primeLinkFlow();
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
        self::assertStringContainsString('sso_error=sso_disabled', $this->location($res));
        self::assertNull((new ExternalIdentityRepository($this->pdo))->findGlobalByIssuerSubject(self::ISSUER, 'wid-sub-1'));
    }

    public function testForAiAppsOnlyASignedInPersonLinksAndNobodyIsSignedIn(): void
    {
        $this->forAiAppsOnly();
        $this->exec("UPDATE tenants SET branding_host = 'app.test' WHERE id = {$this->tenantId}");

        $_COOKIE = ['access_token' => $this->sessionCookie()];
        self::assertSame(['Google'], $this->offered('app.test'), 'on a workspace\'s own address');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth', $this->startWith(['link' => '1']));

        $this->primeLinkFlow();
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
        self::assertStringContainsString('/settings/security?identity_link=linked', $this->location($res));
        $link = (new ExternalIdentityRepository($this->pdo))->findGlobalByIssuerSubject(self::ISSUER, 'wid-sub-1');
        self::assertSame($this->profileId, (int) ($link['profile_id'] ?? 0));

        // The link it just made opens nothing here.
        $this->primeFlow(sub: 'wid-sub-1');
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        self::assertStringContainsString('sso_error=sso_disabled', $this->location($this->runCallback()));
    }

    public function testForAiAppsOnlyAVisitorCannotLink(): void
    {
        $this->forAiAppsOnly();
        $_GET = ['link' => '1'];
        $res = $this->linkHandler()->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);

        self::assertStringContainsString('identity_link=sign_in_first', $this->location($res));
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function otherUsesAtStart(): iterable
    {
        $native = ['mode' => 'native', 'port' => '50000', 'code_challenge' => str_repeat('a', 43), 'state' => 'state-of-the-app'];
        yield 'sign-in' => [[], 'sso_error=sso_disabled'];
        yield 'joining' => [['join' => 'acme'], 'sso_error=sso_disabled'];
        yield 'a form' => [['form' => 'contact'], 'sso_error=sso_disabled'];
        yield 'an invitation' => [['invite' => 'token-1'], 'sso_error=sso_disabled'];
        yield 'an app' => [$native, 'sso_error=sso_disabled'];
        yield 'an app that says it links' => [$native + ['link' => '1'], 'sso_error=native_unavailable'];
        yield 'signing a document' => [['reauth' => 'sign', 'route_id' => '5', 'return_to' => '/x'], 'sso_error=sso_disabled'];
        yield 'signing that says it links' => [['reauth' => 'sign', 'route_id' => '5', 'return_to' => '/x', 'link' => '1'], 'sso_error=sso_disabled'];
        yield 'an approval' => [['reauth' => 'gate', 'purpose' => 'password-reset:1', 'return_to' => '/x'], 'sso_error=sso_disabled'];
        yield 'an approval that says it links' => [['reauth' => 'gate', 'purpose' => 'password-reset:1', 'return_to' => '/x', 'link' => '1'], 'sso_error=sso_disabled'];
    }

    /** @param array<string, string> $query */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherUsesAtStart')]
    public function testForAiAppsOnlyEveryOtherUseIsRefusedAtTheStart(array $query, string $refusal): void
    {
        $this->forAiAppsOnly();

        self::assertStringContainsString($refusal, $this->startWith($query));
    }

    /** @return iterable<string, array{array<string, mixed>}> what the signed cookie of a flow begun before the switch says */
    public static function otherUsesAtTheCallback(): iterable
    {
        yield 'sign-in' => [[]];
        yield 'joining' => [['join_tenant_id' => 1, 'join_slug' => 'acme']];
        yield 'a form' => [['form_tenant_id' => 1, 'form_id' => 1, 'form_slug' => 'contact']];
        yield 'an invitation' => [['invite_token' => 'token-1']];
        yield 'an app' => [['native_port' => 50000, 'native_challenge' => 'c', 'native_state' => 's']];
        yield 'an app, with a link' => [['native_port' => 50000, 'native_challenge' => 'c', 'native_state' => 's', 'link_profile_id' => 1]];
        yield 'signing a document' => [['reauth_profile_id' => 1, 'reauth_tenant_id' => 1, 'reauth_route_id' => 5, 'reauth_return_to' => '/x']];
        yield 'an approval' => [['reauth_profile_id' => 1, 'reauth_tenant_id' => 1, 'reauth_purpose' => 'password-reset:1', 'reauth_return_to' => '/x']];
        yield 'an approval, with a link' => [['reauth_profile_id' => 1, 'reauth_purpose' => 'password-reset:1', 'reauth_return_to' => '/x', 'link_profile_id' => 1]];
    }

    /** @param array<string, mixed> $flow */
    #[\PHPUnit\Framework\Attributes\DataProvider('otherUsesAtTheCallback')]
    public function testForAiAppsOnlyEveryOtherUseIsRefusedAgainAtTheCallback(array $flow): void
    {
        $this->forAiAppsOnly();
        $this->linkIdentity();
        $this->primeFlow();
        $_COOKIE['sso_flow_token'] = $this->jwtParser->create($flow + [
            'state' => 'state-1', 'nonce' => 'nonce-1', 'code_verifier' => 'verifier-1',
            'provider_id' => $this->providerId, 'tenant_id' => 0, 'provider_key' => 'google',
        ], 600, 'oidc_flow');
        $_COOKIE['access_token'] = $this->sessionCookie();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
        self::assertStringContainsString('/login?sso_error=sso_disabled', $this->location($res));
        self::assertSame(0, (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.identity.linked'"));
    }

    public function testForAiAppsOnlyNoPageOffersTheProvider(): void
    {
        $this->forAiAppsOnly();
        $visit = new Request('GET', '/api/v1/auth/sso/providers', [], '');

        foreach ([[], ['access_token' => $this->sessionCookie()]] as $cookies) {
            $_COOKIE = $cookies;
            $_GET = [];
            $body = json_decode($this->linkHandler()->providers($visit)->getBody(), true);
            self::assertSame([], $body['data']);
            self::assertArrayNotHasKey('link_only', $body, 'the sign-in page is not told');
        }
        self::assertSame([], $this->linkHandler()->signInProviders($visit), 'the page apps open');
        self::assertSame([], (new \Whity\Core\Signup\JoinProviders(new IdentityProviderRepository($this->pdo), $this->settings))->list(), 'join, register and form pages');
        $_COOKIE = [];
        self::assertSame([], $this->offered('app.test'), 'a visitor who asks what may be linked');
    }

    public function testTheCardIsToldWhenALinkSignsNobodyIn(): void
    {
        $linkOnly = function (): bool {
            $_GET = ['link' => '1'];
            $_COOKIE = ['access_token' => $this->sessionCookie()];

            return json_decode($this->linkHandler()->providers(new Request('GET', '/api/v1/auth/sso/providers', [], ''))->getBody(), true)['link_only'];
        };
        $on = $linkOnly();
        $this->forAiAppsOnly();
        self::assertSame([false, true], [$on, $linkOnly()]);
    }

    public function testALinkThatFailsAtTheProviderComesBackToSettings(): void
    {
        $this->primeLinkFlow();
        $_GET = ['error' => 'access_denied', 'state' => 'state-1'];
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

        self::assertStringContainsString('/settings/security?identity_link=failed', $this->location($res));
    }

    public function testLinkingAttachesTheProviderAccountWhateverItsAddressAndIsAudited(): void
    {
        $this->primeLinkFlow();
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

        self::assertStringContainsString('/settings/security?identity_link=linked', $this->location($res));
        $link = (new ExternalIdentityRepository($this->pdo))->findGlobalByIssuerSubject(self::ISSUER, 'wid-sub-1');
        self::assertNotNull($link);
        self::assertSame($this->profileId, (int) $link['profile_id']);
        self::assertSame(1, (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.identity.linked'"));
        self::assertArrayNotHasKey('user', json_decode($res->getBody(), true) ?? [], 'no session is minted');
    }

    public function testLinkingByHandMakesAMatchedLinkThePersonsOwn(): void
    {
        $links = new ExternalIdentityRepository($this->pdo);
        $id = $links->link($this->profileId, 'google', self::ISSUER, 'wid-sub-1', 'amro@acme.test', linkedVia: ExternalIdentityRepository::VIA_AI_APP);
        $audited = fn (): int => (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.identity.linked'");

        // Another account there is refused as before, and changes nothing.
        $this->primeLinkFlow('wid-sub-2');
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
        self::assertStringContainsString('identity_link=already_linked', $this->location($res));
        self::assertSame(ExternalIdentityRepository::VIA_AI_APP, $links->findByProfileId($this->profileId)[0]['linked_via']);

        foreach ([1, 1] as $entries) {
            $this->primeLinkFlow('wid-sub-1');
            $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

            self::assertStringContainsString('identity_link=linked', $this->location($res));
            $rows = $links->findByProfileId($this->profileId);
            self::assertSame([[$id, null]], array_map(static fn (array $r): array => [$r['id'], $r['linked_via']], $rows));
            self::assertSame($entries, $audited(), 'once, when it became theirs');
        }
    }

    public function testAProviderAccountLinkedToSomebodyElseIsRefused(): void
    {
        $this->exec("INSERT INTO profiles (display_name, password_hash, two_factor_enabled, token_epoch, created_at, updated_at)
            VALUES ('Awss Haddad', '', false, 0, NOW(), NOW())");
        $other = (int) $this->pdo->lastInsertId();
        (new ExternalIdentityRepository($this->pdo))->link($other, 'google', self::ISSUER, 'wid-sub-1', 'awss@acme.test');

        $this->primeLinkFlow();
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

        self::assertStringContainsString('identity_link=taken', $this->location($res));
        self::assertSame(0, (int) $this->col("SELECT COUNT(*) FROM external_identities WHERE profile_id = {$this->profileId}"));
    }

    public function testTheCallbackRefusesWhenTheSessionIsNoLongerThePersonWhoStarted(): void
    {
        $this->primeLinkFlow(linkProfileId: $this->profileId + 999);
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

        self::assertStringContainsString('identity_link=failed', $this->location($res));
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM external_identities'));
    }

    // ── several services beside each other (WHIT-2344) ───────────────────────

    /** A second provider of the operator's, `orbit` by name, at its own issuer. */
    private function secondProvider(int $tenantId = 0): int
    {
        return (new IdentityProviderRepository($this->pdo))->insert($tenantId, [
            'provider_key' => 'whity_id', 'display_name' => 'Orbit', 'client_id' => self::CLIENT_ID,
            'client_secret_encrypted' => null, 'issuer' => 'https://orbit.example.test',
            'discovery_url' => null, 'scopes' => 'openid email profile', 'enabled' => true,
        ]);
    }

    /** @return array<string, mixed> */
    private function signInPage(?string $host = null): array
    {
        $_GET = [];

        return json_decode($this->handler->providers(new Request('GET', '/api/v1/auth/sso/providers', $host === null ? [] : ['Host' => $host], ''))->getBody(), true);
    }

    public function testTheOperatorsOrderHoldsOnEveryPageAndEmptyIsTheOrderThereWas(): void
    {
        $this->secondProvider();
        $this->secondProvider($this->tenantId);
        $this->exec("UPDATE tenants SET branding_host = 'app.test' WHERE id = {$this->tenantId}");
        $keys = fn (?string $host = null): array => array_column($this->signInPage($host)['data'], 'provider_key');
        $join = fn (): array => array_column((new \Whity\Core\Signup\JoinProviders(new IdentityProviderRepository($this->pdo), $this->settings))->list(), 'provider_key');

        self::assertSame(['google', 'whity_id'], $keys());
        self::assertSame(['google', 'whity_id'], $join());

        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SIGN_IN_ORDER, 'whity_id,google');
        self::assertSame(['whity_id', 'google'], $keys());
        self::assertSame(['whity_id', 'google'], $join());
        self::assertSame(['whity_id', 'google'], $keys('app.test'), 'a workspace with its own providers');
        $_COOKIE = ['access_token' => $this->sessionCookie()];
        self::assertSame(['Orbit', 'Google'], $this->offered('app.test'), 'My settings');

        // One the order doesn't name comes last, and one that is gone changes nothing.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SIGN_IN_ORDER, 'microsoft,whity_id');
        self::assertSame(['whity_id', 'google'], $keys());
    }

    public function testTheLineAndTheLinkAreNullUntilTheOperatorWritesThem(): void
    {
        $page = $this->signInPage();
        self::assertNull($page['sign_in_note']);
        self::assertNull($page['sign_in_link']);

        $this->settings->setGlobal('auth.sign_in_note_ar', 'استخدمت مدار من قبل؟');
        $this->settings->setGlobal('auth.sign_in_link_url', '/f/help');
        self::assertSame(['ar' => 'استخدمت مدار من قبل؟'], $this->signInPage()['sign_in_note']);
        self::assertNull($this->signInPage()['sign_in_link'], 'an address without words');

        $this->settings->setGlobal('auth.sign_in_link_en', 'Get help');
        $link = ['url' => '/f/help', 'text' => ['en' => 'Get help']];
        self::assertSame($link, $this->signInPage()['sign_in_link']);
        self::assertSame(
            ['sign_in_note' => ['ar' => 'استخدمت مدار من قبل؟'], 'sign_in_link' => $link],
            (new \Whity\Core\Signup\JoinProviders(new IdentityProviderRepository($this->pdo), $this->settings))->beside(),
        );
    }

    public function testAnAddressWrittenPastTheCheckIsNotShown(): void
    {
        $this->settings->setGlobal('auth.sign_in_link_en', 'Get help');
        (new \Whity\Core\Settings\GlobalSettingsRepository($this->pdo))->set('auth.sign_in_link_url', 'javascript:alert(1)');

        self::assertNull($this->signInPage()['sign_in_link']);
    }

    public function testAServiceSaysItMakesAWorkspaceOnlyWhereItDoes(): void
    {
        $this->exec("UPDATE tenants SET branding_host = 'app.test' WHERE id = {$this->tenantId}");
        self::assertSame([false], array_column($this->signInPage()['data'], 'creates_workspace'), 'nothing makes workspaces here');

        $args = $this->handlerArgsWithReauth();
        $this->handler = new SsoAuthHandler(...$args + ['workspaces' => new \Whity\Core\Tenant\FederatedWorkspaceProvisioner($this->pdo, $this->settings)]);
        self::assertSame([false], array_column($this->signInPage()['data'], 'creates_workspace'), 'the operator keeps it off');

        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_SELF_PROVISION_WORKSPACE, 'true');
        self::assertSame([true], array_column($this->signInPage()['data'], 'creates_workspace'));
        self::assertSame([false], array_column($this->signInPage('app.test')['data'], 'creates_workspace'), "a workspace's own provider never does");
    }

    public function testEachOfTwoServicesIsLinkedByItselfAndTheResultNamesIt(): void
    {
        $this->secondProvider();
        $links = new ExternalIdentityRepository($this->pdo);
        // The other service is linked already, for the same person.
        $links->link($this->profileId, 'whity_id', 'https://orbit.example.test', 'orbit-1', 'alice@acme.test');

        $this->primeLinkFlow();
        $res = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);

        self::assertStringEndsWith('/settings/security?identity_link=linked&provider=google', $this->location($res));
        self::assertSame(['google', 'whity_id'], $this->linkedKeys());

        // A second account at the same service is refused, and both links stay.
        $this->primeLinkFlow('wid-sub-2');
        $again = $this->linkHandler()->callback(new Request('GET', '/api/v1/auth/sso/google/callback', [], ''), ['provider' => 'google']);
        self::assertStringEndsWith('identity_link=already_linked&provider=google', $this->location($again));
        self::assertSame(['google', 'whity_id'], $this->linkedKeys());
    }

    /** @return list<string> */
    private function linkedKeys(): array
    {
        $keys = array_map(static fn (array $row): string => (string) $row['provider_key'], (new ExternalIdentityRepository($this->pdo))->findByProfileId($this->profileId));
        sort($keys);

        return $keys;
    }

    public function testALinkThatDoesNotStartNamesTheServiceAndTheNextRequestDoesNot(): void
    {
        $handler = $this->linkHandler();
        $_GET = ['link' => '1'];
        $res = $handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertStringEndsWith('identity_link=sign_in_first&provider=google', $this->location($res));

        $_GET = [];
        $_COOKIE = [];
        self::assertStringNotContainsString('provider=', $this->location($handler->callback(new Request('GET', '/x', [], ''), ['provider' => 'google'])));
    }

    // ── headless frontend (WHIT-693) ──────────────────────────────────────────

    public function testHeadlessFrontendReceivesTheRedirectsWhileTheCallbackStaysOnTheBackend(): void
    {
        $this->handler = ($this->makeHandler)(new \Whity\Core\Http\FrontendUrls([
            'APP_URL' => self::APP_URL,
            'FRONTEND_URL' => 'https://portal.example',
            'SSO_SUCCESS_URL' => 'https://portal.example/home',
        ]));

        // The provider is sent back to the BACKEND's callback, never the frontend.
        $start = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertStringContainsString(
            'redirect_uri=' . rawurlencode(self::APP_URL . '/api/v1/auth/sso/google/callback'),
            $this->location($start)
        );

        // A failure bounces to the frontend's login page...
        $bounce = $this->handler->start(new Request('GET', '/x', [], ''), ['provider' => 'nope']);
        self::assertSame('https://portal.example/login?sso_error=provider_unavailable', $this->location($bounce));

        // ...and a success lands on the overridden page.
        $this->linkIdentity();
        $this->primeFlow();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        self::assertSame('https://portal.example/home', $this->location($this->runCallback()));
    }

    // ── callback ────────────────────────────────────────────────────────────────

    public function testCallbackLinkedIdentityLogsInAndRedirectsToDashboard(): void
    {
        $this->linkIdentity();
        $this->primeFlow();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertSame(302, $res->getStatusCode(), $res->getBody());
        self::assertSame(self::APP_URL . '/dashboard', $this->location($res));

        // The link's last_login_at was stamped.
        self::assertNotNull(
            $this->col("SELECT last_login_at FROM external_identities WHERE subject = '" . self::SUBJECT . "'"),
            'a successful federated login stamps last_login_at'
        );
    }

    // ── the page they asked for (WHIT-2342) ─────────────────────────────────────

    private const ASKED = '/money/invoices/12?tab=lines#notes';

    /** @param array<string, string> $query */
    private function callbackFor(mixed $returnTo, array $query = []): string
    {
        $this->primeFlow(returnTo: $returnTo);
        $_GET = $query + ['code' => 'authcode', 'state' => 'state-1'];

        return $this->location($this->runCallback());
    }

    public function testASignInOpensThePageThatWasAskedFor(): void
    {
        $this->linkIdentity();
        self::assertSame(self::APP_URL . self::ASKED, $this->callbackFor(self::ASKED));
        // A worker keeps the handler: the next person's sign-in knows nothing of it.
        self::assertSame(self::APP_URL . '/dashboard', $this->callbackFor(null));
    }

    public function testThePageComesOnlyFromTheSignedCookie(): void
    {
        $this->linkIdentity();
        $raw = ['next' => '/admin/roles', 'return_to' => '/admin/roles'];

        self::assertSame(self::APP_URL . '/dashboard', $this->callbackFor(null, $raw));
        self::assertSame(self::APP_URL . self::ASKED, $this->callbackFor(self::ASKED, $raw));
    }

    /** @return iterable<string, array{mixed}> */
    public static function pagesNobodyIsSentTo(): iterable
    {
        yield 'another site' => ['https://evil.example/'];
        yield 'two slashes' => ['//evil.example'];
        yield 'a backslash' => ['/\\evil.example'];
        yield 'a new line' => ["/admin\r\nSet-Cookie: a=b"];
        yield 'the API' => ['/api/v1/auth/logout'];
        yield 'the sign-in page' => ['/login'];
        yield 'not text' => [['/admin']];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('pagesNobodyIsSentTo')]
    public function testAPageThatMayNotBeKeptOpensHomeInstead(mixed $page): void
    {
        $this->linkIdentity();
        self::assertSame(self::APP_URL . '/dashboard', $this->callbackFor($page));
    }

    public function testThePageStaysWithTheSignInPageWhileThereIsMoreToDo(): void
    {
        $kept = '&next=' . rawurlencode(self::ASKED);
        $this->linkIdentity();

        // Cancelled at the provider: they can try again.
        $this->primeFlow(returnTo: self::ASKED);
        $_GET = ['error' => 'access_denied', 'state' => 'state-1'];
        self::assertSame(self::APP_URL . '/login?sso_error=denied' . $kept, $this->location($this->runCallback()));

        // A workspace that requires a code app they don't have yet.
        $this->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at) VALUES ({$this->tenantId}, 'tenant', NULL, 0, '2026-01-01 00:00:00')");
        self::assertSame(self::APP_URL . '/login?sso=enroll' . $kept, $this->callbackFor(self::ASKED));
        $this->exec('DELETE FROM two_factor_policies');

        // Two workspaces to choose from.
        $this->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Sunrise', 'sunrise', NOW())");
        $this->exec('INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
            SELECT profile_id, ' . (int) $this->pdo->lastInsertId() . ", role_id, NULL, 'active', NOW() FROM memberships WHERE profile_id = {$this->profileId}");
        self::assertSame(self::APP_URL . '/login?sso=select' . $kept, $this->callbackFor(self::ASKED));
        self::assertSame(self::APP_URL . '/login?sso=select', $this->callbackFor(null));
    }

    public function testThePageGoesIntoTheSignedCookieAndIsNeverToldToTheProvider(): void
    {
        $start = function (array $query): string {
            $_GET = $query;

            return $this->location($this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']));
        };

        $location = $start(['next' => self::ASKED]);
        self::assertStringStartsWith('https://accounts.google.com/', $location);
        self::assertStringNotContainsString('invoices', $location);
        self::assertSame(self::ASKED, $this->signedFlow['return_to']);

        $start(['next' => '//evil.example']);
        self::assertNull($this->signedFlow['return_to']);
        $start(['next' => '/admin/roles', 'invite' => 'abc']);
        self::assertNull($this->signedFlow['return_to']);
    }

    /** The longest page that may be kept still leaves a cookie a browser takes. */
    public function testTheSignedCookieStaysSmallEnough(): void
    {
        $long = '/' . str_repeat('a/', 249) . 'a';
        $_GET = ['next' => $long];
        $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);

        self::assertSame($long, $this->signedFlow['return_to']);
        self::assertLessThan(3500, strlen($this->jwtParser->create($this->signedFlow->getArrayCopy(), 600, 'oidc_flow')));
    }

    public function testAStartThatFailsKeepsOnlyAPageThatMayBeKept(): void
    {
        $start = function (array $query): string {
            $_GET = $query;

            return $this->location($this->handler->start(new Request('GET', '/x', [], ''), ['provider' => 'nope']));
        };
        $failed = self::APP_URL . '/login?sso_error=provider_unavailable';

        self::assertSame($failed . '&next=%2Fadmin%2Froles', $start(['next' => '/admin/roles']));
        self::assertSame($failed, $start(['next' => '//evil.example']));
        // An invitation has its own way back, and the next request starts clean.
        self::assertSame($failed, $start(['next' => '/admin/roles', 'invite' => 'abc']));
        self::assertSame($failed, $start([]));
    }

    public function testAnInvitationLandsWhereItAlwaysDid(): void
    {
        $token = $this->inviteTo('alice@acme.test')['token'];
        $this->linkIdentity();
        $this->primeFlow(invite: $token);
        $_GET = ['code' => 'authcode', 'state' => 'state-1', 'next' => '/admin/roles'];

        self::assertSame(self::APP_URL . '/dashboard', $this->location($this->runCallback()));
    }

    /** WHIT-2136: past the workspace's deadline without a code app, they are led to set one up, not told they have no workspace. */
    public function testAProviderSignInThatNeedsACodeAppOpensItsSetUp(): void
    {
        $this->linkIdentity();
        $this->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at) VALUES ({$this->tenantId}, 'tenant', NULL, 0, '2026-01-01 00:00:00')");
        $signIn = function (int $provider, int $tenant): string {
            $this->primeFlow(providerId: $provider, tenantId: $tenant);
            $_GET = ['code' => 'authcode', 'state' => 'state-1'];
            $to = $this->location($this->runCallback());
            self::assertArrayNotHasKey('access_token', $_COOKIE);

            return $to;
        };
        self::assertSame(self::APP_URL . '/login?sso=enroll', $signIn($this->providerId, 0));
        // The workspace's own provider may not change the person's account, so it says so.
        self::assertStringContainsString('sso_error=needs_code_app', $signIn($this->tenantProviderId, $this->tenantId));
        // Nor can an app be set up while password sign-in is off.
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::PASSWORD_SIGN_IN, 'false');
        self::assertStringContainsString('sso_error=needs_code_app', $signIn($this->providerId, 0));

        // Once it is set up, the same sign-in goes straight in.
        $this->exec("UPDATE profiles SET two_factor_enabled = true WHERE id = {$this->profileId}");
        $this->primeFlow();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        self::assertSame(self::APP_URL . '/dashboard', $this->location($this->runCallback()));
    }

    public function testCallbackRefusesADeactivatedProfileEvenWithAnActiveMembership(): void
    {
        // Password login and refresh refuse profiles.status = 'inactive'; the
        // federated path must too, or deactivation is bypassed by the IdP button.
        $this->linkIdentity();
        $this->exec("UPDATE profiles SET status = 'inactive' WHERE id = {$this->profileId}");
        $this->primeFlow();
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();

        self::assertStringContainsString('/login?sso_error=no_membership', $this->location($res));
        self::assertArrayNotHasKey('access_token', $_COOKIE);
    }

    public function testCallbackVerifiedEmailMatchAutoLinksExistingProfileAndLogsIn(): void
    {
        // No prior link, but the verified IdP email matches Alice's VERIFIED
        // primary email → link-by-verified-email → login (WC-f3b17bd2).
        $this->primeFlow(email: 'alice@acme.test', emailVerified: true);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
        // A link to Alice's profile now exists.
        self::assertSame(
            (string) $this->profileId,
            (string) $this->col("SELECT profile_id FROM external_identities WHERE subject = '" . self::SUBJECT . "'")
        );
    }

    public function testCallbackUnverifiedEmailIsRefused(): void
    {
        // Verified-match would link, but the IdP says the email is NOT verified →
        // never link/provision by an unproven address (anti-takeover).
        $this->primeFlow(email: 'alice@acme.test', emailVerified: false);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=email_unverified', $this->location($res));
        self::assertSame(0, (int) $this->col("SELECT COUNT(*) FROM external_identities WHERE subject = '" . self::SUBJECT . "'"));
    }

    public function testCallbackNewVerifiedIdentityProvisionsAPasswordlessProfile(): void
    {
        // A verified identity whose email matches NO local profile → provision a
        // new passwordless profile + verified email + link. It has no membership,
        // so it lands on the "no workspace yet" page (WHIT-994), but the account
        // is provisioned and linked.
        $this->primeFlow(sub: 'brand-new-sub', email: 'newperson@fresh.test', emailVerified: true);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertSame(self::APP_URL . '/welcome', $this->location($res));

        // A passwordless profile + verified email + link were created.
        $pid = (int) $this->col("SELECT profile_id FROM external_identities WHERE subject = 'brand-new-sub'");
        self::assertGreaterThan(0, $pid);
        self::assertSame('', (string) $this->col("SELECT password_hash FROM profiles WHERE id = {$pid}"));
        self::assertContains(
            (string) $this->col("SELECT verified FROM profile_emails WHERE email = 'newperson@fresh.test'"),
            ['1', 't', 'true']
        );
    }

    public function testCallbackUnverifiedLocalEmailConflictIsRefused(): void
    {
        // A local profile_email for the IdP's email exists but is UNVERIFIED →
        // refuse (a half-registered local account must not be seizable via SSO).
        $this->exec("INSERT INTO profiles
            (display_name, password_hash, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES ('Pending', 'x', false, NULL, 0, 0, NOW(), NOW())");
        $pendingId = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($pendingId, 'pending@acme.test', false, true);

        $this->primeFlow(sub: 'conflict-sub', email: 'pending@acme.test', emailVerified: true);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=link_conflict', $this->location($res));
        self::assertSame(0, (int) $this->col("SELECT COUNT(*) FROM external_identities WHERE subject = 'conflict-sub'"));
    }

    public function testCallbackTenantTrustLinksActiveMemberAndConfinesSession(): void
    {
        // Acme's own IdP (tenant-trust) asserts a verified email belonging to an
        // ACTIVE MEMBER of Acme → link in the tenant namespace + session into Acme.
        $this->primeFlow(
            sub: 'tenant-sub',
            email: 'alice@acme.test',
            emailVerified: true,
            providerId: $this->tenantProviderId,
            tenantId: $this->tenantId,
        );
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
        // Linked in the TENANT namespace (provider_id = Acme's provider), so it can
        // never collide with or spoof the global (issuer, subject) namespace.
        self::assertSame(
            (string) $this->tenantProviderId,
            (string) $this->col("SELECT provider_id FROM external_identities WHERE subject = 'tenant-sub'")
        );
    }

    /** WHIT-2106: whether their sign-in was linked before or not. */
    public function testAWorkspacesOwnProviderSaysThatAccessIsPaused(): void
    {
        $come = function (): string {
            $this->primeFlow(emailVerified: true, providerId: $this->tenantProviderId, tenantId: $this->tenantId);
            $_GET = ['code' => 'authcode', 'state' => 'state-1'];

            return $this->location($this->runCallback());
        };
        $pause = fn () => $this->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$this->profileId} AND tenant_id = {$this->tenantId}");

        $pause();
        self::assertStringContainsString('/login?sso_error=access_paused', $come(), 'not linked yet');
        self::assertSame(1, (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login.failure' AND CAST(metadata AS TEXT) LIKE '%access_paused%'"));
        $this->exec("UPDATE profiles SET status = 'inactive' WHERE id = {$this->profileId}");
        self::assertStringContainsString('/login?sso_error=no_membership', $come(), 'switched off, not linked yet');
        $this->exec("UPDATE profiles SET status = 'active' WHERE id = {$this->profileId}");
        $this->exec("UPDATE memberships SET status = 'active' WHERE profile_id = {$this->profileId} AND tenant_id = {$this->tenantId}");
        self::assertStringNotContainsString('sso_error', $come());
        unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
        $pause();
        self::assertStringContainsString('/login?sso_error=access_paused', $come(), 'linked');
        self::assertArrayNotHasKey('access_token', $_COOKIE);
        $this->exec("UPDATE profiles SET status = 'inactive' WHERE id = {$this->profileId}");
        self::assertStringContainsString('/login?sso_error=no_membership', $come(), 'a switched-off account is not told apart');
    }

    /** Suspended here and at work elsewhere: they hear that it is paused, and nothing about the other workspace. */
    public function testPausedHereSaysNothingOfAnotherWorkspace(): void
    {
        $this->exec("INSERT INTO tenants (id, name, slug) VALUES (77, 'Other Bakery', 'other-bakery')");
        $this->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) SELECT profile_id, 77, role_id, 'active', created_at FROM memberships WHERE profile_id = {$this->profileId} AND tenant_id = {$this->tenantId}");
        foreach (['not linked yet', 'linked'] as $when) {
            if ($when === 'linked') {
                $this->exec("UPDATE memberships SET status = 'active' WHERE profile_id = {$this->profileId} AND tenant_id = {$this->tenantId}");
                $this->primeFlow(emailVerified: true, providerId: $this->tenantProviderId, tenantId: $this->tenantId);
                $_GET = ['code' => 'authcode', 'state' => 'state-1'];
                self::assertStringNotContainsString('sso_error', $this->location($this->runCallback()));
                unset($_COOKIE['access_token'], $_COOKIE['refresh_token']);
            }
            $this->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$this->profileId} AND tenant_id = {$this->tenantId}");
            $this->primeFlow(emailVerified: true, providerId: $this->tenantProviderId, tenantId: $this->tenantId);
            $_GET = ['code' => 'authcode', 'state' => 'state-1'];
            $answer = $this->runCallback();
            self::assertStringEndsWith('/login?sso_error=access_paused', $this->location($answer), $when);
            self::assertArrayNotHasKey('access_token', $_COOKIE, $when);
        }
    }

    public function testCallbackTenantTrustRefusesNonMember(): void
    {
        // A DIFFERENT tenant's member (Bob) — Acme's IdP asserts his verified email.
        // Bob is NOT a member of Acme, so the tenant-trust IdP must not reach him
        // (the cross-tenant takeover the review flagged). Refused, no link.
        $this->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Other', 'other', NOW())");
        $otherTenant = (int) $this->pdo->lastInsertId();
        $roleId = (int) $this->col('SELECT id FROM roles ORDER BY id ASC LIMIT 1');
        $this->exec("INSERT INTO profiles
            (display_name, password_hash, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES ('Bob', '" . password_hash('x', PASSWORD_BCRYPT, ['cost' => 4]) . "', false, NULL, 0, 0, NOW(), NOW())");
        $bobId = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($bobId, 'bob@other.test', true, true);
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
            VALUES (:p, :t, :r, NULL, 'active', NOW())")
            ->execute([':p' => $bobId, ':t' => $otherTenant, ':r' => $roleId]);

        $this->primeFlow(
            sub: 'bob-sub',
            email: 'bob@other.test',
            emailVerified: true,
            providerId: $this->tenantProviderId,
            tenantId: $this->tenantId,
        );
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=no_account', $this->location($res));
        self::assertSame(0, (int) $this->col("SELECT COUNT(*) FROM external_identities WHERE subject = 'bob-sub'"));
    }

    public function testCallbackStateMismatchIsRejected(): void
    {
        $this->linkIdentity();
        $this->primeFlow('real-state');
        $_GET = ['code' => 'authcode', 'state' => 'forged-state'];

        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=state_mismatch', $this->location($res));
    }

    public function testCallbackMissingFlowCookieIsRejected(): void
    {
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        // No $_COOKIE['sso_flow_token'].
        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=expired', $this->location($res));
    }

    public function testCallbackProviderErrorIsRejected(): void
    {
        $this->primeFlow();
        $_GET = ['error' => 'access_denied', 'state' => 'state-1'];
        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=denied', $this->location($res));
    }

    public function testCallbackNonceMismatchFailsVerification(): void
    {
        $this->linkIdentity();
        // Flow cookie nonce differs from the id_token nonce → verifyIdToken rejects.
        $this->primeFlow('state-1', 'cookie-nonce');
        // Re-sign the id_token with a DIFFERENT nonce.
        $now = time();
        $this->http->tokenResponse = ['id_token' => JWT::encode([
            'iss' => self::ISSUER, 'aud' => self::CLIENT_ID, 'sub' => self::SUBJECT,
            'nonce' => 'attacker-nonce', 'iat' => $now, 'exp' => $now + 3600,
        ], $this->privatePem, 'RS256', $this->kid)];
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();
        self::assertStringContainsString('/login?sso_error=failed', $this->location($res));
    }

    // ── self-service workspace on a first global-trust sign-in ───────────────

    // ── WHIT-1168: an invitation accepted by signing in ──────────────────────

    /** @return array{tenant: int, token: string} */
    private function inviteTo(string $email): array
    {
        $this->exec("INSERT INTO tenants (name, slug, created_at) VALUES ('Example Bakery', 'example-bakery', NOW())");
        $tenant = (int) $this->pdo->lastInsertId();
        $roleId = (int) $this->col('SELECT id FROM roles ORDER BY id ASC LIMIT 1');
        $invited = (new \Whity\Core\Identity\InvitationService($this->pdo, new \Whity\Core\Identity\ProfileProvisioner($this->pdo)))
            ->invite($tenant, $email, $roleId);

        return ['tenant' => $tenant, 'token' => $invited['token']];
    }

    public function testANewPersonAcceptsAnInvitationBySigningInAndLandsInTheWorkspace(): void
    {
        $invite = $this->inviteTo('newbie@fresh.test');
        $this->primeFlow(sub: 'newbie-sub', email: 'newbie@fresh.test', invite: $invite['token']);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();

        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
        $profile = $this->profileFor('newbie-sub');
        self::assertSame(1, (int) $this->col(
            "SELECT COUNT(*) FROM memberships WHERE profile_id = {$profile} AND tenant_id = {$invite['tenant']} AND status = 'active'"
        ));
        self::assertSame('accepted', (string) $this->col("SELECT status FROM invitations WHERE tenant_id = {$invite['tenant']}"));
        // No password was ever chosen.
        self::assertSame('', (string) $this->col("SELECT password_hash FROM profiles WHERE id = {$profile}"));
    }

    /** WHIT-1840: an account this sign-in makes starts in the language the invitation was read in. */
    public function testANewPersonsAccountStartsInTheLanguageOfTheInvitation(): void
    {
        $this->exec("DELETE FROM languages WHERE code = 'ar'");
        $this->exec("INSERT INTO languages (code, name, direction, enabled) VALUES ('ar', 'العربية', 'rtl', true)");
        $invite = $this->inviteTo('newbie@fresh.test');

        $this->primeFlow(sub: 'newbie-sub', email: 'newbie@fresh.test', invite: $invite['token'], inviteLanguage: 'ar');
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        self::assertSame(self::APP_URL . '/dashboard', $this->location($this->runCallback()));
        self::assertSame('ar', $this->col('SELECT language_code FROM profiles WHERE id = ' . $this->profileFor('newbie-sub')));
    }

    public function testAnExistingPersonsOwnLanguageStays(): void
    {
        $this->exec("DELETE FROM languages WHERE code = 'ar'");
        $this->exec("INSERT INTO languages (code, name, direction, enabled) VALUES ('ar', 'العربية', 'rtl', true)");
        $this->linkIdentity();
        $invite = $this->inviteTo('alice@acme.test');
        $this->primeFlow(invite: $invite['token'], inviteLanguage: 'ar');
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        self::assertSame(self::APP_URL . '/dashboard', $this->location($this->runCallback()));
        self::assertNull($this->col("SELECT language_code FROM profiles WHERE id = {$this->profileId}"));
    }

    public function testAnExistingPersonAcceptsAnInvitationBySigningIn(): void
    {
        $this->linkIdentity();
        $invite = $this->inviteTo('alice@acme.test');
        $this->primeFlow(invite: $invite['token']);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();

        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
        self::assertSame(1, (int) $this->col(
            "SELECT COUNT(*) FROM memberships WHERE profile_id = {$this->profileId} AND tenant_id = {$invite['tenant']} AND status = 'active'"
        ));
    }

    public function testAnInvitationSentToAnotherAddressIsNotTaken(): void
    {
        $invite = $this->inviteTo('someone-else@fresh.test');
        $this->primeFlow(sub: 'newbie-sub', email: 'newbie@fresh.test', invite: $invite['token']);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();

        self::assertStringContainsString('/login?sso_error=invite_other_email', $this->location($res));
        self::assertSame('pending', (string) $this->col("SELECT status FROM invitations WHERE tenant_id = {$invite['tenant']}"));
    }

    public function testAnUnusableInvitationSaysSo(): void
    {
        $this->primeFlow(sub: 'newbie-sub', email: 'newbie@fresh.test', invite: 'not-a-real-token');
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        self::assertStringContainsString('/login?sso_error=invite_invalid', $this->location($this->runCallback()));
    }

    private function enableSelfProvision(): void
    {
        $this->settings->setGlobal(\Whity\Core\Settings\SettingsRegistry::SSO_SELF_PROVISION_WORKSPACE, 'true');
    }

    private function signInNewPerson(string $sub = 'fresh-sub', string $email = 'fresh@person.test'): \Whity\Sdk\Http\Response
    {
        $this->primeFlow(sub: $sub, email: $email, emailVerified: true);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        return $this->runCallback();
    }

    private function profileFor(string $sub): int
    {
        return (int) $this->col("SELECT profile_id FROM external_identities WHERE subject = '{$sub}'");
    }

    public function testSelfProvisionOffSendsANewPersonToThePlainNeedAnInvitationPage(): void
    {
        // WHIT-994: no error code. They land on the "no workspace yet" page,
        // which says they need an invitation and names the address.
        $tenantsBefore = (int) $this->col('SELECT COUNT(*) FROM tenants');

        $res = $this->signInNewPerson();

        self::assertSame(self::APP_URL . '/welcome', $this->location($res));
        self::assertSame($tenantsBefore, (int) $this->col('SELECT COUNT(*) FROM tenants'));
    }

    public function testSelfProvisionOnAsksInsteadOfCreatingAWorkspaceSilently(): void
    {
        $this->enableSelfProvision();
        $tenantsBefore = (int) $this->col('SELECT COUNT(*) FROM tenants');

        $res = $this->signInNewPerson();

        self::assertSame(self::APP_URL . '/welcome', $this->location($res), $res->getBody());
        self::assertSame($tenantsBefore, (int) $this->col('SELECT COUNT(*) FROM tenants'));
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM memberships WHERE profile_id = ' . $this->profileFor('fresh-sub')));
    }

    public function testOnceTheyHaveCreatedTheirWorkspaceASignInGoesStraightIn(): void
    {
        $this->enableSelfProvision();
        $this->signInNewPerson();
        $pid = $this->profileFor('fresh-sub');
        (new \Whity\Core\Tenant\FederatedWorkspaceProvisioner($this->pdo, $this->settings))
            ->provisionFor($pid, 'fresh@person.test', new \Whity\Core\Identity\FederatedProviderContext($this->providerId, 'google', 0), 'Example Bakery');
        $tenantsAfter = (int) $this->col('SELECT COUNT(*) FROM tenants');

        $res = $this->signInNewPerson();

        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
        self::assertSame($tenantsAfter, (int) $this->col('SELECT COUNT(*) FROM tenants'));
        self::assertSame(1, (int) $this->col('SELECT COUNT(*) FROM memberships WHERE profile_id = ' . $pid));
    }

    public function testSelfProvisionLeavesAlonePeopleWhoAlreadyBelongSomewhere(): void
    {
        // Somebody already invited (not yet active) has been placed by a human;
        // a fresh workspace would route around that decision. They land on the
        // same page, which tells them their place is waiting (WHIT-994).
        $this->enableSelfProvision();
        $this->exec("INSERT INTO profiles
            (display_name, password_hash, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, created_at, updated_at)
            VALUES ('Invitee', '', false, NULL, 0, 0, NOW(), NOW())");
        $inviteeId = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($inviteeId, 'invitee@acme.test', true, true);
        $roleId = (int) $this->col('SELECT id FROM roles ORDER BY id ASC LIMIT 1');
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, ou_id, status, created_at)
            VALUES (:p, :t, :r, NULL, 'invited', NOW())")
            ->execute([':p' => $inviteeId, ':t' => $this->tenantId, ':r' => $roleId]);
        $tenantsBefore = (int) $this->col('SELECT COUNT(*) FROM tenants');

        $res = $this->signInNewPerson('invitee-sub', 'invitee@acme.test');

        self::assertSame(self::APP_URL . '/welcome', $this->location($res));
        self::assertSame($tenantsBefore, (int) $this->col('SELECT COUNT(*) FROM tenants'));
    }

    public function testATenantsOwnProviderIsNeverSentToTheCreateStep(): void
    {
        // A bring-your-own IdP is confined to its tenant: a person it signs in
        // who is not a member there is refused, never offered a workspace.
        $this->enableSelfProvision();
        $tenantsBefore = (int) $this->col('SELECT COUNT(*) FROM tenants');
        $this->primeFlow(sub: 'outsider-sub', email: 'outsider@elsewhere.test', providerId: $this->tenantProviderId, tenantId: $this->tenantId);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];

        $res = $this->runCallback();

        self::assertStringContainsString('/login?sso_error=', $this->location($res));
        self::assertStringNotContainsString('/welcome', $this->location($res));
        self::assertSame($tenantsBefore, (int) $this->col('SELECT COUNT(*) FROM tenants'));
    }

    public function testASignInIsAnnouncedWithTheSubjectAndNoWorkspace(): void
    {
        $this->enableSelfProvision();
        $seen = [];
        $this->hooks->listen(SsoAuthHandler::SIGNED_IN_EVENT, function (array $data) use (&$seen): array {
            $seen[] = $data;
            return $data;
        });

        $this->signInNewPerson();

        self::assertCount(1, $seen);
        self::assertSame($this->profileFor('fresh-sub'), $seen[0]['profile_id']);
        self::assertSame('fresh-sub', $seen[0]['subject']);
        self::assertSame(self::ISSUER, $seen[0]['issuer']);
        self::assertSame('google', $seen[0]['provider_key']);
        self::assertTrue($seen[0]['global_trust']);
        // A sign-in no longer creates a workspace (WHIT-994).
        self::assertNull($seen[0]['provisioned_tenant_id']);
    }

    public function testADeactivatedAccountSigningInGetsNoWorkspace(): void
    {
        // An operator's deactivation is their deny switch; removing somebody's
        // last membership must not turn it into a free new workspace.
        $this->enableSelfProvision();
        $this->exec("INSERT INTO profiles
            (display_name, password_hash, two_factor_enabled, two_factor_secret,
             two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
            VALUES ('Banned', '', false, NULL, 0, 0, 'inactive', NOW(), NOW())");
        $bannedId = (int) $this->pdo->lastInsertId();
        (new ProfileEmailRepository($this->pdo))->insert($bannedId, 'banned@example.test', true, true);
        $tenantsBefore = (int) $this->col('SELECT COUNT(*) FROM tenants');

        $res = $this->signInNewPerson('banned-sub', 'banned@example.test');

        self::assertStringContainsString('/login?sso_error=', $this->location($res));
        self::assertSame($tenantsBefore, (int) $this->col('SELECT COUNT(*) FROM tenants'));
    }

    // ── WHIT-1181: the person's phone from a verified phone_number ─────────

    private function phoneOf(int $profileId): ?string
    {
        $phone = $this->col('SELECT phone FROM profiles WHERE id = ' . $profileId);

        return is_string($phone) ? $phone : null;
    }

    private function signInWithPhone(string $phone, bool $verified = true): void
    {
        $this->primeFlow(extraClaims: ['phone_number' => $phone, 'phone_number_verified' => $verified]);
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        $res = $this->runCallback();
        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
    }

    public function testAVerifiedPhoneFromTheOperatorsProviderFillsAnEmptyPhoneAndRefreshesItsOwn(): void
    {
        $this->linkIdentity();
        $this->signInWithPhone('+962 79 123 4567');
        self::assertSame('+962791234567', $this->phoneOf($this->profileId));
        self::assertSame('identity_provider', $this->col('SELECT phone_source FROM profiles WHERE id = ' . $this->profileId));

        $this->signInWithPhone('+962791112222');
        self::assertSame('+962791112222', $this->phoneOf($this->profileId), 'a phone that came from a sign-in follows the provider');
    }

    public function testASignInNeverReplacesOrRefillsAPhoneThePersonSetOrCleared(): void
    {
        $this->linkIdentity();
        $phones = new \Whity\Core\Identity\PersonalPhone($this->pdo);

        $phones->setByPerson($this->profileId, '+447400123456');
        $this->signInWithPhone('+962791234567');
        self::assertSame('+447400123456', $this->phoneOf($this->profileId));

        $phones->setByPerson($this->profileId, null);
        $this->signInWithPhone('+962791234567');
        self::assertNull($this->phoneOf($this->profileId), 'cleared on purpose stays cleared');
    }

    public function testAnUnverifiedOrUnreadablePhoneIsIgnored(): void
    {
        $this->linkIdentity();
        $this->signInWithPhone('+962791234567', verified: false);
        self::assertNull($this->phoneOf($this->profileId));

        $this->signInWithPhone('0791234567');
        self::assertNull($this->phoneOf($this->profileId), 'no country code, nothing to store');
    }

    public function testAWorkspacesOwnProviderNeverWritesThePersonsPhone(): void
    {
        $this->primeFlow(
            sub: 'tenant-sub',
            email: 'alice@acme.test',
            emailVerified: true,
            providerId: $this->tenantProviderId,
            tenantId: $this->tenantId,
            extraClaims: ['phone_number' => '+962791234567', 'phone_number_verified' => true],
        );
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
        $res = $this->runCallback();
        self::assertSame(self::APP_URL . '/dashboard', $this->location($res), $res->getBody());
        self::assertNull($this->phoneOf($this->profileId));
    }
    private const NATIVE_VERIFIER = 'native-verifier-0123456789abcdefghijklmnopqrstuvwxyz-ABCDEF';

    /** @return array{port: int, challenge: string, state: string} */
    private function nativeTarget(): array
    {
        return ['port' => 43127, 'challenge' => \Whity\Auth\NativeSignInCodes::challengeFor(self::NATIVE_VERIFIER), 'state' => 'app-state-12345678'];
    }

    private function primeNativeFlow(): void
    {
        $this->primeFlow();
        $_COOKIE['sso_flow_token'] = $this->jwtParser->create([
            'state' => 'state-1',
            'nonce' => 'nonce-1',
            'code_verifier' => 'verifier-1',
            'provider_id' => $this->providerId,
            'tenant_id' => 0,
            'provider_key' => 'google',
            'native_port' => 43127,
            'native_challenge' => $this->nativeTarget()['challenge'],
            'native_state' => $this->nativeTarget()['state'],
        ], 600, 'oidc_flow');
        $_GET = ['code' => 'authcode', 'state' => 'state-1'];
    }

    /** @return array<string, string> */
    private function loopbackQuery(\Whity\Sdk\Http\Response $res): array
    {
        $loc = $this->location($res);
        self::assertStringStartsWith('http://127.0.0.1:43127/callback?', $loc, 'only ever to the loopback port the app named');
        parse_str((string) parse_url($loc, PHP_URL_QUERY), $query);
        /** @var array<string, string> $query */
        return $query;
    }

    /** What the page's form sends, through the checks that stand before every request. */
    private function answerApp(?string $check, string $answer = 'continue'): \Whity\Sdk\Http\Response
    {
        $request = new Request(
            'POST',
            \Whity\Api\AppSignInHandler::PAGE,
            ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => 'access_token=somebody', 'Origin' => 'null'],
            http_build_query(['check' => $check, 'answer' => $answer]),
        );

        return (new \Whity\Http\Middleware\RequestBodyValidator())->handle(
            $request,
            fn (Request $r): \Whity\Sdk\Http\Response => (new \Whity\Http\Middleware\CsrfGuard())->handle($r, fn (Request $r2): \Whity\Sdk\Http\Response => $this->appSignIn->answer($r2)),
        );
    }

    private function appPage(): \Whity\Sdk\Http\Response
    {
        return $this->appSignIn->show(new Request('GET', \Whity\Api\AppSignInHandler::PAGE, [], ''));
    }

    private function checkOnPage(): string
    {
        self::assertSame(1, preg_match('/name="check" value="([0-9a-f]{32})"/', $this->appPage()->getBody(), $m));

        return (string) ($m[1] ?? '');
    }

    /** @return array<string, string> what the app hears once the person pressed Continue */
    private function continueInApp(): array
    {
        self::assertSame(\Whity\Api\AppSignInHandler::PAGE, $this->location($this->runCallback()));

        return $this->loopbackQuery($this->answerApp($this->checkOnPage()));
    }

    /** @param array<string, string> $headers */
    private function exchange(string $code, string $verifier = self::NATIVE_VERIFIER, array $headers = ['X-Auth-Mode' => 'token']): \Whity\Sdk\Http\Response
    {
        return $this->handler->exchange(new Request(
            'POST',
            '/api/v1/auth/sso/native/exchange',
            $headers,
            (string) json_encode(['code' => $code, 'code_verifier' => $verifier]),
        ));
    }

    public function testNativeStartCarriesTheReturnInsideTheFlowCookie(): void
    {
        $target = $this->nativeTarget();
        $_GET = ['mode' => 'native', 'port' => (string) $target['port'], 'code_challenge' => $target['challenge'], 'state' => $target['state']];
        $res = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);

        // The flow cookie is sent as a header, which this harness can't read; the
        // callback tests build the same flow and prove what the claims do.
        self::assertSame(302, $res->getStatusCode());
        $loc = $this->location($res);
        self::assertStringStartsWith('https://accounts.google.com/', $loc);
        self::assertStringContainsString('code_challenge_method=S256', $loc);
        self::assertStringNotContainsString($target['state'], $loc, "the app's state is not the provider's state");
        self::assertStringNotContainsString($target['challenge'], $loc, "the app's challenge is not the provider's challenge");
        self::assertStringNotContainsString('43127', $loc, 'the loopback port stays inside the signed flow cookie');
    }

    public function testNativeStartRefusesAnythingButALoopbackPortAChallengeAndAState(): void
    {
        $target = $this->nativeTarget();
        $cases = [
            'privileged port' => ['port' => '80'],
            'port too high' => ['port' => '70000'],
            'not a port' => ['port' => 'abc'],
            'no challenge' => ['code_challenge' => ''],
            'short challenge' => ['code_challenge' => 'abc'],
            'no state' => ['state' => ''],
        ];
        foreach ($cases as $label => $override) {
            $_GET = ['mode' => 'native', 'port' => (string) $target['port'], 'code_challenge' => $target['challenge'], 'state' => $target['state']] + [];
            foreach ($override as $k => $v) {
                $_GET[$k] = $v;
            }
            $res = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
            self::assertStringContainsString('sso_error=native_invalid', $this->location($res), $label);
            self::assertArrayNotHasKey('sso_flow_token', $_COOKIE, $label . ': no flow starts');
            $_GET = [];
            $_COOKIE = [];
        }

        // Native never rides with a join, a form, a link, an invitation or a reauth.
        $_GET = ['mode' => 'native', 'port' => '43127', 'code_challenge' => $target['challenge'], 'state' => $target['state'], 'invite' => 'tok'];
        $res = $this->handler->start(new Request('GET', '/api/v1/auth/sso/google/start', [], ''), ['provider' => 'google']);
        self::assertStringContainsString('sso_error=native_unavailable', $this->location($res));
    }

    /** WHIT-2117: signing in at the provider alone gives an app nothing. */
    public function testThePersonIsAskedBeforeAnAppGetsAnything(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();

        $res = $this->runCallback();
        self::assertSame(\Whity\Api\AppSignInHandler::PAGE, $this->location($res), 'to the page, not to the app');
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));

        $page = $this->appPage();
        self::assertSame(200, $page->getStatusCode());
        foreach (['An app on this device wants to sign in to', 'Alice', 'alice@acme.test', 'press Cancel', '>Continue<', '>Cancel<'] as $said) {
            self::assertStringContainsString($said, $page->getBody());
        }
        self::assertStringNotContainsString('<script', $page->getBody());
        self::assertStringNotContainsString('43127', $page->getBody());
        self::assertSame(\Whity\Http\SecurityHeaders::SCRIPTLESS_FORM_PAGE, $page->getHeaders()['content-security-policy'] ?? null);
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'), 'looking at the page answers nothing');

        $this->reads = 'ar';
        self::assertStringContainsString('dir="rtl"', $this->appPage()->getBody());
        self::assertStringContainsString('متابعة', $this->appPage()->getBody());
    }

    /** The page's policy leaves its form free to lead anywhere, so no name may bring a form of its own. */
    public function testANameWithHtmlInItStaysText(): void
    {
        $html = '"><form action="https://elsewhere.test"><button>Continue</button></form>';
        $this->pdo->prepare('UPDATE profiles SET display_name = ? WHERE id = ?')->execute([$html, $this->profileId]);
        $this->pdo->prepare('UPDATE tenants SET name = ? WHERE id = ?')->execute([$html, $this->tenantId]);
        $this->appSignIn->ask($this->profileId, $html . '@acme.test', 1, 'google', $this->tenantId, true, $this->nativeTarget());

        $page = $this->appPage()->getBody();
        self::assertSame(3, substr_count($page, '&lt;form action=&quot;https://elsewhere.test&quot;&gt;'), 'the person, their address and the workspace');
        self::assertSame(1, substr_count($page, '<form'), 'one form, core\'s own');
        self::assertStringContainsString('<form method="post" action="' . \Whity\Api\AppSignInHandler::PAGE . '">', $page);
        self::assertSame(2, substr_count($page, '<button'));
    }

    public function testCancelTellsTheAppAndMakesNoCode(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $this->runCallback();
        $check = $this->checkOnPage();

        self::assertSame(['state' => 'app-state-12345678', 'error' => 'access_denied'], $this->loopbackQuery($this->answerApp($check, 'cancel')));
        self::assertSame(410, $this->answerApp($check)->getStatusCode(), 'a no stays a no');
        self::assertSame(410, $this->appPage()->getStatusCode());
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));
        self::assertSame(1, (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.native.cancelled'"));
    }

    public function testOnlyThePagesOwnAnswerCountsAndOnlyOnce(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $this->runCallback();
        $check = $this->checkOnPage();
        $cookie = $_COOKIE['app_sign_in_token'];

        self::assertSame(410, $this->answerApp(null)->getStatusCode(), 'without what the page holds');
        self::assertSame(410, $this->answerApp(str_repeat('0', 32))->getStatusCode(), 'with a guess');
        unset($_COOKIE['app_sign_in_token']);
        $gone = $this->answerApp($check);
        self::assertSame(410, $gone->getStatusCode(), 'without the cookie');
        self::assertStringContainsString('Go back to the app', $gone->getBody());
        self::assertStringContainsString('ارجع إلى التطبيق', $gone->getBody(), 'nobody known, so in both languages');
        $_COOKIE['app_sign_in_token'] = $this->jwtParser->create(['check' => $check] + (array) $this->jwtParser->parse($cookie), 300, 'oidc_flow');
        self::assertSame(410, $this->answerApp($check)->getStatusCode(), 'with a cookie made for something else');
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));

        $_COOKIE['app_sign_in_token'] = $cookie;
        self::assertArrayHasKey('code', $this->loopbackQuery($this->answerApp($check)));
        self::assertSame(410, $this->answerApp($check)->getStatusCode(), 'pressed twice');
        self::assertSame(1, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));
    }

    /** The older page says it is no longer waiting, and the newer one still works. */
    public function testASecondSignInMakesTheFirstPagesAnswerWorthless(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $this->runCallback();
        $first = $this->checkOnPage();
        $this->primeNativeFlow();
        $this->runCallback();
        $second = $this->checkOnPage();

        self::assertSame(410, $this->answerApp($first)->getStatusCode());
        self::assertSame(410, $this->answerApp($first, 'cancel')->getStatusCode());
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));
        self::assertArrayHasKey('code', $this->loopbackQuery($this->answerApp($second)));
    }

    /** @return array<string, array{string, bool}> what happens while the page is open, and whether Continue still answers */
    public static function whileThePageIsOpen(): array
    {
        return [
            'password changed or signed out everywhere' => ['UPDATE profiles SET token_epoch = token_epoch + 1 WHERE id = %d', false],
            'suspended' => ["UPDATE memberships SET status = 'suspended' WHERE profile_id = %d", true],
            'removed' => ['DELETE FROM memberships WHERE profile_id = %d', true],
            'switched off' => ["UPDATE profiles SET status = 'inactive' WHERE id = %d", true],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whileThePageIsOpen')]
    public function testWhatChangesWhileThePageIsOpenCounts(string $change, bool $answers): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $this->runCallback();
        $check = $this->checkOnPage();
        $this->pdo->exec(sprintf($change, $this->profileId));

        $answer = $this->answerApp($check);
        if (!$answers) {
            self::assertSame(410, $answer->getStatusCode());
            self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));

            return;
        }
        $session = $this->exchange($this->loopbackQuery($answer)['code']);
        self::assertSame(403, $session->getStatusCode());
        self::assertStringNotContainsString('access_token', $session->getBody());
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM sessions'));
    }

    /** Continue was pressed; then the password changes, or they sign out everywhere, before the app comes for its session. */
    public function testWhatEndsThePersonsSessionsEndsTheirUnusedCode(): void
    {
        $this->pdo->exec('UPDATE profiles SET token_epoch = 7 WHERE id = ' . $this->profileId);
        $this->linkIdentity();
        $this->primeNativeFlow();
        $code = $this->continueInApp()['code'];
        self::assertSame(200, $this->exchange($code)->getStatusCode(), 'an account that changed its password before');

        $this->primeNativeFlow();
        $code = $this->continueInApp()['code'];
        $this->pdo->exec('UPDATE profiles SET token_epoch = token_epoch + 1 WHERE id = ' . $this->profileId);
        $sessions = (int) $this->col('SELECT COUNT(*) FROM sessions');
        $refused = $this->exchange($code);
        self::assertSame(401, $refused->getStatusCode());
        self::assertStringNotContainsString('access_token', $refused->getBody());
        self::assertSame($sessions, (int) $this->col('SELECT COUNT(*) FROM sessions'));
        self::assertSame(
            'signed_out',
            json_decode((string) $this->col("SELECT metadata FROM audit_log WHERE action = 'auth.native.exchange_refused' ORDER BY id DESC LIMIT 1"), true)['reason'] ?? null,
        );
    }

    public function testThePagesCookieOpensNothingElse(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $this->runCallback();
        $token = $_COOKIE['app_sign_in_token'];
        $tokens = new \Whity\Auth\TokenValidator($this->jwtParser, $this->pdo);
        $_COOKIE = ['access_token' => $token, 'refresh_token' => $token, 'tenant_select_token' => $token, 'sso_flow_token' => $token];

        self::assertNull($tokens->validateAccessToken(), 'a session');
        self::assertNull($tokens->validateRefreshToken(), 'a refresh');
        self::assertNull($tokens->validateRefreshTokenFromString($token), 'an app\'s refresh');
        self::assertNull($tokens->validateAccessTokenFromBearer($token), 'a Bearer');
        self::assertNull($tokens->validateBearerForMcp($token), 'an AI app');
        self::assertNull($tokens->validateDeviceToken($token), 'a paired device');
        self::assertNull($tokens->validateTwoFactorEnrollmentToken($token), 'setting up a second step');
        $auth = new AuthHandler($this->pdo, $this->jwtParser, null, null, null, new NullLogger(), new AuditLogger($this->pdo, new NullLogger()), null);
        self::assertSame(401, $auth->handleSelectTenant(new Request('POST', '/api/v1/auth/select-tenant', [], '{"tenant_id":1}'))->getStatusCode(), 'choosing a workspace');
        self::assertStringContainsString('error', $this->location($this->runCallback()), 'a sign-in under way');
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM sessions'));
    }

    public function testNativeCallbackSendsAOneTimeCodeToTheLoopbackAndSetsNoSession(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();

        $query = $this->continueInApp();
        self::assertSame('app-state-12345678', $query['state']);
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $query['code']);
        self::assertArrayNotHasKey('access_token', $_COOKIE, 'the browser gets no session');
        self::assertArrayNotHasKey('refresh_token', $_COOKIE);
        self::assertSame(1, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));
        self::assertSame(0, (int) $this->col("SELECT COUNT(*) FROM native_sign_in_codes WHERE code_hash = " . $this->pdo->quote($query['code'])), 'only the hash is stored');
    }

    public function testTheCodeExchangesOnceForATokenModeSessionAndNeverAgain(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $code = $this->continueInApp()['code'];

        $res = $this->exchange($code);
        self::assertSame(200, $res->getStatusCode(), $res->getBody());
        $body = json_decode($res->getBody(), true);
        self::assertSame('Bearer', $body['token_type']);
        self::assertNotEmpty($body['access_token']);
        self::assertNotEmpty($body['refresh_token']);
        self::assertSame('alice@acme.test', $body['user']['email']);
        self::assertSame($this->tenantId, $body['user']['tenant_id']);
        self::assertArrayNotHasKey('access_token', $_COOKIE, 'token mode sets no cookie');
        $claims = $this->jwtParser->parse($body['access_token']);
        self::assertNotNull($claims);
        self::assertSame($this->profileId, $claims['profile_id']);
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'), 'spent');

        // Replay.
        $again = $this->exchange($code);
        self::assertSame(401, $again->getStatusCode());
        self::assertSame(1, (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.native.exchange_refused'"));
        self::assertSame(1, (int) $this->col("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.native.exchanged'"));
    }

    public function testAWrongVerifierSpendsTheCodeAndGetsNothing(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $code = $this->continueInApp()['code'];

        $wrong = $this->exchange($code, 'another-verifier-0123456789abcdefghijklmnopqrstuvwxyz');
        self::assertSame(401, $wrong->getStatusCode());
        self::assertStringNotContainsString('access_token', $wrong->getBody());

        // The right verifier is too late now: one attempt spends the code.
        self::assertSame(401, $this->exchange($code)->getStatusCode());
        self::assertSame(
            'wrong_verifier',
            json_decode((string) $this->col("SELECT metadata FROM audit_log WHERE action = 'auth.native.exchange_refused' ORDER BY id ASC LIMIT 1"), true)['reason'] ?? null,
        );
    }

    public function testAnExpiredCodeIsRefused(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $code = $this->continueInApp()['code'];

        $this->now += SsoAuthHandler::NATIVE_CODE_TTL + 1;
        $res = $this->exchange($code);
        self::assertSame(401, $res->getStatusCode());
        self::assertSame(
            'expired',
            json_decode((string) $this->col("SELECT metadata FROM audit_log WHERE action = 'auth.native.exchange_refused' ORDER BY id DESC LIMIT 1"), true)['reason'] ?? null,
        );
    }

    public function testTheExchangeIsTokenModeOnlyAndChecksItsInput(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $code = $this->continueInApp()['code'];

        self::assertSame(400, $this->exchange($code, self::NATIVE_VERIFIER, [])->getStatusCode(), 'no X-Auth-Mode: token');
        self::assertSame(400, $this->exchange('short', self::NATIVE_VERIFIER)->getStatusCode());
        self::assertSame(400, $this->exchange($code, 'short')->getStatusCode());
        self::assertSame(1, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'), 'a refused shape spends nothing');
        self::assertSame(200, $this->exchange($code)->getStatusCode());
    }

    public function testAProviderErrorOnANativeFlowGoesBackToTheLoopback(): void
    {
        $this->primeNativeFlow();
        $_GET = ['error' => 'access_denied', 'state' => 'state-1'];

        $query = $this->loopbackQuery($this->runCallback());
        self::assertSame('denied', $query['error']);
        self::assertSame('app-state-12345678', $query['state']);
        self::assertArrayNotHasKey('code', $query);
    }


    public function testExpiredCodesAreSweptOnTheNextExchangeAndByTheCleanupJob(): void
    {
        $this->linkIdentity();
        $this->primeNativeFlow();
        $stale = $this->continueInApp()['code'];
        $this->now += SsoAuthHandler::NATIVE_CODE_TTL + 1;
        self::assertSame(1, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'), 'the expired row waits for a sweep');

        // Another exchange sweeps it, whatever that exchange's own outcome.
        self::assertSame(401, $this->exchange(str_repeat('x', 43))->getStatusCode());
        self::assertSame(0, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'));
        self::assertSame(401, $this->exchange($stale)->getStatusCode(), 'and it cannot be used afterwards');

        // The daily job covers an instance nobody exchanges on. It runs on the
        // real clock, so these rows are dated against it.
        $codes = new \Whity\Auth\NativeSignInCodes($this->pdo);
        $codes->issue($this->profileId, 'alice@acme.test', $this->providerId, 0, false, 'challenge-0123456789012345678901234567890123', 0, 60);
        $codes->issue($this->profileId, 'alice@acme.test', $this->providerId, 0, false, 'challenge-0123456789012345678901234567890123', 0, -1);
        ob_start();
        (new \Whity\Commands\RevokedTokensCleanupCommand($this->pdo))->execute();
        $output = (string) ob_get_clean();
        self::assertStringContainsString('Cleaned 1 expired native sign-in codes', $output);
        self::assertSame(1, (int) $this->col('SELECT COUNT(*) FROM native_sign_in_codes'), 'the live one stays');
    }
}

/**
 * Stub OIDC HTTP client: canned discovery (getJson) + token response (postForm).
 */
final class StubOidcHttp implements HttpClient
{
    /** @var array<string, mixed>|null */
    public ?array $discovery = null;
    /** @var array<string, mixed>|null */
    public ?array $tokenResponse = null;

    public function getJson(string $url): ?array
    {
        return $this->discovery;
    }

    public function postForm(string $url, array $params): ?array
    {
        return $this->tokenResponse;
    }

    // ── native sign-in return (WHIT-1406) ────────────────────────────────────

}
