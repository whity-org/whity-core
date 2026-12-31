<?php

declare(strict_types=1);

namespace Tests\Integration\Notification\Push;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentQuestionDraft;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Notification\AgentQuestionNotifier;
use Whity\Core\Notification\AgentQuestionsTogetherJob;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\Push\Base64Url;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Core\Notification\Push\VapidKeys;
use Whity\Core\Notification\QuietHours;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\QueueService;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;

/**
 * An assistant asks a question and the person's device says so (WHIT-2274), end
 * to end: once for half an hour, through the dispatcher's gate, the queue, the
 * worker and a push service that decrypts like the browser.
 */
final class AgentQuestionPushRealEngineTest extends TestCase
{
    private const TENANT = 1;

    private PDO $pdo;
    private FakePushService $service;
    private JobRunner $runner;
    private AgentQuestionRepository $questions;
    private AgentQuestionNotifier $notifier;
    private SettingsService $settings;
    private int $profileId;
    private string $principal;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery')");
        $this->pdo->exec(
            "INSERT INTO profiles (display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES ('Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->profileId = (int) $this->pdo->lastInsertId();
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (900, 'baker', '', 1, CURRENT_TIMESTAMP)");
        $this->pdo->exec(
            "INSERT INTO memberships (profile_id, tenant_id, role_id, is_primary, status, created_at)
             VALUES ({$this->profileId}, 1, 900, true, 'active', CURRENT_TIMESTAMP)"
        );
        $agentId = (new AgentRepository($this->pdo))->create(self::TENANT, ['slug' => 'site', 'name' => 'Website assistant', 'name_ar' => 'مساعد الموقع', 'role' => 'Looks after the site', 'tone' => 'plain', 'language' => 'auto'], $this->profileId);
        $this->principal = AgentAssignmentRepository::principalId((new AgentAssignmentRepository($this->pdo))->assign($agentId, $this->profileId, self::TENANT, []));

        $keys = new VapidKeys(new GlobalSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => 'push_test_key_0123456789abcdef0123456789'], 'v1'));
        $this->service = new FakePushService($keys->publicKey());
        $queue = new QueueService(new JobRepository($this->pdo));
        $push = new PushTransport(
            $this->pdo,
            new PushSubscriptionRepository($this->pdo),
            static fn (): VapidKeys => $keys,
            $this->service,
            new DatabaseSharedStore($this->pdo),
            $queue,
            'https://app.example.test',
        );
        $transports = CoreTransports::make();
        $transports->register($push);
        $this->settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $dispatcher = new NotificationDispatcher(new NotificationRepository($this->pdo), $transports, $queue, null, null, null, null, new EmailGate($this->settings, $this->pdo));

        $this->questions = new AgentQuestionRepository($this->pdo);
        $this->notifier = new AgentQuestionNotifier($dispatcher, $this->questions, new AgentProposalRepository($this->pdo), $push, new DatabaseSharedStore($this->pdo), $queue);

        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo, $transports);
        $registry->register(AgentQuestionsTogetherJob::NAME, new AgentQuestionsTogetherJob($this->notifier->together(...)), false);
        $this->runner = new JobRunner(new JobRepository($this->pdo), $registry);
        TenantContext::setTenantId(self::TENANT);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function device(): FakeBrowser
    {
        $browser = new FakeBrowser('https://fcm.googleapis.com/fcm/send/p1');
        (new PushSubscriptionRepository($this->pdo))->upsert(self::TENANT, $this->profileId, $browser->endpoint, $browser->p256dh(), Base64Url::encode($browser->auth), 'Chrome');
        $this->service->browsers[$browser->endpoint] = $browser;

        return $browser;
    }

    private function ask(string $question, bool $urgent = false, ?string $name = null): int
    {
        $id = $this->questions->ask(self::TENANT, $this->principal, $this->profileId, AgentQuestionDraft::from(
            ['question' => $question, 'options' => ['The cake counter', 'The bread shelf'], 'suggested' => 2, 'urgent' => $urgent],
            time(),
        ), \Whity\Core\Agent\AskerName::from($name));
        self::assertNotNull($id);
        $this->notifier->asked(self::TENANT, $this->profileId);
        $this->work();

        return $id;
    }

    private function work(): void
    {
        for ($ran = 0; $this->runner->processNext('default'); $ran++) {
            self::assertLessThan(20, $ran, 'queue did not drain');
        }
        TenantContext::setTenantId(self::TENANT);
    }

    /** The half hour passes: its counter runs out and the job that waited for it is due. */
    private function halfAnHourLater(): void
    {
        $this->pdo->exec("UPDATE shared_store SET expires_at = '2020-01-01 00:00:00' WHERE store_key LIKE 'agent-questions:%'");
        $this->pdo->exec("UPDATE jobs SET available_at = '2020-01-01 00:00:00' WHERE status = 'pending'");
        $this->work();
    }

    private function notices(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM notifications');

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    public function testTheFirstQuestionIsToldAtOnceAndOpensIt(): void
    {
        $browser = $this->device();
        $id = $this->ask('Which photo goes on the new menu page?');

        self::assertCount(1, $browser->received);
        self::assertSame('Example Bakery · Website assistant asks you', $browser->received[0]['title']);
        self::assertSame('Which photo goes on the new menu page?', $browser->received[0]['body']);
        self::assertSame('/admin/inbox?question=' . $id, $browser->received[0]['url']);
        self::assertSame(['title', 'body', 'url', 'tag', 'lang', 'dir'], array_keys($browser->received[0]), 'it only opens the app');
    }

    public function testWhatIsAskedInTheHalfHourAfterItIsToldTogether(): void
    {
        $browser = $this->device();
        $this->ask('One?');
        $urgent = $this->ask('Two?', true);
        $this->ask('Three?');
        self::assertCount(1, $browser->received, 'nothing rings again within the half hour');

        $this->halfAnHourLater();
        self::assertCount(2, $browser->received);
        self::assertSame('Example Bakery · 3 questions wait for you', $browser->received[1]['title']);
        self::assertSame('Website assistant: Two?', $browser->received[1]['body']);
        self::assertSame('/admin/inbox?question=' . $urgent, $browser->received[1]['url']);
        self::assertSame($browser->received[0]['tag'], $browser->received[1]['tag'], 'the newer one takes the place of the older one');

        $this->halfAnHourLater();
        self::assertCount(2, $browser->received, 'each question is told once');
    }

    /** Many assistants on one connection still ring once, and once more for the rest (WHIT-2282). */
    public function testFiftyQuestionsAreTwoNotifications(): void
    {
        $browser = $this->device();
        for ($i = 0; $i < 50; $i++) {
            $this->ask("Question {$i}?", $i === 7, 'Desk ' . intdiv($i, 3));
        }
        self::assertCount(1, $browser->received);
        self::assertStringEndsWith("Website assistant (“\u{2068}Desk 0\u{2069}”) asks you", $browser->received[0]['title']);

        $this->halfAnHourLater();
        self::assertCount(2, $browser->received);
        self::assertStringEndsWith('50 questions wait for you', $browser->received[1]['title']);
        self::assertStringEndsWith('Question 7?', $browser->received[1]['body'], 'the urgent one is named');
    }

    public function testWhatWasAnsweredMeanwhileIsNotTold(): void
    {
        $browser = $this->device();
        $this->ask('One?');
        $second = $this->ask('Two?');
        $this->questions->answer(self::TENANT, $this->profileId, $second, 0, null);

        $this->halfAnHourLater();
        self::assertCount(1, $browser->received);
    }

    public function testItIsSaidInArabic(): void
    {
        $this->settings->setTenant(self::TENANT, SettingsRegistry::LOCALE, 'ar');
        $browser = $this->device();
        $this->ask('أي صورة نضع في صفحة القائمة الجديدة؟');
        $this->ask('متى ننشر الصفحة؟');
        $this->halfAnHourLater();

        self::assertSame('rtl', $browser->received[0]['dir']);
        self::assertStringEndsWith("سؤال من \u{2068}مساعد الموقع\u{2069}", $browser->received[0]['title']);
        self::assertStringEndsWith('سؤالان بانتظارك', $browser->received[1]['title']);
    }

    public function testNothingRingsInQuietHours(): void
    {
        $browser = $this->device();
        (new QuietHours($this->pdo))->save($this->profileId, ['on' => true, 'from' => '00:00', 'to' => '23:59', 'days_off' => [0, 1, 2, 3, 4, 5, 6], 'time_zone' => 'Asia/Amman']);
        $this->ask('One?');

        self::assertSame([], $browser->received);
        self::assertCount(1, $this->questions->waitingFor(self::TENANT, $this->profileId), 'it waits in the Inbox all the same');
    }

    public function testThePersonTurnsTheKindOffAlone(): void
    {
        $browser = $this->device();
        (new NotificationPreferenceRepository($this->pdo))->set(self::TENANT, $this->profileId, AgentQuestionNotifier::TYPE, 'push', false);
        $this->ask('One?');

        self::assertSame([], $browser->received);
    }

    public function testWithNoDeviceNothingIsWritten(): void
    {
        $this->ask('One?');

        self::assertSame(0, $this->notices());
    }
}
