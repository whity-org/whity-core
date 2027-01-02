<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\EmailCodeSignInHandler;
use Whity\Api\InboundMessagesApiHandler;
use Whity\Auth\AuthHandler;
use Whity\Auth\EmailSignInCodes;
use Whity\Auth\JwtParser;
use Whity\Auth\ReturnedCodeEmails;
use Whity\Auth\TwoFactorPolicyResolver;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Form\FormRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Http\AfterResponse;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Identity\CustomerGradePermissions;
use Whity\Core\Identity\CustomerSafeRole;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Mail\ThreadedMailer;
use Whity\Core\Messaging\CoreMessaging;
use Whity\Core\Messaging\Email\EmailChannel;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\MessagingSettings;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Signup\CustomerSignupService;
use Whity\Core\Signup\EmailSignInCodeMailer;
use Whity\Core\Signup\SignInSignUpHint;
use Whity\Core\Signup\WorkspaceSignupSettings;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/**
 * Signing in with an emailed six-digit code (WHIT-1617), against the
 * migration-built schema: from a form, where the code also joins its
 * workspace, and from the sign-in page.
 */
final class EmailCodeSignInRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const OTHER = 2;

    private PDO $pdo;
    private SettingsService $settings;
    private EmailCodeSignInHandler $handler;
    private string $slug;
    private int $customerRole;
    private int $now;

    private MessagingSettings $inbound;
    private MessagingService $messaging;

    /** @var list<array{to: string, subject: string, body: string, id: string|null}> */
    private array $sent = [];
    private EmailSignInCodeMailer $mail;

    protected function setUp(): void
    {
        AfterResponse::reset();
        CustomerGradePermissions::reset();
        TenantContext::reset();
        $this->now = time();
        $this->pdo = SchemaFromMigrations::make(true);
        foreach ([self::TENANT => 'tenant-a', self::OTHER => 'tenant-b'] as $id => $name) {
            $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES ({$id}, '{$name}', '{$name}')");
        }
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->pdo->exec("INSERT INTO roles (name, description, tenant_id, created_at) VALUES ('customers', '', 1, CURRENT_TIMESTAMP)");
        $this->customerRole = (int) $this->scalar("SELECT id FROM roles WHERE name = 'customers' AND tenant_id = 1");
        $this->pdo->exec('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT ' . $this->customerRole . ", id, CURRENT_TIMESTAMP FROM permissions WHERE name = 'forms:submit'");

        $this->slug = str_repeat('ab12', 16);
        $this->pdo->prepare(
            "INSERT INTO forms (tenant_id, form_key, name, status, public_enabled, public_requires_sign_in, public_slug)
             VALUES (1, 'application', 'Application', 'published', TRUE, TRUE, ?)"
        )->execute([$this->slug]);

        $globals = new GlobalSettingsRepository($this->pdo);
        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $this->settings = new SettingsService($globals, new TenantSettingsRepository($this->pdo));
        $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, 'true');
        $signup = new WorkspaceSignupSettings($this->pdo);
        $audit = new AuditLogger($this->pdo, new NullLogger());
        $hosts = new TenantHostRepository($this->pdo);
        $mailer = new class (function (string $to, string $subject, string $body, ?string $id = null): void {
            $this->sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body, 'id' => $id];
        }) implements Mailer, ThreadedMailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->sink)($toEmail, $subject, $textBody);
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                ($this->sink)($email->to, $email->subject, $email->textBody, $email->messageId);
            }
        };
        $database = Database::withFactory(fn (): PDO => $this->pdo, 86400, 86400);
        $database->forceConnect();

        $secrets = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');
        $this->inbound = new MessagingSettings($this->pdo, $secrets);
        $returned = new ReturnedCodeEmails(new DatabaseSharedStore($this->pdo), $this->inbound, 'this instance', 'app.whity.test');
        $this->messaging = CoreMessaging::build(
            $this->pdo,
            new MessageChannelRegistry(),
            $mailer,
            $secrets,
            static fn (string $name, array $payload, array $opts): int => 1,
            codes: $returned,
        );

        $this->mail = new EmailSignInCodeMailer(new BrandedEmailSender($mailer, new EmailLayout(), $this->settings));
        $this->handler = new EmailCodeSignInHandler(
            $this->pdo,
            new EmailSignInCodes($this->pdo, fn (): int => $this->now),
            $this->mail,
            new AuthHandler(
                $this->pdo,
                new JwtParser('test-secret-key-padded-for-hs256-min-32-byte-key'),
                null,
                null,
                null,
                new NullLogger(),
                $audit,
                null,
                new TwoFactorPolicyResolver($database, new NullLogger()),
                settingsService: $this->settings,
            ),
            new CustomerSignupService($this->pdo, $signup, CustomerSafeRole::make($this->pdo), new HookManager()),
            $signup,
            new FormRepository($this->pdo),
            new HostResolver($hosts, 'whity.test'),
            $hosts,
            new BotCheck($globals, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            $audit,
            $this->settings,
            new SignInSignUpHint($this->pdo, $this->settings),
            $returned,
        );
        $this->signUp('open', ['uni.example']);
    }

    protected function tearDown(): void
    {
        CustomerGradePermissions::reset();
        TenantContext::reset();
    }

    public function testANewPersonGetsIntoTheFormWithAnEmailACodeAndAName(): void
    {
        $challenge = $this->ask('new@uni.example', $this->slug);
        self::assertSame('new@uni.example', $this->sent[0]['to']);
        self::assertStringContainsString('tenant-a', $this->sent[0]['subject'], 'the form\'s workspace is named');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'new@uni.example'"), 'nothing is made before the code');

        $noName = $this->verify($challenge, $this->code());
        self::assertSame(422, $noName->getStatusCode());
        self::assertSame('required', $this->decode($noName)['details']['name']);

        $in = $this->verify($challenge, $this->code(), 'Nadia Example');
        self::assertSame(200, $in->getStatusCode(), $in->getBody());
        self::assertSame('new@uni.example', $this->decode($in)['user']['email']);
        self::assertSame(self::TENANT, $this->decode($in)['user']['tenant_id']);
        self::assertSame(
            'Nadia Example||customer',
            $this->scalar("SELECT p.display_name || '|' || COALESCE(p.password_hash, '') || '|' || m.kind FROM profiles p
                JOIN profile_emails e ON e.profile_id = p.id JOIN memberships m ON m.profile_id = p.id WHERE e.email = 'new@uni.example'"),
        );

        self::assertSame(401, $this->verify($challenge, $this->code(), 'Nadia Example')->getStatusCode(), 'a code works once');
    }

    public function testThePageHearsThatTheAddressDoesNotExist(): void
    {
        $secret = $this->inbound->rotateInboundSecret(self::TENANT);
        $asked = $this->decode($this->request('nobdy@uni.example', $this->slug))['data'];
        self::assertTrue($asked['watch']);
        $id = (string) $this->sent[0]['id'];
        self::assertStringNotContainsString($asked['challenge'], $id . $this->sent[0]['body'], 'the handle never travels with the code');
        self::assertNull($this->why($asked['challenge']));

        $this->report($id, $secret, 'delayed', '4.4.7');
        self::assertNull($this->why($asked['challenge']), 'the server is still trying');
        $this->report($id, $secret);
        self::assertSame('no_address', $this->why($asked['challenge']));
        self::assertNull($this->why(str_repeat('0', 64)), 'only the browser that asked is told');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM messages'), 'it is not a customer message');

        $again = $this->ask('nobody@uni.example', $this->slug);
        self::assertNull($this->why($again), 'the next address starts clean');
        $this->report((string) $this->sent[1]['id'], $secret, 'failed', '5.2.2');
        self::assertSame('not_delivered', $this->why($again));
    }

    public function testAnotherWorkspaceCannotSayThatACodeCameBack(): void
    {
        $this->inbound->rotateInboundSecret(self::TENANT);
        $other = $this->inbound->rotateInboundSecret(self::OTHER);
        $challenge = $this->ask('real@uni.example', $this->slug);

        $this->report((string) $this->sent[0]['id'], $other, 'failed', '5.1.1', 'tenant-b');
        self::assertNull($this->why($challenge));
    }

    public function testNothingIsWatchedWhereAReportCouldNotArriveOrWouldTellOfAnAccount(): void
    {
        self::assertFalse($this->decode($this->request('a@uni.example', $this->slug))['data']['watch'], 'no inbound email');
        self::assertNull($this->sent[0]['id']);

        $this->joinAs('known@uni.example');
        $this->inbound->rotateInboundSecret(self::TENANT);
        $this->signUp('off', []);
        self::assertFalse($this->decode($this->request('known@uni.example'))['data']['watch'], 'only accounts get a code here');
        self::assertNull($this->sent[count($this->sent) - 1]['id']);
    }

    public function testComingBackTakesOnlyAnotherCode(): void
    {
        $this->joinAs('back@uni.example');

        $in = $this->verify($this->ask('back@uni.example'), $this->code());
        self::assertSame(200, $in->getStatusCode(), $in->getBody());
        self::assertSame(1, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'back@uni.example'"));
    }

    public function testAnAddressTheWorkspaceDoesNotAcceptIsToldSoAndGetsNothing(): void
    {
        $refused = $this->request('someone@elsewhere.example', $this->slug);
        self::assertSame(422, $refused->getStatusCode());
        self::assertSame('domain', $this->decode($refused)['details']['email']);
        self::assertSame([], $this->sent);
    }

    public function testTheSignInPageDoesNotSayWhetherAnAddressHasAnAccount(): void
    {
        $this->joinAs('known@uni.example');
        // No workspace to join from the sign-in page: only an account gets a code.
        $this->signUp('off', []);
        $this->sent = [];

        $known = $this->request('known@uni.example');
        $unknown = $this->request('unknown@uni.example');
        self::assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $strip = fn (Response $r): array => ['challenge' => ''] + $this->decode($r)['data'];
        self::assertSame($strip($known), $strip($unknown));
        self::assertSame(['known@uni.example'], array_column($this->sent, 'to'));

        $guess = $this->verify($this->decode($unknown)['data']['challenge'], '123456');
        self::assertSame(401, $guess->getStatusCode());
        self::assertSame('credentials', $guess->getHeaders()['x-auth-refusal'] ?? null, 'the client must not send it again');
    }

    /** The email leaves after the answer, so the time an answer takes is the same for every address. */
    public function testTheEmailIsSentOnlyOnceTheAnswerHasGoneOut(): void
    {
        $this->joinAs('known@uni.example');
        $this->sent = [];

        $answer = $this->handler->request($this->post('/api/v1/auth/email-code', ['email' => 'known@uni.example']));
        self::assertSame(202, $answer->getStatusCode());
        self::assertSame([], $this->sent, 'nothing is sent while the person waits');

        AfterResponse::run(false);
        self::assertSame(['known@uni.example'], array_column($this->sent, 'to'));
    }

    /** The request's workspace, address and person are cleared by then: the email still says what it said before. */
    public function testTheEmailSentAfterTheAnswerIsTheOneOfTheWorkspaceAsked(): void
    {
        (new TenantHostRepository($this->pdo))->setBrandingHost(self::TENANT, 'learn.example.edu');
        (new TenantHostRepository($this->pdo))->setBrandingHost(self::OTHER, 'other.example.edu');
        TenantContext::setTenantId(self::TENANT);
        $answer = $this->handler->request(new Request(
            'POST',
            '/api/v1/auth/email-code',
            ['Host' => 'learn.example.edu', 'Content-Type' => 'application/json'],
            (string) json_encode(['email' => 'new@uni.example', 'language' => 'ar'])
        ));
        self::assertSame(202, $answer->getStatusCode(), $answer->getBody());

        // What the kernel clears before the deferred work runs.
        TenantContext::reset();
        \Whity\Core\Audit\AuditContext::reset();
        AfterResponse::run(false);
        self::assertCount(1, $this->sent);

        $this->mail->send('new@uni.example', $this->code(), 'tenant-a', 'ar');
        self::assertSame($this->sent[1], $this->sent[0]);
        self::assertStringContainsString('رمزك في tenant-a', $this->sent[0]['subject']);
    }

    public function testTheSignInPageSaysWhenAnAddressIsOutsideTheDomainsButStillSendsToAnAccount(): void
    {
        $this->joinAs('known@uni.example');
        (new WorkspaceSignupSettings($this->pdo))->save(1, 'open', $this->customerRole, ['learnco.example.edu'], null);
        $this->sent = [];

        $known = $this->request('known@uni.example');
        $unknown = $this->request('typo@uni.example');
        $inside = $this->request('new@learnco.example.edu');
        self::assertTrue($this->decode($known)['data']['outside_domains']);
        self::assertTrue($this->decode($unknown)['data']['outside_domains'], 'the same answer whether or not it has an account');
        self::assertFalse($this->decode($inside)['data']['outside_domains']);
        self::assertSame(
            ['known@uni.example', 'new@learnco.example.edu'],
            array_column($this->sent, 'to'),
            'somebody with an account still gets a code; a newcomer outside the domains does not (WHIT-1687)',
        );
    }

    public function testANewcomerOnAOneWorkspaceSiteJoinsWithACodeFromTheSignInPage(): void
    {
        $challenge = $this->ask('newcomer@uni.example');
        self::assertSame('newcomer@uni.example', $this->sent[0]['to']);
        self::assertStringContainsString('tenant-a', $this->sent[0]['subject'], 'the workspace they join is named');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'newcomer@uni.example'"), 'nothing is made before the code');

        self::assertSame(422, $this->verify($challenge, $this->code())->getStatusCode(), 'a name first');
        $in = $this->verify($challenge, $this->code(), 'Sam Learner');
        self::assertSame(200, $in->getStatusCode(), $in->getBody());
        self::assertSame(self::TENANT, $this->decode($in)['user']['tenant_id']);
        self::assertSame(
            'Sam Learner||customer|1',
            $this->scalar("SELECT p.display_name || '|' || COALESCE(p.password_hash, '') || '|' || m.kind || '|' || m.tenant_id FROM profiles p
                JOIN profile_emails e ON e.profile_id = p.id JOIN memberships m ON m.profile_id = p.id WHERE e.email = 'newcomer@uni.example'"),
            'a customer of the workspace, with no password',
        );
    }

    public function testAnUnknownAddressOnADomainTheWorkspaceRefusesGetsNoAccount(): void
    {
        $asked = $this->request('stranger@elsewhere.example');
        self::assertSame(202, $asked->getStatusCode(), 'the same answer as for any address');
        self::assertTrue($this->decode($asked)['data']['outside_domains']);
        self::assertSame([], $this->sent, 'no code is sent');

        $guess = $this->verify((string) $this->decode($asked)['data']['challenge'], '123456', 'Stranger');
        self::assertSame(401, $guess->getStatusCode());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'stranger@elsewhere.example'"));
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM profiles WHERE display_name = 'Stranger'"));
    }

    public function testTheWorkspacesRulesAreAppliedAgainWhenTheCodeIsUsed(): void
    {
        $challenge = $this->ask('late@uni.example');
        $this->signUp('open', ['learnco.example.edu']);

        $refused = $this->verify($challenge, $this->code(), 'Late Person');
        self::assertNotSame(200, $refused->getStatusCode(), $refused->getBody());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM memberships m JOIN profile_emails e ON e.profile_id = m.profile_id WHERE e.email = 'late@uni.example'"));
    }

    public function testNoNewcomerJoinsWhenTheSiteStandsForNoOneWorkspace(): void
    {
        $this->pdo->exec("INSERT INTO roles (name, description, tenant_id, created_at) VALUES ('shoppers', '', 2, CURRENT_TIMESTAMP)");
        $other = (int) $this->scalar("SELECT id FROM roles WHERE name = 'shoppers' AND tenant_id = 2");
        (new WorkspaceSignupSettings($this->pdo))->save(self::OTHER, 'open', $other, [], null);

        $asked = $this->request('newcomer@uni.example');
        self::assertSame(202, $asked->getStatusCode());
        self::assertSame([], $this->sent, 'two workspaces take sign-ups: joining one would be a guess');
    }

    public function testSomebodyWithAnAccountSignsInFromTheSignInPageWithoutBeingAddedToTheWorkspace(): void
    {
        $this->joinAs('elsewhere@uni.example');
        $profile = (int) $this->scalar("SELECT profile_id FROM profile_emails WHERE email = 'elsewhere@uni.example'");
        $this->pdo->exec("UPDATE memberships SET tenant_id = 2 WHERE profile_id = {$profile}");

        $this->verify($this->ask('elsewhere@uni.example'), $this->code());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM memberships WHERE tenant_id = 1 AND profile_id = {$profile}"));
    }

    public function testFiveWrongTriesSpendTheCode(): void
    {
        $challenge = $this->ask('tries@uni.example', $this->slug);
        $right = $this->code();
        $wrong = $right === '000000' ? '000001' : '000000';
        for ($i = 0; $i < EmailSignInCodes::MAX_ATTEMPTS; $i++) {
            self::assertSame(401, $this->verify($challenge, $wrong)->getStatusCode());
        }
        self::assertSame(401, $this->verify($challenge, $right, 'Name')->getStatusCode());
    }

    public function testACodeSentToOnePersonNeverSignsInAnother(): void
    {
        $theirs = $this->ask('layla@uni.example', $this->slug);
        $this->code();
        $mine = $this->ask('omar@uni.example', $this->slug);
        $myCode = $this->code();

        self::assertSame(401, $this->verify($theirs, $myCode, 'Omar')->getStatusCode());
        self::assertSame(200, $this->verify($mine, $myCode, 'Omar')->getStatusCode());
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM profile_emails WHERE email = 'layla@uni.example'"));
    }

    public function testACodeExpiresAndANewOneReplacesIt(): void
    {
        $first = $this->ask('late@uni.example', $this->slug);
        $firstCode = $this->code();
        $second = $this->ask('late@uni.example', $this->slug);
        self::assertSame(401, $this->verify($first, $firstCode, 'Name')->getStatusCode(), 'replaced');

        $this->now += EmailSignInCodes::TTL_SECONDS + 1;
        self::assertSame(401, $this->verify($second, $this->code(), 'Name')->getStatusCode(), 'expired');
    }

    public function testADeactivatedAccountStaysOut(): void
    {
        $this->joinAs('gone@uni.example');
        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = (SELECT profile_id FROM profile_emails WHERE email = 'gone@uni.example')");

        self::assertSame(401, $this->verify($this->ask('gone@uni.example', $this->slug), $this->code())->getStatusCode());
    }

    /**
     * WHIT-2106: they were told the right code was wrong. After it, and only
     * then, from a form's page as from the sign-in page.
     */
    public function testSomebodySuspendedHearsItAfterTheRightCodeOnly(): void
    {
        $this->joinAs('lina@uni.example');
        $lina = (int) $this->scalar("SELECT profile_id FROM profile_emails WHERE email = 'lina@uni.example'");
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = {$lina}");
        foreach ([null, $this->slug] as $from) {
            $challenge = $this->ask('lina@uni.example', $from);
            $right = $this->code();
            self::assertStringNotContainsString('paused', $this->verify($challenge, $right === '000000' ? '000001' : '000000')->getBody());
            $told = $this->verify($challenge, $right);
            self::assertSame([401, "Your access is paused. Ask your workspace's administrator.", ['reason' => 'access_paused']], [$told->getStatusCode(), $this->decode($told)['error'], $this->decode($told)['details'] ?? null], (string) $from);
        }

        // Turned down is not told apart, and neither is an account that is switched off.
        $this->pdo->exec("UPDATE memberships SET rejected_at = CURRENT_TIMESTAMP WHERE profile_id = {$lina}");
        self::assertStringNotContainsString('paused', $this->verify($this->ask('lina@uni.example'), $this->code())->getBody());
        $this->pdo->exec("UPDATE memberships SET rejected_at = NULL WHERE profile_id = {$lina}");
        $this->pdo->exec("UPDATE profiles SET status = 'inactive' WHERE id = {$lina}");
        foreach ([null, $this->slug] as $from) {
            self::assertStringNotContainsString('paused', $this->verify($this->ask('lina@uni.example', $from), $this->code())->getBody());
        }
    }

    public function testTwoStepVerificationIsStillAskedFor(): void
    {
        $this->joinAs('two@uni.example');
        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE WHERE id = (SELECT profile_id FROM profile_emails WHERE email = 'two@uni.example')");

        $half = $this->verify($this->ask('two@uni.example', $this->slug), $this->code());
        self::assertSame(202, $half->getStatusCode());
        self::assertTrue($this->decode($half)['requires_2fa']);
        self::assertArrayNotHasKey('user', $this->decode($half));
    }

    /** WHIT-2347: somebody made here without a password or a sign-in service can come back another day. */
    public function testAnAccountWithNoPasswordAndNoServiceComesBackWithACode(): void
    {
        $profile = $this->account('back@learnco.example', 'local');
        $this->signUp('off', []);

        $in = $this->verify($this->ask('back@learnco.example'), $this->code());
        self::assertSame(200, $in->getStatusCode(), $in->getBody());
        self::assertSame('back@learnco.example', $this->decode($in)['user']['email']);
        self::assertSame('', $this->scalar("SELECT COALESCE(password_hash, '') FROM profiles WHERE id = {$profile}"), 'still no password');

        $this->pdo->exec("UPDATE profiles SET two_factor_enabled = TRUE WHERE id = {$profile}");
        $half = $this->verify($this->ask('back@learnco.example'), $this->code());
        self::assertSame(202, $half->getStatusCode(), $half->getBody());
        self::assertTrue($this->decode($half)['requires_2fa']);
        self::assertArrayNotHasKey('user', $this->decode($half));
    }

    /** WHIT-2347: an account only a sign-in service looks after gets no code, and the answer doesn't show it. */
    public function testAnAccountOnlyAServiceLooksAfterGetsNoCodeAndTheSameAnswer(): void
    {
        $this->account('service@learnco.example', 'idp');
        $this->account('both@learnco.example', 'both');
        $strip = fn (Response $r): array => [$r->getStatusCode(), ['challenge' => ''] + $this->decode($r)['data']];

        foreach (['off', 'open'] as $mode) {
            $this->signUp($mode, ['uni.example']);
            $this->sent = [];
            $service = $this->request('service@learnco.example');
            $unknown = $this->request('unknown@learnco.example');
            $both = $this->request('both@learnco.example');

            self::assertSame($strip($unknown), $strip($service), $mode);
            self::assertSame($strip($unknown), $strip($both), $mode);
            self::assertSame(['both@learnco.example'], array_column($this->sent, 'to'), 'an account with a password as well gets one');

            $guess = $this->verify($this->decode($service)['data']['challenge'], '123456');
            $stranger = $this->verify($this->decode($unknown)['data']['challenge'], '123456');
            self::assertSame([401, $stranger->getBody()], [$guess->getStatusCode(), $guess->getBody()]);
        }
    }

    /** WHIT-2347: turning codes on never opens sign-up, whether or not people may make their own workspace. */
    public function testWhereWorkspacesAreOpenedByHandAStrangerGetsNoAccount(): void
    {
        $this->signUp('off', []);
        $count = fn (): string => $this->scalar('SELECT COUNT(*) FROM profiles') . '/' . $this->scalar('SELECT COUNT(*) FROM memberships') . '/' . $this->scalar('SELECT COUNT(*) FROM tenants');
        $before = $count();

        foreach (['false', 'true'] as $ownWorkspaces) {
            $this->settings->setGlobal(SettingsRegistry::SELF_REGISTRATION_ENABLED, $ownWorkspaces);
            $challenge = $this->ask('stranger@elsewhere.example');
            self::assertSame([], $this->sent, 'no code is sent');
            self::assertSame(401, $this->verify($challenge, '123456', 'Stranger')->getStatusCode());
        }

        // Even a right code makes nobody: sign-up closed between the email and the code.
        $this->settings->setGlobal(SettingsRegistry::SELF_REGISTRATION_ENABLED, 'false');
        $this->signUp('open', []);
        $challenge = $this->ask('stranger@elsewhere.example');
        $this->signUp('off', []);
        self::assertNotSame(200, $this->verify($challenge, $this->code(), 'Stranger')->getStatusCode());
        self::assertSame($before, $count(), 'no person, membership or workspace was made');
    }

    /** WHIT-2347: codes need the robot check set up, or the operator's choice to go without. */
    public function testNoCodeIsSentBeforeTheRobotCheckIsSetUp(): void
    {
        $this->account('back@learnco.example', 'local');
        $globals = new GlobalSettingsRepository($this->pdo);
        $globals->set(BotCheck::SETTING_ALLOW_NONE, '0');

        foreach (['back@learnco.example', 'unknown@learnco.example'] as $email) {
            $refused = $this->request($email);
            self::assertSame(409, $refused->getStatusCode(), $refused->getBody());
        }
        self::assertSame([], $this->sent);

        $globals->set(BotCheck::SETTING_ALLOW_NONE, '1');
        self::assertSame(202, $this->request('back@learnco.example')->getStatusCode());
        self::assertCount(1, $this->sent);
    }

    public function testAWorkspaceTwoStepRuleAsksStaffButNotCustomers(): void
    {
        $this->joinAs('applicant@uni.example');
        $this->joinAs('staff@uni.example');
        $this->pdo->exec("UPDATE memberships SET kind = 'member' WHERE profile_id = (SELECT profile_id FROM profile_emails WHERE email = 'staff@uni.example')");
        $this->pdo->exec("INSERT INTO two_factor_policies (tenant_id, scope_type, scope_id, grace_period_days, created_at, updated_at) VALUES (1, 'tenant', NULL, 7, '2020-01-01 00:00:00', '2020-01-01 00:00:00')");
        $this->pdo->exec("UPDATE memberships SET created_at = '2020-01-01 00:00:00'");

        $applicant = $this->verify($this->ask('applicant@uni.example', $this->slug), $this->code());
        self::assertSame(200, $applicant->getStatusCode(), $applicant->getBody());
        self::assertArrayNotHasKey('two_factor_enrollment_required', $this->decode($applicant));

        $staff = $this->verify($this->ask('staff@uni.example', $this->slug), $this->code());
        self::assertSame(202, $staff->getStatusCode(), $staff->getBody());
        self::assertTrue($this->decode($staff)['requires_2fa_enrollment']);
    }

    public function testApprovalModeWaitsAndSignUpOffTakesNobodyNew(): void
    {
        $this->signUp('approval', []);
        $waiting = $this->verify($this->ask('wait@uni.example', $this->slug), $this->code(), 'Name');
        self::assertSame(200, $waiting->getStatusCode(), $waiting->getBody());
        self::assertSame('pending_approval', $this->decode($waiting)['data']['status']);

        $this->signUp('off', []);
        $this->sent = [];
        self::assertSame(202, $this->request('nobody@uni.example', $this->slug)->getStatusCode());
        self::assertSame([], $this->sent);
    }

    public function testItIsOffUntilTheOperatorTurnsItOn(): void
    {
        $this->settings->setGlobal(SettingsRegistry::EMAIL_CODE_SIGN_IN, 'false');

        self::assertSame(404, $this->request('new@uni.example', $this->slug)->getStatusCode());
        self::assertSame(404, $this->verify('x', '123456')->getStatusCode());
    }

    public function testOneAddressIsSentOnlySoManyCodes(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->ask('many@uni.example', $this->slug);
        }
        self::assertSame(429, $this->request('many@uni.example', $this->slug)->getStatusCode());
    }

    /** @param list<string> $domains */
    private function signUp(string $mode, array $domains): void
    {
        (new WorkspaceSignupSettings($this->pdo))->save(1, $mode, $this->customerRole, $domains, null);
    }

    private function joinAs(string $email): void
    {
        $in = $this->verify($this->ask($email, $this->slug), $this->code(), 'Some Person');
        self::assertSame(200, $in->getStatusCode(), $in->getBody());
    }

    /** A member of the first workspace with no password, signing in as `$method` says. */
    private function account(string $email, string $method): int
    {
        $this->joinAs(str_replace('learnco.example', 'uni.example', $email));
        $profile = (int) $this->scalar("SELECT profile_id FROM profile_emails WHERE email = '" . str_replace('learnco.example', 'uni.example', $email) . "'");
        $this->pdo->exec("UPDATE profile_emails SET email = '{$email}' WHERE profile_id = {$profile}");
        $this->pdo->exec("UPDATE profiles SET auth_method = '{$method}' WHERE id = {$profile}");
        $this->sent = [];

        return $profile;
    }

    private function ask(string $email, ?string $form = null): string
    {
        $asked = $this->request($email, $form);
        self::assertSame(202, $asked->getStatusCode(), $asked->getBody());

        return (string) $this->decode($asked)['data']['challenge'];
    }

    private function why(string $challenge): ?string
    {
        $answer = $this->handler->returned($this->post('/api/v1/auth/email-code/returned', ['challenge' => $challenge]));
        self::assertSame(200, $answer->getStatusCode());

        return $this->decode($answer)['data']['returned'];
    }

    private function report(string $messageId, string $secret, string $action = 'failed', string $status = '5.1.10', string $slug = 'tenant-a'): void
    {
        $raw = implode("\r\n", [
            'From: Mail Delivery System <mailer-daemon@mx.example.test>', 'To: no-reply@whity.test', 'Subject: Undeliverable',
            'MIME-Version: 1.0', 'Content-Type: multipart/report; report-type=delivery-status; boundary="b1"',
            '', '--b1', 'Content-Type: text/plain', '', 'I could not deliver your message.',
            '--b1', 'Content-Type: message/delivery-status', '', 'Reporting-MTA: dns; mx.example.test', '',
            'Final-Recipient: rfc822; nobody@uni.example', 'Action: ' . $action, 'Status: ' . $status,
            '--b1', 'Content-Type: message/rfc822', '', 'From: no-reply@whity.test', 'Message-ID: ' . $messageId, '', 'Hello', '--b1--', '',
        ]);
        (new InboundMessagesApiHandler($this->messaging, new TenantHostRepository($this->pdo), new DatabaseSharedStore($this->pdo)))->receive(
            new Request('POST', '/api/public/messages/inbound/email/' . $slug, ['X-Whity-Signature' => EmailChannel::sign($raw, $secret)], $raw),
            ['channel' => 'email', 'workspace' => $slug]
        );
    }

    private function code(): string
    {
        $last = $this->sent[count($this->sent) - 1]['subject'] ?? '';
        self::assertSame(1, preg_match('/\b\d{6}\b/', $last, $m), 'a code was sent');

        return $m[0] ?? '';
    }

    private function request(string $email, ?string $form = null): Response
    {
        $answer = $this->handler->request($this->post('/api/v1/auth/email-code', ['email' => $email] + ($form === null ? [] : ['form' => $form])));
        AfterResponse::run(false);

        return $answer;
    }

    private function verify(string $challenge, string $code, ?string $name = null): Response
    {
        return $this->handler->verify($this->post('/api/v1/auth/email-code/verify', ['challenge' => $challenge, 'code' => $code] + ($name === null ? [] : ['name' => $name])));
    }

    /** @param array<string, string> $body */
    private function post(string $path, array $body): Request
    {
        return new Request('POST', $path, ['Host' => 'app.test', 'Content-Type' => 'application/json'], (string) json_encode($body));
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $body = json_decode($response->getBody(), true);
        self::assertIsArray($body);

        return $body;
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }
}
