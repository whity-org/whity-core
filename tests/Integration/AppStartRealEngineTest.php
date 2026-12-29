<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AppSignInHandler;
use Whity\Api\AppSignInPage;
use Whity\Api\AppStartHandler;
use Whity\Api\EmailCodeSignInHandler;
use Whity\Api\SsoAuthHandler;
use Whity\Auth\AppSignInRequest;
use Whity\Auth\AuthHandler;
use Whity\Auth\EmailSignInCodes;
use Whity\Auth\JwtParser;
use Whity\Auth\LoginThrottleService;
use Whity\Auth\NativeSignInCodes;
use Whity\Auth\Oidc\JwksProvider;
use Whity\Auth\Oidc\OidcEngine;
use Whity\Auth\TenantConfinement;
use Whity\Auth\TotpService;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\AfterResponse;
use Whity\Core\Http\FrontendUrls;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Identity\ExternalIdentityRepository;
use Whity\Core\Identity\FederatedIdentityLinker;
use Whity\Core\Identity\IdentityProviderRepository;
use Whity\Core\Identity\MembershipRepository;
use Whity\Core\Identity\PasswordSignIn;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Identity\TenantEmailDomainsRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\EmailSignInCodeMailer;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;
use Whity\Http\Middleware\CsrfGuard;
use Whity\Http\Middleware\RequestBodyValidator;
use Whity\Sdk\Http\Response;

/**
 * An app signs its person in with the server's own sign-in (WHIT-2175),
 * against the migration-built schema and the real sign-in handlers, through
 * the checks that stand before every request.
 */
final class AppStartRealEngineTest extends TestCase
{
    private const SECRET = 'app_start_test_key_0123456789abcdef0123456789';
    private const TOTP_KEY = 'app-start-totp-test-encryption-key';
    private const VERIFIER = 'app-verifier-0123456789abcdefghijklmnopqrstuvwxyz-ABCDEF';
    private const PASSWORD = 'correct horse battery';
    private const EMAIL = 'sara@northwind.example';

    private PDO $pdo;
    private JwtParser $jwt;
    private SettingsService $settings;
    private AuthHandler $auth;
    private SsoAuthHandler $sso;
    private AppStartHandler $start;
    private AppSignInHandler $confirm;
    private TotpService $totp;
    private int $tenant;
    private int $person;

    /** @var list<string> */
    private array $sent = [];

