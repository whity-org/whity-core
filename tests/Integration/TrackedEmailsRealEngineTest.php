<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InboundMessagesApiHandler;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Mail\SdkWorkspaceEmails;
use Whity\Core\Mail\SmtpConfig;
use Whity\Core\Mail\SmtpConnection;
use Whity\Core\Mail\SmtpMailer;
use Whity\Core\Mail\ThreadedMailer;
use Whity\Core\Mail\TrackedEmails;
use Whity\Core\Messaging\CoreMessaging;
use Whity\Core\Messaging\Email\EmailChannel;
use Whity\Core\Messaging\Email\InboundEmailParser;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\MessagingSettings;
use Whity\Core\Plugin\PluginIdentity;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Contribute\PluginReturnedEmailsInterface;
use Whity\Sdk\Mail\ReturnedEmail;
use Whity\Sdk\Mail\WorkspaceEmail;
use Whity\Sdk\PluginInterface;

/**
 * SDK 1.285 (WHIT-2073): the plugin that sent an email, and no other, hears
 * that it came back. From the send to the report on the inbound route.
 */
final class TrackedEmailsRealEngineTest extends TestCase
{
    private const A = 9201;
    private const B = 9202;

    private PDO $pdo;
    private MessagingService $messaging;
    private TrackedEmails $tracked;

