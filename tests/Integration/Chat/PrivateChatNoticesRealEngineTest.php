<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\PrivateChatDailyJob;
use Whity\Core\Chat\PrivateChats\PrivateChatEmailJob;
use Whity\Core\Chat\PrivateChats\PrivateChatEmails;
use Whity\Core\Chat\PrivateChats\PrivateChatModerators;
use Whity\Core\Chat\PrivateChats\PrivateChatNewsJob;
use Whity\Core\Chat\PrivateChats\PrivateChatNotices;
use Whity\Core\Chat\PrivateChats\PrivateChatPushes;
use Whity\Core\Chat\PrivateChats\PrivateChatPushJob;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatStaff;
use Whity\Core\Chat\PrivateChats\PrivateChatSwitch;
use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Document\Print\WorkspaceName;
use Whity\Core\Identity\ProfileEmailRepository;
use Whity\Core\Mail\BrandedEmailSender;
use Whity\Core\Mail\EmailGate;
use Whity\Core\Mail\EmailLayout;
use Whity\Core\Mail\Mailer;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListSource;
use Whity\Sdk\Chat\ChatListStaff;

/**
 * Who is told of what in private chats, and what it says (WHIT-1746, design
 * section 51 §9).
 *
 * Learnco (1): Carla (10) is the coach of class 4B, where Hala (12) helps.
 * Lina (20), a customer, and Nour (22) learn in 4B, Lina in 5A too.
 */
