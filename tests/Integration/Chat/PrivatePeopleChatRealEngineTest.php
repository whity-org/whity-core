<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Api\ChatWebhooksApiHandler;
use Whity\Core\Chat\ChannelRepository;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatNavConditions;
use Whity\Core\Chat\ChatPersonal;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatSearch;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\ChatWebhooks;
use Whity\Core\Chat\HeldLinesInboxSource;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Http\Response;

/**
 * Private people are not part of team chat, for anybody (WHIT-1740,
 * {@see \Whity\Core\Chat\ChatAudience}).
 *
 * The school is Learnco. The learner was in a group, a direct chat and the
 * general channel before the role became private.
 */
final class PrivatePeopleChatRealEngineTest extends TestCase
{
    private const SCHOOL = 1;
    private const TALA = 10;
    private const SAMI = 11;
    private const LEARNER = 12;

    private PDO $pdo;
    private ChatRepository $repo;
    private ChatService $chat;
    private ChatApiHandler $handler;
    private ChatWebhooksApiHandler $webhooks;
    private int $group = 0;
    private int $direct = 0;
    private int $message = 0;

    /** @var list<string> topics the hub was told */
    private array $told = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Learnco', 'learnco')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (100, 'teacher', '', 1, CURRENT_TIMESTAMP), (101, 'learner', '', 1, CURRENT_TIMESTAMP)");
        foreach ([self::TALA => ['Tala Teacher', 100], self::SAMI => ['Sami Staff', 100], self::LEARNER => ['Lina Learner', 101]] as $id => [$name, $role]) {
            $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
        SchemaFromMigrations::syncSequences($this->pdo);

        $hub = new RealtimeHub('a_test_secret_of_at_least_32_characters', function (array $topics): void {
            array_push($this->told, ...$topics);
        });
        $store = new DatabaseSharedStore($this->pdo);
        $this->repo = new ChatRepository($this->pdo);
        $this->chat = new ChatService($this->repo, null, $store, null, null, null, $hub);
        $this->handler = new ChatApiHandler(
            $this->chat,
            new ChatInbox($this->pdo, $this->chat),
            live: $hub,
            channels: new ChatChannels($this->chat, new ChannelRepository($this->pdo, $this->repo), new TenantSettingsRepository($this->pdo), static fn (int $tenantId): string => 'en'),
            everywhere: new ChatSearch($this->pdo, $this->chat),
            personal: new ChatPersonal($this->pdo, new AwayService($this->pdo)),
        );
        $this->webhooks = new ChatWebhooksApiHandler(new ChatWebhooks($this->pdo, $this->chat), $this->repo, $store);
        TenantContext::setTenantId(self::SCHOOL);

        $tala = ChatViewer::person(self::TALA);
        $this->group = $this->chat->createGroup(self::SCHOOL, $tala, 'Year one', [self::SAMI, self::LEARNER], null);
        $this->direct = $this->chat->directWithPerson(self::SCHOOL, $tala, self::LEARNER);
        $this->message = (int) $this->ok($this->handler->post($this->as(self::LEARNER, ['body' => 'timetable please']), ['id' => (string) $this->group]), 201)['id'];
        $this->pdo->exec("UPDATE roles SET private_set_by = 'admin' WHERE id = 101");
        $this->told = [];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /**
     * Every chat route in public/index.php, so a new one is covered by being
     * registered. The live line also carries plugin topics, so it has its own test below.
     */
    public function testEveryChatRouteIsClosedToThem(): void
    {
        $code = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        preg_match_all('/register\(\s*\'(\w+)\',\s*\'(\/api\/chat\/[^\']+)\',\s*\[\$(\w+), \'(\w+)\'\]/', $code, $routes, PREG_SET_ORDER);
        self::assertSame(substr_count($code, "'/api/chat/"), count($routes), 'a chat route is registered in a way this test does not read');

        foreach ($routes as [, $method, $path, $handler, $action]) {
            if ($action === 'liveToken') {
                continue;
            }
            self::assertContains($handler, ['chatHandler', 'chatWebhooksHandler'], $path);
            $to = $handler === 'chatHandler' ? $this->handler : $this->webhooks;
            $params = ['id' => (string) (str_contains($path, 'messages/') ? $this->message : $this->group), 'member' => '1', 'webhook' => '1', 'hash' => str_repeat('a', 64), 'kind' => 'reply'];
            foreach ([null, 1] as $agent) {
                $status = $to->{$action}($this->as(self::LEARNER, ['body' => 'x'], $method, $path, $agent), $params)->getStatusCode();
                self::assertSame(403, $status, "{$method} {$path}" . ($agent === null ? '' : ' for their agent'));
            }
        }
    }

    public function testTheyAreNotAmongThePeopleToTalkWith(): void
    {
        self::assertSame([self::SAMI, self::TALA], array_column($this->ok($this->handler->directory($this->as(self::TALA)))['people'], 'id'));

        $id = ['id' => (string) $this->group];
        self::assertSame(422, $this->handler->create($this->as(self::TALA, ['type' => 'group', 'title' => 'New', 'people' => [self::LEARNER]]))->getStatusCode());
        self::assertSame(422, $this->handler->create($this->as(self::TALA, ['type' => 'direct', 'profile_id' => self::LEARNER]))->getStatusCode());
        self::assertSame(422, $this->handler->addMember($this->as(self::TALA, ['profile_id' => self::LEARNER]), $id)->getStatusCode());
    }

    public function testAnEarlierPlaceInAChatGivesThemNothing(): void
    {
        $learner = ChatViewer::person(self::LEARNER);

        self::assertSame([], $this->chat->list(self::SCHOOL, $learner));
        self::assertSame([], (new ChatSearch($this->pdo, $this->chat))->find(self::SCHOOL, $learner, false, ['q' => 'timetable'])['data']);
        self::assertNotSame([], (new ChatSearch($this->pdo, $this->chat))->find(self::SCHOOL, ChatViewer::person(self::SAMI), false, ['q' => 'timetable'])['data']);
        foreach ([$this->group, $this->direct] as $chat) {
            try {
                $this->chat->show(self::SCHOOL, $learner, $chat);
                self::fail('the chat opened');
            } catch (\Whity\Core\Chat\ChatException $e) {
                self::assertSame(404, $e->status());
            }
        }
    }

    public function testStaffKeepTheGroupWithoutThemAndNobodyTellsThemAnything(): void
    {
        $group = $this->ok($this->handler->show($this->as(self::TALA), ['id' => (string) $this->group]));
        self::assertSame(['Tala Teacher', 'Sami Staff'], array_column($group['members'], 'name'));
        self::assertContains('timetable please', array_column($group['messages'], 'body'), 'what was written stays');

        $this->ok($this->handler->post($this->as(self::TALA, ['body' => 'Term starts Sunday', 'mentions' => [['type' => 'person', 'id' => self::LEARNER]]]), ['id' => (string) $this->group]), 201);

        self::assertNotSame([], $this->told);
        self::assertSame([], array_filter($this->told, static fn (string $topic): bool => preg_match('/\b' . self::LEARNER . '$/', $topic) === 1));
        self::assertSame([], $this->chat->repository()->membersOf(self::SCHOOL, [$this->direct])[$this->direct][1] ?? []);
    }

    public function testAnOldDirectChatKeepsItsNameAndTakesNoNewMessage(): void
    {
        $list = array_column($this->ok($this->handler->list($this->as(self::TALA))), null, 'id');
        self::assertSame('Lina Learner', $list[$this->direct]['title']);

        $sent = $this->handler->post($this->as(self::TALA, ['body' => 'Hello']), ['id' => (string) $this->direct]);
        self::assertSame(403, $sent->getStatusCode());
    }

    public function testTheChannelsEverybodyIsInLeaveThemOut(): void
    {
        $channels = new ChannelRepository($this->pdo, $this->repo);
        $general = $channels->create(self::SCHOOL, 'general', '', 'public', true, null);
        self::assertNotNull($general);
        $this->pdo->exec("UPDATE roles SET private_set_by = NULL WHERE id = 101");
        $channels->addStaff(self::SCHOOL);
        self::assertSame([self::TALA, self::SAMI, self::LEARNER], $this->inChannel($general), 'before the role is private');

        $this->pdo->exec("UPDATE roles SET private_set_by = 'admin' WHERE id = 101");
        $listed = $this->ok($this->handler->browseChannels($this->as(self::TALA)));

        self::assertSame([self::TALA, self::SAMI], $this->inChannel($general));
        self::assertSame(2, array_column($listed, null, 'id')[$general]['people_count']);
    }

    public function testTheLiveLineCarriesNoChatForThem(): void
    {
        self::assertSame(403, $this->handler->liveToken($this->as(self::LEARNER))->getStatusCode());
        // Their own topic, and the one that says their access ended.
        self::assertCount(2, $this->ok($this->handler->liveToken($this->as(self::TALA)))['topics']);
    }

    public function testChatIsNotInTheirMenuOrTheirInbox(): void
    {
        self::assertFalse((new ChatNavConditions($this->repo))->isStaff(self::LEARNER, self::SCHOOL));
        self::assertTrue((new ChatNavConditions($this->repo))->isStaff(self::TALA, self::SCHOOL));
        self::assertSame(0, (new HeldLinesInboxSource($this->pdo))->count(self::SCHOOL, self::LEARNER, true));
    }

    public function testSomebodyWhoAlsoTeachesIsStaff(): void
    {
        $this->pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, is_primary, created_at) VALUES (12, 1, 100, 'active', 'member', FALSE, CURRENT_TIMESTAMP)");

        self::assertCount(2, $this->ok($this->handler->list($this->as(self::LEARNER))));
        $this->ok($this->handler->post($this->as(self::TALA, ['body' => 'Welcome']), ['id' => (string) $this->direct]), 201);
    }

    /** @return list<int> */
    private function inChannel(int $chat): array
    {
        $rows = $this->pdo->query("SELECT profile_id FROM chat_members WHERE conversation_id = {$chat} AND removed_at IS NULL ORDER BY profile_id");
        self::assertNotFalse($rows);

        return array_values(array_map(intval(...), $rows->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @param array<string, mixed> $body */
    private function as(int $person, array $body = [], string $method = 'GET', string $path = '/x', ?int $agent = null): Request
    {
        $request = new Request($body === [] ? $method : ($method === 'GET' ? 'POST' : $method), $path, ['Content-Type' => 'application/json'], (string) json_encode($body));
        $user = ['profile_id' => $person, 'tenant_id' => self::SCHOOL];
        if ($agent !== null) {
            $user += ['principal_kind' => McpPrincipal::KIND_AGENT, 'agent_principal_id' => 'agent:' . $agent];
        }
        $request->user = (object) $user;

        return $request;
    }

    private function ok(Response $response, int $status = 200): mixed
    {
        self::assertSame($status, $response->getStatusCode(), $response->getBody());

        return json_decode($response->getBody(), true)['data'];
    }
}
