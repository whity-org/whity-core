<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Integration\Notification\Push\FakeBrowser;
use Tests\Integration\Notification\Push\FakePushService;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatPersonal;
use Whity\Core\Chat\ChatPushNotifier;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Notification\CoreTransports;
use Whity\Core\Notification\NotificationDispatcher;
use Whity\Core\Notification\NotificationPreferenceRepository;
use Whity\Core\Notification\NotificationRepository;
use Whity\Core\Notification\Push\Base64Url;
use Whity\Core\Notification\Push\PushBranding;
use Whity\Core\Notification\Push\PushDigestJob;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Core\Notification\Push\VapidKeys;
use Whity\Core\Notification\QuietHours;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\QueueService;
use Whity\Core\Request;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Notification\NotificationMessage;

/**
 * Team chat lines as web push, end to end on a real database (WHIT-1077): a
 * post, the dispatcher's gate, the queue, the worker, encryption, and a push
 * service that decrypts like the browser. The author and people looking at
 * the chat get none; a chat's pushes share one tag and count what's unread;
 * mentions are their own kind; the rate limit holds a burst to a digest.
 */
final class ChatPushRealEngineTest extends TestCase
{
    private const KEY = 'push_test_key_0123456789abcdef0123456789';
    private const A = 1;
    private const AMRO = 10;
    private const AHMAD = 11;
    private const EMAD = 12;

    private PDO $pdo;
    private ChatApiHandler $handler;
    private FakePushService $service;
    private JobRunner $runner;
    private PushTransport $transport;
    private int $now = 1_800_000_000;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();

