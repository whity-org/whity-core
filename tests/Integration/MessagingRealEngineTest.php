<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\InboundMessagesApiHandler;
use Whity\Api\MeMessagesApiHandler;
use Whity\Api\MessagesApiHandler;
use Whity\Api\PublicChatApiHandler;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Http\HttpFetcher;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Mail\ThreadedMailer;
use Whity\Core\Messaging\CoreMessaging;
use Whity\Core\Messaging\HostCustomerMessages;
use Whity\Core\Messaging\Email\EmailChannel;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessagesInboxSource;
use Whity\Core\Messaging\MessagesPresenter;
use Whity\Core\Messaging\MessagingException;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\MessagingSettings;
use Whity\Core\Messaging\Recipient;
use Whity\Core\Messaging\SendOptions;
use Whity\Core\Plugin\PublicForm\BotCheck;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Messaging\ChannelCapabilities;
use Whity\Sdk\Messaging\MessageChannel;
use Whity\Sdk\Messaging\OutboundMessage;
use Whity\Sdk\Messaging\SendOutcome;
use Whity\Sdk\PluginInterface;

/**
 * Messages end to end on the real schema (ADR 0016, WHIT-938): the send API,
 * delivery, email threading in and out, the inbound webhook, web chat for
 * visitors and customers, agent holds, and that nothing crosses workspaces.
 */
