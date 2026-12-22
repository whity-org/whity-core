<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\PrivateDirectsApiHandler;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\PrivateChatModerators;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatStaff;
use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Request;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListSource;
use Whity\Sdk\Chat\ChatListStaff;

/**
 * One to one between a learner and a coach (WHIT-1743, design section 51 §5,
 * §7, §9).
 *
 * Learnco (1): Carla (10) is the coach of classes 4B and 5A. Hala (12) helps in
 * 4B and is a learner herself. Omar (11) is on 4B's staff and takes no private
 * messages there. Lina (20) and Nour (22) learn in 4B, Lina in 5A too.
 */
final class PrivateDirectsRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const BAKERY = 2;
    private const CARLA = 10;
    private const OMAR = 11;
    private const HALA = 12;
    private const LINA = 20;
    private const NOUR = 22;
    private const CLASS_TYPE = 'acme_classes:class';

    private PDO $pdo;
    private ChatListCopy $copy;
    private PrivateChatSettings $settings;
    private PrivateChatStaff $staff;
    private PrivateGroups $groups;
    private PrivateDirects $directs;
    /** @var array<int|string, ChatList> */
    private array $classes = [];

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
        $this->copy = new ChatListCopy($this->pdo, $registry);
        $this->settings = new PrivateChatSettings($this->pdo, new PrivateChatModerators($rule, static fn (): bool => true));
        $this->staff = new PrivateChatStaff($this->pdo, static fn (): \DateTimeZone => new \DateTimeZone('Asia/Amman'));
        $this->groups = new PrivateGroups($this->pdo, $repo, $rule, $this->settings, $registry, $this->copy);
        $this->directs = new PrivateDirects($this->pdo, $repo, $rule, $this->settings, $this->staff, $this->groups);
        $this->settings->change(self::LEARNCO, self::CARLA, ['enabled' => true]);
        $this->class4b([self::LINA, self::NOUR]);
        $this->class5a([self::LINA]);
    }

    protected function tearDown(): void
    {
        ActiveApiKey::reset();
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testOnlyALearnerAndACoachOfTheirsWhoTakesMessages(): void
    {
        $this->directs->open(self::LEARNCO, self::LINA, self::CARLA);
        foreach ([[self::LINA, self::NOUR], [self::LINA, self::OMAR], [self::LINA, self::HALA], [self::HALA, self::NOUR], [self::CARLA, self::OMAR], [self::LINA, self::LINA], [self::LINA, 999]] as [$one, $other]) {
            $this->refused(404, fn () => $this->directs->open(self::LEARNCO, $one, $other));
        }
        $this->refused(404, fn () => $this->directs->open(self::BAKERY, self::LINA, self::CARLA));
    }

    public function testTheSameTwoHaveOneChatHoweverManyClassesTheyShare(): void
    {
        $first = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA);
        $again = $this->directs->open(self::LEARNCO, self::CARLA, self::LINA);

        self::assertSame([true, false, $first['id']], [$first['created'], $again['created'], $again['id']]);
        $chat = $this->directs->show(self::LEARNCO, self::LINA, $first['id']);
        self::assertSame(['Class 4B', 'Class 5A'], array_column($chat['lists'], 'en'));
        self::assertSame(['Carla Coach', 'person', true], [$chat['with']['name'], $chat['my_role'], $chat['can_write']]);
        self::assertSame('staff', $this->directs->show(self::LEARNCO, self::CARLA, $first['id'])['my_role']);
        self::assertNull($this->directs->show(self::LEARNCO, self::CARLA, $first['id'])['staff']);
    }

    public function testAnOpenedChatShowsOnceSomethingIsWrittenAndOnlyToTheTwo(): void
    {
        $id = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        self::assertSame([], $this->directs->mine(self::LEARNCO, self::CARLA));

        $sent = $this->directs->post(self::LEARNCO, self::LINA, $id, ' May I ask? ', 'client-0001');
        $twice = $this->directs->post(self::LEARNCO, self::LINA, $id, 'May I ask?', 'client-0001');

        self::assertSame(['May I ask?', 'person', true, null], [$sent['body'], $sent['author']['role'], $sent['mine'], $sent['quote']]);
        self::assertSame($sent['id'], $twice['id']);
        self::assertSame([1, 0], [$this->directs->mine(self::LEARNCO, self::CARLA)[0]['unread'], $this->directs->mine(self::LEARNCO, self::LINA)[0]['unread']]);
        $this->directs->read(self::LEARNCO, self::CARLA, $id, PHP_INT_MAX);
        self::assertSame(0, $this->directs->mine(self::LEARNCO, self::CARLA)[0]['unread']);
        $this->directs->post(self::LEARNCO, self::CARLA, $id, 'Of course.');
        self::assertSame(1, $this->directs->mine(self::LEARNCO, self::LINA)[0]['unread']);

        foreach ([self::NOUR, self::OMAR, self::HALA] as $who) {
            self::assertSame([], $this->directs->mine(self::LEARNCO, $who));
            $this->refused(404, fn () => $this->directs->messages(self::LEARNCO, $who, $id, null, null));
            $this->refused(404, fn () => $this->directs->post(self::LEARNCO, $who, $id, 'Hello'));
            $this->refused(404, fn () => $this->groups->messages(self::LEARNCO, $who, $id, null, null));
        }
        $this->refused(404, fn () => $this->directs->messages(self::BAKERY, self::LINA, $id, null, null));
        $this->refused(422, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, '  '));
    }

    public function testReadOnlyWhenTheLastClassTheyShareIsOver(): void
    {
        $id = $this->chat();
        $this->class4b([self::NOUR]);
        self::assertTrue($this->directs->show(self::LEARNCO, self::LINA, $id)['can_write'], 'class 5A still joins them');

        $this->class5a([]);
        foreach ([self::LINA => 'person', self::CARLA => 'staff'] as $who => $role) {
            $chat = $this->directs->show(self::LEARNCO, $who, $id);
            self::assertSame([false, 'ended', $role, []], [$chat['can_write'], $chat['why_not'], $chat['my_role'], $chat['lists']]);
            self::assertCount(1, $this->directs->messages(self::LEARNCO, $who, $id, null, null));
            $this->refused(403, fn () => $this->directs->post(self::LEARNCO, $who, $id, 'Hello'));
        }
        $this->class5a([self::LINA]);
        self::assertTrue($this->directs->show(self::LEARNCO, self::LINA, $id)['can_write'], 'back in a class');

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::LINA);
        $this->refused(404, fn () => $this->directs->messages(self::LEARNCO, self::LINA, $id, null, null));
        self::assertSame([], $this->directs->mine(self::LEARNCO, self::LINA));
    }

    public function testACoachWhoTakesNoMessagesCanStillWriteFirst(): void
    {
        $id = $this->chat();
        $this->directs->changePreferences(self::LEARNCO, self::CARLA, ['takes_messages' => false, 'note' => ' Ask me after class. ']);

        $chat = $this->directs->show(self::LEARNCO, self::LINA, $id);
        self::assertSame([false, 'not_taking', false, 'Ask me after class.'], [$chat['can_write'], $chat['why_not'], $chat['staff']['takes_messages'], $chat['staff']['note']]);
        $this->refused(403, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, 'Hello'));
        $this->refused(403, fn () => $this->directs->open(self::LEARNCO, self::NOUR, self::CARLA));

        $first = $this->directs->open(self::LEARNCO, self::CARLA, self::NOUR)['id'];
        $this->directs->post(self::LEARNCO, self::CARLA, $first, 'Your work is ready.');
        self::assertCount(1, $this->directs->messages(self::LEARNCO, self::NOUR, $first, null, null));
        $this->refused(403, fn () => $this->directs->post(self::LEARNCO, self::NOUR, $first, 'Thank you'));
    }

    public function testTheWorkspaceCanTurnThemOffForAll(): void
    {
        $id = $this->chat();
        $this->settings->change(self::LEARNCO, self::OMAR, ['private_messages' => false]);

        foreach ([self::LINA, self::CARLA] as $who) {
            self::assertSame('off_here', $this->directs->show(self::LEARNCO, $who, $id)['why_not']);
            self::assertSame(['staff' => [], 'lists' => []], $this->directs->contacts(self::LEARNCO, $who));
            $this->refused(403, fn () => $this->directs->post(self::LEARNCO, $who, $id, 'Hello'));
        }
        self::assertFalse($this->directs->preferences(self::LEARNCO, self::CARLA)['allowed']);

        $this->settings->change(self::LEARNCO, self::OMAR, ['enabled' => false]);
        $this->refused(404, fn () => $this->directs->show(self::LEARNCO, self::LINA, $id));
    }

    public function testEachSideSeesWhomTheyCanWriteTo(): void
    {
        $lina = $this->directs->contacts(self::LEARNCO, self::LINA);
        self::assertSame([[self::CARLA, 'Carla Coach', ['Class 4B', 'Class 5A'], true, null]], array_map(
            static fn (array $s): array => [$s['profile_id'], $s['name'], array_column($s['lists'], 'en'), $s['takes_messages'], $s['usual']],
            $lina['staff']
        ));
        self::assertSame([], $lina['lists']);

        $carla = $this->directs->contacts(self::LEARNCO, self::CARLA);
        self::assertSame([], $carla['staff']);
        self::assertSame([['Class 4B', 2], ['Class 5A', 1]], array_map(static fn (array $l): array => [$l['name']['en'], $l['people']], $carla['lists']));
        self::assertSame(['Lina Learner', 'Nour Learner'], array_column($this->directs->peopleOf(self::LEARNCO, self::CARLA, $carla['lists'][0]['id']), 'name'));

        foreach ([self::OMAR, self::LINA, self::HALA] as $who) {
            $this->refused(404, fn () => $this->directs->peopleOf(self::LEARNCO, $who, $carla['lists'][0]['id']));
        }
        $this->refused(404, fn () => $this->directs->peopleOf(self::BAKERY, self::CARLA, $carla['lists'][0]['id']));
    }

    public function testReplyPrivatelyQuotesTheAnnouncementOnlyToItsAuthor(): void
    {
        $group = $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42')['id'];
        $news = $this->groups->post(self::LEARNCO, self::CARLA, $group, 'The room changed.')['id'];
        $helpers = $this->groups->post(self::LEARNCO, self::HALA, $group, 'Bring a pen.')['id'];
        $id = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];

        $line = $this->directs->post(self::LEARNCO, self::LINA, $id, 'Which one?', null, $news);
        self::assertSame(['id' => $news, 'chat_id' => $group, 'body' => 'The room changed.'], $line['quote']);
        self::assertSame('The room changed.', $this->directs->messages(self::LEARNCO, self::CARLA, $id, null, null)[0]['quote']['body'] ?? null);

        $this->refused(409, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, 'And this?', null, $helpers));
        $this->refused(409, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, 'And this?', null, $line['id']));
        $this->refused(409, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, 'And this?', null, 99999));
        $this->groups->change(self::LEARNCO, self::CARLA, $group, ['reply_privately' => false]);
        $this->refused(409, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, 'And this?', null, $news));
        $this->groups->change(self::LEARNCO, self::CARLA, $group, ['reply_privately' => true]);
        $this->settings->change(self::LEARNCO, self::OMAR, ['may_reply_privately' => false]);
        $this->refused(409, fn () => $this->directs->post(self::LEARNCO, self::LINA, $id, 'And this?', null, $news));
        self::assertCount(1, $this->directs->messages(self::LEARNCO, self::LINA, $id, null, null));
    }

    public function testUsualHoursAreInTheWorkspacesTime(): void
    {
        self::assertNull($this->staff->usual(self::LEARNCO, $this->staff->of(self::LEARNCO, self::CARLA)));
        // Sunday to Thursday, 10:00 to 15:00 in Amman, which is three hours ahead of UTC.
        $chose = $this->staff->change(self::LEARNCO, self::CARLA, ['usual_days' => [4, 0, 1, 2, 3], 'usual_from' => '10:00', 'usual_to' => '15:00']);
        self::assertSame([0, 1, 2, 3, 4], $chose['usual_days']);

        // 22 December 2026 is a Tuesday, 24 a Thursday.
        foreach ([
            '2026-12-22T06:59:00Z' => [false, '2026-12-22T07:00:00Z'],
            '2026-12-22T07:00:00Z' => [true, '2026-12-23T07:00:00Z'],
            '2026-12-22T12:00:00Z' => [false, '2026-12-23T07:00:00Z'],
            '2026-12-24T18:00:00Z' => [false, '2026-12-27T07:00:00Z'],
        ] as $when => $expected) {
            $usual = $this->staff->usual(self::LEARNCO, $chose, (int) strtotime($when));
            self::assertNotNull($usual);
            self::assertSame($expected, [$usual['now'], $usual['next']], $when);
        }

        foreach ([['usual_from' => null], ['usual_from' => '16:00'], ['usual_days' => []], ['usual_days' => [7]], ['usual_to' => '25:00'], ['takes_messages' => 'no'], ['note' => str_repeat('a', 281)], ['colour' => 'red']] as $wrong) {
            $this->refused(422, fn () => $this->staff->change(self::LEARNCO, self::CARLA, $wrong));
        }
        self::assertSame($chose, $this->staff->of(self::LEARNCO, self::CARLA));
        $none = $this->staff->change(self::LEARNCO, self::CARLA, ['usual_days' => null, 'usual_from' => null, 'usual_to' => null]);
        self::assertNull($this->staff->usual(self::LEARNCO, $none));
    }

    public function testOnlyStaffHaveChoicesAboutMessagesToThem(): void
    {
        foreach ([self::LINA, self::NOUR, self::HALA] as $who) {
            $this->refused(404, fn () => $this->directs->preferences(self::LEARNCO, $who));
            $this->refused(404, fn () => $this->directs->changePreferences(self::LEARNCO, $who, ['takes_messages' => false]));
        }
        self::assertTrue($this->directs->preferences(self::LEARNCO, self::OMAR)['takes_messages']);
    }

    public function testAppsAndKeysAreRefused(): void
    {
        $id = $this->chat();
        $handler = new PrivateDirectsApiHandler($this->directs);
        TenantContext::setTenantId(self::LEARNCO);
        $read = fn (string $type = 'access'): int => $handler->messages($this->request($type), ['id' => (string) $id])->getStatusCode();

        self::assertSame([200, 403], [$read(), $read('mcp')]);
        ActiveApiKey::set(new ActiveApiKey(1, self::LEARNCO, self::CARLA, 'personal', 'Reports', [], null));
        self::assertSame([403, 403], [$read(), $handler->contacts($this->request())->getStatusCode()]);
        ActiveApiKey::reset();
        self::assertSame(422, $handler->open($this->request(body: '{"with":"20"}'))->getStatusCode());
        self::assertSame(200, $handler->open($this->request(body: '{"with":20}'))->getStatusCode());
        self::assertSame(201, $handler->open($this->request(body: '{"with":22}'))->getStatusCode());
    }

    // ── Learnco ──────────────────────────────────────────────────────────────

    /** Lina's chat with Carla, with one message in it. */
    private function chat(): int
    {
        $id = $this->directs->open(self::LEARNCO, self::LINA, self::CARLA)['id'];
        $this->directs->post(self::LEARNCO, self::LINA, $id, 'Good morning');

        return $id;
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

    private function request(string $type = 'access', string $body = ''): Request
    {
        $request = new Request($body === '' ? 'GET' : 'POST', '/api/me/private-chats/direct', ['Content-Type' => 'application/json'], $body);
        $request->user = (object) ['profile_id' => self::CARLA, 'type' => $type];

        return $request;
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
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
    }
}