        $keys = new VapidKeys(new GlobalSettingsRepository($this->pdo), new EncryptedSecretStore(['v1' => self::KEY], 'v1'));
        $this->service = new FakePushService($keys->publicKey());
        $queue = new QueueService(new JobRepository($this->pdo));
        $store = new DatabaseSharedStore($this->pdo);
        $clock = fn (): int => $this->now;
        $this->transport = new PushTransport(
            $this->pdo,
            new PushSubscriptionRepository($this->pdo),
            static fn (): VapidKeys => $keys,
            $this->service,
            $store,
            $queue,
            'https://app.example.test',
            null,
            PushBranding::fromPdo($this->pdo),
            $clock,
        );
        $transports = CoreTransports::make();
        $transports->register($this->transport);
        $gate = new EmailGate(new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo)), $this->pdo);
        $dispatcher = new NotificationDispatcher(new NotificationRepository($this->pdo), $transports, $queue, null, null, null, null, $gate);

        $chats = new ChatRepository($this->pdo);
        $personal = new ChatPersonal($this->pdo, new AwayService($this->pdo), $clock);
        $notifier = new ChatPushNotifier($dispatcher, $chats, new PushSubscriptionRepository($this->pdo), $store, null, $clock, $personal);
        $service = new ChatService($chats, $notifier);
        $this->handler = new ChatApiHandler($service, new ChatInbox($this->pdo, $service), null, null, null, null, null, null, null, null, null, $personal);

        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo, $transports);
        $this->runner = new JobRunner(new JobRepository($this->pdo), $registry);
        TenantContext::setTenantId(self::A);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    private function device(int $profileId): FakeBrowser
    {
        $browser = new FakeBrowser('https://fcm.googleapis.com/fcm/send/p' . $profileId);
        (new PushSubscriptionRepository($this->pdo))->upsert(self::A, $profileId, $browser->endpoint, $browser->p256dh(), Base64Url::encode($browser->auth), 'Chrome');
        $this->service->browsers[$browser->endpoint] = $browser;

        return $browser;
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, array $body = []): Request
    {
        $request = new Request($body === [] ? 'GET' : 'POST', '/x', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function group(): int
    {
        $response = $this->handler->create($this->as(self::AMRO, ['type' => 'group', 'title' => 'Ramadan boxes', 'people' => [self::AHMAD, self::EMAD]]));
        self::assertSame(201, $response->getStatusCode(), $response->getBody());

        return (int) json_decode($response->getBody(), true)['data']['id'];
    }

    /** @param list<array{type: string, id: int}> $mentions */
    private function say(int $profileId, int $chatId, string $text, array $mentions = []): void
    {
        $response = $this->handler->post($this->as($profileId, ['body' => $text, 'mentions' => $mentions]), ['id' => (string) $chatId]);
        self::assertSame(201, $response->getStatusCode(), $response->getBody());
    }

    private function focus(int $profileId, int $chatId, bool $focused): void
    {
        $response = $this->handler->focus($this->as($profileId, ['focused' => $focused]), ['id' => (string) $chatId]);
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
    }

    private function drain(): void
    {
        $ran = 0;
        while ($this->runner->processNext('default')) {
            if (++$ran > 50) {
                self::fail('queue did not drain');
            }
        }
        // The runner restores the origin workspace per job and clears it after.
        TenantContext::setTenantId(self::A);
    }

    public function testALineReachesTheOthersWithADeviceButNotItsAuthor(): void
    {
        $chat = $this->group();
        $amro = $this->device(self::AMRO);
        $ahmad = $this->device(self::AHMAD);
        $this->say(self::AMRO, $chat, "How many gift boxes\nfor the first week?");
        $this->drain();

        self::assertSame([], $amro->received, 'never to the author');
        self::assertCount(1, $ahmad->received);
        $push = $ahmad->received[0];
        self::assertSame('Example Bakery · New message in #Ramadan boxes', $push['title']);
        self::assertSame('Amro Saleh: How many gift boxes for the first week?', $push['body']);
        self::assertSame('/chat?c=' . $chat, $push['url']);
        self::assertSame('chat' . $chat, $push['tag']);
        self::assertSame('/push-icon/badge?l=E', $push['badge'], 'the workspace\'s badge');
        self::assertSame(0, (int) $this->scalar("SELECT COUNT(*) FROM notification_deliveries WHERE channel = 'in_app'"), 'push only');
    }

    /** Still on the chat's list, with a phone that is on: a line there is for the workspace's people. */
    public function testALineDoesNotReachSomebodyWhoIsNoLongerInTheWorkspace(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        $emad = $this->device(self::EMAD);
        $this->pdo->exec('DELETE FROM memberships WHERE tenant_id = 1 AND profile_id = ' . self::AHMAD);
        $this->say(self::AMRO, $chat, 'For us only');
        $this->drain();

        self::assertCount(1, $emad->received);
        self::assertSame([], $ahmad->received);
    }

    public function testMoreLinesReplaceThePushAndCountTheUnread(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        foreach (['One', 'Two', 'Three'] as $text) {
            $this->say(self::AMRO, $chat, $text);
        }
        $this->drain();

        $last = end($ahmad->received);
        self::assertIsArray($last);
        self::assertSame('Example Bakery · 3 new messages in #Ramadan boxes', $last['title']);
        self::assertSame('Amro Saleh: Three', $last['body']);
        self::assertSame(['chat' . $chat], array_values(array_unique(array_column($ahmad->received, 'tag'))), 'one tag: each replaces the last');
    }

    public function testNoPushWhileThePersonIsLookingAtTheChat(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        $this->focus(self::AHMAD, $chat, true);
        $this->say(self::AMRO, $chat, 'Are you there?');
        $this->drain();
        self::assertSame([], $ahmad->received);

        // Window blurred: pushes start at once.
        $this->focus(self::AHMAD, $chat, false);
        $this->say(self::AMRO, $chat, 'Still there?');
        $this->drain();
        self::assertCount(1, $ahmad->received);
    }

    public function testLookingEndsWhenTheBeatsStop(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        $this->focus(self::AHMAD, $chat, true);
        $this->now += ChatPushNotifier::HEARTBEAT * 2;
        $this->say(self::AMRO, $chat, 'Hello?');
        $this->drain();

        self::assertCount(1, $ahmad->received, 'two missed beats: no longer looking');
    }

    public function testLookingAtAnotherChatStillGetsThisOne(): void
    {
        $chat = $this->group();
        $other = (int) json_decode($this->handler->create($this->as(self::AHMAD, ['type' => 'group', 'title' => 'Stock', 'people' => [self::AMRO]]))->getBody(), true)['data']['id'];
        $ahmad = $this->device(self::AHMAD);
        $this->focus(self::AHMAD, $other, true);
        $this->say(self::AMRO, $chat, 'Over here');
        $this->drain();

        self::assertCount(1, $ahmad->received);
    }

    public function testAMentionIsItsOwnKindAndSaysSo(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        (new NotificationPreferenceRepository($this->pdo))->set(self::A, self::AHMAD, ChatPushNotifier::TYPE_MESSAGE, 'push', false);

        $this->say(self::AMRO, $chat, 'Not for you');
        $this->say(self::AMRO, $chat, 'Ahmad, can you count them?', [['type' => 'person', 'id' => self::AHMAD]]);
        $this->drain();

        self::assertCount(1, $ahmad->received, 'chat messages off, mentions still on');
        self::assertSame('Example Bakery · Amro Saleh mentioned you in #Ramadan boxes', $ahmad->received[0]['title']);
    }

    public function testAMentionReachesTheInboxEvenWithoutADevice(): void
    {
        $chat = $this->group();
        // Emad has no device; Ahmad has one.
        $ahmad = $this->device(self::AHMAD);

        $this->say(self::AMRO, $chat, 'Please check', [['type' => 'person', 'id' => self::EMAD], ['type' => 'person', 'id' => self::AHMAD]]);
        $this->drain();

        // N4: both get a chat.mention notice for the Inbox's Mentions tab.
        $told = $this->pdo->query("SELECT recipient_profile_id FROM notifications WHERE type = 'chat.mention' ORDER BY recipient_profile_id");
        self::assertNotFalse($told);
        self::assertEqualsCanonicalizing([self::AHMAD, self::EMAD], array_map('intval', $told->fetchAll(\PDO::FETCH_COLUMN)));
        // Ahmad's device still gets the push.
        self::assertCount(1, $ahmad->received);
    }

    public function testAPlainLineMakesNoInboxNotice(): void
    {
        $chat = $this->group();
        $this->device(self::AHMAD);

        $this->say(self::AMRO, $chat, 'Morning');
        $this->drain();

        $rows = $this->pdo->query("SELECT COUNT(*) FROM notifications WHERE type = 'chat.message' AND id IN (SELECT notification_id FROM notification_deliveries WHERE channel = 'in_app')");
        self::assertNotFalse($rows);
        self::assertSame(0, (int) $rows->fetchColumn(), 'chat lines live in Chat, not the Inbox');
    }

    public function testADirectChatIsNamedForThePersonAndInTheirLanguage(): void
    {
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = " . self::AHMAD);
        $response = $this->handler->create($this->as(self::AMRO, ['type' => 'direct', 'profile_id' => self::AHMAD]));
        $chat = (int) json_decode($response->getBody(), true)['data']['id'];
        $ahmad = $this->device(self::AHMAD);
        $this->say(self::AMRO, $chat, 'السلام عليكم');
        $this->drain();

        $push = $ahmad->received[0];
        self::assertSame('Example Bakery · رسالة جديدة من Amro Saleh', $push['title']);
        self::assertSame('السلام عليكم', $push['body']);
        self::assertSame('rtl', $push['dir']);
    }

    public function testABurstIsHeldToTheDigest(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        for ($i = 1; $i <= PushTransport::PER_MINUTE + 2; $i++) {
            $this->say(self::AMRO, $chat, 'Line ' . $i);
        }
        $this->drain();

        self::assertCount(PushTransport::PER_MINUTE, $ahmad->received);
        $payload = $this->scalar("SELECT payload FROM jobs WHERE name = '" . PushDigestJob::NAME . "'");
        self::assertIsString($payload);
        (new PushDigestJob(fn (): PushTransport => $this->transport))->handle(json_decode($payload, true));
        $last = end($ahmad->received);
        self::assertIsArray($last);
        self::assertSame('Example Bakery · 2 more things are waiting for you', $last['title']);
    }

    // ── Levels, keywords, quiet hours and status (WHIT-1499) ─────────────────

    /**
     * @param array<string, mixed>  $body
     * @param array<string, string> $params
     */
    private function call(string $method, string $action, int $profileId, array $body, array $params = [], int $status = 200): mixed
    {
        $request = new Request($method, '/x', ['Content-Type' => 'application/json'], (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];
        $response = $this->handler->{$action}($request, $params);
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'] ?? null;
    }

    private function mentionsFor(int $profileId): int
    {
        return (int) $this->scalar("SELECT COUNT(*) FROM notifications WHERE type = 'chat.mention' AND recipient_profile_id = " . $profileId);
    }

    public function testEachChatHasItsOwnLevel(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        $mention = [['type' => 'person', 'id' => self::AHMAD]];

        $this->call('PUT', 'notify', self::AHMAD, ['level' => 'mentions'], ['id' => (string) $chat]);
        $this->say(self::AMRO, $chat, 'Morning all');
        $this->say(self::AMRO, $chat, 'Ahmad, look', $mention);
        $this->drain();
        self::assertCount(1, $ahmad->received, 'only the mention');

        $this->call('PUT', 'notify', self::AHMAD, ['level' => 'nothing'], ['id' => (string) $chat]);
        $this->say(self::AMRO, $chat, 'Ahmad, look again', $mention);
        $this->drain();
        self::assertCount(1, $ahmad->received, 'no push at all');
        self::assertSame(2, $this->mentionsFor(self::AHMAD), 'the Inbox still has it');
        $row = $this->call('GET', 'inbox', self::AHMAD, [])[0];
        self::assertSame(['nothing', true], [$row['notify'], $row['muted']]);

        $this->call('PUT', 'notify', self::AHMAD, ['level' => 'all'], ['id' => (string) $chat]);
        $this->say(self::AMRO, $chat, 'Evening all');
        $this->drain();
        self::assertCount(2, $ahmad->received);

        // The older Mute is Mentions, and Unmute is All messages.
        $this->call('POST', 'mute', self::AHMAD, ['muted' => true], ['id' => (string) $chat]);
        self::assertSame('mentions', $this->call('GET', 'inbox', self::AHMAD, [])[0]['notify']);
        $this->call('POST', 'mute', self::AHMAD, ['muted' => false], ['id' => (string) $chat]);
        self::assertSame('all', $this->call('GET', 'inbox', self::AHMAD, [])[0]['notify']);

        $this->call('PUT', 'notify', self::AHMAD, ['level' => 'loud'], ['id' => (string) $chat], 422);
        $this->call('PUT', 'notify', 13, ['level' => 'all'], ['id' => (string) $chat], 404);
    }

    public function testAKeywordNotifiesLikeAMention(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        $this->call('PUT', 'notify', self::AHMAD, ['level' => 'mentions'], ['id' => (string) $chat]);
        $kept = $this->call('PUT', 'keywords', self::AHMAD, ['keywords' => [' oven ', 'Oven', 'طحين', '', 7]]);
        self::assertSame(['oven', 'طحين'], $kept['keywords'], 'one of each, without the empty ones');
        self::assertSame($kept, $this->call('GET', 'keywords', self::AHMAD, []));

        foreach (['The ovens are cold', 'نطحين', 'Nothing here'] as $text) {
            $this->say(self::AMRO, $chat, $text);
        }
        $this->drain();
        self::assertSame([], $ahmad->received, 'whole words only');

        $this->say(self::AMRO, $chat, 'OVEN 2 is fixed');
        $this->say(self::AMRO, $chat, 'وصل السكر والطَّحين اليوم');
        $this->drain();
        self::assertSame(
            ['Example Bakery · Amro Saleh wrote “oven” in #Ramadan boxes', 'Example Bakery · Amro Saleh wrote “طحين” in #Ramadan boxes'],
            array_column($ahmad->received, 'title'),
        );
        self::assertSame(2, $this->mentionsFor(self::AHMAD));

        // Not their own messages, and not a chat they are not in.
        $this->say(self::AHMAD, $chat, 'Which oven?');
        $this->call('PUT', 'keywords', 13, ['keywords' => ['oven']]);
        $this->say(self::AMRO, $chat, 'The oven by the door');
        $this->drain();
        self::assertSame([3, 0], [$this->mentionsFor(self::AHMAD), $this->mentionsFor(13)]);

        $this->call('PUT', 'keywords', self::AHMAD, ['keywords' => [str_repeat('a', 41)]], [], 422);
        $this->call('PUT', 'keywords', self::AHMAD, ['keywords' => array_map(static fn (int $i): string => "word {$i}", range(1, 21))], [], 422);
    }

    public function testQuietHoursHoldEveryPushButSecurity(): void
    {
        $hours = new QuietHours($this->pdo);
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        // Friday 15 January 2027, 23:30 in Amman (UTC+3).
        $this->now = (new \DateTimeImmutable('2027-01-15T20:30:00Z'))->getTimestamp();
        self::assertNotNull($hours->save(self::AHMAD, ['on' => true, 'from' => '20:00', 'to' => '08:00', 'days_off' => [], 'time_zone' => 'Asia/Amman']));

        $this->say(self::AMRO, $chat, 'Ahmad, tomorrow?', [['type' => 'person', 'id' => self::AHMAD]]);
        $this->drain();
        self::assertSame([], $ahmad->received);
        self::assertSame(1, $this->mentionsFor(self::AHMAD), 'in the Inbox for the morning');

        $sent = $this->transport->send(new NotificationMessage('push', (string) self::AHMAD, self::A, 'security.new_device', 'New sign-in', 'Was it you?'));
        self::assertSame(PushTransport::PROVIDER_SENT, $sent->providerId);
        self::assertCount(1, $ahmad->received, 'security always comes');

        // Saturday 08:00: over.
        $this->now = (new \DateTimeImmutable('2027-01-16T05:00:00Z'))->getTimestamp();
        $this->say(self::AMRO, $chat, 'Good morning');
        $this->drain();
        self::assertCount(2, $ahmad->received);
    }

    public function testQuietHoursKnowMidnightDaysOffAndTimeZones(): void
    {
        $at = static fn (string $when): int => (new \DateTimeImmutable($when, new \DateTimeZone('Asia/Amman')))->getTimestamp();
        $night = ['on' => true, 'from' => '20:00', 'to' => '08:00', 'days_off' => [5], 'time_zone' => 'Asia/Amman'];
        self::assertFalse(QuietHours::covers($night, $at('2027-01-14 19:59')));
        self::assertTrue(QuietHours::covers($night, $at('2027-01-14 20:00')));
        self::assertTrue(QuietHours::covers($night, $at('2027-01-15 12:00')), 'Friday is off');
        self::assertFalse(QuietHours::covers($night, $at('2027-01-16 08:00')));
        self::assertFalse(QuietHours::covers(['on' => false] + $night, $at('2027-01-15 12:00')));
        self::assertFalse(QuietHours::covers(['from' => '09:00', 'to' => '09:00'] + $night, $at('2027-01-16 09:00')), 'no hours, only days off');

        $hours = new QuietHours($this->pdo);
        self::assertSame(QuietHours::DEFAULTS, $hours->of(self::AHMAD));
        foreach ([['from' => '8'], ['to' => '24:00'], ['days_off' => [7]], ['days_off' => ['5']], ['time_zone' => 'Amman'], ['time_zone' => null]] as $wrong) {
            self::assertNull($hours->save(self::AHMAD, $wrong + $night));
        }
        self::assertSame($night, $hours->save(self::AHMAD, $night));
        self::assertSame($night, $hours->of(self::AHMAD));
        self::assertSame(QuietHours::DEFAULTS, $hours->of(self::EMAD), 'their own');
    }

    public function testAStatusShowsUntilItEndsAndCanPausePushes(): void
    {
        $chat = $this->group();
        $ahmad = $this->device(self::AHMAD);
        $until = gmdate('Y-m-d\TH:i:s\Z', $this->now + 3600);
        $all = $this->call('PUT', 'status', self::AHMAD, ['emoji' => '📞', 'text' => '  On a   call ', 'until' => $until, 'paused' => true]);
        $his = ['profile_id' => self::AHMAD, 'emoji' => '📞', 'text' => 'On a call', 'until' => $until, 'paused' => true, 'away' => null];
        self::assertSame([$his], $all['statuses']);
        self::assertSame([$his], $this->call('POST', 'here', self::AMRO, [])['statuses'], 'the team sees it');

        $this->say(self::AMRO, $chat, 'Call me');
        $this->drain();
        self::assertSame([], $ahmad->received);

        $this->now += 3600;
        self::assertSame([], $this->call('POST', 'here', self::AMRO, [])['statuses']);
        $this->say(self::AMRO, $chat, 'Call me now');
        $this->drain();
        self::assertCount(1, $ahmad->received);

        $this->call('PUT', 'status', self::AHMAD, ['text' => 'In Irbid']);
        self::assertSame([], $this->call('DELETE', 'status', self::AHMAD, [])['statuses']);
        foreach ([[], ['emoji' => 'yes'], ['text' => 'Hi', 'until' => '2020-01-01T10:00:00Z'], ['text' => 'Hi', 'until' => 'soon']] as $wrong) {
            $this->call('PUT', 'status', self::AHMAD, $wrong, [], 422);
        }
    }

    public function testAStatusFollowsAway(): void
    {
        $away = new AwayService($this->pdo);
        $today = gmdate('Y-m-d', $this->now);
        $back = gmdate('Y-m-d', $this->now + 5 * 86400);
        self::assertIsArray($away->start(self::A, self::AHMAD, self::EMAD, $today, $back, [AwayService::FLOWS], 'Emad decides for me.', $today));

        $his = ['profile_id' => self::AHMAD, 'emoji' => null, 'text' => null, 'until' => null, 'paused' => false, 'away' => ['back_on' => $back, 'message' => 'Emad decides for me.']];
        self::assertSame([$his], $this->call('POST', 'here', self::AMRO, [])['statuses']);
        // His own words beside it.
        $this->call('PUT', 'status', self::AHMAD, ['emoji' => '🌴']);
        self::assertSame([['emoji' => '🌴'] + $his], array_map(static fn (array $s): array => ['emoji' => $s['emoji']] + $s, $this->call('POST', 'here', self::AMRO, [])['statuses']));
        $this->now += 5 * 86400;
        self::assertNull($this->call('POST', 'here', self::AMRO, [])['statuses'][0]['away']);
    }

    public function testFocusIsForMembersOnly(): void
    {
        $chat = $this->group();
        $response = $this->handler->focus($this->as(13, ['focused' => true]), ['id' => (string) $chat]);
        self::assertContains($response->getStatusCode(), [403, 404]);
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (" . self::A . ", 'Example Bakery', 'bakery')");
        $role = (int) $this->scalar("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        foreach ([self::AMRO => 'Amro Saleh', self::AHMAD => 'Ahmad Khalil', self::EMAD => 'Emad Nasser', 13 => 'Awss Haddad'] as $id => $name) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        }
        foreach ([self::AMRO, self::AHMAD, self::EMAD, 13] as $id) {
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, " . self::A . ", {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}