final class PrivateChatNoticesRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const CARLA = 10;
    private const OMAR = 11;
    private const HALA = 12;
    private const LINA = 20;
    private const NOUR = 22;
    private const CLASS_TYPE = 'acme_classes:class';
    private const DAY = 86400;

    private PDO $pdo;
    private ChatListCopy $copy;
    private PrivateChatSettings $settings;
    private PrivateGroups $groups;
    private PrivateDirects $directs;
    private PrivateChatNotices $notices;
    private PrivateChatPushes $pushes;
    private SettingsService $all;
    private ArraySharedStore $store;
    /** @var list<int> who has a device on */
    private array $devices = [self::CARLA, self::HALA, self::LINA, self::NOUR];
    /** @var list<array{to: string, subject: string, text: string}> */
    private array $mail = [];
    /** @var array<int|string, ChatList> */
    private array $classes = [];
    private int $group = 0;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $registry = new ChatListRegistry();
        $registry->register('Acme Classes', [$this->source()]);
        $rule = new PrivateChatRule($this->pdo, $registry);
        $repo = new ChatRepository($this->pdo);
        $this->store = new ArraySharedStore();
        $this->all = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->copy = new ChatListCopy($this->pdo, $registry);
        $this->settings = new PrivateChatSettings($this->pdo, new PrivateChatModerators($rule, static fn (): bool => true));
        $this->notices = new PrivateChatNotices($this->pdo, $rule, new PrivateChatSwitch($this->pdo, $registry, $this->settings), $this->settings, (new TenantHostRepository($this->pdo))->findSlugById(...));
        $this->pushes = new PrivateChatPushes($this->notices, $this->queue(), $this->hasDevice(...));
        $this->groups = new PrivateGroups($this->pdo, $repo, $rule, $this->settings, $registry, $this->copy);
        $this->directs = new PrivateDirects($this->pdo, $repo, $rule, $this->settings, new PrivateChatStaff($this->pdo, static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman')), $this->groups);
        $this->settings->change(self::LEARNCO, self::CARLA, ['enabled' => true]);
        $this->class4b([self::LINA, self::NOUR]);
        $this->class5a([self::LINA]);
        $this->group = $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42')['id'];
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testAMessageOnlyQueuesAJobAndAnnouncementsReachTheLearners(): void
    {
        $this->announce('The room changed to 7');
        $this->pushes->changed(self::LEARNCO, $this->group);

        self::assertSame([PrivateChatNewsJob::NAME], $this->queued(), 'sending a message tells nobody itself');
        (new PrivateChatNewsJob(fn (): PrivateChatPushes => $this->pushes))->handle(['tenant_id' => self::LEARNCO, 'chat_id' => $this->group]);

        self::assertSame([
            self::LINA => ['New announcement in Class 4B', 'إعلان جديد في الصف 4ب', '/@learnco/messages?c=' . $this->group],
            self::NOUR => ['New announcement in Class 4B', 'إعلان جديد في الصف 4ب', '/private-chats?c=' . $this->group],
        ], $this->told());
        // Once: neither a second run nor a change without a new message tells again.
        self::assertSame(0, $this->pushes->tell(self::LEARNCO, $this->group));
        $this->clear();
        $this->pushes->changed(self::LEARNCO, $this->group);
        self::assertSame([], $this->queued());
    }

    public function testNothingWrittenAndNoLearnersNameIsEverInANotificationOrAnEmail(): void
    {
        $this->everyoneWrites();
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'SECRET words');
        $this->announce('SECRET words');
        $direct = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        $this->directs->post(self::LEARNCO, self::LINA, $direct, 'SECRET words');
        $this->pushes->tell(self::LEARNCO, $this->group);
        $this->pushes->tell(self::LEARNCO, $direct);
        $this->pushes->summarise(self::LEARNCO, time() + 60, '20261223');
        $this->devices = [];
        $this->emails()->send(self::LEARNCO, self::LINA, time() + self::DAY + 60);

        self::assertNotSame([], $this->told());
        self::assertCount(1, $this->mail);
        $everything = json_encode([$this->column('SELECT payload FROM jobs'), $this->mail], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        foreach (['SECRET', 'Lina', 'Nour'] as $never) {
            self::assertStringNotContainsString($never, $everything);
        }
        self::assertSame('New private message', $this->told()[self::CARLA][0]);
    }

    public function testOneToOneTellsTheOtherAndCountsUp(): void
    {
        $id = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        $this->directs->post(self::LEARNCO, self::LINA, $id, 'One');
        $this->pushes->tell(self::LEARNCO, $id);
        $this->directs->post(self::LEARNCO, self::LINA, $id, 'Two');
        $this->pushes->tell(self::LEARNCO, $id);
        self::assertSame(['New private message', '2 new private messages'], $this->toCarla());
        self::assertSame('/chat?p=' . $id, $this->told()[self::CARLA][2]);

        $this->directs->post(self::LEARNCO, self::CARLA, $id, 'Answer');
        $this->pushes->tell(self::LEARNCO, $id);
        self::assertSame(['New message from Carla Coach', 'رسالة جديدة من Carla Coach'], array_slice($this->told()[self::LINA], 0, 2));

        // Read on an open screen before the job runs: nothing to tell.
        $this->clear();
        $this->directs->post(self::LEARNCO, self::LINA, $id, 'Three');
        $this->directs->read(self::LEARNCO, self::CARLA, $id, PHP_INT_MAX);
        self::assertSame(0, $this->pushes->tell(self::LEARNCO, $id));
    }

    public function testWhatLearnersWriteInAGroupWaitsForOneSummary(): void
    {
        $this->everyoneWrites();
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'Which page?');
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'Found it');
        self::assertSame(0, $this->pushes->tell(self::LEARNCO, $this->group));
        $this->announce('Page 12');
        $this->pushes->tell(self::LEARNCO, $this->group);
        self::assertSame([self::LINA, self::NOUR], array_keys($this->told()), 'a coach is told of nothing in a group at once');

        $this->clear();
        self::assertSame(2, $this->pushes->summarise(self::LEARNCO, time() + 60, '20261223'));
        $told = $this->told();
        self::assertSame(['3 new messages in Class 4B', '3 رسائل جديدة في الصف 4ب'], array_slice($told[self::HALA], 0, 2));
        self::assertSame('2 new messages in Class 4B', $told[self::NOUR][0], 'the coach\'s own message was told of already');
        self::assertSame([self::HALA, self::NOUR], array_keys($told), 'the coach wrote after them, so has read them');

        $this->pushes->summarise(self::LEARNCO, time() + 90, '20261223');
        self::assertCount(2, $this->queued(), 'once a day');
        $this->clear();
        self::assertSame(0, $this->pushes->summarise(self::LEARNCO, time() + 2 * self::DAY, '20261225'), 'only what is new since yesterday');
    }

    public function testEachPersonChoosesForEachChat(): void
    {
        $this->everyoneWrites();
        self::assertSame('usual', $this->groups->show(self::LEARNCO, self::LINA, $this->group)['notify']);
        $this->groups->notify(self::LEARNCO, self::LINA, $this->group, 'nothing');
        $this->groups->notify(self::LEARNCO, self::HALA, $this->group, 'all');
        self::assertSame(['nothing', 'usual'], [$this->groups->show(self::LEARNCO, self::LINA, $this->group)['notify'], $this->groups->show(self::LEARNCO, self::NOUR, $this->group)['notify']]);

        $this->announce('Page 12');
        $this->groups->post(self::LEARNCO, self::NOUR, $this->group, 'Thanks');
        $this->pushes->tell(self::LEARNCO, $this->group);
        self::assertSame([self::HALA], array_keys($this->told()));
        $this->clear();
        $this->pushes->summarise(self::LEARNCO, time() + 60, '20261223');
        self::assertSame([self::CARLA], array_keys($this->told()));
        $this->devices = [];
        self::assertSame('nothing', $this->emails()->send(self::LEARNCO, self::LINA, time() + self::DAY + 60));

        foreach ([null, 'often', ['all']] as $wrong) {
            $this->refused(422, fn () => $this->groups->notify(self::LEARNCO, self::LINA, $this->group, $wrong));
        }
        $this->refused(404, fn () => $this->groups->notify(self::LEARNCO, 999, $this->group, 'all'));
        $id = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        $this->directs->notify(self::LEARNCO, self::LINA, $id, 'nothing');
        self::assertSame('nothing', $this->directs->show(self::LEARNCO, self::LINA, $id)['notify']);
        $this->refused(404, fn () => $this->directs->notify(self::LEARNCO, self::NOUR, $id, 'all'));
    }

    public function testNobodyIsToldAfterLeavingOrWhilePrivateChatsAreOff(): void
    {
        $this->announce('Page 12');
        $this->class4b([self::NOUR]);
        $this->pushes->tell(self::LEARNCO, $this->group);
        self::assertSame([self::NOUR], array_keys($this->told()));

        $this->clear();
        $this->announce('Page 13');
        $this->settings->change(self::LEARNCO, self::CARLA, ['enabled' => false]);
        $this->devices = [];
        self::assertSame(0, $this->pushes->tell(self::LEARNCO, $this->group));
        self::assertSame(0, $this->pushes->summarise(self::LEARNCO, time() + 60, '20261223'));
        self::assertSame(0, $this->emails()->queue(self::LEARNCO, time() + self::DAY + 60, '20261224'));
        self::assertSame('skipped', $this->emails()->send(self::LEARNCO, self::NOUR, time() + self::DAY + 60));
        self::assertSame([[], []], [$this->queued(), $this->mail]);
    }

    public function testOneEmailADayForWhoHasNoDeviceAndHasNotReadIt(): void
    {
        $this->devices = [self::NOUR];
        $this->announce('Page 12');
        $this->announce('Page 13');
        self::assertSame(0, $this->emails()->queue(self::LEARNCO, time() + 3600, '20261223'), 'not a day old');

        $tomorrow = time() + self::DAY + 60;
        self::assertSame(1, $this->emails()->queue(self::LEARNCO, $tomorrow, '20261224'));
        $this->emails()->queue(self::LEARNCO, $tomorrow, '20261224');
        self::assertSame([PrivateChatEmailJob::NAME], $this->queued());
        self::assertSame('sent', $this->emails()->send(self::LEARNCO, self::LINA, $tomorrow));
        self::assertSame(['lina@example.test', '2 new announcements at Learnco'], [$this->mail[0]['to'], $this->mail[0]['subject']]);
        self::assertStringContainsString('Class 4B', $this->mail[0]['text']);
        self::assertStringContainsString('https://app.whity.test/@learnco/messages?c=' . $this->group, $this->mail[0]['text']);

        self::assertSame('nothing', $this->emails()->send(self::LEARNCO, self::LINA, $tomorrow + self::DAY), 'each is told of once');
        self::assertSame(0, $this->emails()->queue(self::LEARNCO, $tomorrow + self::DAY, '20261225'));
        // The email keeps what is read as it was.
        self::assertSame(2, $this->groups->mine(self::LEARNCO, self::LINA)[0]['unread']);
    }

    public function testTheEmailIsInTheReadersLanguageAndStopsAtTheDaysLimit(): void
    {
        $this->devices = [];
        $this->announce('Page 12');
        $this->pdo->exec("UPDATE profiles SET language_code = 'ar' WHERE id = " . self::LINA);
        self::assertSame('500', $this->all->getGlobal()[SettingsRegistry::PRIVATE_CHATS_EMAILS_PER_DAY]);
        $this->all->setGlobal(SettingsRegistry::PRIVATE_CHATS_EMAILS_PER_DAY, '1');
        self::assertSame('sent', $this->emails()->send(self::LEARNCO, self::LINA, time() + self::DAY + 60));
        self::assertStringContainsString('إعلان جديد لدى', $this->mail[0]['subject']);
        self::assertStringContainsString('الصف 4ب', $this->mail[0]['text']);
        self::assertSame('full', $this->emails()->send(self::LEARNCO, self::NOUR, time() + self::DAY + 60));
        self::assertCount(1, $this->mail);
        $this->all->setGlobal(SettingsRegistry::PRIVATE_CHATS_EMAILS_PER_DAY, '0');
        self::assertSame(0, $this->emails()->queue(self::LEARNCO, time() + self::DAY + 60, '20261224'), 'the operator turned them off');
    }

    public function testTheDailyJobActsAtSixInTheWorkspacesOwnTime(): void
    {
        $this->everyoneWrites();
        $this->groups->post(self::LEARNCO, self::LINA, $this->group, 'Which page?');
        $at = static fn (string $time): int => (new \DateTimeImmutable('tomorrow ' . $time, new \DateTimeZone('Asia/Amman')))->getTimestamp();
        $run = fn (int $now): array => (new PrivateChatDailyJob($this->pdo, static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman'), fn (): array => [$this->pushes, $this->emails()], null, static fn (): int => $now))->handle([]);
        // Within a day of the message, whatever the time is now.
        $this->pdo->exec("UPDATE messages SET created_at = '" . gmdate('Y-m-d H:i:s', $at('12:00')) . "'");
        $this->pdo->exec("UPDATE conversations SET last_message_at = '" . gmdate('Y-m-d H:i:s', $at('12:00')) . "'");

        self::assertSame(['summaries' => 0, 'emails' => 0], $run($at('17:00')));
        self::assertSame(['summaries' => 3, 'emails' => 0], $run($at('18:00')));
        self::assertSame(['summaries' => 0, 'emails' => 0], $run($at('19:00')));
    }

    public function testThePushKeepsToTheWorkspacesAndThePersonsSwitch(): void
    {
        $asked = 0;
        $job = new PrivateChatPushJob(static function () use (&$asked): null {
            $asked++;

            return null;
        }, new EmailGate($this->all, $this->pdo));

        self::assertSame(['status' => 'skipped'], $job->handle(['tenant_id' => self::LEARNCO, 'profile_id' => self::LINA, 'type' => PrivateChatPushes::TYPE]));
        self::assertSame(1, $asked);
    }

    private function announce(string $words): void
    {
        $this->groups->post(self::LEARNCO, self::CARLA, $this->group, $words);
    }

    private function everyoneWrites(): void
    {
        $this->groups->change(self::LEARNCO, self::CARLA, $this->group, ['everyone_writes' => true]);
    }

    private function hasDevice(int $tenantId, int $profileId): bool
    {
        return $tenantId === self::LEARNCO && in_array($profileId, $this->devices, true);
    }

    private function queue(): QueueService
    {
        return new QueueService(new JobRepository($this->pdo));
    }

    /** @return list<string> the names of the jobs that wait */
    private function queued(): array
    {
        return $this->column('SELECT name FROM jobs ORDER BY id');
    }

    private function clear(): void
    {
        $this->pdo->exec('DELETE FROM jobs');
    }

    /** @return list<array<string, mixed>> */
    private function payloads(): array
    {
        $out = [];
        foreach ($this->column("SELECT payload FROM jobs WHERE name = '" . PrivateChatPushJob::NAME . "' ORDER BY id") as $payload) {
            /** @var array<string, mixed> $one */
            $one = json_decode($payload, true, 16, JSON_THROW_ON_ERROR);
            $out[] = $one;
        }

        return $out;
    }

    /** @return list<string> */
    private function column(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return array<int, array{0: string, 1: string, 2: string}> each person's last notification: English, Arabic, address */
    private function told(): array
    {
        $out = [];
        foreach ($this->payloads() as $one) {
            $out[(int) $one['profile_id']] = [(string) $one['en'], (string) $one['ar'], (string) $one['url']];
        }
        ksort($out);

        return $out;
    }

    /** @return list<string> */
    private function toCarla(): array
    {
        return array_values(array_map(static fn (array $one): string => (string) $one['en'], array_filter($this->payloads(), static fn (array $one): bool => $one['profile_id'] === self::CARLA)));
    }

    private function emails(): PrivateChatEmails
    {
        $mailer = new class (function (string $to, string $subject, string $text): void {
            $this->mail[] = ['to' => $to, 'subject' => $subject, 'text' => $text];
        }) implements Mailer {
            /** @param \Closure(string, string, string): void $to */
            public function __construct(private readonly \Closure $to)
            {
            }

            public function send(string $toEmail, string $subject, string $textBody, ?string $htmlBody = null): void
            {
                ($this->to)($toEmail, $subject, $textBody);
            }
        };
        $sender = new BrandedEmailSender($mailer, new EmailLayout(), $this->all);
        $sender->useBranding(new BrandingService($this->all));
        $sender->useWorkspaceNames(new WorkspaceName($this->pdo));

        return new PrivateChatEmails($this->pdo, $this->notices, $this->queue(), $this->hasDevice(...), $sender, new ProfileEmailRepository($this->pdo), $this->store, $this->all, 'https://app.whity.test');
    }

    /** @param \Closure(): mixed $call */
    private function refused(int $status, \Closure $call): void
    {
        try {
            $call();
        } catch (ChatException $e) {
            self::assertSame($status, $e->status(), $e->plain());

            return;
        }
        self::fail('it was allowed');
    }

    /** @param list<int> $people */
    private function class4b(array $people): void
    {
        $this->classes['42'] = new ChatList(
            ['en' => 'Class 4B', 'ar' => 'الصف 4ب'],
            [new ChatListStaff(self::CARLA), new ChatListStaff(self::HALA), new ChatListStaff(self::OMAR, takesPrivateMessages: false)],
            $people
        );
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
    }

    /** @param list<int> $people */
    private function class5a(array $people): void
    {
        $this->classes['43'] = new ChatList(['en' => 'Class 5A'], [new ChatListStaff(self::CARLA)], $people);
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '43');
    }

    private function source(): ChatListSource
    {
        return new class (fn (string $id): ?ChatList => $this->classes[$id] ?? null) implements ChatListSource {
            /** @param \Closure(string): ?ChatList $answer */
            public function __construct(private readonly \Closure $answer)
            {
            }

            public function type(): string
            {
                return 'acme_classes:class';
            }

            public function list(string $id): ?ChatList
            {
                return ($this->answer)($id);
            }

            public function openIds(): iterable
            {
                return ['42', '43'];
            }
        };
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco'), (2, 'Example Bakery', 'example-bakery')");
        $pdo->exec("INSERT INTO roles (id, name, description, tenant_id, private_set_by, created_at) VALUES
            (100, 'coach', '', 1, NULL, CURRENT_TIMESTAMP), (101, 'learner', '', 1, 'plugin', CURRENT_TIMESTAMP)");
        $people = [
            self::CARLA => ['Carla Coach', 100, 'member'], self::OMAR => ['Omar Coach', 100, 'member'],
            self::HALA => ['Hala Helper', 101, 'member'], self::LINA => ['Lina Learner', 101, 'customer'],
            self::NOUR => ['Nour Learner', 101, 'member'],
        ];
        foreach ($people as $id => [$name, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $address = strtolower(explode(' ', $name)[0]) . '@example.test';
            $pdo->exec("INSERT INTO profile_emails (profile_id, email, verified, is_primary) VALUES ({$id}, '{$address}', true, true)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
    }
}