    /** @var list<OutgoingEmail> */
    private array $mail = [];
    /** @var list<PluginInterface> */
    private array $on = [];
    /** @var array<int, string> */
    private array $secrets = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::A . ", 'Example Bakery', 'bakery'), (" . self::B . ", 'Example Florist', 'florist')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $store = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');
        $mailer = new class (function (OutgoingEmail $e): void {
            $this->mail[] = $e;
        }) implements ThreadedMailer, Mailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                ($this->sink)($email);
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \LogicException('it carries a Message-ID, so it goes out threaded');
            }
        };
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $settings);
        $this->tracked = $this->tracked($sender, 'this instance');
        $this->messaging = CoreMessaging::build(
            $this->pdo,
            new MessageChannelRegistry(),
            $mailer,
            $store,
            static fn (string $name, array $payload, array $opts): int => 1,
            appUrl: 'https://app.whity.test',
            sender: $sender,
            tracked: $this->tracked,
        );
        $inbound = new MessagingSettings($this->pdo, $store);
        foreach ([self::A, self::B] as $tenant) {
            $this->secrets[$tenant] = $inbound->rotateInboundSecret($tenant);
        }
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testOnlyThePluginThatSentTheEmailHearsThatItCameBack(): void
    {
        $sales = $this->plugin('Example Sales');
        $other = $this->plugin('Example Stock');
        $email = new WorkspaceEmail(heading: 'Your invoice');

        self::assertTrue($this->tracked->send($sales, self::A, 'customer@example.test', 'Invoice 42', $email, 'invoice-42'));
        $id = (string) $this->mail[0]->messageId;
        self::assertStringNotContainsString('invoice-42', $id);
        self::assertStringNotContainsString('invoice-42', (string) base64_decode(strtr(substr($id, 3), '-_', '+/')), 'the reader cannot see the reference');

        $this->report($id, 'delayed', '4.4.1');
        self::assertSame([], $sales->heard(), 'the other server is still trying');
        self::assertSame(0, $this->messages(self::A));

        $before = time();
        $this->report($id);
        self::assertCount(1, $sales->heard());
        [$heard, $workspace] = $sales->heard()[0];
        self::assertSame([self::A, 'invoice-42', ReturnedEmail::NO_ADDRESS], [$heard->tenantId, $heard->reference, $heard->reason]);
        self::assertGreaterThanOrEqual($before, $heard->returnedAt->getTimestamp());
        self::assertSame(self::A, $workspace, 'called with its workspace in scope');
        self::assertNull(TenantContext::getTenantId());
        self::assertStringNotContainsString('customer@example.test', serialize($heard), 'never the address');
        self::assertSame(0, $this->messages(self::A), 'nothing from Mail Delivery System in Chat');
        self::assertSame([], $other->heard(), 'no other plugin hears it');
    }

    public function testAReportNobodyHereSentStaysAMessage(): void
    {
        $sales = $this->plugin('Example Sales');
        $this->tracked->send($sales, self::A, 'customer@example.test', 'Invoice 42', new WorkspaceEmail(heading: 'Hi'), 'invoice-42');
        $id = (string) $this->mail[0]->messageId;

        $this->report($id, tenant: self::B);
        self::assertSame(1, $this->messages(self::B), 'another workspace: kept as a message there');
        $this->report(substr_replace($id, $id[40] === 'A' ? 'B' : 'A', 40, 1));
        self::assertSame(1, $this->messages(self::A), 'changed on the way');
        $elsewhere = $this->tracked(new BrandedEmailSender($this->sink(), new EmailLayout(), $this->settings()), 'another instance');
        $elsewhere->send($sales, self::A, 'customer@example.test', 'Invoice 42', new WorkspaceEmail(heading: 'Hi'), 'invoice-42');
        $this->report((string) $this->mail[1]->messageId);
        self::assertSame(2, $this->messages(self::A), 'sent by another instance');
        self::assertSame([], $sales->heard());
    }

    public function testAReportIsKeptWhenThePluginIsOffOrFails(): void
    {
        $sales = $this->plugin('Example Sales');
        $this->tracked->send($sales, self::A, 'customer@example.test', 'Invoice 42', new WorkspaceEmail(heading: 'Hi'), 'invoice-42');
        $id = (string) $this->mail[0]->messageId;

        $sales->fails = true;
        $this->report($id);
        self::assertSame(1, $this->messages(self::A), 'the plugin failed');
        self::assertNull(TenantContext::getTenantId());

        $this->on = [];
        $this->report($id, status: '5.2.2');
        self::assertSame(2, $this->messages(self::A), 'the plugin is off for this workspace');
    }

    public function testAReportThatArrivesAfterThePluginWasSwitchedOffStaysAMessage(): void
    {
        $sales = $this->plugin('Example Sales');
        foreach (['invoice-42', 'invoice-43'] as $reference) {
            $this->tracked->send($sales, self::A, 'customer@example.test', 'Invoice', new WorkspaceEmail(heading: 'Hi'), $reference);
        }
        $this->report((string) $this->mail[0]->messageId);
        self::assertCount(1, $sales->heard());
        self::assertSame(0, $this->messages(self::A));

        // Another plugin stays on: it must not get what was meant for this one.
        $other = $this->plugin('Example Stock');
        $this->on = [$other];
        $this->report((string) $this->mail[1]->messageId);
        self::assertCount(1, $sales->heard());
        self::assertSame([], $other->heard());
        self::assertSame(1, $this->messages(self::A), 'a person reads it in Chat');
        $subject = $this->pdo->query('SELECT subject FROM conversations WHERE tenant_id = ' . self::A);
        self::assertNotFalse($subject);
        self::assertStringContainsString('Undelivered Mail', (string) $subject->fetchColumn());
    }

    /** Through the real SMTP mailer: a server may cut a line over 998 characters, and a folded id is not the same id. */
    public function testTheLongestIdGoesOutOnOneLineAndComesBackWhole(): void
    {
        $workspace = PHP_INT_MAX;
        $reference = str_repeat('r', TrackedEmails::MAX_REFERENCE);
        $plugin = $this->plugin('P' . str_repeat('l', 254));
        $host = implode('.', [str_repeat('a', 63), str_repeat('b', 63), str_repeat('c', 63), str_repeat('d', 61)]);
        $wire = new class implements SmtpConnection {
            public string $written = '';
            /** @var list<string> */
            private array $replies = ['220 hi', '250 ok', '250 ok', '250 ok', '354 go', '250 taken', '221 bye'];

            public function readLine(): string
            {
                return (string) array_shift($this->replies);
            }

            public function write(string $data): void
            {
                $this->written .= $data;
            }

            public function enableCrypto(): void
            {
            }

            public function close(): void
            {
            }
        };
        $mailer = new SmtpMailer(new SmtpConfig('mail.test', 25, 'no-reply@whity.test', 'Whity', 'none'), static fn (): SmtpConnection => $wire);
        $tracked = new TrackedEmails(new SdkWorkspaceEmails(new BrandedEmailSender($mailer, new EmailLayout(), $this->settings())), 'this instance', $host, fn (int $tenantId): array => $this->on);

        self::assertTrue($tracked->send($plugin, $workspace, 'customer@example.test', 'Hi', new WorkspaceEmail(heading: 'Hi'), $reference));
        self::assertSame(1, preg_match('/\r\nMessage-ID: (<p\.[^\r\n]+>)\r\n(?![ \t])/', $wire->written, $m), 'one whole line');
        $messageId = $m[1] ?? '';
        self::assertStringEndsWith('@' . $host . '>', $messageId);
        self::assertLessThanOrEqual(998, strlen('Message-ID: ' . $messageId), 'the longest line email allows (RFC 5322)');

        $report = InboundEmailParser::returned($this->raw($messageId));
        self::assertNotNull($report);
        self::assertTrue($tracked->returned($workspace, $report));
        self::assertSame([$workspace, $reference], [$plugin->heard()[0][0]->tenantId, $plugin->heard()[0][0]->reference]);
    }

    public function testThePluginSaysWhoItIsAndGivesAReference(): void
    {
        $sales = $this->plugin('Example Sales');
        $deaf = $this->createStub(PluginInterface::class);
        PluginIdentity::bind($deaf, 'Example Deaf');
        $email = new WorkspaceEmail(heading: 'Hi');
        $refused = 0;
        foreach ([[$deaf, 'x'], [$this->createStub(PluginInterface::class), 'x'], [$sales, ''], [$sales, str_repeat('x', 65)], [$sales, 'a b'], [$sales, "a\n"]] as [$from, $reference]) {
            try {
                $this->tracked->send($from, self::A, 'customer@example.test', 'Hi', $email, $reference);
            } catch (\InvalidArgumentException) {
                $refused++;
            }
        }
        self::assertSame(6, $refused);
        self::assertSame([], $this->mail);

        self::assertFalse($this->tracked->send($sales, 0, 'customer@example.test', 'Hi', $email, 'x'));
        self::assertTrue($this->tracked->send($sales, self::A, 'customer@example.test', 'Hi', $email, str_repeat('x', 64)));
        $this->report($this->lastId());
        self::assertSame(str_repeat('x', 64), $sales->heard()[0][0]->reference, 'the longest reference comes back whole');
    }

    /** The Message-ID of the newest email. */
    private function lastId(): string
    {
        $last = array_key_last($this->mail);
        self::assertNotNull($last);

        return (string) $this->mail[$last]->messageId;
    }

    private function plugin(string $name): PluginThatHears
    {
        $plugin = new PluginThatHears($name);
        PluginIdentity::bind($plugin, $name);
        $this->on[] = $plugin;

        return $plugin;
    }

    private function tracked(BrandedEmailSender $sender, string $secret): TrackedEmails
    {
        return new TrackedEmails(new SdkWorkspaceEmails($sender), $secret, 'app.whity.test', fn (int $tenantId): array => $this->on);
    }

    private function settings(): SettingsService
    {
        return new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
    }

    private function sink(): Mailer
    {
        return new class (function (OutgoingEmail $e): void {
            $this->mail[] = $e;
        }) implements ThreadedMailer, Mailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                ($this->sink)($email);
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \LogicException('it carries a Message-ID, so it goes out threaded');
            }
        };
    }

    private function messages(int $tenantId): int
    {
        $statement = $this->pdo->prepare('SELECT COUNT(*) FROM messages WHERE tenant_id = :t');
        $statement->execute([':t' => $tenantId]);

        return (int) $statement->fetchColumn();
    }

    private function report(string $messageId, string $action = 'failed', string $status = '5.1.1', int $tenant = self::A): void
    {
        $raw = $this->raw($messageId, $action, $status);
        $slug = $tenant === self::A ? 'bakery' : 'florist';
        $answer = (new InboundMessagesApiHandler($this->messaging, new TenantHostRepository($this->pdo), new DatabaseSharedStore($this->pdo)))->receive(
            new Request('POST', '/api/public/messages/inbound/email/' . $slug, ['X-Whity-Signature' => EmailChannel::sign($raw, $this->secrets[$tenant])], $raw),
            ['channel' => 'email', 'workspace' => $slug]
        );
        self::assertSame(202, $answer->getStatusCode());
    }

    private function raw(string $messageId, string $action = 'failed', string $status = '5.1.1'): string
    {
        // The long id on a line of its own, as mail servers fold it.
        return implode("\r\n", [
            'From: Mail Delivery System <mailer-daemon@mx.example.test>',
            'To: no-reply@whity.test',
            'Subject: Undelivered Mail Returned to Sender',
            'Message-ID: <' . bin2hex(random_bytes(6)) . '@mx.example.test>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/report; report-type=delivery-status; boundary="b1"',
            '', '--b1', 'Content-Type: text/plain', '', 'I could not deliver your message.',
            '--b1', 'Content-Type: message/delivery-status', '',
            'Reporting-MTA: dns; mx.example.test', '',
            'Final-Recipient: rfc822; customer@example.test', 'Action: ' . $action, 'Status: ' . $status,
            '--b1', 'Content-Type: text/rfc822-headers', '',
            'From: no-reply@whity.test', 'To: customer@example.test', 'Message-ID:', ' ' . $messageId,
            '--b1--', '',
        ]);
    }
}

/** A plugin that wants to hear when its email comes back, and keeps what it heard. */
class PluginThatHears implements PluginInterface, PluginReturnedEmailsInterface
{
    /** @var list<array{0: ReturnedEmail, 1: ?int}> */
    private array $heard = [];
    public bool $fails = false;

    public function __construct(private readonly string $name)
    {
    }

    /**
     * @phpstan-impure another email may have come back since
     * @return list<array{0: ReturnedEmail, 1: ?int}>
     */
    public function heard(): array
    {
        return $this->heard;
    }

    public function emailReturned(ReturnedEmail $email): void
    {
        if ($this->fails) {
            throw new \RuntimeException('not now');
        }
        $this->heard[] = [$email, TenantContext::getTenantId()];
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return '1.0.0';
    }

    public function getRoutes(): array
    {
        return [];
    }

    public function getMigrations(): array
    {
        return [];
    }

    public function getHooks(): array
    {
        return [];
    }

    public function getPermissions(): array
    {
        return [];
    }
}
