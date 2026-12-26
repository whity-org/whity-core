<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PublicContactApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Mail\OutgoingEmail;
use Whity\Core\Mail\ThreadedMailer;
use Whity\Core\Messaging\CoreMessaging;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Messaging\MessagingService;
use Whity\Core\Messaging\NewMessageNotice;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Messaging\InboundMessage;

/**
 * The team hears about a customer's message (WHIT-2072), from filing it to the
 * queue, the worker and the dispatcher, on the real schema; and the website
 * form's safe repeat.
 */
final class NewMessageNoticeRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    private const READER = 10;
    private const READER_TOO = 11;
    private const NO_READER = 12;
    private const CUSTOMER = 13;
    private const READER_B = 14;
    private const SECRET = 'My cake order number is 4417';

    private PDO $pdo;
    private MessagingService $messaging;
    private JobRunner $runner;
    private bool $queueDown = false;

    protected function setUp(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $queue = new QueueService(new JobRepository($this->pdo));
        $mailer = new class () implements ThreadedMailer {
            public function sendThreaded(OutgoingEmail $email): void
            {
            }
        };
        $this->messaging = CoreMessaging::build(
            $this->pdo,
            new MessageChannelRegistry(),
            $mailer,
            new EncryptedSecretStore(['v1' => str_repeat('k', 32)], 'v1'),
            fn (string $name, array $payload, array $opts): ?int => $this->queueDown
                ? throw new \RuntimeException('the queue is down')
                : $queue->dispatch($name, $payload, $opts),
        );
        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo, CoreTransports::make());
        $this->runner = new JobRunner(new JobRepository($this->pdo), $registry);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        RoleChecker::clearCache();
    }

    public function testEveryoneWhoMayReadMessagesIsToldInTheInboxAndByEmailAndNobodyElse(): void
    {
        $conversation = $this->write('ana@example.test');

        self::assertSame([self::READER, self::READER_TOO], $this->told());
        self::assertSame([self::READER, self::READER_TOO], $this->emailed());
        $stmt = $this->pdo->prepare('SELECT subject, body, data FROM notifications WHERE type = :t LIMIT 1');
        $stmt->execute([':t' => NewMessageNotice::TYPE]);
        $row = (array) $stmt->fetch(PDO::FETCH_ASSOC);
        $data = json_decode((string) $row['data'], true);
        self::assertSame('/chat?c=' . $conversation . '&k=customer', $data['url']);
        self::assertNotSame('', $data['subjectAr']);
        self::assertNotSame('', $data['bodyAr']);
        $all = implode(' ', array_map('strval', $row));
        self::assertStringNotContainsString('4417', $all, 'never what the customer wrote');
        self::assertStringNotContainsString('ana@example.test', $all, 'never who wrote');
    }

    public function testAConversationSomebodyHasTellsOnlyThem(): void
    {
        $conversation = $this->write('ana@example.test', null, false);
        $this->messaging->conversations()->assign(self::A, $conversation, self::READER_TOO);
        $this->drain();

        self::assertSame([self::READER_TOO], $this->told());
    }

    public function testSomebodyWhoMayNoLongerReadItIsNotTheOnlyOneTold(): void
    {
        $conversation = $this->write('ana@example.test', null, false);
        $this->messaging->conversations()->assign(self::A, $conversation, self::NO_READER);
        $this->drain();

        self::assertSame([self::READER, self::READER_TOO], $this->told());
    }

    public function testAChatGoingBackAndForthIsOneNoticeUntilItHasBeenQuiet(): void
    {
        $this->write('ana@example.test');
        $this->write('ana@example.test');
        self::assertCount(2, $this->told(), 'one each');

        $this->pdo->exec("UPDATE messages SET created_at = '2026-01-01 08:00:00'");
        $this->write('ana@example.test');

        self::assertCount(4, $this->told(), 'after a quiet time it is news again');
    }

    public function testAPersonsChoicesAreKept(): void
    {
        (new NotificationPreferenceRepository($this->pdo))->set(self::A, self::READER, NewMessageNotice::TYPE, 'email', false);
        $this->write('ana@example.test');

        self::assertSame([self::READER, self::READER_TOO], $this->told());
        self::assertSame([self::READER_TOO], $this->emailed());
    }

    public function testAFloodStopsAndSaysSoOnce(): void
    {
        for ($i = 0; $i < NewMessageNotice::PER_HOUR + 5; $i++) {
            $this->write("junk{$i}@example.test");
        }

        self::assertCount((NewMessageNotice::PER_HOUR + 1) * 2, $this->told());
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM notifications WHERE type = :t AND subject = 'Several customers wrote to you'");
        $stmt->execute([':t' => NewMessageNotice::TYPE]);
        self::assertSame(2, (int) $stmt->fetchColumn());
        self::assertSame(NewMessageNotice::PER_HOUR + 5, $this->messageCount(), 'every message is still filed');
    }

    public function testAQueueThatIsDownNeverLosesTheMessage(): void
    {
        $this->queueDown = true;
        $filed = $this->messaging->ingest(self::A, 'webchat', new InboundMessage('visitor:1', null, 'Hello'));

        self::assertNotNull($filed);
        self::assertSame(1, $this->messageCount());
    }

    // ── the website form ────────────────────────────────────────────────────

    public function testTheSameRequestSentAgainIsStoredOnceAndToldOnce(): void
    {
        $handler = $this->form();
        $codes = [];
        for ($i = 0; $i < 8; $i++) {
            $codes[] = $handler->send($this->request(['request_id' => '0b8f7c1e-1111-4222-8333-944455556666']))->getStatusCode();
        }
        $this->drain();

        self::assertSame(array_fill(0, 8, 201), $codes, 'a repeat is answered like the first and uses no allowance');
        self::assertSame(1, $this->messageCount());
        self::assertCount(2, $this->told());
        self::assertSame(201, $handler->send($this->request(['request_id' => '0b8f7c1e-1111-4222-8333-000000000000']))->getStatusCode());
        self::assertSame(2, $this->messageCount(), 'another press is another request');
    }

    public function testARepeatIsAnsweredEvenWhenTheLimitIsReached(): void
    {
        $handler = $this->form();
        $id = ['request_id' => '0b8f7c1e-1111-4222-8333-944455556666'];
        $handler->send($this->request($id));
        for ($i = 0; $i < 4; $i++) {
            $handler->send($this->request([]));
        }

        self::assertSame(429, $handler->send($this->request([]))->getStatusCode());
        self::assertSame(201, $handler->send($this->request($id))->getStatusCode());
        self::assertSame(5, $this->messageCount());
    }

    public function testABadRequestIdIsIgnored(): void
    {
        foreach (['short', str_repeat('a', 65), "0b8f7c1e-1111-4222\n8333", ['x'], 5] as $bad) {
            self::assertSame(201, $this->form()->send($this->request(['request_id' => $bad]))->getStatusCode());
        }
        self::assertSame(5, $this->messageCount());
    }

    public function testARequestThatCouldNotBeTakenUsesNoAllowance(): void
    {
        $handler = $this->form('');
        for ($i = 0; $i < 7; $i++) {
            self::assertSame(503, $handler->send($this->request([]))->getStatusCode());
        }
    }

    public function testAPhoneNumberInArabicDigitsIsTheSameNumber(): void
    {
        self::assertSame(201, $this->form()->send($this->request(['contact' => '+٩٦٢ ٧٩ ٠٠٠ ٠٠٠٠']))->getStatusCode());

        $stmt = $this->pdo->prepare('SELECT body_text FROM messages');
        $stmt->execute();
        self::assertStringContainsString('+962 79 000 0000', (string) $stmt->fetchColumn());
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    /** @return int the conversation */
    private function write(string $from, ?string $externalId = null, bool $drain = true): int
    {
        $filed = $this->messaging->ingest(self::A, 'email', new InboundMessage($from, 'Ana', self::SECRET, $externalId));
        self::assertNotNull($filed);
        if ($drain) {
            $this->drain();
        }

        return (int) $filed['conversation_id'];
    }

    private function drain(): void
    {
        $ran = 0;
        while ($this->runner->processNext('default')) {
            self::assertLessThan(200, ++$ran, 'the queue did not drain');
        }
    }

    /** @return list<int> */
    private function told(): array
    {
        $stmt = $this->pdo->prepare('SELECT recipient_profile_id FROM notifications WHERE tenant_id = :tid AND type = :t ORDER BY recipient_profile_id');
        $stmt->execute([':tid' => self::A, ':t' => NewMessageNotice::TYPE]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<int> */
    private function emailed(): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT n.recipient_profile_id FROM notification_deliveries d JOIN notifications n ON n.id = d.notification_id
              WHERE n.tenant_id = :tid AND n.type = :t AND d.channel = 'email' ORDER BY n.recipient_profile_id"
        );
        $stmt->execute([':tid' => self::A, ':t' => NewMessageNotice::TYPE]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    private function messageCount(): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM messages WHERE kind = 'inbound'");
        $stmt->execute();

        return (int) $stmt->fetchColumn();
    }

    private function form(string $workspace = 'bakery'): PublicContactApiHandler
    {
        $globals = new GlobalSettingsRepository($this->pdo);
        $globals->set(SettingsRegistry::WEBSITE_CONTACT_WORKSPACE, $workspace);

        return new PublicContactApiHandler($this->messaging, new TenantHostRepository($this->pdo), $globals, new ArraySharedStore(), static fn (): ?int => null);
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

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Florist', 'florist')");
        $pdo->exec("INSERT INTO roles (id, name, tenant_id, created_at) VALUES (901, 'front desk', 1, CURRENT_TIMESTAMP), (902, 'kitchen', 1, CURRENT_TIMESTAMP), (903, 'front desk', 2, CURRENT_TIMESTAMP)");
        $pdo->exec("INSERT INTO role_permissions (role_id, permission_id) SELECT r.id, p.id FROM roles r, permissions p WHERE r.id IN (901, 903) AND p.name = 'messages:read'");
        $people = [self::READER => [self::A, 901, 'member'], self::READER_TOO => [self::A, 901, 'member'], self::NO_READER => [self::A, 902, 'member'],
            self::CUSTOMER => [self::A, 902, 'customer'], self::READER_B => [self::B, 903, 'member']];
        foreach ($people as $id => [$tenant, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, 'Person {$id}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary, created_at) VALUES ({$id}, 'p{$id}@example.test', true, true, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($pdo);
    }
}
