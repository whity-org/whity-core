<?php

declare(strict_types=1);

namespace Tests\Integration\Notification\Push;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Chat\ChatGuestPush;
use Whity\Core\Chat\ChatGuests;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Notification\Push\Native\NativePush;
use Whity\Core\Notification\Push\Native\NativePushSender;
use Whity\Core\Notification\Push\Native\PushDeviceRepository;
use Whity\Core\Notification\Push\PushSubscriptionRepository;
use Whity\Core\Notification\Push\PushTransport;
use Whity\Core\Notification\QuietHours;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Sdk\Notification\NotificationMessage;

/**
 * Native phone push on a real database (design 45 §9.2, MK10, WHIT-1594): the
 * phone tokens, what each answer does to them, and an order's conversation
 * reaching its guests' phones.
 *
 * Example Bakery (1): Amro (10). Example Couriers (2): Emad (12). Ibrahim (14)
 * is a customer with no workspace.
 */
final class NativePushRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const COURIERS = 2;
    private const AMRO = 10;
    private const EMAD = 12;
    private const IBRAHIM = 14;

    private PDO $pdo;
    private PushDeviceRepository $devices;
    private ScriptedSender $fcm;
    private ScriptedSender $apns;
    private NativePush $push;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->devices = new PushDeviceRepository($this->pdo);
        $this->fcm = new ScriptedSender('fcm');
        $this->apns = new ScriptedSender('apns');
        $this->push = new NativePush($this->devices, [$this->fcm, $this->apns]);
    }

    public function testATokenIsOnePersonsAndMovesWhenSomeoneElseSignsIn(): void
    {
        $first = $this->devices->register(self::IBRAHIM, null, 'fcm', 'android', 'tok-1', '', 'Pixel 8', '1.0.0');
        $again = $this->devices->register(self::IBRAHIM, null, 'fcm', 'android', 'tok-1', '', 'Pixel 8', '1.0.1');
        self::assertSame($first, $again, 'the same phone again is brought up to date');
        self::assertSame('1.0.1', $this->devices->forPerson(self::IBRAHIM)[0]['app_version']);

        $this->devices->register(self::EMAD, null, 'fcm', 'android', 'tok-1', '', 'Pixel 8', '1.0.1');
        self::assertSame([], $this->devices->forPerson(self::IBRAHIM), 'a phone shows one person\'s pushes');
        self::assertCount(1, $this->devices->forPerson(self::EMAD));

        self::assertFalse($this->devices->removeToken(self::IBRAHIM, 'fcm', 'tok-1'), 'not his any more');
        self::assertTrue($this->devices->removeToken(self::EMAD, 'fcm', 'tok-1'));
        self::assertFalse($this->devices->hasAny(self::EMAD));
    }

    public function testAPhoneGoesWithTheSessionThatRegisteredIt(): void
    {
        $live = $this->session(self::IBRAHIM, 'jti-live', '+1 day');
        $over = $this->session(self::IBRAHIM, 'jti-over', '-1 minute');
        self::assertSame($live, $this->devices->sessionFor(self::IBRAHIM, 'jti-live'));
        self::assertNull($this->devices->sessionFor(self::EMAD, 'jti-live'), 'only the caller\'s own session');

        $this->devices->register(self::IBRAHIM, $live, 'fcm', 'android', 'tok-live', '', 'Pixel 8', '1.0.0');
        $this->devices->register(self::IBRAHIM, $over, 'apns', 'ios', str_repeat('ab', 32), '', 'iPhone', '1.0.0');
        self::assertSame(['tok-live'], array_column($this->devices->forPerson(self::IBRAHIM), 'token'), 'an ended session\'s phone gets nothing');

        $this->pdo->prepare('UPDATE sessions SET revoked_at = CURRENT_TIMESTAMP WHERE id = ?')->execute([$live]);
        self::assertFalse($this->push->reaches(self::IBRAHIM), 'signed out');
    }

    public function testAPhoneFromBeforeAPasswordChangeStopsGettingNotifications(): void
    {
        $session = $this->session(self::AMRO, 'jti-before', '+1 day');
        $this->pdo->prepare('UPDATE sessions SET token_epoch = (SELECT token_epoch FROM profiles WHERE id = ?) WHERE id = ?')->execute([self::AMRO, $session]);
        $this->devices->register(self::AMRO, $session, 'fcm', 'android', 'tok-old', '', 'Old phone', '1.0.0');
        self::assertCount(1, $this->devices->forPerson(self::AMRO));

        $this->pdo->prepare('UPDATE profiles SET token_epoch = token_epoch + 1 WHERE id = ?')->execute([self::AMRO]);
        self::assertSame([], $this->devices->forPerson(self::AMRO));
    }

    public function testOnlyTheNewestTenPhonesAreKept(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            $this->devices->register(self::AMRO, null, 'fcm', 'android', 'tok-' . $i, '', 'Phone ' . $i, '1.0.0');
        }
        $names = array_column($this->devices->forPerson(self::AMRO), 'device_name');
        self::assertCount(10, $names);
        self::assertSame('Phone 12', $names[0]);
        self::assertNotContains('Phone 1', $names);
        self::assertNotContains('Phone 2', $names);
    }

    public function testWhatEachAnswerDoesToThePhone(): void
    {
        $sent = $this->devices->register(self::AMRO, null, 'fcm', 'android', 'tok-sent', '', 'Pixel', '1.0.0');
        $gone = $this->devices->register(self::AMRO, null, 'fcm', 'android', 'tok-gone', '', 'Old Pixel', '1.0.0');
        $retry = $this->devices->register(self::AMRO, null, 'apns', 'ios', str_repeat('cd', 32), '', 'iPhone', '1.0.0');
        $this->fcm->answers = ['tok-sent' => NativePushSender::SENT, 'tok-gone' => NativePushSender::GONE];
        $this->apns->answers = [str_repeat('cd', 32) => NativePushSender::RETRY];

        self::assertSame(['sent' => 1, 'retry' => 1], $this->push->toPerson(self::AMRO, $this->message()));

        $left = [];
        foreach ($this->devices->forPerson(self::AMRO) as $d) {
            $left[$d['id']] = [$d['failures'], $d['last_success_at'] !== null];
        }
        self::assertSame([$retry => [1, false], $sent => [0, true]], $left);
        self::assertArrayNotHasKey($gone, $left, 'a gone token is forgotten');
    }

    public function testAPhoneThatKeepsFailingIsForgottenAndAnUnsetProviderIsSkipped(): void
    {
        $this->devices->register(self::AMRO, null, 'fcm', 'android', 'tok-bad', '', 'Pixel', '1.0.0');
        $this->fcm->answers = ['tok-bad' => NativePushSender::FAILED];
        for ($i = 1; $i < NativePush::MAX_FAILURES; $i++) {
            $this->push->toPerson(self::AMRO, $this->message());
        }
        self::assertTrue($this->devices->hasAny(self::AMRO));
        $this->push->toPerson(self::AMRO, $this->message());
        self::assertFalse($this->devices->hasAny(self::AMRO));

        $this->devices->register(self::AMRO, null, 'apns', 'ios', str_repeat('ef', 32), '', 'iPhone', '1.0.0');
        $this->apns->ready = false;
        self::assertFalse($this->push->reaches(self::AMRO));
        self::assertSame(['sent' => 0, 'retry' => 0], $this->push->toPerson(self::AMRO, $this->message()));
        self::assertSame([], $this->apns->sent);
        self::assertTrue($this->devices->hasAny(self::AMRO), 'left as it is until the server is set up');
    }

    public function testAnOrdersConversationReachesItsGuestsPhones(): void
    {
        $repo = new ChatRepository($this->pdo);
        $guestPush = new ChatGuestPush($this->pdo, $this->push, null, static fn (): int => 1_800_000_000);
        $chat = new ChatService($repo);
        $guests = new ChatGuests($this->pdo, $repo, $chat);
        $id = $guests->open(self::BAKERY, 'acme_orders:order', '42', 'Order 42', [self::AMRO])['id'];
        $guests->addGuest(self::BAKERY, $id, self::IBRAHIM, 'customer', null, 'acme_orders');
        $guests->addGuest(self::BAKERY, $id, self::EMAD, 'mover', self::COURIERS, 'acme_orders');
        $this->devices->register(self::IBRAHIM, null, 'fcm', 'android', 'tok-ibrahim', '', 'Pixel', '1.0.0');
        $this->devices->register(self::EMAD, null, 'fcm', 'android', 'tok-emad', '', 'Galaxy', '1.0.0');
        $this->fcm->answers = ['tok-ibrahim' => NativePushSender::SENT, 'tok-emad' => NativePushSender::SENT];

        self::assertSame(2, $guestPush->posted(self::BAKERY, $id, self::AMRO, 'Amro Saleh', "Your cake\nis in the oven."));
        self::assertSame(['tok-ibrahim', 'tok-emad'], array_column($this->fcm->sent, 'token'));
        self::assertSame(['title' => 'Order 42', 'body' => 'Amro Saleh: Your cake is in the oven.', 'url' => '/conversations/' . $id, 'tag' => 'conversation' . $id, 'tenant_id' => self::BAKERY, 'urgent' => false], $this->fcm->sent[0]['push']);

        // The author's own phone stays quiet.
        $this->fcm->sent = [];
        $guestPush->posted(self::BAKERY, $id, self::IBRAHIM, 'Ibrahim Mansour', 'Please ring twice.');
        self::assertSame(['tok-emad'], array_column($this->fcm->sent, 'token'));

        // A guest's quiet hours hold it; Ibrahim's cover every day.
        self::assertNotNull((new QuietHours($this->pdo))->save(self::IBRAHIM, ['on' => true, 'from' => '00:00', 'to' => '23:59', 'days_off' => [0, 1, 2, 3, 4, 5, 6], 'time_zone' => 'UTC']));
        $this->fcm->sent = [];
        $guestPush->posted(self::BAKERY, $id, self::AMRO, 'Amro Saleh', 'Out for delivery.');
        self::assertSame(['tok-emad'], array_column($this->fcm->sent, 'token'));

        // A guest who left, and then a closed conversation, get nothing.
        $guests->removeGuest(self::BAKERY, $id, self::EMAD);
        $this->fcm->sent = [];
        self::assertSame(0, $guestPush->posted(self::BAKERY, $id, self::AMRO, 'Amro Saleh', 'Delivered.'));
        // Ibrahim's quiet hours end: he hears again, until the conversation closes.
        self::assertNotNull((new QuietHours($this->pdo))->save(self::IBRAHIM, ['on' => false, 'from' => '22:00', 'to' => '07:00', 'days_off' => [], 'time_zone' => 'UTC']));
        self::assertSame(1, $guestPush->posted(self::BAKERY, $id, self::AMRO, 'Amro Saleh', 'Delivered, enjoy!'));
        self::assertSame(['tok-ibrahim'], array_column($this->fcm->sent, 'token'));
        $this->fcm->sent = [];
        $guests->close(self::BAKERY, $id);
        self::assertSame(0, $guestPush->posted(self::BAKERY, $id, self::AMRO, 'Amro Saleh', 'Thanks!'));
        self::assertSame([], $this->fcm->sent);
        self::assertSame(0, $guestPush->posted(self::BAKERY, 999_999, self::AMRO, 'Amro Saleh', 'Nowhere'));
    }

    public function testTheNotificationChannelReachesAPersonWithOnlyAPhone(): void
    {
        $transport = new PushTransport(
            $this->pdo,
            new PushSubscriptionRepository($this->pdo),
            static fn (): never => throw new \LogicException('no browser, so no web push key is needed'),
            new FakePushService(''),
            new DatabaseSharedStore($this->pdo),
            null,
            'https://app.example.test',
            null,
            null,
            static fn (): int => 1_800_000_000,
            $this->push,
        );
        $message = new NotificationMessage('push', (string) self::AMRO, self::BAKERY, 'document.routing.awaiting', 'Leave request is waiting for you', 'Open it to approve or decline.');

        self::assertFalse($transport->hasDevice(self::BAKERY, self::AMRO));
        self::assertSame(PushTransport::PROVIDER_NO_DEVICE, $transport->send($message)->providerId);

        $this->devices->register(self::AMRO, null, 'fcm', 'android', 'tok-amro', '', 'Pixel', '1.0.0');
        self::assertTrue($transport->hasDevice(self::BAKERY, self::AMRO));
        $this->fcm->answers = ['tok-amro' => NativePushSender::RETRY];
        self::assertFalse($transport->send($message)->success, 'retried later');

        $this->fcm->answers = ['tok-amro' => NativePushSender::SENT];
        self::assertSame(PushTransport::PROVIDER_SENT, $transport->send($message)->providerId);
        $sent = end($this->fcm->sent);
        self::assertNotFalse($sent);
        self::assertStringContainsString('Leave request is waiting for you', $sent['push']['title'] . ' ' . $sent['push']['body']);
        self::assertSame(self::BAKERY, $sent['push']['tenant_id']);

        $this->fcm->answers = ['tok-amro' => NativePushSender::GONE];
        self::assertSame(PushTransport::PROVIDER_NO_DEVICE, $transport->send($message)->providerId, 'nothing left to try');
        self::assertFalse($transport->hasDevice(self::BAKERY, self::AMRO));
    }

    public function testAWorkspaceCanKeepWhatItsPhonePushesSayOffGoogleAndApple(): void
    {
        $transport = $this->transport();
        $this->devices->register(self::AMRO, null, 'fcm', 'android', 'tok-amro', '', 'Pixel', '1.0.0');
        $this->fcm->answers = ['tok-amro' => NativePushSender::SENT];
        $message = new NotificationMessage('push', (string) self::AMRO, self::BAKERY, 'chat.message', 'Amro Saleh', 'Your test results are ready.', data: ['_notification_id' => 77, 'url' => '/chat/9']);

        // On by default: what every workspace had before the switch.
        self::assertSame(PushTransport::PROVIDER_SENT, $transport->send($message)->providerId);
        $sent = end($this->fcm->sent);
        self::assertNotFalse($sent);
        self::assertStringContainsString('Your test results are ready.', $sent['push']['body']);
        self::assertSame('chat.message', $sent['push']['type']);
        self::assertSame('77', $sent['push']['id']);
        self::assertFalse($sent['push']['private']);

        $this->pdo->exec("INSERT INTO tenant_settings (tenant_id, setting_key, value) VALUES (1, 'notifications.push_show_content', 'false')");
        self::assertSame(PushTransport::PROVIDER_SENT, $transport->send($message)->providerId);
        $sent = end($this->fcm->sent);
        self::assertNotFalse($sent);
        self::assertSame('You have something new', $sent['push']['title'], 'no workspace name, no sender');
        self::assertSame('', $sent['push']['body']);
        self::assertSame('', $sent['push']['url'], 'no link');
        self::assertSame('chat.message', $sent['push']['type']);
        self::assertSame('77', $sent['push']['id']);
        self::assertSame(self::BAKERY, $sent['push']['tenant_id']);
        self::assertTrue($sent['push']['private']);

        $arabic = new NotificationMessage('push', (string) self::AMRO, self::BAKERY, 'chat.message', 'x', 'y', data: ['_notification_id' => 78], locale: 'ar');
        $transport->send($arabic);
        $sent = end($this->fcm->sent);
        self::assertNotFalse($sent);
        self::assertSame('لديك شيء جديد', $sent['push']['title']);
    }

    private function transport(): PushTransport
    {
        return new PushTransport(
            $this->pdo,
            new PushSubscriptionRepository($this->pdo),
            static fn (): never => throw new \LogicException('no browser, so no web push key is needed'),
            new FakePushService(''),
            new DatabaseSharedStore($this->pdo),
            null,
            'https://app.example.test',
            null,
            null,
            static fn (): int => 1_800_000_000,
            $this->push,
        );
    }

    /** @return array{title: string, body: string, url: string, tag: string, tenant_id: int, urgent: bool} */
    private function message(): array
    {
        return ['title' => 'Example Bakery', 'body' => 'Leave request is waiting for you', 'url' => '/admin/inbox', 'tag' => 'n1', 'tenant_id' => self::BAKERY, 'urgent' => false];
    }

    private function session(int $profileId, string $jti, string $until): int
    {
        $this->pdo->prepare('INSERT INTO sessions (profile_id, tenant_id, refresh_jti, access_jti, expires_at) VALUES (?, ?, ?, ?, ?)')
            ->execute([$profileId, self::BAKERY, 'r-' . $jti, $jti, gmdate('Y-m-d H:i:s', (int) strtotime($until))]);

        return (int) $this->pdo->lastInsertId();
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Couriers', 'couriers')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        foreach ([self::AMRO => ['Amro Saleh', self::BAKERY], self::EMAD => ['Emad Nasser', self::COURIERS], self::IBRAHIM => ['Ibrahim Mansour', null]] as $id => [$name, $tenant]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            if ($tenant !== null) {
                $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
            }
        }
    }
}

/** A provider that answers from a script, by token, and remembers what it was sent. */
final class ScriptedSender implements NativePushSender
{
    /** @var array<string, 'sent'|'gone'|'retry'|'failed'> */
    public array $answers = [];
    /** @var list<array{token: string, push: array<string, mixed>}> */
    public array $sent = [];
    public bool $ready = true;

    public function __construct(private readonly string $name)
    {
    }

    public function provider(): string
    {
        return $this->name;
    }

    public function configured(): bool
    {
        return $this->ready;
    }

    public function send(array $device, array $push): string
    {
        $this->sent[] = ['token' => $device['token'], 'push' => $push];

        return $this->answers[$device['token']] ?? NativePushSender::RETRY;
    }
}