    protected function setUp(): void
    {
        AfterResponse::reset();
        TenantContext::reset();
        $_GET = $_COOKIE = [];
        $this->pdo = SchemaFromMigrations::make(true);
        $this->jwt = new JwtParser(self::SECRET);
        $this->totp = new TotpService(self::TOTP_KEY);
        $globals = new GlobalSettingsRepository($this->pdo);
        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $this->settings = new SettingsService($globals, new TenantSettingsRepository($this->pdo));
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $database = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $database->forceConnect();
        $store = new DatabaseSharedStore($this->pdo);
        $throttle = new LoginThrottleService($store, 3, 50, 900);
        $this->auth = new AuthHandler($this->pdo, $this->jwt, null, null, $this->totp, new NullLogger(), $audit, $throttle, new TwoFactorPolicyResolver($database, new NullLogger()), $this->settings);

        $hostRepository = new TenantHostRepository($this->pdo);
        $hosts = new HostResolver($hostRepository, 'whity.test');
        $emails = new ProfileEmailRepository($this->pdo);
        $secrets = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');
        $bot = new BotCheck($globals, $secrets, new HttpFetcher());
        $signup = new WorkspaceSignupSettings($this->pdo);
        $mailer = new class (function (string $body): void {
            $this->sent[] = $body;
        }) implements Mailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)($subject);
            }
        };
        $codes = new NativeSignInCodes($this->pdo);
        $brand = static fn (Request $request): array => [
            'name' => 'Northwind <b>', 'language' => 'en', 'logo' => '/api/v1/branding/asset/1/logo.png', 'logo_dark' => null,
            'light' => ['primary' => '#7a1fa2', 'primary-foreground' => '#ffffff'], 'dark' => [],
        ];
        $this->confirm = new AppSignInHandler($this->pdo, $this->jwt, $codes, 'https://app.test', static fn (int $profileId): string => 'en', $audit, static function (string $token): void {
            $_COOKIE['app_sign_in_token'] = $token;
        }, $brand, $this->settings);
        $this->sso = new SsoAuthHandler(
            new OidcEngine(new HttpFetcher(), new JwksProvider(static fn (string $uri): array => []), $this->jwt),
            new IdentityProviderRepository($this->pdo),
            $emails,
            $hosts,
            $this->jwt,
            $secrets,
            $this->auth,
            new FederatedIdentityLinker($this->pdo, new ExternalIdentityRepository($this->pdo), $emails, new MembershipRepository($this->pdo), new TenantEmailDomainsRepository($this->pdo)),
            $this->settings,
            'https://app.test',
            audit: $audit,
            nativeCodes: $codes,
            appSignIn: $this->confirm,
        );
        $this->start = new AppStartHandler(
            $this->jwt,
            $this->auth,
            \Closure::fromCallable(PasswordSignIn::guard([$this->auth, 'handle'], $this->settings)),
            new EmailCodeSignInHandler(
                $this->pdo,
                new EmailSignInCodes($this->pdo),
                new EmailSignInCodeMailer(new BrandedEmailSender($mailer, new EmailLayout(), $this->settings)),
                $this->auth,
                new CustomerSignupService($this->pdo, $signup, CustomerSafeRole::make($this->pdo), new HookManager()),
                $signup,
                new FormRepository($this->pdo),
                $hosts,
                $hostRepository,
                $bot,
                $store,
                $audit,
                $this->settings,
            ),
            $this->sso,
            $this->confirm,
            $this->settings,
            $bot,
            new FrontendUrls(['APP_URL' => 'https://app.test']),
            $brand,
            static function (string $token): void {
                $_COOKIE['app_start_token'] = $token;
            },
        );

        $this->tenant = $this->workspace('Northwind', 'northwind');
        $this->pdo->prepare(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_secret, two_factor_backup_codes_version, token_epoch, status, created_at, updated_at)
             VALUES ('Sara Haddad', ?, FALSE, NULL, 0, 0, 'active', NOW(), NOW())"
        )->execute([password_hash(self::PASSWORD, PASSWORD_BCRYPT, ['cost' => 4])]);
        $this->person = (int) $this->pdo->lastInsertId();
        $emails->insert($this->person, self::EMAIL, true, true);
        // Shown before, so an emailed code is no fresh start of the account (which would end its second step).
        $this->pdo->prepare('UPDATE profile_emails SET shown_by = ?')->execute([\Whity\Core\Identity\ProfileProvisioner::SHOWN_BY_CODE]);
        $this->join($this->tenant);
    }

    protected function tearDown(): void
    {
        $_GET = $_COOKIE = [];
        TenantContext::reset();
        AfterResponse::reset();
        putenv(PasswordSignIn::BREAK_GLASS_ENV);
    }

    // ── the whole way ─────────────────────────────────────────────────────────

    public function testAPersonSignsInAndOnlyTheirContinueGivesTheAppASession(): void
    {
        $page = $this->open();
        self::assertStringContainsString('name="password"', $page->getBody());

        $asked = $this->post(['step' => 'password', 'email' => ' Sara@Northwind.example ', 'password' => self::PASSWORD]);
        self::assertSame([303, AppSignInHandler::PAGE], [$asked->getStatusCode(), $this->to($asked)]);
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM sessions'), 'signing in on the page makes no session');
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM native_sign_in_codes'), 'and no code before Continue');

        $tokens = $this->tokens($this->exchange($this->code($this->answer('continue'))));
        self::assertSame($this->person, $tokens['profile_id']);
        self::assertSame($this->tenant, $tokens['active_tenant_id']);
        self::assertArrayNotHasKey(TenantConfinement::CLAIM, $tokens);
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login.success'"), 'recorded once, as an ordinary sign-in');
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login.sso'"));
    }

    public function testTheCodeWorksOnceAndOnlyForTheAppThatAsked(): void
    {
        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $code = $this->code($this->answer('continue'));
        self::assertSame(401, $this->exchange($code, str_repeat('w', 43))->getStatusCode());
        self::assertSame(401, $this->exchange($code)->getStatusCode(), 'a wrong try spends it');
        self::assertSame(410, $this->answer('continue')->getStatusCode(), 'and the page answers once');
    }

    public function testCancelTellsTheApp(): void
    {
        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertStringContainsString('error=access_denied', $this->to($this->answer('cancel')));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM native_sign_in_codes'));
    }

    // ── the same refusals as any sign-in ──────────────────────────────────────

    public function testAWrongPasswordAndAnUnknownAddressGetTheSameAnswer(): void
    {
        $this->open();
        $wrong = $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => 'nope']);
        $this->open();
        $unknown = $this->post(['step' => 'password', 'email' => 'nobody@northwind.example', 'password' => 'nope']);
        self::assertSame([401, 401], [$wrong->getStatusCode(), $unknown->getStatusCode()]);
        $same = static fn (Response $page): string => (string) preg_replace(['/value="[0-9a-f]{32}"/', '/value="[^"]*@[^"]*"/'], '', $page->getBody());
        self::assertSame($same($wrong), $same($unknown));
        self::assertStringNotContainsString('nope', $wrong->getBody(), 'the password is not written back');
        self::assertSame(2, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action = 'auth.login.failure'"));
    }

    public function testTheLimitOnWrongPasswordsIsTheOneOfTheOrdinarySignIn(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->auth->handle(new Request('POST', '/api/v1/login', [], (string) json_encode(['email' => self::EMAIL, 'password' => 'nope'])));
        }
        $this->open();
        $page = $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame(429, $page->getStatusCode(), 'tries made elsewhere count here');
        self::assertNotEmpty($page->getHeaders()['retry-after'] ?? null);
    }

    /** The address is the one the server settled on, whatever a caller writes in the header. */
    public function testAnInventedAddressIsNeitherCountedNorRecorded(): void
    {
        $this->open();
        $request = new Request('POST', AppStartHandler::PAGE, ['X-Whity-Client-Ip' => '203.0.113.9'], (string) json_encode(['check' => $this->check(), 'step' => 'password', 'email' => self::EMAIL, 'password' => 'nope']));
        \Whity\Core\RateLimit\ClientIp::authenticate($request, ['REMOTE_ADDR' => '198.51.100.7'], []);
        $settled = \Whity\Core\RateLimit\ClientIp::fromRequest($request);
        self::assertNotSame('203.0.113.9', $settled);
        self::assertSame($settled, \Whity\Core\RateLimit\ClientIp::fromRequest(AppSignInRequest::of($request, '/api/v1/login', [])));
        self::assertSame(401, $this->start->answer($request)->getStatusCode());
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM audit_log WHERE ip_address = '203.0.113.9'"));
    }

    /** @return iterable<string, array{string, int}> */
    public static function whoMayNot(): iterable
    {
        yield 'a deactivated account' => ["UPDATE profiles SET status = 'inactive'", 401];
        yield 'paused access' => ["UPDATE memberships SET status = 'suspended'", 403];
        yield 'no workspace at all' => ['DELETE FROM memberships', 401];
        yield 'an unverified address' => ['UPDATE profile_emails SET verified = FALSE', 401];
        yield 'two-step required and not set up' => ["INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at, updated_at) SELECT id, 'tenant', NULL, 0, '2020-01-01 00:00:00', '2020-01-01 00:00:00' FROM tenants WHERE slug = 'northwind'", 200];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('whoMayNot')]
    public function testWhoMayNotSignInMayNotSignInToAnAppEither(string $change, int $status): void
    {
        $this->pdo->exec($change);
        $this->open();
        $page = $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertSame($status, $page->getStatusCode(), $page->getBody());
        self::assertSame('', $this->to($page));
        self::assertArrayNotHasKey('app_sign_in_token', $_COOKIE, 'the app is not even asked about');
    }

    public function testAChangeWhileTheQuestionIsOpenCounts(): void
    {
        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $code = $this->code($this->answer('continue'));
        $this->pdo->exec("UPDATE memberships SET status = 'suspended'");
        self::assertSame(403, $this->exchange($code)->getStatusCode());

        $this->pdo->exec("UPDATE memberships SET status = 'active'");
        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->pdo->exec('UPDATE profiles SET token_epoch = token_epoch + 1');
        self::assertSame(410, $this->answer('continue')->getStatusCode(), 'signed out everywhere meanwhile');
    }

    public function testPasswordSignInTurnedOffIsOffHereToo(): void
    {
        $this->provider();
        $this->open();
        $check = $this->check();
        $this->settings->setGlobal(SettingsRegistry::PASSWORD_SIGN_IN, 'false');
        $page = $this->start->show(new Request('GET', AppStartHandler::PAGE));
        self::assertStringNotContainsString('name="password"', $page->getBody());
        self::assertStringContainsString('/api/v1/auth/sso/orbit/start?mode=native&amp;port=43127&amp;code_challenge=', $page->getBody());
        self::assertSame(1, substr_count($page->getBody(), 'class="button main"') + substr_count($page->getBody(), '<button class="main"'), 'one main button');

        $sent = $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD], $check);
        self::assertSame(403, $sent->getStatusCode(), 'a form kept from before');
        self::assertSame('', $this->to($sent));
    }

    // ── second step, workspaces ───────────────────────────────────────────────

    public function testTheSecondStepIsAskedAndAWrongCodeDoesNotPass(): void
    {
        $secret = $this->twoStep();
        $this->open();
        self::assertSame(AppStartHandler::PAGE, $this->to($this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD])));
        self::assertArrayNotHasKey('app_sign_in_token', $_COOKIE, 'the password alone is not enough');
        self::assertStringNotContainsString('name="password"', $this->start->show(new Request('GET', AppStartHandler::PAGE))->getBody());

        $wrong = $this->post(['step' => 'two_step', 'code' => '000000']);
        self::assertSame(401, $wrong->getStatusCode());
        self::assertArrayNotHasKey('app_sign_in_token', $_COOKIE);

        $right = $this->post(['step' => 'two_step', 'code' => \OTPHP\TOTP::createFromSecret($secret)->now()]);
        self::assertSame(AppSignInHandler::PAGE, $this->to($right), $right->getBody());
        self::assertSame($this->person, $this->tokens($this->exchange($this->code($this->answer('continue'))))['profile_id']);
    }

    /** Somebody else's half-finished sign-in in this browser is never the one finished here. */
    public function testTheSecondStepOfAnotherTabIsNotTaken(): void
    {
        $secret = $this->twoStep();
        $_COOKIE['temp_auth_token'] = $this->jwt->create(['profile_id' => $this->person, 'email' => self::EMAIL, 'token_epoch' => 0, 'active_tenant_id' => $this->tenant], 300, 'temp');
        $this->open();
        $page = $this->post(['step' => 'two_step', 'code' => \OTPHP\TOTP::createFromSecret($secret)->now()]);
        self::assertSame('', $this->to($page));

        $ask = AppSignInRequest::of(new Request('POST', AppStartHandler::PAGE, ['Cookie' => 'x=y', 'Authorization' => 'Bearer ' . $_COOKIE['temp_auth_token']]), '/api/v1/login/2fa', ['code' => \OTPHP\TOTP::createFromSecret($secret)->now()]);
        self::assertSame(401, $this->auth->handle2fa($ask)->getStatusCode());
        self::assertNull($ask->proof());
    }

    public function testSeveralWorkspacesAreChosenInTheAppAsUsual(): void
    {
        $this->join($this->workspace('Orbit', 'orbit'));
        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $answer = $this->json($this->exchange($this->code($this->answer('continue'))));
        self::assertTrue($answer['requires_tenant_selection'] ?? false);
        self::assertCount(2, $answer['memberships']);
        self::assertArrayNotHasKey('access_token', $answer);
    }

    // ── somebody signed in in this browser already ────────────────────────────

    public function testSomebodySignedInIsOnlyAskedAndNeverSkipsTheQuestion(): void
    {
        $this->browser();
        $asked = $this->start->start($this->startRequest());
        self::assertSame(AppSignInHandler::PAGE, $this->to($asked));
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM native_sign_in_codes'));
        self::assertStringContainsString(self::EMAIL, $this->confirm->show(new Request('GET', AppSignInHandler::PAGE))->getBody());
        self::assertSame($this->person, $this->tokens($this->exchange($this->code($this->answer('continue'))))['profile_id']);
    }

    public function testTheRefreshCookieOfALiveSessionCountsAndIsNotRenewed(): void
    {
        $this->browser();
        $refresh = $_COOKIE['refresh_token'];
        unset($_COOKIE['access_token']);
        self::assertSame(AppSignInHandler::PAGE, $this->to($this->start->start($this->startRequest())));
        self::assertSame($refresh, $_COOKIE['refresh_token']);
        self::assertSame(1, $this->rows('SELECT COUNT(*) FROM sessions'));

        $this->pdo->exec('DELETE FROM sessions');
        self::assertSame(AppStartHandler::PAGE, $this->to($this->start->start($this->startRequest())), 'a session that has ended');
    }

    /** An access cookie outlives its session by up to a quarter of an hour. */
    public function testAnAccessCookieWhoseSessionEndedIsNoWayToANewOne(): void
    {
        $this->browser();
        unset($_COOKIE['refresh_token']);
        self::assertSame(AppSignInHandler::PAGE, $this->to($this->start->start($this->startRequest())));
        $this->pdo->exec('UPDATE sessions SET revoked_at = NOW()');
        self::assertSame(AppStartHandler::PAGE, $this->to($this->start->start($this->startRequest())));
    }

    /** On a shared computer the next person finds the question still open. */
    public function testTheQuestionEndsWithTheSessionThatOpenedItAndOutlivesARenewal(): void
    {
        $this->browser();
        $this->start->start($this->startRequest());
        $this->pdo->exec("UPDATE sessions SET access_jti = 'renewed-a', refresh_jti = 'renewed-r'");
        self::assertSame(200, $this->confirm->show(new Request('GET', AppSignInHandler::PAGE))->getStatusCode(), 'renewed meanwhile: the same session');
        $this->pdo->exec('UPDATE sessions SET revoked_at = NOW()');
        self::assertSame(410, $this->confirm->show(new Request('GET', AppSignInHandler::PAGE))->getStatusCode());
        self::assertSame(410, $this->answer('continue')->getStatusCode());
        self::assertSame(0, $this->rows('SELECT COUNT(*) FROM native_sign_in_codes'));
    }

    /** A workspace's own provider speaks for that workspace only, and so does the app signed in after it. */
    public function testASessionKeptToOneWorkspaceGivesTheAppNoMore(): void
    {
        $this->join($this->workspace('Orbit', 'orbit'));
        $in = $this->json($this->auth->completeFederatedLogin($this->person, self::EMAIL, new Request('GET', '/x', ['X-Auth-Mode' => 'token']), $this->tenant, true));
        $_COOKIE['access_token'] = (string) ($in['access_token'] ?? '');
        $this->start->start($this->startRequest());
        $tokens = $this->tokens($this->exchange($this->code($this->answer('continue'))));
        self::assertSame($this->tenant, $tokens['active_tenant_id']);
        self::assertSame($this->tenant, $tokens[TenantConfinement::CLAIM] ?? null);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function notASession(): iterable
    {
        yield 'a computer\'s token' => [['device_id' => 7], 'access'];
        yield 'an old epoch' => [['token_epoch' => -1], 'access'];
        yield 'a second step\'s token' => [[], 'temp'];
        yield 'kept to no workspace' => [[TenantConfinement::CLAIM => 'x'], 'access'];
    }

    /** @param array<string, mixed> $claims */
    #[\PHPUnit\Framework\Attributes\DataProvider('notASession')]
    public function testWhatIsNoBrowserSessionHasToSignIn(array $claims, string $type): void
    {
        $token = $this->jwt->create($claims + ['profile_id' => $this->person, 'active_tenant_id' => $this->tenant, 'email' => self::EMAIL, 'token_epoch' => 0], 900, $type);
        // Listed, so that it is what the token says that counts.
        $this->browser();
        $this->pdo->prepare('UPDATE sessions SET access_jti = ?')->execute([$this->jwt->parse($token)['jti'] ?? '']);
        $_COOKIE = ['access_token' => $token];
        self::assertSame(AppStartHandler::PAGE, $this->to($this->start->start($this->startRequest())));
    }

    public function testAnotherAccountCanBeChosenOnTheQuestion(): void
    {
        $this->browser();
        $this->start->start($this->startRequest());
        $back = $this->to($this->answer('other'));
        self::assertStringStartsWith(AppStartHandler::START . '?port=43127&', $back);
        parse_str((string) parse_url($back, PHP_URL_QUERY), $_GET);
        self::assertSame(AppStartHandler::PAGE, $this->to($this->start->start(new Request('GET', $back))), 'the session in the browser is passed over');
        self::assertSame(410, $this->answer('continue')->getStatusCode(), 'and the first question is closed');
    }

    // ── the emailed code ──────────────────────────────────────────────────────

    public function testAnEmailedCodeSignsInAndSaysNothingAboutTheAddress(): void
    {
        self::assertStringNotContainsString('value="email_code"', $this->open()->getBody(), 'off');
        $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, 'true');
        self::assertStringContainsString('value="email_code"', $this->open()->getBody());

        $this->post(['step' => 'email_code', 'email' => 'nobody@northwind.example']);
        $unknown = $this->start->show(new Request('GET', AppStartHandler::PAGE))->getBody();
        AfterResponse::run(false);
        self::assertSame([], $this->sent);

        $this->open();
        self::assertSame(AppStartHandler::PAGE, $this->to($this->post(['step' => 'email_code', 'email' => self::EMAIL])));
        $known = $this->start->show(new Request('GET', AppStartHandler::PAGE))->getBody();
        AfterResponse::run(false);
        self::assertCount(1, $this->sent);
        $same = static fn (string $page): string => (string) preg_replace(['/value="[0-9a-f]{32}"/', '/<bdi>[^<]*@[^<]*<\/bdi>/'], '', $page);
        self::assertSame($same($unknown), $same($known));

        self::assertSame(1, preg_match('/\b\d{6}\b/', implode(' ', $this->sent), $m));
        $code = $m[0] ?? '';
        self::assertSame(401, $this->post(['step' => 'code', 'code' => $code === '123456' ? '654321' : '123456'])->getStatusCode());
        self::assertSame(AppSignInHandler::PAGE, $this->to($this->post(['step' => 'code', 'code' => $code])));
        self::assertSame($this->person, $this->tokens($this->exchange($this->code($this->answer('continue'))))['profile_id']);
    }

    public function testAnEmailedCodeStillNeedsTheSecondStep(): void
    {
        $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, 'true');
        $this->twoStep();
        $this->open();
        $this->post(['step' => 'email_code', 'email' => self::EMAIL]);
        AfterResponse::run(false);
        preg_match('/\b\d{6}\b/', $this->sent[0] ?? '', $m);
        self::assertSame(AppStartHandler::PAGE, $this->to($this->post(['step' => 'code', 'code' => $m[0] ?? ''])));
        self::assertStringContainsString('value="two_step"', $this->start->show(new Request('GET', AppStartHandler::PAGE))->getBody());
        self::assertArrayNotHasKey('app_sign_in_token', $_COOKIE);
    }

    /** This page can't run the check that a person is asking, so it never sends a code without it. */
    public function testWhereTheCheckForAPersonIsNeededNoCodeIsSentFromHere(): void
    {
        $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, 'true');
        (new GlobalSettingsRepository($this->pdo))->set(BotCheck::SETTING_ALLOW_NONE, '0');
        $page = $this->open()->getBody();
        self::assertStringNotContainsString('value="email_code"', $page);
        self::assertStringContainsString('https://app.test/login', $page, 'the site itself can');
        $this->post(['step' => 'email_code', 'email' => self::EMAIL]);
        AfterResponse::run(false);
        self::assertSame([], $this->sent);
    }

    // ── the page itself ───────────────────────────────────────────────────────

    public function testOnlyThePagesOwnFormCounts(): void
    {
        $this->open();
        $old = $this->check();
        $form = ['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD];
        self::assertSame(410, $this->post($form, 'forged')->getStatusCode());
        self::assertSame(410, $this->post($form, '')->getStatusCode());
        $cookie = $_COOKIE['app_start_token'];
        unset($_COOKIE['app_start_token']);
        self::assertSame(410, $this->post($form, $old)->getStatusCode(), 'another site\'s form comes without the cookie');
        $_COOKIE['app_start_token'] = $cookie;
        $this->open();
        self::assertSame(410, $this->post($form, $old)->getStatusCode(), 'an older page');
        self::assertSame(0, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'auth.login%'"), 'the password was never looked at');
    }

    public function testThePagesCookieOpensNothingElse(): void
    {
        $this->open();
        $token = $_COOKIE['app_start_token'];
        self::assertNull((new \Whity\Auth\TokenValidator($this->jwt, $this->pdo))->validateAccessTokenFromBearer($token));
        $_COOKIE = ['app_sign_in_token' => $token];
        self::assertSame(410, $this->confirm->show(new Request('GET', AppSignInHandler::PAGE))->getStatusCode());
        $_COOKIE = ['access_token' => $token, 'refresh_token' => $token];
        self::assertSame(AppStartHandler::PAGE, $this->to($this->start->start($this->startRequest())));
    }

    public function testAnAppsLinkIsCheckedAndLeadsNowhereElse(): void
    {
        foreach ([['port' => '80'], ['port' => '43127@evil.example'], ['code_challenge' => 'short'], ['state' => 'a b'], ['state' => null]] as $change) {
            $request = $this->startRequest($change);
            $page = $this->start->start($request);
            self::assertSame(400, $page->getStatusCode(), (string) json_encode($change));
            self::assertSame('', $this->to($page));
        }
    }

    public function testThePageRunsNoScriptIsNeverFramedAndEscapesNames(): void
    {
        $page = $this->open();
        self::assertSame(\Whity\Http\SecurityHeaders::SCRIPTLESS_FORM_PAGE, $page->getHeaders()['content-security-policy'] ?? null);
        self::assertStringContainsString("frame-ancestors 'none'", \Whity\Http\SecurityHeaders::SCRIPTLESS_FORM_PAGE);
        self::assertSame('no-store', $page->getHeaders()['cache-control'] ?? null);
        self::assertStringNotContainsString('<script', $page->getBody());
        self::assertStringNotContainsString('Northwind <b>', $page->getBody());
        self::assertStringContainsString('src="/api/v1/branding/asset/1/logo.png"', $page->getBody());
        self::assertStringContainsString('--primary:#7a1fa2', $page->getBody());

        $typed = $this->post(['step' => 'password', 'email' => '"><script>x</script>@a.example', 'password' => 'x']);
        self::assertStringNotContainsString('<script', $typed->getBody());
        self::assertLessThan(500, $this->post(['step' => 'password', 'email' => "\xff\xfe" . str_repeat('a', 5000), 'password' => "\xff"], $this->check())->getStatusCode());
        self::assertLessThan(4000, strlen($_COOKIE['app_start_token']), 'a browser drops a bigger one');
    }

    public function testArabicIsAChoiceThatStays(): void
    {
        $this->open();
        $_GET = ['lang' => 'ar'];
        self::assertStringContainsString('<html lang="ar" dir="rtl">', $this->start->show(new Request('GET', AppStartHandler::PAGE))->getBody());
        $_GET = [];
        self::assertStringContainsString('كلمة المرور', $this->start->show(new Request('GET', AppStartHandler::PAGE))->getBody());
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        self::assertStringContainsString('<html lang="ar" dir="rtl">', $this->confirm->show(new Request('GET', AppSignInHandler::PAGE))->getBody());
    }

    public function testBothLanguagesSayTheSameThings(): void
    {
        /** @var array<string, array<string, string>> $words */
        $words = (new \ReflectionClassConstant(AppStartHandler::class, 'WORDS'))->getValue();
        self::assertSame(array_keys($words['en']), array_keys($words['ar']));
        foreach ($words['en'] as $key => $text) {
            self::assertSame(substr_count($text, '%s'), substr_count($words['ar'][$key], '%s'), $key);
        }
    }

    // ── the setting ───────────────────────────────────────────────────────────

    public function testItIsOnByDefaultAndTurnedOffItRefusesEverywhere(): void
    {
        $providers = fn (): array => $this->json($this->sso->providers(new Request('GET', '/api/v1/auth/sso/providers')));
        self::assertSame(['start' => AppStartHandler::START], $providers()['app_sign_in'] ?? null);
        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $code = $this->code($this->answer('continue'));

        $this->open();
        $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD]);
        $this->settings->setGlobal(SettingsRegistry::APP_SIGN_IN, 'false');
        self::assertSame(410, $this->answer('continue')->getStatusCode(), 'a question open meanwhile');
        self::assertArrayHasKey('app_sign_in', $providers());
        self::assertNull($providers()['app_sign_in']);
        $this->browser();
        self::assertSame(403, $this->start->start($this->startRequest())->getStatusCode());
        self::assertSame(403, $this->start->show(new Request('GET', AppStartHandler::PAGE))->getStatusCode());
        self::assertSame(403, $this->post(['step' => 'password', 'email' => self::EMAIL, 'password' => self::PASSWORD], 'x')->getStatusCode());
        self::assertSame(404, $this->exchange($code)->getStatusCode(), 'a code made just before');
        $this->provider();
        $_GET['mode'] = 'native';
        self::assertStringContainsString('native_unavailable', $this->to($this->sso->start($this->startRequest(), ['provider' => 'orbit'])));
    }

    public function testThePageIsKnownWhereEachPathIsListed(): void
    {
        self::assertContains(AppStartHandler::PAGE, AppSignInPage::FORMS);
        self::assertContains(AppStartHandler::START, AppSignInPage::PATHS);
        self::assertNotContains(AppStartHandler::START, AppSignInPage::FORMS, 'nothing is posted there');
    }

    // ── helpers ───────────────────────────────────────────────────────────────

    /** @param array<string, ?string> $change */
    private function startRequest(array $change = []): Request
    {
        $mode = $_GET['mode'] ?? null;
        $_GET = array_filter($change + ['port' => '43127', 'code_challenge' => NativeSignInCodes::challengeFor(self::VERIFIER), 'state' => 'app-state-12345678', 'mode' => $mode], is_string(...));

        return new Request('GET', AppStartHandler::START);
    }

    /** The app opens the browser, where nobody is signed in: the sign-in page. */
    private function open(): Response
    {
        self::assertSame(AppStartHandler::PAGE, $this->to($this->start->start($this->startRequest())));
        $_GET = [];
        $page = $this->start->show(new Request('GET', AppStartHandler::PAGE));
        self::assertSame(200, $page->getStatusCode());

        return $page;
    }

    private function check(): string
    {
        return (string) ($this->jwt->parse($_COOKIE['app_start_token'] ?? '')['check'] ?? '');
    }

    /**
     * The page's form, through the checks that stand before every request.
     *
     * @param array<string, string> $fields
     */
    private function post(array $fields, ?string $check = null): Response
    {
        $_GET = [];

        return $this->send(AppStartHandler::PAGE, ['check' => $check ?? $this->check()] + $fields, fn (Request $r): Response => $this->start->answer($r));
    }

    private function answer(string $answer): Response
    {
        $check = (string) ($this->jwt->parse($_COOKIE['app_sign_in_token'] ?? '')['check'] ?? '');

        return $this->send(AppSignInHandler::PAGE, ['check' => $check, 'answer' => $answer], fn (Request $r): Response => $this->confirm->answer($r));
    }

    /** @param array<string, string> $fields */
    private function send(string $path, array $fields, \Closure $handler): Response
    {
        $request = new Request('POST', $path, ['Content-Type' => 'application/x-www-form-urlencoded', 'Cookie' => 'access_token=somebody', 'Origin' => 'null'], http_build_query($fields));

        return (new RequestBodyValidator())->handle($request, static fn (Request $r): Response => (new CsrfGuard())->handle($r, $handler));
    }

    private function to(Response $response): string
    {
        return (string) ($response->getHeaders()['location'] ?? '');
    }

    private function code(Response $response): string
    {
        self::assertStringStartsWith('http://127.0.0.1:43127/callback?', $this->to($response));
        parse_str((string) parse_url($this->to($response), PHP_URL_QUERY), $query);
        self::assertSame('app-state-12345678', $query['state'] ?? null);

        return is_string($query['code'] ?? null) ? $query['code'] : '';
    }

    private function exchange(string $code, string $verifier = self::VERIFIER): Response
    {
        // The app has no cookies of the browser's.
        $browser = $_COOKIE;
        $_COOKIE = [];
        try {
            return $this->sso->exchange(new Request('POST', '/api/v1/auth/sso/native/exchange', ['X-Auth-Mode' => 'token'], (string) json_encode(['code' => $code, 'code_verifier' => $verifier])));
        } finally {
            $_COOKIE = $browser;
        }
    }

    /** @return array<string, mixed> the claims of the app's access token */
    private function tokens(Response $response): array
    {
        self::assertSame(200, $response->getStatusCode(), $response->getBody());

        return $this->jwt->parse((string) ($this->json($response)['access_token'] ?? '')) ?? [];
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** Sign in in the browser itself: a real session, in its cookies. */
    private function browser(): void
    {
        $in = $this->json($this->auth->handle(new Request('POST', '/api/v1/login', ['X-Auth-Mode' => 'token'], (string) json_encode(['email' => self::EMAIL, 'password' => self::PASSWORD]))));
        $_COOKIE['access_token'] = (string) ($in['access_token'] ?? '');
        $_COOKIE['refresh_token'] = (string) ($in['refresh_token'] ?? '');
    }

    /** @return non-empty-string */
    private function twoStep(): string
    {
        $secret = $this->totp->generateSecret();
        if ($secret === '') {
            self::fail('no secret generated');
        }
        $this->pdo->prepare('UPDATE profiles SET two_factor_enabled = TRUE, two_factor_secret = ? WHERE id = ?')->execute([$this->totp->encryptSecret($secret), $this->person]);

        return $secret;
    }

    private function provider(): void
    {
        (new IdentityProviderRepository($this->pdo))->insert(0, [
            'provider_key' => 'orbit', 'display_name' => 'Orbit', 'client_id' => 'app', 'client_secret_encrypted' => null,
            'issuer' => 'https://id.orbit.example', 'discovery_url' => null, 'scopes' => 'openid email', 'enabled' => true,
        ]);
    }

    private function workspace(string $name, string $slug): int
    {
        $this->pdo->prepare('INSERT INTO tenants (name, slug, created_at) VALUES (?, ?, NOW())')->execute([$name, $slug]);

        return (int) $this->pdo->lastInsertId();
    }

    private function join(int $tenant): void
    {
        $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) SELECT ?, ?, id, 'active', NOW() FROM roles ORDER BY id LIMIT 1")->execute([$this->person, $tenant]);
    }

    private function rows(string $sql): int
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }
}
