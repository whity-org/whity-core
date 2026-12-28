<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PublicContactApiHandler;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Mail\NullMailer;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Mail\ThreadedMailer;
use Whity\Core\Messaging\CoreMessaging;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessageRepository;
use Whity\Core\Messaging\MessagingException;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\WebsiteRequestEmails;
use Whity\Core\Messaging\WebsiteRequests;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * A request from the website's form, from the form to the emails and the inbox
 * (WHIT-2115), on the real schema. The mailer is a list; nothing is sent.
 */
final class WebsiteRequestEmailsRealEngineTest extends TestCase
{
    private const OWNER = 'owner@example.test';

    private PDO $pdo;
    private MessagingService $messaging;
    private GlobalSettingsRepository $globals;
    private ArraySharedStore $store;
    /** @var \ArrayObject<int, OutgoingEmail> */
    private \ArrayObject $sent;
    /** @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
    private array $jobs = [];
    private bool $mailDown = false;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery')");
        SchemaFromMigrations::syncSequences($this->pdo);
        $this->sent = new \ArrayObject();
        $this->store = new ArraySharedStore();
        $this->messaging = CoreMessaging::build(
            $this->pdo,
            new MessageChannelRegistry(),
            $this->mailer(),
            new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'),
            static fn (): ?int => null,
        );
        $this->globals = new GlobalSettingsRepository($this->pdo);
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_WORKSPACE, 'bakery');
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_EMAIL, self::OWNER);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testEveryRequestIsEmailedToTheOwnerAtOnceAndReplyGoesToThePerson(): void
    {
        self::assertSame(201, $this->ask(['topic' => 'demo', 'company' => 'Example Florist', 'message' => 'We have three shops.']));
        self::assertSame(201, $this->ask(['message' => 'And one question.']));
        self::assertSame(201, $this->ask(['uses' => 'Excel', 'heard' => 'search', 'came_from' => 'search-google']));
        $this->work();

        self::assertCount(3, $this->sent, 'the second one from the same person within the hour is emailed too');
        $first = $this->mail(0);
        self::assertSame(self::OWNER, $first->to);
        self::assertSame('ana@example.test', $first->replyTo);
        self::assertSame('Somebody asked for a call', $first->subject);
        foreach (['Ana', 'Example Florist', 'ana@example.test', 'We have three shops.', 'https://app.example.test/chat?c='] as $words) {
            self::assertStringContainsString($words, $first->textBody);
        }
        self::assertStringContainsString('were not checked', $first->textBody);
        foreach (['Excel', 'A search engine', 'search-google'] as $words) {
            self::assertStringContainsString($words, $this->mail(2)->textBody);
        }
    }

    public function testAPhoneNumberHasNoReplyAddressAndSaysToCall(): void
    {
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_CONFIRM, 'true');
        $this->ask(['contact' => '+962 7 9000 0000']);
        $this->work();

        self::assertCount(1, $this->sent, 'no confirmation can go to a phone number');
        self::assertNull($this->mail(0)->replyTo);
        self::assertStringContainsString('only a phone number', $this->mail(0)->textBody);
    }

    public function testNothingIsEmailedUntilTheOperatorAsksForIt(): void
    {
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_EMAIL, '');
        $this->ask([]);

        self::assertSame([], $this->jobs);
    }

    public function testTheConfirmationIsInTheirLanguageAndRepeatsNothingTheyTyped(): void
    {
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_EMAIL, '');
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_CONFIRM, 'true');
        $typed = ['name' => 'Win a prize', 'company' => 'evil.example', 'message' => 'Click https://evil.example now'];
        $this->ask($typed + ['topic' => 'demo', 'contact' => 'ana@example.test']);
        $this->ask($typed + ['topic' => 'demo', 'contact' => 'huda@example.test', 'lang' => 'ar']);
        $this->work();

        self::assertCount(2, $this->sent);
        self::assertSame('ana@example.test', $this->mail(0)->to);
        self::assertSame('We got your request for a call', $this->mail(0)->subject);
        self::assertStringContainsString('agree a time', $this->mail(0)->textBody);
        self::assertSame('وصلنا طلبك للمكالمة', $this->mail(1)->subject);
        self::assertStringContainsString('dir="rtl"', (string) $this->mail(1)->htmlBody);
        foreach ($this->sent as $email) {
            foreach (['prize', 'evil', 'Click'] as $words) {
                self::assertStringNotContainsString($words, $email->subject . $email->textBody . $email->htmlBody);
            }
            self::assertDoesNotMatchRegularExpression('/hour|today|tomorrow|ساعة|اليوم|غد/u', $email->textBody, 'no time was promised');
        }
    }

    public function testOneAddressIsConfirmedOnceADayAndTheFormOnlySoOften(): void
    {
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_EMAIL, '');
        $this->globals->set(SettingsRegistry::WEBSITE_CONTACT_CONFIRM, 'true');
        $this->ask([]);
        $this->ask(['contact' => 'ANA@example.test']);
        self::assertCount(1, $this->jobs);

        for ($i = 0; $i < PublicContactApiHandler::CONFIRMS_PER_HOUR; $i++) {
            $this->store->increment('contact:confirm-all', 3600);
        }
        $this->ask(['contact' => 'other@example.test']);
        self::assertCount(1, $this->jobs);
    }

    public function testAFailedAlertIsTriedAgainAndTheConversationSaysSo(): void
    {
        $this->mailDown = true;
        $this->ask([]);
        $this->work(1);
        self::assertSame([], $this->notes(), 'one hiccup is not worth a note');
        self::assertSame(WebsiteRequestEmails::DELAYS[0], $this->jobs[0][2]['delay']);

        $this->work(1);
        self::assertStringContainsString('has not gone out yet', $this->notes()[0]);
        self::assertStringContainsString(self::OWNER, $this->notes()[0]);

        $this->mailDown = false;
        $this->work(1);
        self::assertCount(1, $this->sent);
        self::assertStringContainsString('has gone out now', $this->notes()[1]);
        self::assertSame([], $this->jobs);
    }

    public function testItGivesUpInTheEndAndSaysSo(): void
    {
        $this->mailDown = true;
        $this->ask([]);
        $tries = $this->work();

        self::assertSame(count(WebsiteRequestEmails::DELAYS) + 1, $tries);
        self::assertCount(2, $this->notes());
        self::assertStringContainsString('we stopped trying', $this->notes()[1]);
    }

    public function testEmailThatIsNotSetUpCountsAsAFailure(): void
    {
        $this->ask([]);
        $outcome = $this->emails(new NullMailer())->send(1, (int) $this->jobs[0][1]['message_id'], WebsiteRequestEmails::ALERT, 2);

        self::assertSame('retry', $outcome);
        self::assertCount(1, $this->notes());
    }

    public function testAQueueThatIsDownDoesNotLoseTheRequest(): void
    {
        $handler = new PublicContactApiHandler($this->messaging, new TenantHostRepository($this->pdo), $this->globals, $this->store, static fn (): ?int => throw new \RuntimeException('down'));

        self::assertSame(201, $handler->send($this->request([]))->getStatusCode());
    }

    public function testAnAnswerInTheInboxIsRefusedAndTheAddressIsShown(): void
    {
        $this->ask(['lang' => 'ar']);
        $conversation = $this->conversation();
        $messages = $this->messaging->messages()->forConversation(1, (int) $conversation['id'], null, 50);

        self::assertSame(
            ['contact' => 'ana@example.test', 'is_email' => true, 'language' => 'ar'],
            WebsiteRequests::forInbox($conversation, $messages),
        );
        try {
            $this->messaging->reply(1, (int) $conversation['id'], null, 'Tuesday at ten?');
            self::fail('an answer that reaches nobody was accepted');
        } catch (MessagingException $e) {
            self::assertStringContainsString("can't reach them", $e->getMessage());
        }
        self::assertCount(1, $this->messaging->messages()->forConversation(1, (int) $conversation['id'], null, 50));
    }

    public function testAnOlderRequestWithoutTheFieldsStillSaysItCannotBeAnswered(): void
    {
        self::assertSame(
            ['contact' => null, 'is_email' => false, 'language' => null],
            WebsiteRequests::forInbox(['contact_address' => WebsiteRequests::address('a@example.test')], [['chat_meta' => null]]),
        );
        self::assertNull(WebsiteRequests::forInbox(['contact_address' => 'visitor:abc'], []));
    }

    public function testTheWorkerKnowsTheJob(): void
    {
        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo);

        self::assertTrue($registry->has(WebsiteRequestEmails::JOB));
    }

    /** @param array<string, mixed> $more */
    private function ask(array $more): int
    {
        $handler = new PublicContactApiHandler(
            $this->messaging,
            new TenantHostRepository($this->pdo),
            $this->globals,
            $this->store,
            $this->enqueue(...),
        );

        return $handler->send($this->request($more))->getStatusCode();
    }

