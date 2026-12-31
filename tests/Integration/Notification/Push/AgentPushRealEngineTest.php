<?php

declare(strict_types=1);

namespace Tests\Integration\Notification\Push;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Agent\AgentAssignmentRepository;
use Whity\Core\Agent\AgentProposalEvents;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Notification\AgentEmailNotifier;
use Whity\Core\Notification\AgentPushNotifier;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\Push\Base64Url;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Core\Notification\Push\VapidKeys;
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
 * An agent asks first and the person's device says so, end to end: the
 * proposal's event, the dispatcher's gate, the queue, the worker and a push
 * service that decrypts like the browser.
 */
final class AgentPushRealEngineTest extends TestCase
{
    private const TENANT = 1;

    private PDO $pdo;
    private FakePushService $service;
    private JobRunner $runner;
    private AgentProposalRepository $proposals;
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
        $agentId = (new AgentRepository($this->pdo))->create(self::TENANT, ['slug' => 'billing', 'name' => 'Billing assistant', 'name_ar' => 'مساعد الفواتير', 'role' => 'Sends reminders', 'tone' => 'plain', 'language' => 'auto'], $this->profileId);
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

        $hooks = new HookManager();
        $this->proposals = new AgentProposalRepository($this->pdo, new AgentProposalEvents($hooks));
        (new AgentPushNotifier(
            $dispatcher,
            $this->proposals,
            $push,
            null,
            static fn (string $tool): ?string => ['invoices.remind' => 'إرسال تذكير'][$tool] ?? null,
        ))->subscribe($hooks);

        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo, $transports);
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

    private function propose(string $summary, string $tool = 'invoices.remind'): int
    {
        $id = $this->proposals->create(self::TENANT, $this->principal, $this->profileId, $tool, [], [], [], $summary);
        for ($ran = 0; $this->runner->processNext('default'); $ran++) {
            self::assertLessThan(20, $ran, 'queue did not drain');
        }
        TenantContext::setTenantId(self::TENANT);

        return $id;
    }

    private function notices(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM notifications');

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
    }

    public function testTheRequestReachesTheDeviceAndOpensIt(): void
    {
        $browser = $this->device();
        $id = $this->propose('Send 12 payment reminders');

        self::assertCount(1, $browser->received);
        self::assertSame('Example Bakery · Billing assistant needs your approval', $browser->received[0]['title']);
        self::assertSame('Send 12 payment reminders', $browser->received[0]['body']);
        self::assertSame('/admin/approvals?proposal=' . $id, $browser->received[0]['url']);
    }

    public function testTheNextOneReplacesItAndSaysHowManyWait(): void
    {
        $browser = $this->device();
        $this->propose('First');
        $this->propose('Second');

        [$first, $second] = $browser->received;
        self::assertSame($first['tag'], $second['tag']);
        self::assertSame('Example Bakery · 2 requests need your approval', $second['title']);
        self::assertSame('Billing assistant: Second', $second['body']);
        self::assertSame('/admin/approvals', $second['url']);
    }

    public function testASignInRequestStandsAlone(): void
    {
        $browser = $this->device();
        $this->propose('First');
        $id = $this->propose('Let Billing assistant sign in', 'auth.sign_in');

        self::assertNotSame($browser->received[0]['tag'], $browser->received[1]['tag']);
        self::assertSame('/admin/approvals?proposal=' . $id, $browser->received[1]['url']);
    }

    public function testItIsSaidInArabic(): void
    {
        $this->settings->setTenant(self::TENANT, SettingsRegistry::LOCALE, 'ar');
        $browser = $this->device();
        $this->propose('Send 12 payment reminders');

        self::assertSame('rtl', $browser->received[0]['dir']);
        self::assertStringContainsString("طلب من \u{2068}مساعد الفواتير\u{2069} يحتاج موافقتك", $browser->received[0]['title']);
        self::assertSame('إرسال تذكير', $browser->received[0]['body']);
    }

    public function testThePersonTurnsTheKindOff(): void
    {
        $browser = $this->device();
        (new NotificationPreferenceRepository($this->pdo))->set(self::TENANT, $this->profileId, AgentEmailNotifier::TYPE_NEEDS_APPROVAL, 'push', false);
        $this->propose('Send 12 payment reminders');

        self::assertSame([], $browser->received);
    }

    public function testWithNoDeviceNothingIsWritten(): void
    {
        $this->propose('Send 12 payment reminders');

        self::assertSame(0, $this->notices());
    }
}