final class MessagingRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    private const STAFF_A = 10;
    private const STAFF_B = 11;
    private const CUSTOMER_A = 12;

    private PDO $pdo;
    use \Tests\Support\TwoConnections;

    /** @var \Closure(PDO): MessagingService */
    private \Closure $messagingOn;
    private MessagingService $messaging;
    private MessagingSettings $settings;

    /** @var list<OutgoingEmail> */
    private array $mail = [];

    /** @var list<array{0: string, 1: array<string, mixed>, 2: array<string, mixed>}> */
    private array $jobs = [];

    private bool $queueBroken = false;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();

        $secrets = new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1');
        $this->settings = new MessagingSettings($this->pdo, $secrets);
        $mailer = new class (function (OutgoingEmail $e): void {
            $this->mail[] = $e;
        }) implements ThreadedMailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                ($this->sink)($email);
            }
        };

        $this->messagingOn = fn (PDO $pdo): MessagingService => CoreMessaging::build(
            $pdo,
            new MessageChannelRegistry(),
            $mailer,
            $secrets,
            function (string $name, array $payload, array $opts): int {
                if ($this->queueBroken) {
                    throw new \RuntimeException('The queue is not there.');
                }
                $this->jobs[] = [$name, $payload, $opts];

                return count($this->jobs);
            },
            null,
            'https://app.whity.test',
        );
        $this->messaging = ($this->messagingOn)($this->pdo);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testWithTheSharedSenderAReplyIsTheWorkspacesHtmlCard(): void
    {
        $this->settings->save(self::A, false, null, 'hello@bakery.example');
        $mails = [];
        $mailer = new class (function (OutgoingEmail $e) use (&$mails): void {
            $mails[] = $e;
        }) implements ThreadedMailer, \Whity\Core\Mail\Mailer {
            public function __construct(private readonly \Closure $sink)
            {
            }

            public function sendThreaded(OutgoingEmail $email): void
            {
                ($this->sink)($email);
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                throw new \LogicException('a message goes out threaded');
            }
        };
        $settings = new \Whity\Core\Settings\SettingsService(new GlobalSettingsRepository($this->pdo), new \Whity\Core\Settings\TenantSettingsRepository($this->pdo));
        $sender = new \Whity\Core\Mail\BrandedEmailSender($mailer, new \Whity\Core\Mail\EmailLayout(), $settings);
        $messaging = CoreMessaging::build(
            $this->pdo,
            new MessageChannelRegistry(),
            $mailer,
            new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'),
            static fn (string $name, array $payload, array $opts): int => 1,
            null,
            'https://app.whity.test',
            $sender,
        );

        $first = $messaging->send(self::A, Recipient::person(self::CUSTOMER_A), 'Your cake is ready.', new SendOptions(subject: 'Your order'));
        self::assertSame('sent', $messaging->deliver(self::A, (int) $first['id']));
        $second = $messaging->reply(self::A, (int) $first['conversation_id'], self::STAFF_A, "Pick-up is at 5.\nSee you then.");
        self::assertSame('sent', $messaging->deliver(self::A, (int) $second['id']));

        self::assertCount(2, $mails);
        $reply = $mails[1];
        // E2 `message-reply`: HTML, not plain text, and still threaded into the conversation.
        self::assertNotNull($reply->htmlBody);
        self::assertStringContainsString('<b style="font-weight:600">Staff A</b> from ', (string) $reply->htmlBody);
        self::assertStringContainsString(' replied:', (string) $reply->htmlBody);
        self::assertStringContainsString('Pick-up is at 5.<br>', (string) $reply->htmlBody);
        self::assertStringContainsString('it goes straight to the same conversation', (string) $reply->htmlBody);
        self::assertStringContainsString('> Pick-up is at 5.', $reply->textBody);
        self::assertSame('Re: Your order', $reply->subject);
        self::assertSame('hello@bakery.example', $reply->replyTo);
        self::assertSame($mails[0]->messageId, $reply->inReplyTo);
        self::assertSame('Example Bakery', $reply->fromName, 'from the workspace itself');
        // The first message is the workspace writing, not replying.
        self::assertStringContainsString(' wrote:', (string) $mails[0]->htmlBody);
    }

    /** WHIT-2033: the worker was gone while it sent: nobody knows, so the writer is asked and it never goes twice. */
    public function testAMessageCutOffWhileItWasSentIsNotSentAgainByItself(): void
    {
        $message = $this->messaging->send(self::A, Recipient::person(self::CUSTOMER_A), 'Your cake is ready.', new SendOptions());
        $id = (int) $message['id'];
        self::assertTrue($this->messaging->messages()->startSending(self::A, $id));

        self::assertSame('failed', $this->messaging->deliver(self::A, $id));
        self::assertSame('skipped', $this->messaging->deliver(self::A, $id));
        self::assertSame([], $this->mail);
        $shown = $this->messaging->messages()->find(self::A, $id);
        self::assertSame(['failed', MessagingService::CUT_OFF], [$shown['status'] ?? null, $shown['status_detail'] ?? null]);

        // Cut off before it began: it simply goes.
        $next = $this->messaging->reply(self::A, (int) $message['conversation_id'], self::STAFF_A, 'Pick-up is at 5.');
        self::assertSame('sent', $this->messaging->deliver(self::A, (int) $next['id']));
        self::assertCount(1, $this->mail);
    }

    /** A customer never reads that we couldn't confirm a message, nor the message nobody confirmed. */
    public function testACustomerNeverSeesThatAMessageWasCutOff(): void
    {
        $this->settings->save(self::A, true, null, null);
        $me = new MeMessagesApiHandler($this->messaging);
        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $started = $me->start($this->staffRequest(self::CUSTOMER_A, 'POST', '/api/me/messages', ['message' => 'Is it ready?']), []);
        $cid = (int) json_decode($started->getBody(), true)['data']['conversation_id'];
        $cut = $this->cutOff($cid, 'Almost ready.');

        $customer = $me->show($this->staffRequest(self::CUSTOMER_A, 'GET', '/x'), ['id' => (string) $cid])->getBody();
        self::assertSame(['Is it ready?'], array_column(json_decode($customer, true)['data']['messages'], 'body'));
        self::assertStringNotContainsString(MessagingService::CUT_OFF, $customer);
        $row = (array) $this->messaging->messages()->find(self::A, $cut);
        self::assertSame(['id', 'from', 'author_name', 'body', 'created_at'], array_keys(\Whity\Core\Messaging\MessagesPresenter::customerMessage($row)), 'whoever builds the customer\'s view: no status in it');

        // The team reads it, also those who may only read.
        $staff = (new MessagesApiHandler($this->messaging, $this->settings))->show($this->staffRequest(self::STAFF_A, 'GET', '/x'), ['id' => (string) $cid]);
        self::assertContains(MessagingService::CUT_OFF, array_column(json_decode($staff->getBody(), true)['data']['messages'], 'status_detail'));
    }

    public function testOnlySomebodyWhoMayWriteSendsItAgain(): void
    {
        $routes = array_values(array_filter(
            \Whity\OpenAPI\CoreApiSchemas::routes(),
            static fn (array $r): bool => $r['method'] === 'POST' && str_ends_with($r['path'], '/send-again') && str_contains($r['path'], '/api/messages/'),
        ));
        self::assertSame(['messages:reply'], array_column($routes, 'requiredPermission'));
        self::assertStringContainsString(
            "[\$messagesHandler, 'sendAgain'], null, null, \\Whity\\Core\\RBAC\\CorePermissions::MESSAGES_REPLY)",
            (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php'),
        );

        $first = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $cut = $this->cutOff((int) $first['conversation_id'], 'Ready.');
        $handler = new MessagesApiHandler($this->messaging, $this->settings);
        TenantContext::reset();
        TenantContext::setTenantId(self::B);
        self::assertSame(409, $handler->sendAgain($this->staffRequest(self::STAFF_B, 'POST', '/x'), ['id' => (string) $cut])->getStatusCode(), 'another workspace');
        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $agent = $this->staffRequest(self::STAFF_A, 'POST', '/x');
        $agent->setAttribute(Request::ATTR_ACTOR_KIND, Request::ACTOR_AGENT);
        self::assertTrue($agent->isAgent());
        self::assertSame(403, $handler->sendAgain($agent, ['id' => (string) $cut])->getStatusCode());
        self::assertSame(2, $this->rows('messages'));
    }

    /** Two people press "Send again": one new message, sent once. */
    public function testSendAgainPressedTwiceSendsOne(): void
    {
        $first = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $cid = (int) $first['conversation_id'];
        $cut = $this->cutOff($cid, 'Your cake is ready.');
        $handler = new MessagesApiHandler($this->messaging, $this->settings);
        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $press = fn (int $id): Response => $handler->sendAgain($this->staffRequest(self::STAFF_A, 'POST', '/x'), ['id' => (string) $id]);

        $answer = $press($cut);
        self::assertSame(201, $answer->getStatusCode());
        $new = json_decode($answer->getBody(), true)['data'];
        self::assertSame(['Your cake is ready.', 'queued', self::STAFF_A], [$new['body'], $new['status'], $new['author']['id']]);
        self::assertSame(409, $press($cut)->getStatusCode());
        self::assertSame(409, $press((int) $new['id'])->getStatusCode(), 'one on its way isn\'t sent again');
        $old = (array) $this->messaging->messages()->find(self::A, $cut);
        self::assertSame(['failed', MessagingService::SENT_AGAIN], [$old['status'], $old['status_detail']]);
        self::assertSame(3, $this->rows('messages'));

        self::assertSame('skipped', $this->messaging->deliver(self::A, $cut));
        self::assertSame('sent', $this->messaging->deliver(self::A, (int) $new['id']));
        self::assertCount(1, $this->mail);
    }

    /** The customer can't be reached that way now: the writer reads why, and may try again later. */
    public function testSendAgainThatCannotGoLeavesTheFailedOneAsItWas(): void
    {
        $this->messaging->channels()->register('Test', [new class implements MessageChannel {
            public function key(): string
            {
                return 'texts';
            }

            public function label(): array
            {
                return ['en' => 'Texts', 'ar' => 'رسائل'];
            }

            public function isEnabled(int $tenantId): bool
            {
                return true;
            }

            public function capabilities(): ChannelCapabilities
            {
                return new ChannelCapabilities(requiresTemplate: true, freeformWindowSeconds: 86400);
            }

            public function send(OutboundMessage $message): SendOutcome
            {
                return SendOutcome::sent('text-1');
            }

            public function receive(int $tenantId, string $rawBody, array $headers): array
            {
                return [];
            }

            public function templates(int $tenantId): array
            {
                return [];
            }
        }]);
        $key = (string) array_values(array_filter($this->messaging->channels()->keys(), static fn (string $k): bool => str_ends_with($k, ':texts')))[0];
        $handler = new MessagesApiHandler($this->messaging, $this->settings);
        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $press = fn (int $id): Response => $handler->sendAgain($this->staffRequest(self::STAFF_A, 'POST', '/x'), ['id' => (string) $id]);
        $failed = function (int $conversation) use ($key): int {
            $id = $this->messaging->messages()->insert(self::A, $conversation, [
                'kind' => 'outbound', 'status' => 'queued', 'body_text' => 'Ready.', 'author_profile_id' => self::STAFF_A, 'source' => 'staff.reply', 'channel' => $key,
            ]);
            $this->messaging->messages()->markFailed(self::A, $id, 'No signal');

            return $id;
        };
        $asBefore = function (int $id, int $messages): void {
            $row = (array) $this->messaging->messages()->find(self::A, $id);
            self::assertSame(['failed', 'No signal'], [$row['status'], $row['status_detail']]);
            self::assertSame($messages, $this->rows('messages'), 'no new one');
            self::assertSame([], $this->jobs);
        };

        // It went by text once, and there is no number any more: the conversation is by email.
        $byEmail = $this->messaging->conversations()->create(self::A, 'email', 'x@example.test', 'X', null, null);
        $noAddress = $failed($byEmail);
        $answer = $press($noAddress);
        self::assertSame(422, $answer->getStatusCode());
        self::assertStringContainsString('there is no address to send to', $answer->getBody());
        $asBefore($noAddress, 1);

        // They wrote two days ago: only a template may go.
        $byText = $this->messaging->conversations()->create(self::A, $key, '+962790000000', 'X', null, null);
        $wrote = function (int $ago) use ($byText): void {
            $this->pdo->exec("UPDATE conversations SET last_inbound_at = '" . gmdate('Y-m-d H:i:s', time() - $ago) . "' WHERE id = {$byText}");
        };
        $wrote(2 * 86400);
        $needsTemplate = $failed($byText);
        $answer = $press($needsTemplate);
        self::assertSame(422, $answer->getStatusCode());
        self::assertStringContainsString('approved template', $answer->getBody());
        $asBefore($needsTemplate, 2);

        // They write again, and now it goes.
        $wrote(60);
        self::assertSame(201, $press($needsTemplate)->getStatusCode());
        self::assertSame(3, $this->rows('messages'));
    }

    /** The queue can't take it: nothing half-made stays, and the next press sends one. */
    public function testSendAgainThatBreaksHalfWayLeavesNothing(): void
    {
        $first = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $cut = $this->cutOff((int) $first['conversation_id'], 'Ready.');
        $before = $this->rows('messages');
        $this->queueBroken = true;
        try {
            $this->messaging->sendAgain(self::A, $cut, self::STAFF_A);
            self::fail('It went through.');
        } catch (\RuntimeException $e) {
            self::assertSame('The queue is not there.', $e->getMessage());
        }
        self::assertFalse($this->pdo->inTransaction());
        self::assertSame($before, $this->rows('messages'));
        self::assertSame(MessagingService::CUT_OFF, ((array) $this->messaging->messages()->find(self::A, $cut))['status_detail']);

        $this->queueBroken = false;
        self::assertNotNull($this->messaging->sendAgain(self::A, $cut, self::STAFF_A));
        self::assertSame($before + 1, $this->rows('messages'));
    }

    /** At the same instant, each on a connection of their own. */
    #[\PHPUnit\Framework\Attributes\DataProvider('bothWays')]
    public function testTwoPeopleSendAgainAtOnce(bool $firstGoesThrough): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Two connections need PostgreSQL.');
        }
        $first = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $cut = $this->cutOff((int) $first['conversation_id'], 'Ready.');
        $other = $this->secondConnection($this->pdo);
        $theirs = ($this->messagingOn)($other);

        $this->pdo->beginTransaction();
        self::assertNotNull($this->messaging->sendAgain(self::A, $cut, self::STAFF_A));
        $this->waits($other, fn (): ?array => $theirs->sendAgain(self::A, $cut, self::STAFF_A));
        $firstGoesThrough ? $this->pdo->commit() : $this->pdo->rollBack();

        $second = $theirs->sendAgain(self::A, $cut, self::STAFF_A);
        self::assertSame($firstGoesThrough, $second === null, 'the second sends only when the first didn\'t');
        self::assertSame(3, $this->rows('messages'));
    }

    /** @return array<string, array{bool}> */
    public static function bothWays(): array
    {
        return ['the first goes through' => [true], 'the first fails' => [false]];
    }

    private function cutOff(int $conversationId, string $body): int
    {
        // As a worker that was gone while it sent leaves it, also in web chat.
        $id = $this->messaging->messages()->insert(self::A, $conversationId, [
            'kind' => 'outbound', 'status' => 'queued', 'body_text' => $body, 'author_profile_id' => self::STAFF_A, 'source' => 'staff.reply',
        ]);
        self::assertTrue($this->messaging->messages()->startSending(self::A, $id));
        self::assertSame('failed', $this->messaging->deliver(self::A, $id));

        return $id;
    }

    public function testSendQueuesThenDeliversWithThreadingHeaders(): void
    {
        $this->settings->save(self::A, false, null, 'hello@bakery.example');

        $first = $this->messaging->send(self::A, Recipient::person(self::CUSTOMER_A), 'Your cake is ready.', new SendOptions(subject: 'Your order', source: 'calendar.reminder'));
        self::assertSame('queued', $first['status']);
        self::assertSame('calendar.reminder', $first['source']);
        self::assertSame(MessagingService::DELIVER_JOB, $this->jobs[0][0]);
        self::assertSame(0, $this->jobs[0][2]['delay']);

        self::assertSame('sent', $this->messaging->deliver(self::A, (int) $first['id']));
        self::assertSame('customer-a@example.test', $this->mail[0]->to);
        self::assertSame('Example Bakery', $this->mail[0]->fromName);
        self::assertSame('hello@bakery.example', $this->mail[0]->replyTo);
        self::assertMatchesRegularExpression('/^<m\.\d+\.[0-9a-f]+@app\.whity\.test>$/', (string) $this->mail[0]->messageId);
        self::assertSame('skipped', $this->messaging->deliver(self::A, (int) $first['id']), 'delivered once');

        $conversation = $this->messaging->conversations()->find(self::A, (int) $first['conversation_id']);
        self::assertSame(self::CUSTOMER_A, (int) ($conversation['customer_profile_id'] ?? 0), 'linked to the customer');

        $second = $this->messaging->reply(self::A, (int) $first['conversation_id'], self::STAFF_A, 'Pick-up is at 5.');
        $this->messaging->deliver(self::A, (int) $second['id']);
        self::assertSame($this->mail[0]->messageId, $this->mail[1]->inReplyTo);
        self::assertSame('Re: Your order', $this->mail[1]->subject);
    }

    public function testInboundEmailThreadsIntoTheConversationOnlyWhenSigned(): void
    {
        $this->settings->save(self::A, false, null, 'hello@bakery.example');
        $secret = $this->settings->rotateInboundSecret(self::A);
        $sent = $this->messaging->send(self::A, Recipient::address('walkin@example.test', 'Walk In'), 'Hello', new SendOptions(subject: 'Quote'));
        $this->messaging->deliver(self::A, (int) $sent['id']);
        $ourId = (string) $this->mail[0]->messageId;

        $raw = "From: Walk In <walkin@example.test>\nSubject: Re: Quote\nMessage-ID: <r1@example.test>\nIn-Reply-To: {$ourId}\n\nThanks!";
        $handler = new InboundMessagesApiHandler($this->messaging, new TenantHostRepository($this->pdo), new DatabaseSharedStore($this->pdo));
        $post = fn (string $sig, string $slug = 'bakery'): Response => $handler->receive(
            new Request('POST', '/api/public/messages/inbound/email/' . $slug, ['X-Whity-Signature' => $sig], $raw),
            ['channel' => 'email', 'workspace' => $slug]
        );

        self::assertSame(202, $post('sha256=nope')->getStatusCode());
        self::assertSame(1, $this->rows('messages'), 'an unsigned mail files nothing');

        self::assertSame(202, $post(EmailChannel::sign($raw, $secret))->getStatusCode());
        self::assertSame(202, $post(EmailChannel::sign($raw, $secret))->getStatusCode(), 'a retried delivery');
        self::assertSame(202, $post(EmailChannel::sign($raw, $secret), 'florist')->getStatusCode(), 'another workspace has no secret');

        $thread = $this->messaging->messages()->forConversation(self::A, (int) $sent['conversation_id'], null, 50);
        self::assertCount(2, $thread, 'filed once, in the same conversation');
        self::assertSame('inbound', $thread[1]['kind']);
        self::assertSame('Thanks!', $thread[1]['body_text']);
        self::assertSame(0, $this->rows('messages', self::B));
    }

    /** A delivery report as mail servers write it (RFC 3464). */
    private static function report(string $about, string $action = 'failed', string $status = '5.1.1', string $lineEnd = "\r\n"): string
    {
        return implode($lineEnd, [
            'Return-Path: <>',
            'From: Mail Delivery System <MAILER-DAEMON@mx.example.test>',
            'To: no-reply@whity.test',
            'Subject: Undelivered Mail Returned to Sender',
            'Message-ID: <report-' . bin2hex(random_bytes(4)) . '@mx.example.test>',
            'Content-Type: multipart/report; report-type=delivery-status;',
            "\tboundary=\"R1\"",
            '',
            '--R1',
            'Content-Type: text/plain; charset=us-ascii',
            '',
            'I could not deliver your message.',
            '--R1',
            'Content-Type: message/delivery-status',
            '',
            'Reporting-MTA: dns; mx.example.test',
            '',
            'Final-Recipient: rfc822; walkin@example.test',
            'Action: ' . $action,
            'Status: ' . $status,
            'Diagnostic-Code: smtp; 550 5.1.1 <walkin@example.test> <script>x</script>',
            '',
            '--R1',
            'Content-Type: message/rfc822',
            '',
            'From: Example Bakery <no-reply@whity.test>',
            'To: walkin@example.test',
            'Subject: Quote',
            'Message-ID: ' . $about,
            '',
            'Hello',
            '--R1--',
            '',
        ]);
    }

    public function testAnEmailThatComesBackMarksItsMessageAndStartsNoConversation(): void
    {
        $this->settings->save(self::A, false, null, 'hello@bakery.example');
        $secret = $this->settings->rotateInboundSecret(self::A);
        $secretB = $this->settings->rotateInboundSecret(self::B);
        $sent = $this->messaging->send(self::A, Recipient::address('walkin@example.test', 'Walk In'), 'Hello', new SendOptions(subject: 'Quote'));
        $this->messaging->deliver(self::A, (int) $sent['id']);
        $ourId = (string) $this->mail[0]->messageId;
        $handler = new InboundMessagesApiHandler($this->messaging, new TenantHostRepository($this->pdo), new DatabaseSharedStore($this->pdo));
        $post = function (string $raw, string $key, string $slug = 'bakery') use ($handler): void {
            $answer = $handler->receive(
                new Request('POST', '/api/public/messages/inbound/email/' . $slug, ['X-Whity-Signature' => EmailChannel::sign($raw, $key)], $raw),
                ['channel' => 'email', 'workspace' => $slug]
            );
            self::assertSame(202, $answer->getStatusCode());
        };
        $now = fn (): array => array_intersect_key((array) $this->messaging->messages()->find(self::A, (int) $sent['id']), ['status' => 1, 'status_detail' => 1]);

        $post(self::report($ourId), 'not the secret');
        self::assertSame('sent', $now()['status'], 'an unsigned report changes nothing');
        $post(self::report($ourId), $secretB, 'florist');
        self::assertSame('sent', $now()['status'], 'another workspace cannot mark it');
        self::assertSame(1, $this->rows('messages', self::B), 'and the report does not disappear');
        $post(self::report($ourId, 'delayed', '4.4.1'), $secret);
        self::assertSame('sent', $now()['status'], 'the server is still trying');

        $post(self::report($ourId), $secret);
        self::assertSame(['status' => 'failed', 'status_detail' => 'returned.no_address'], $now());
        $post(self::report($ourId, 'failed', '5.2.2'), $secret);
        self::assertSame('returned.no_address', $now()['status_detail'], 'the first report counts');
        $shown = \Whity\Core\Messaging\MessagesPresenter::message((array) $this->messaging->messages()->find(self::A, (int) $sent['id']));
        self::assertSame(['The email came back: this address does not exist.', 'returned.no_address'], [$shown['status_detail'], $shown['status_reason']]);
        self::assertSame(1, $this->rows('messages'), 'no message from Mail Delivery System');
        self::assertSame(1, $this->rows('conversations'));
        self::assertSame(1, $this->rows('conversations', self::B));
    }

    public function testAReportAboutAnotherEmailStaysAMessageSomebodyCanRead(): void
    {
        $this->settings->save(self::A, false, null, 'hello@bakery.example');
        $secret = $this->settings->rotateInboundSecret(self::A);
        $raw = self::report('<newsletter-1@elsewhere.example>');
        (new InboundMessagesApiHandler($this->messaging, new TenantHostRepository($this->pdo), new DatabaseSharedStore($this->pdo)))->receive(
            new Request('POST', '/api/public/messages/inbound/email/bakery', ['X-Whity-Signature' => EmailChannel::sign($raw, $secret)], $raw),
            ['channel' => 'email', 'workspace' => 'bakery']
        );
        self::assertSame(1, $this->rows('messages'));
        self::assertSame(1, $this->rows('conversations'));
    }

    public function testAnAgentsReplyIsHeldAndCanBeCancelled(): void
    {
        $c = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $held = $this->messaging->reply(self::A, (int) $c['conversation_id'], self::STAFF_A, 'Drafted by the agent', true);

        self::assertTrue($held['by_agent']);
        self::assertSame('agent.reply', $held['source']);
        self::assertNotNull($held['send_after']);
        self::assertSame(MessagingService::AGENT_HOLD_SECONDS, $this->jobs[count($this->jobs) - 1][2]['delay']);
        self::assertSame('skipped', $this->messaging->deliver(self::A, (int) $held['id']), 'not before the hold ends');
        self::assertTrue($this->messaging->cancel(self::A, (int) $held['id']));
        self::assertFalse($this->messaging->cancel(self::A, (int) $held['id']));
        self::assertFalse($this->messaging->cancel(self::B, (int) $c['id']), 'another workspace cannot cancel it');
    }

    /** WHIT-2154: the person was told when it goes; it doesn't wait five minutes more. */
    public function testAnAgentsReplyThatWaitedAfterItsApprovalGoesNow(): void
    {
        $c = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $sent = \Whity\Core\Agent\HeldRun::during(fn (): array => $this->messaging->reply(self::A, (int) $c['conversation_id'], self::STAFF_A, 'Approved half an hour ago', true));

        self::assertTrue($sent['by_agent']);
        self::assertNull($sent['send_after']);
        self::assertSame(0, $this->jobs[count($this->jobs) - 1][2]['delay']);
    }

    /**
     * #2220. A held message picked up before its hold ends is queued again. The
     * job doing the picking up still holds the first key, so the new one must
     * carry a different key, or the queue drops it as a duplicate and the
     * message stays queued for ever.
     */
    public function testAHeldMessagePickedUpEarlyIsQueuedAgainUnderANewKey(): void
    {
        $c = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $held = $this->messaging->reply(self::A, (int) $c['conversation_id'], self::STAFF_A, 'Drafted by the agent', true);
        $first = $this->jobs[count($this->jobs) - 1];

        self::assertSame('skipped', $this->messaging->deliver(self::A, (int) $held['id']));

        $again = $this->jobs[count($this->jobs) - 1];
        self::assertNotSame($first, $again, 'nothing was queued again');
        self::assertSame(MessagingService::DELIVER_JOB, $again[0]);
        self::assertSame((int) $held['id'], $again[1]['message_id']);
        self::assertSame(1, $again[1]['attempt'], 'deferring is not a failed attempt');
        self::assertGreaterThan(0, $again[2]['delay']);
        self::assertNotSame($first[2]['idempotency_key'], $again[2]['idempotency_key']);
        self::assertStringStartsWith($first[2]['idempotency_key'] . ':', $again[2]['idempotency_key']);
    }

    public function testStaffApiIsBoundToTheCallersWorkspace(): void
    {
        $c = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $handler = new MessagesApiHandler($this->messaging, $this->settings);

        TenantContext::reset();
        TenantContext::setTenantId(self::B);
        $show = $handler->show($this->staffRequest(self::STAFF_B, 'GET', '/api/messages/conversations/1'), ['id' => (string) $c['conversation_id']]);
        self::assertSame(404, $show->getStatusCode());
        $list = json_decode($handler->list($this->staffRequest(self::STAFF_B, 'GET', '/api/messages/conversations'))->getBody(), true);
        self::assertSame([], $list['data']);

        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $assign = $handler->update(
            $this->staffRequest(self::STAFF_A, 'PATCH', '/x', ['assigned_profile_id' => self::STAFF_B]),
            ['id' => (string) $c['conversation_id']]
        );
        self::assertSame(422, $assign->getStatusCode(), 'only staff of this workspace');
        $assign = $handler->update(
            $this->staffRequest(self::STAFF_A, 'PATCH', '/x', ['assigned_profile_id' => self::STAFF_A, 'status' => 'pending']),
            ['id' => (string) $c['conversation_id']]
        );
        $data = json_decode($assign->getBody(), true)['data'];
        self::assertSame(['id' => self::STAFF_A, 'name' => 'Staff A'], $data['assignee']);
        self::assertSame('pending', $data['status']);

        $search = json_decode($handler->list($this->staffRequest(self::STAFF_A, 'GET', '/api/messages/conversations?q=X%40EXAMPLE'))->getBody(), true);
        self::assertCount(1, $search['data']);

        $note = $handler->note($this->staffRequest(self::STAFF_A, 'POST', '/x', ['body' => 'Called them']), ['id' => (string) $c['conversation_id']]);
        self::assertSame(201, $note->getStatusCode());
        $empty = $handler->reply($this->staffRequest(self::STAFF_A, 'POST', '/x', ['body' => '  ']), ['id' => (string) $c['conversation_id']]);
        self::assertSame(422, $empty->getStatusCode());

        $source = new MessagesInboxSource($this->messaging->conversations(), static fn (int $profileId, string $permission, int $tenantId): bool => $permission === 'messages:read');
        self::assertSame(0, $source->count(self::A, self::STAFF_A, true), 'pending is not open');
        $this->messaging->conversations()->setStatus(self::A, (int) $c['conversation_id'], 'open');
        self::assertSame((string) $c['conversation_id'], $source->listAfter(self::A, self::STAFF_A, true, null, 5)[0]->id);
        self::assertSame(0, $source->count(self::B, self::STAFF_A, true));

        // Still theirs, but they may not read messages any more.
        $without = new MessagesInboxSource($this->messaging->conversations(), static fn (): bool => false);
        self::assertSame([], $without->listAfter(self::A, self::STAFF_A, true, null, 5));
        self::assertSame(0, $without->count(self::A, self::STAFF_A, true));
    }

    public function testTheChatBoxCarriesTheWorkspacesOwnBrand(): void
    {
        // WHIT-1044 (card TplChatBox): the chat box wears the workspace's logo and colour, as booking pages do (WHIT-1014).
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $settings->setTenant(self::A, 'branding_main_color', '#b74c05');
        $settings->setTenant(self::A, 'support_email', 'owner@example.com');
        $chat = new PublicChatApiHandler(
            $this->pdo,
            $this->messaging,
            $this->settings,
            new TenantHostRepository($this->pdo),
            new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'),
            new BotCheck(new GlobalSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            'pepper',
            new BrandingService($settings),
        );
        $this->settings->save(self::A, true, null, null);

        $info = json_decode($chat->info(new Request('GET', '/api/public/chat/bakery', ['Host' => 'app.whity.test']), ['workspace' => 'bakery'])->getBody(), true);
        $brand = $info['data']['brand'];
        self::assertSame(['name', 'logo_wide_url', 'logo_square_url', 'main_color', 'theme', 'built_on_whity', 'country', 'arabic_months', 'theme_high'], array_keys($brand), 'only public brand fields');
        self::assertSame('Example Bakery', $brand['name']);
        self::assertSame('#b74c05', $brand['main_color']);
        self::assertStringNotContainsString('owner@example.com', (string) json_encode($info));
    }

    public function testWebChatWithoutAProviderButAllowedWithoutABotCheckLetsVisitorsSend(): void
    {
        // WHIT-1220: "allow without a bot check" and no provider made the chat ask for a
        // check that could never pass, so Send stayed off and every first message got 422.
        $global = new GlobalSettingsRepository($this->pdo);
        $global->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $chat = new PublicChatApiHandler(
            $this->pdo,
            $this->messaging,
            $this->settings,
            new TenantHostRepository($this->pdo),
            new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'),
            new BotCheck($global, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            'pepper',
        );
        $this->settings->save(self::A, true, null, null);
        $req = fn (string $method, array $body = []): Request => new Request(
            $method,
            '/api/public/chat/bakery/conversations',
            ['Host' => 'app.whity.test', ClientIp::HEADER => '203.0.113.20'],
            json_encode($body) ?: ''
        );
        $params = ['workspace' => 'bakery'];

        self::assertNull(json_decode($chat->info($req('GET'), $params)->getBody(), true)['data']['bot_check'], 'no provider, no check to show');
        $started = $chat->start($req('POST', ['message' => 'Are you open today?']), $params);
        self::assertSame(201, $started->getStatusCode(), (string) $started->getBody());
        self::assertSame(1, $this->rows('messages'));
    }

    /**
     * WHIT-1286 (#2203): a provider chosen with its secret or site key missing
     * can't check anyone, so no chat starts, rather than skipping the check.
     */
    public function testWebChatWithAHalfSetUpBotCheckStartsNoChat(): void
    {
        $global = new GlobalSettingsRepository($this->pdo);
        $global->set(BotCheck::SETTING_PROVIDER, 'turnstile');
        $global->set(BotCheck::SETTING_ALLOW_NONE, '1'); // only covers having no provider
        $chat = new PublicChatApiHandler(
            $this->pdo,
            $this->messaging,
            $this->settings,
            new TenantHostRepository($this->pdo),
            new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'),
            new BotCheck($global, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            'pepper',
        );
        $this->settings->save(self::A, true, null, null);
        $req = fn (string $method, array $body = []): Request => new Request(
            $method,
            '/api/public/chat/bakery/conversations',
            ['Host' => 'app.whity.test', ClientIp::HEADER => '203.0.113.21'],
            json_encode($body) ?: ''
        );
        $params = ['workspace' => 'bakery'];

        self::assertNull(json_decode($chat->info($req('GET'), $params)->getBody(), true)['data']['bot_check'], 'no empty site key');
        foreach ([[], ['bot_token' => 'anything']] as $extra) {
            $started = $chat->start($req('POST', ['message' => 'Are you open today?'] + $extra), $params);
            self::assertSame(503, $started->getStatusCode(), (string) $started->getBody());
        }
        $global->set(BotCheck::SETTING_SITE_KEY, '0x4AAA-site');
        self::assertSame(503, $chat->start($req('POST', ['message' => 'Still there?']), $params)->getStatusCode(), 'a site key but no secret');
        self::assertSame(0, $this->rows('messages'));
    }

    /**
     * WHIT-1298 (#2203, owner 2026-11-19): no provider and "allow without a
     * bot check" off: the box says chat isn't ready and no chat starts.
     */
    public function testWebChatWithNoBotCheckAndNotAllowedWithoutOneStartsNoChat(): void
    {
        $chat = new PublicChatApiHandler(
            $this->pdo,
            $this->messaging,
            $this->settings,
            new TenantHostRepository($this->pdo),
            new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'),
            new BotCheck(new GlobalSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            'pepper',
        );
        $this->settings->save(self::A, true, null, null);
        $req = fn (string $method, array $body = []): Request => new Request(
            $method,
            '/api/public/chat/bakery/conversations',
            ['Host' => 'app.whity.test', ClientIp::HEADER => '203.0.113.22'],
            json_encode($body) ?: ''
        );
        $params = ['workspace' => 'bakery'];

        $info = json_decode($chat->info($req('GET'), $params)->getBody(), true)['data'];
        self::assertFalse($info['bot_check_ready']);
        self::assertNull($info['bot_check']);
        $started = $chat->start($req('POST', ['message' => 'Are you open today?']), $params);
        self::assertSame(503, $started->getStatusCode(), (string) $started->getBody());
        self::assertSame(0, $this->rows('messages'));
    }

    public function testWebChatForVisitorsHidesNotesAndChecksTheToken(): void
    {
        $global = new GlobalSettingsRepository($this->pdo);
        // No provider here, so chat needs "allow without a bot check" (WHIT-1298).
        $global->set(BotCheck::SETTING_ALLOW_NONE, '1');
        $chat = new PublicChatApiHandler(
            $this->pdo,
            $this->messaging,
            $this->settings,
            new TenantHostRepository($this->pdo),
            new HostResolver(new TenantHostRepository($this->pdo), 'whity.test'),
            new BotCheck($global, new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'), new HttpFetcher()),
            new DatabaseSharedStore($this->pdo),
            'pepper',
        );
        $req = fn (string $method, array $body = [], ?string $token = null, string $ip = '203.0.113.9'): Request => new Request(
            $method,
            '/api/public/chat/bakery/messages',
            array_filter(['Host' => 'app.whity.test', ClientIp::HEADER => $ip, 'Authorization' => $token !== null ? 'Bearer ' . $token : null]),
            json_encode($body) ?: ''
        );
        $params = ['workspace' => 'bakery'];

        self::assertSame(404, $chat->info($req('GET'), $params)->getStatusCode(), 'off by default');
        $this->settings->save(self::A, true, 'Hello! How can we help?', null);
        self::assertSame('Hello! How can we help?', json_decode($chat->info($req('GET'), $params)->getBody(), true)['data']['greeting']);
        self::assertNull(json_decode($chat->info($req('GET'), $params)->getBody(), true)['data']['brand'], 'no branding service, no brand');

        $bot = $chat->start($req('POST', ['message' => 'buy now', 'website' => 'spam.example']), $params);
        self::assertSame(201, $bot->getStatusCode());
        self::assertSame(0, $this->rows('messages'), 'the honeypot writes nothing');

        // #2174: a bad email address is refused through the shared field validator,
        // with the sentence the chat page shows and the field's problem in both languages.
        $badEmail = $chat->start($req('POST', ['message' => 'Hi', 'email' => 'not-an-email']), $params);
        self::assertSame(422, $badEmail->getStatusCode());
        $refused = json_decode($badEmail->getBody(), true);
        self::assertSame('The email address is not valid.', $refused['error']);
        self::assertSame(['email' => 'invalid_email'], $refused['details']['field_codes']);
        self::assertSame('email_wrong', $refused['details']['code'] ?? null);
        $empty = $chat->start($req('POST', ['message' => ' ']), $params);
        self::assertSame([422, ['code' => 'message_empty']], [$empty->getStatusCode(), json_decode($empty->getBody(), true)['details'] ?? null]);
        self::assertNotSame('', $refused['details']['fields_ar']['email']);

        $started = $chat->start($req('POST', ['message' => 'Do you deliver?', 'name' => 'Visitor']), $params);
        self::assertSame(201, $started->getStatusCode());
        $token = json_decode($started->getBody(), true)['data']['token'];
        $conversationId = $this->scalar('SELECT conversation_id FROM webchat_visitors');

        $this->messaging->note(self::A, $conversationId, self::STAFF_A, 'Internal: check the van');
        $this->messaging->reply(self::A, $conversationId, self::STAFF_A, 'Yes, across Amman.');
        $this->messaging->reply(self::A, $conversationId, self::STAFF_A, 'Agent draft', true);

        $poll = json_decode($chat->poll($req('GET', [], $token), $params)->getBody(), true)['data'];
        self::assertSame(['Do you deliver?', 'Yes, across Amman.'], array_column($poll, 'body'), 'no note, nothing held');
        self::assertSame(['you', 'workspace'], array_column($poll, 'from'));

        self::assertSame(401, $chat->poll($req('GET', [], 'not-a-token'), $params)->getStatusCode());
        self::assertSame(201, $chat->send($req('POST', ['message' => 'Great'], $token), $params)->getStatusCode());
        self::assertSame(404, $chat->poll($req('GET', [], $token), ['workspace' => 'florist'])->getStatusCode(), 'chat is off there');

        for ($i = 0; $i < 4; $i++) {
            $chat->start($req('POST', ['message' => 'again ' . $i], null, '198.51.100.1'), $params);
        }
        self::assertSame(429, $chat->start($req('POST', ['message' => 'one more'], null, '198.51.100.1'), $params)->getStatusCode());
    }

    public function testAnEmailBelongsToACustomerOnlyOnceTheyConfirmedTheAddress(): void
    {
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at)
                          VALUES (" . self::CUSTOMER_A . ", 'someone@example.test', false, false, CURRENT_TIMESTAMP)");
        $owner = function (string $id): ?int {
            $filed = $this->messaging->ingest(self::A, 'email', new \Whity\Sdk\Messaging\InboundMessage('someone@example.test', null, 'Where is my order?', $id));
            self::assertNotNull($filed);
            $row = $this->messaging->conversations()->find(self::A, (int) $filed['conversation_id']);

            return isset($row['customer_profile_id']) ? (int) $row['customer_profile_id'] : null;
        };

        self::assertNull($owner('<m1@example.test>'), 'an address nobody confirmed names no customer');
        // WHIT-2051: an administrator typed it for them, in another workspace.
        $this->pdo->exec("UPDATE profile_emails SET verified = true, shown_by = NULL, vouched_by_tenant_id = " . self::B . " WHERE email = 'someone@example.test'");
        self::assertNull($owner('<m2@example.test>'), 'what another workspace typed is not theirs here');
        $this->pdo->exec("UPDATE profile_emails SET shown_by = 'code', vouched_by_tenant_id = NULL WHERE email = 'someone@example.test'");
        self::assertSame(self::CUSTOMER_A, $owner('<m3@example.test>'));
    }

    /** WHIT-2051: a customer copied on somebody's email answers in that thread; it stays the other person's. */
    public function testAReplyInSomebodyElsesThreadDoesNotTakeItOver(): void
    {
        $this->confirmed('copied@example.test');

        $thread = $this->file('email', 'walkin@example.test', '<w1@example.test>');
        self::assertSame($thread, $this->file('email', 'copied@example.test', '<c1@example.test>', '<w1@example.test>'), 'the answer is filed in the thread');
        self::assertNull($this->ownerOf($thread));
        self::assertSame($thread, $this->file('email', 'copied@example.test', '<c2@example.test>', '<c1@example.test>'));
        self::assertNull($this->ownerOf($thread), 'nor with their next one');

        // Shown as theirs, to the team and to the customer.
        $rows = $this->messaging->messages()->forConversation(self::A, $thread, null, 50);
        self::assertSame([null, 'copied@example.test', 'copied@example.test'], array_map(static fn (array $r): ?string => MessagesPresenter::message($r)['copied_from'], $rows));
        self::assertSame(['you', 'workspace', 'workspace'], array_map(static fn (array $r): string => MessagesPresenter::customerMessage($r)['from'], $rows));
        self::assertSame('copied@example.test', MessagesPresenter::customerMessage($rows[1])['author_name']);

        // The team's answer goes to the person the conversation is with.
        $answer = $this->messaging->reply(self::A, $thread, self::STAFF_A, 'It is ready.');
        $this->messaging->deliver(self::A, (int) $answer['id']);
        self::assertSame('walkin@example.test', $this->mail[count($this->mail) - 1]->to);

        // A new email of their own starts their own conversation.
        $own = $this->file('email', 'copied@example.test', '<n1@example.test>');
        self::assertNotSame($thread, $own);
        self::assertSame(self::CUSTOMER_A, $this->ownerOf($own));
    }

    /** WHIT-2051: what was remembered wrongly before is not used, whether or not the thread took their account too. */
    public function testAThreadRememberedWronglyBeforeIsNotUsedAgain(): void
    {
        $this->confirmed('copied@example.test');
        foreach (['NULL', (string) self::CUSTOMER_A] as $i => $ownerThen) {
            $thread = $this->file('email', "first{$i}@example.test", "<a{$i}@example.test>");
            $this->file('email', 'copied@example.test', "<b{$i}@example.test>", "<a{$i}@example.test>");
            // As the earlier version left it.
            $this->pdo->exec("UPDATE messages SET source = 'customer' WHERE conversation_id = {$thread}");
            $this->pdo->exec("UPDATE conversations SET contact_address = 'copied@example.test', customer_profile_id = {$ownerThen} WHERE id = {$thread}");
            $this->pdo->exec("DELETE FROM conversation_contacts WHERE address_key = 'copied@example.test'");
            $this->pdo->exec("INSERT INTO conversation_contacts (tenant_id, channel, address_key, conversation_id) VALUES (" . self::A . ", 'email', 'copied@example.test', {$thread})");
            $this->pdo->exec("UPDATE conversations SET subject = 'Cake' WHERE id = {$thread}");

            $filed = $this->messaging->ingest(self::A, 'email', new \Whity\Sdk\Messaging\InboundMessage('copied@example.test', null, 'About me', "<c{$i}@example.test>", subject: 'Cake'));
            self::assertNotNull($filed);
            self::assertNotSame($thread, (int) $filed['conversation_id'], 'a new email of theirs is their own');

            // The person it began with goes on in it, and is answered again.
            self::assertSame($thread, $this->file('email', "first{$i}@example.test", "<d{$i}@example.test>"));
            $answer = $this->messaging->reply(self::A, $thread, self::STAFF_A, 'It is ready.');
            $this->messaging->deliver(self::A, (int) $answer['id']);
            self::assertSame("first{$i}@example.test", $this->mail[count($this->mail) - 1]->to);
        }
    }

    /** WHIT-2051: a conversation somebody began alone becomes their account's once they confirm the address. */
    public function testAThreadOfTheirOwnBecomesTheirsOnceTheyConfirmTheAddress(): void
    {
        $own = $this->file('email', 'later@example.test', '<o1@example.test>');
        self::assertNull($this->ownerOf($own));
        $this->confirmed('later@example.test');
        self::assertSame($own, $this->file('email', 'later@example.test', '<o2@example.test>', '<o1@example.test>'));
        self::assertSame(self::CUSTOMER_A, $this->ownerOf($own));
    }

    /** WHIT-2051: a customer who has a conversation keeps it, whoever answers in it. */
    public function testAnOwnerIsNeverReplacedByAReply(): void
    {
        $this->pdo->exec("UPDATE profile_emails SET shown_by = 'code' WHERE profile_id = " . self::STAFF_B);
        $this->pdo->exec('UPDATE memberships SET tenant_id = ' . self::A . ", kind = 'customer' WHERE profile_id = " . self::STAFF_B);
        $this->confirmed('first@example.test');
        $thread = $this->file('email', 'first@example.test', '<f1@example.test>');
        self::assertSame(self::CUSTOMER_A, $this->ownerOf($thread));

        self::assertSame($thread, $this->file('email', 'staff-b@example.test', '<s1@example.test>', '<f1@example.test>'));
        self::assertSame(self::CUSTOMER_A, $this->ownerOf($thread));
    }

    /**
     * WHIT-2051: a phone number typed into a public form does not put its
     * owner's messages with the person who typed it, in either direction.
     */
    public function testATypedPhoneNumberDoesNotJoinTwoPeoplesMessages(): void
    {
        $channel = $this->phoneChannel();
        $this->confirmed('typed@example.test');
        $this->contact('typed@example.test', '+962790000001', null);
        $theirs = $this->file('email', 'typed@example.test', '<t1@example.test>');
        self::assertSame(self::CUSTOMER_A, $this->ownerOf($theirs));

        $phone = $this->file($channel, '+962790000001', 'wa-1');
        self::assertNotSame($theirs, $phone, 'the number\'s owner is somebody else');
        self::assertNull($this->ownerOf($phone));

        // And the other way round: the phone wrote first.
        $this->contact('second@example.test', '+962790000002', null);
        $first = $this->file($channel, '+962790000002', 'wa-2');
        $this->confirmed('second@example.test');
        self::assertNotSame($first, $this->file('email', 'second@example.test', '<t2@example.test>'));
        self::assertNull($this->ownerOf($first));
    }

    /** WHIT-2051: a contact a colleague entered is still one customer on every channel. */
    public function testAContactAColleagueEnteredIsOneCustomerOnEveryChannel(): void
    {
        $channel = $this->phoneChannel();
        $this->confirmed('regular@example.test');
        $this->contact('regular@example.test', '0790000003', self::STAFF_A);

        $phone = $this->file($channel, '+962790000003', 'wa-3');
        self::assertSame($phone, $this->file('email', 'regular@example.test', '<r1@example.test>'));
        self::assertSame(self::CUSTOMER_A, $this->ownerOf($phone));

        // Another country's number that ends the same is another person.
        $this->contact('abroad@example.test', '+966790000004', self::STAFF_A);
        $known = $this->file('email', 'abroad@example.test', '<b1@example.test>');
        self::assertNotSame($known, $this->file($channel, '+962790000004', 'wa-4'));
    }

    /** WHIT-2051: web chat has no address to match, so a visitor's chat is nobody's account. */
    public function testAVisitorsWebChatIsNobodysAccount(): void
    {
        $chat = $this->file('webchat', 'visitor:example', 'chat-1');
        self::assertNull($this->ownerOf($chat));
        self::assertSame($chat, $this->file('webchat', 'visitor:example', 'chat-2'));
        self::assertNull($this->ownerOf($chat));
    }

    private function confirmed(string $email): void
    {
        $this->pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, shown_by, created_at)
                          VALUES (" . self::CUSTOMER_A . ", '{$email}', true, false, 'code', CURRENT_TIMESTAMP)");
    }

    private function contact(string $email, string $mobile, ?int $enteredBy): void
    {
        (new \Whity\Core\Contacts\ContactRepository($this->pdo))->insert(self::A, ['name' => $email, 'email' => $email, 'mobile' => $mobile], $enteredBy);
    }

    private function file(string $channel, string $from, string $id, ?string $replyTo = null): int
    {
        $filed = $this->messaging->ingest(self::A, $channel, new \Whity\Sdk\Messaging\InboundMessage($from, null, 'Hello', $id, inReplyTo: $replyTo));
        self::assertNotNull($filed);

        return (int) $filed['conversation_id'];
    }

    private function ownerOf(int $conversationId): ?int
    {
        $owner = $this->messaging->conversations()->find(self::A, $conversationId)['customer_profile_id'] ?? null;

        return $owner === null ? null : (int) $owner;
    }

    public function testACustomerSeesOnlyTheirOwnConversations(): void
    {
        $this->settings->save(self::A, true, null, null);
        $me = new MeMessagesApiHandler($this->messaging);
        TenantContext::reset();
        TenantContext::setTenantId(self::A);

        $empty = $me->start($this->staffRequest(self::CUSTOMER_A, 'POST', '/api/me/messages', ['message' => '']), []);
        self::assertSame([422, 'message_empty'], [$empty->getStatusCode(), json_decode($empty->getBody(), true)['details']['code'] ?? null]);

        $started = $me->start($this->staffRequest(self::CUSTOMER_A, 'POST', '/api/me/messages', ['message' => 'Is my order ready?']), []);
        self::assertSame(201, $started->getStatusCode());
        $cid = json_decode($started->getBody(), true)['data']['conversation_id'];
        $conversation = $this->messaging->conversations()->find(self::A, $cid);
        self::assertSame(self::CUSTOMER_A, (int) ($conversation['customer_profile_id'] ?? 0));

        self::assertCount(1, json_decode($me->list($this->staffRequest(self::CUSTOMER_A, 'GET', '/api/me/messages'), [])->getBody(), true)['data']);
        self::assertSame(404, $me->show($this->staffRequest(self::STAFF_A, 'GET', '/x'), ['id' => (string) $cid])->getStatusCode(), 'not theirs');
    }

    public function testDeliveryNewsOnlyMovesForwardAndChannelsAreChecked(): void
    {
        $m = $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions());
        $this->messaging->deliver(self::A, (int) $m['id']);
        $external = (string) $this->mail[0]->messageId;

        $repo = $this->messaging->messages();
        self::assertSame(1, $repo->applyStatus(self::A, $external, 'read', null));
        self::assertSame(0, $repo->applyStatus(self::A, $external, 'delivered', null), 'read is not undone by a late delivered');
        self::assertSame(0, $repo->applyStatus(self::B, $external, 'failed', 'x'), 'another workspace');

        $this->expectException(MessagingException::class);
        $this->messaging->send(self::A, Recipient::address('x@example.test'), 'Hi', new SendOptions(channel: 'acme:whatsapp'));
    }

    /** @param array<string, mixed> $body */
    private function staffRequest(int $profileId, string $method, string $path, array $body = []): Request
    {
        $request = new Request($method, $path, ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId, 'display_name' => 'Caller'];

        return $request;
    }

    private function scalar(string $sql): int
    {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function rows(string $table, int $tenantId = self::A): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table} WHERE tenant_id = ?");
        $stmt->execute([$tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * WHIT-967: a plugin's customer message never goes to a channel that
     * cannot take it now. A WhatsApp-style channel needs a conversation the
     * customer started (their address) and, outside its window, a template;
     * otherwise email takes the message, so a refused send never drops it.
     */
    public function testCustomerMessagesUseWhatsAppOnlyWhenItCanReachThemAndFallBackToEmail(): void
    {
        $key = $this->phoneChannel();
        $host = new HostCustomerMessages(fn (): MessagingService => $this->messaging);
        $plugin = $this->createStub(PluginInterface::class);
        $plugin->method('getName')->willReturn('WhityPay');

        // No WhatsApp conversation: no address we know reaches them there.
        $first = $host->send($plugin, self::A, self::CUSTOMER_A, 'Your payment did not go through.', ['whatsapp', 'email'], 'Payment failed');
        self::assertSame('email', $first);

        // They wrote on WhatsApp two days ago: outside the window only a template may go.
        $conversation = $this->messaging->conversations()->create(self::A, $key, '+962790000000', 'Customer A', null, self::CUSTOMER_A);
        $this->pdo->exec("UPDATE conversations SET last_inbound_at = '" . gmdate('Y-m-d H:i:s', time() - 2 * 86400) . "' WHERE id = {$conversation}");
        self::assertSame('email', $host->send($plugin, self::A, self::CUSTOMER_A, 'Your payment did not go through.', ['whatsapp', 'email'], 'Payment failed'));

        // They wrote an hour ago: free text is allowed, in their conversation, marked as the plugin's.
        $this->pdo->exec("UPDATE conversations SET last_inbound_at = '" . gmdate('Y-m-d H:i:s', time() - 3600) . "' WHERE id = {$conversation}");
        self::assertSame($key, $host->send($plugin, self::A, self::CUSTOMER_A, 'Your payment did not go through.', ['whatsapp', 'email'], 'Payment failed'));
        $statement = $this->pdo->prepare('SELECT source FROM messages WHERE conversation_id = :c ORDER BY id DESC LIMIT 1');
        $statement->execute([':c' => $conversation]);
        $source = $statement->fetchColumn();
        self::assertSame('plugin.whitypay', $source);

        // Another workspace's person is never reached.
        self::assertNull($host->send($plugin, self::B, self::CUSTOMER_A, 'x', ['whatsapp', 'email']));
    }

    /** A WhatsApp-style channel; returns its key. */
    private function phoneChannel(): string
    {
        $this->messaging->channels()->register('Whity WhatsApp', [new class implements MessageChannel {
            public function key(): string
            {
                return 'whatsapp';
            }

            public function label(): array
            {
                return ['en' => 'WhatsApp', 'ar' => 'واتساب'];
            }

            public function isEnabled(int $tenantId): bool
            {
                return true;
            }

            public function capabilities(): ChannelCapabilities
            {
                return new ChannelCapabilities(requiresTemplate: true, freeformWindowSeconds: 86400);
            }

            public function send(OutboundMessage $message): SendOutcome
            {
                return SendOutcome::sent('wamid');
            }

            public function receive(int $tenantId, string $rawBody, array $headers): array
            {
                return [];
            }

            public function templates(int $tenantId): array
            {
                return [];
            }
        }]);
        return (string) array_values(array_filter($this->messaging->channels()->keys(), static fn (string $k): bool => str_ends_with($k, ':whatsapp')))[0];
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::A . ", 'Example Bakery', 'bakery'), (" . self::B . ", 'Example Florist', 'florist')");
        $role = $this->scalar("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        self::assertGreaterThan(0, $role);

        $people = [self::STAFF_A => 'Staff A', self::STAFF_B => 'Staff B', self::CUSTOMER_A => 'Customer A'];
        foreach ($people as $id => $name) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $email = strtolower(str_replace(' ', '-', $name)) . '@example.test';
            $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES ({$id}, '{$email}', true, true, CURRENT_TIMESTAMP)");
        }
        $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES
            (" . self::STAFF_A . ", " . self::A . ", {$role}, 'active', 'member', CURRENT_TIMESTAMP),
            (" . self::STAFF_B . ", " . self::B . ", {$role}, 'active', 'member', CURRENT_TIMESTAMP),
            (" . self::CUSTOMER_A . ", " . self::A . ", {$role}, 'active', 'customer', CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($pdo);
    }
}