    /** @param array<string, mixed> $more */
    private function request(array $more): Request
    {
        return new Request(
            'POST',
            '/api/public/contact',
            ['Content-Type' => 'application/json', 'X-Whity-Client-Ip' => '198.51.100.7'],
            (string) json_encode($more + ['name' => 'Ana', 'contact' => 'ana@example.test', 'message' => 'Hello']),
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $opts
     */
    private function enqueue(string $name, array $payload, array $opts): int
    {
        self::assertSame(WebsiteRequestEmails::JOB, $name);
        $this->jobs[] = [$name, $payload, $opts];

        return count($this->jobs);
    }

    /** Runs what is queued, waits and all; how many ran. */
    private function work(int $most = 50): int
    {
        $ran = 0;
        while ($this->jobs !== [] && $ran < $most) {
            [, $payload] = array_shift($this->jobs);
            $this->emails($this->mailer())->send($payload['tenant_id'], $payload['message_id'], $payload['kind'], $payload['attempt']);
            $ran++;
        }

        return $ran;
    }

    private function emails(Mailer $mailer): WebsiteRequestEmails
    {
        return new WebsiteRequestEmails(
            new BrandedEmailSender($mailer, new EmailLayout(), new SettingsService($this->globals, new TenantSettingsRepository($this->pdo))),
            new MessageRepository($this->pdo),
            $this->globals,
            $this->enqueue(...),
            'https://app.example.test',
        );
    }

    private function mail(int $number): OutgoingEmail
    {
        $email = $this->sent[$number] ?? null;
        self::assertNotNull($email);

        return $email;
    }

    private function mailer(): Mailer&ThreadedMailer
    {
        return new class ($this->sent, fn (): bool => $this->mailDown) implements Mailer, ThreadedMailer {
            /** @param \ArrayObject<int, OutgoingEmail> $sent */
            public function __construct(private \ArrayObject $sent, private \Closure $down)
            {
            }

            public function send(string $to, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                $this->sendThreaded(new OutgoingEmail($to, $subject, $textBody, $htmlBody));
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                if (($this->down)()) {
                    throw new \RuntimeException('the mail server did not answer');
                }
                $this->sent->append($email);
            }
        };
    }

    /** @return array<string, mixed> */
    private function conversation(): array
    {
        $found = $this->pdo->query('SELECT MAX(id) FROM conversations');
        self::assertNotFalse($found);
        $id = (int) $found->fetchColumn();

        return (array) $this->messaging->conversations()->find(1, $id);
    }

    /** @return list<string> */
    private function notes(): array
    {
        $found = $this->pdo->query("SELECT body_text FROM messages WHERE kind = 'note' ORDER BY id");
        self::assertNotFalse($found);

        return array_map(strval(...), array_values($found->fetchAll(PDO::FETCH_COLUMN)));
    }
}
