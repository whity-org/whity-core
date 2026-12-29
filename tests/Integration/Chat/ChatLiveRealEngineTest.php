<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Auth\JwtParser;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;

/**
 * Live chat on the real schema (design section 47 §4, WHIT-1495; migration
 * 392): a nudge says which chat changed and never what was written, goes only
 * to the people in it, and a failing hub costs nobody their message; a message
 * sent twice is there once; and people show as active to their own team only,
 * for as long as they want to.
 */
final class ChatLiveRealEngineTest extends TestCase
{
    private const SECRET = 'a_test_secret_of_at_least_32_characters';
    private const A = 1;
    private const B = 2;
    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    private const AHMAD = 20;

    private PDO $pdo;
    private ChatApiHandler $handler;
    private int $chat = 0;

    /** @var list<array{topics: list<string>, data: array<string, mixed>}> */
    private array $sent = [];
    private bool $hubFails = false;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $hub = new RealtimeHub(self::SECRET, function (array $topics, string $data): void {
            if ($this->hubFails) {
                throw new \RuntimeException('no hub');
            }
            $this->sent[] = ['topics' => $topics, 'data' => (array) json_decode($data, true)];
        });
        $chat = new ChatService(new ChatRepository($this->pdo), null, new DatabaseSharedStore($this->pdo), null, null, null, $hub);
        $this->handler = new ChatApiHandler($chat, live: $hub);
        $this->in(self::A);
        $this->chat = (int) $this->ok($this->handler->create($this->as(self::AMRO, ['type' => 'group', 'title' => 'Abdali team', 'people' => [self::AWSS, self::EMAD]])), 201)['id'];
        $this->sent = [];
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testANudgeNamesTheChatAndNeverTheWords(): void
    {
        $this->say(self::AMRO, 'The bank card PIN is in the safe');

        self::assertSame([self::AMRO, self::AWSS, self::EMAD], $this->told('message'));
        foreach ($this->sent as $nudge) {
            self::assertSame(['chat', 'kind'], array_keys($nudge['data']));
            self::assertSame($this->chat, $nudge['data']['chat']);
        }
    }

    public function testEveryChangeToAMessageIsTold(): void
    {
        $id = ['id' => (string) $this->say(self::AMRO, 'Oven 2 is fixed')];
        $changes = [
            'edit' => fn (): Response => $this->handler->edit($this->as(self::AMRO, ['body' => 'Oven 3 is fixed']), $id),
            'react' => fn (): Response => $this->handler->react($this->as(self::AWSS, ['emoji' => '🎉']), $id),
            'pin' => fn (): Response => $this->handler->pinMessage($this->as(self::AWSS, ['pinned' => true]), $id),
            'delete' => fn (): Response => $this->handler->deleteMessage($this->as(self::AMRO, [], 'DELETE'), $id),
        ];
        foreach ($changes as $name => $change) {
            $this->sent = [];
            $this->ok($change());
            self::assertSame([self::AMRO, self::AWSS, self::EMAD], $this->told('message'), $name);
        }
    }

    public function testSomeoneRemovedHearsThatOnceAndNothingAfter(): void
    {
        $members = $this->ok($this->handler->show($this->as(self::AMRO), $this->id()))['members'];
        $emad = array_values(array_filter($members, static fn (array $m): bool => ($m['profile_id'] ?? 0) === self::EMAD))[0];
        $this->handler->removeMember($this->as(self::AMRO, [], 'DELETE'), $this->id() + ['member' => (string) $emad['member_id']]);
        self::assertContains(self::EMAD, $this->told('message'), 'their list drops the chat');

        $this->sent = [];
        $this->say(self::AMRO, 'Just us now');
        self::assertSame([self::AMRO, self::AWSS], $this->told('message'));
    }

    public function testTypingIsToldToTheOthersAndReadingToAnotherPersonOnlyInADirectChat(): void
    {
        $this->ok($this->handler->typing($this->as(self::AWSS), $this->id()));
        self::assertSame([self::AMRO, self::EMAD], $this->told('typing'));

        $last = $this->say(self::AMRO, 'Good morning');
        $this->sent = [];
        $this->ok($this->handler->markRead($this->as(self::AWSS, ['message_id' => $last]), $this->id()));
        self::assertSame([self::AWSS], $this->told('read'));

        $this->sent = [];
        $this->ok($this->handler->markRead($this->as(self::AWSS, ['message_id' => $last]), $this->id()));
        self::assertSame([], $this->sent, 'nothing new was read');

        $direct = ['id' => (string) $this->ok($this->handler->create($this->as(self::AMRO, ['type' => 'direct', 'profile_id' => self::AWSS])), 201)['id']];
        $hello = $this->ok($this->handler->post($this->as(self::AMRO, ['body' => 'Hello']), $direct), 201)['id'];
        $this->sent = [];
        $this->ok($this->handler->markRead($this->as(self::AWSS, ['message_id' => $hello]), $direct));
        self::assertSame([self::AMRO, self::AWSS], $this->told('read'));
    }

    public function testAMessageIsSentWhenTheHubIsNotThere(): void
    {
        $this->hubFails = true;
        $id = $this->say(self::AMRO, 'Still here');
        self::assertContains($id, array_column($this->ok($this->handler->show($this->as(self::AWSS), $this->id()))['messages'], 'id'));
    }

    public function testAPersonsTokenOpensTheirOwnTopicInThisWorkspaceAndNothingElse(): void
    {
        $live = $this->ok($this->handler->liveToken($this->as(self::AWSS)));
        $claims = json_decode((string) json_encode(JWT::decode($live['token'], new Key(self::SECRET, 'HS256'))), true);
        self::assertSame(['subscribe'], $claims['authorization_details'][0]['actions']);
        // Their own topic, and the one under it that says their access ended.
        self::assertSame([$live['topics'][0], $live['topics'][0] . '/access'], $live['topics']);
        self::assertSame(array_map(static fn (string $t): array => ['match' => $t], $live['topics']), $claims['authorization_details'][0]['topics']);
        self::assertLessThanOrEqual(time() + RealtimeHub::TOKEN_SECONDS, $claims['exp']);

        // It is the topic this person is nudged on, and nobody else's.
        $this->sent = [];
        $this->say(self::AMRO, 'Hi');
        self::assertContains($live['topics'][0], $this->topicsSent());
        self::assertNotSame($live['topics'], $this->ok($this->handler->liveToken($this->as(self::AMRO)))['topics']);

        $this->in(self::B);
        self::assertSame(403, $this->handler->liveToken($this->as(self::AWSS))->getStatusCode(), 'not staff there');

        // A listener's token is not a session.
        self::assertNull((new JwtParser(self::SECRET))->parse($live['token']));
    }

    public function testAMessageSentAgainIsThereOnce(): void
    {
        $body = ['body' => 'Order 12 is ready', 'client_id' => 'b2b1c6f0-1111-4222-8333-444455556666'];
        $first = $this->ok($this->handler->post($this->as(self::AMRO, $body), $this->id()), 201);
        $this->sent = [];
        $again = $this->ok($this->handler->post($this->as(self::AMRO, $body), $this->id()), 201);

        self::assertSame($first['id'], $again['id']);
        self::assertSame($body['client_id'], $first['client_id']);
        self::assertSame([], $this->sent);
        $seen = array_values(array_filter(
            $this->ok($this->handler->show($this->as(self::AWSS), $this->id()))['messages'],
            static fn (array $m): bool => $m['body'] === 'Order 12 is ready',
        ));
        self::assertCount(1, $seen);
        self::assertNull($seen[0]['client_id'], 'only the sender needs it');

        // The id is the sender's own: the same one from someone else is another message.
        self::assertNotSame($first['id'], $this->ok($this->handler->post($this->as(self::AWSS, $body), $this->id()), 201)['id']);
        self::assertSame(422, $this->handler->post($this->as(self::AMRO, ['body' => 'x', 'client_id' => 'no spaces!']), $this->id())->getStatusCode());
    }

    public function testTheSameMessageSentTwiceAtOnceIsSavedOnce(): void
    {
        // What a race reaches: the second insert finds the first one's row.
        $repo = new ChatRepository($this->pdo);
        $insert = fn (): ?int => $repo->insertMessage(self::A, $this->chat, self::AMRO, false, 'chat.person', 'Once', [], 'noted', null, null, true, 'same-client-id');
        $id = $insert();
        self::assertNotNull($id);
        self::assertNull($insert());
        self::assertSame($id, $repo->sentBefore(self::A, $this->chat, self::AMRO, 'same-client-id'));
    }

    public function testPeopleShowAsActiveToTheirOwnTeamUntilTheyStopOrSayNo(): void
    {
        self::assertSame([self::AMRO], $this->active(self::AMRO));
        self::assertSame([self::AMRO, self::AWSS], $this->active(self::AWSS));

        $this->in(self::B);
        self::assertSame([self::AHMAD], $this->active(self::AHMAD), 'another workspace sees its own people');
        $this->in(self::A);

        // Closed the app a while ago.
        $this->pdo->prepare('UPDATE chat_presence SET active_until = :at WHERE profile_id = :id AND tenant_id = :tid')
            ->execute([':at' => gmdate('Y-m-d H:i:s', time() - 1), ':id' => self::AMRO, ':tid' => self::A]);
        self::assertSame([self::AWSS], $this->active(self::AWSS));

        // Turned off: gone at once, and later beats do not bring them back.
        $off = $this->ok($this->handler->preferences($this->as(self::AWSS, ['show_active' => false], 'PUT')));
        self::assertSame(['auto', false], [$off['layout'], $off['show_active']]);
        self::assertSame([self::AMRO], $this->active(self::AMRO));
        self::assertSame([self::AMRO], $this->active(self::AWSS));
        $this->ok($this->handler->preferences($this->as(self::AWSS, ['show_active' => true], 'PUT')));
        self::assertSame([self::AMRO, self::AWSS], $this->active(self::AWSS));
    }

    public function testSomeoneWhoLeftTheWorkspaceIsNotActiveInIt(): void
    {
        $this->active(self::EMAD);
        $this->pdo->prepare("UPDATE memberships SET status = 'suspended' WHERE profile_id = :id")->execute([':id' => self::EMAD]);
        self::assertSame([self::AMRO], $this->active(self::AMRO));
        self::assertSame(403, $this->handler->here($this->as(self::EMAD, [], 'POST'))->getStatusCode());
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    private function in(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    /** @return list<int> */
    private function active(int $who): array
    {
        return $this->ok($this->handler->here($this->as($who, [], 'POST')))['active'];
    }

    /** @return list<string> */
    private function topicsSent(): array
    {
        return array_merge([], ...array_column($this->sent, 'topics'));
    }

    /** @return list<int> who heard a nudge of this kind, in order */
    private function told(string $kind): array
    {
        $who = [];
        foreach ($this->sent as $nudge) {
            if ($nudge['data']['kind'] === $kind) {
                foreach ($nudge['topics'] as $topic) {
                    self::assertStringContainsString('/workspaces/' . self::A . '/people/', $topic);
                    $who[] = (int) substr($topic, (int) strrpos($topic, '/') + 1);
                }
            }
        }
        $who = array_values(array_unique($who));
        sort($who);

        return $who;
    }

    private function say(int $who, string $body): int
    {
        return (int) $this->ok($this->handler->post($this->as($who, ['body' => $body]), $this->id()), 201)['id'];
    }

    /** @return array<string, string> */
    private function id(): array
    {
        return ['id' => (string) $this->chat];
    }

    /** @param array<string, mixed> $body */
    private function as(int $profileId, array $body = [], ?string $method = null): Request
    {
        $method ??= $body === [] ? 'GET' : 'POST';
        $request = new Request($method, '/x', ['Content-Type' => 'application/json'], $body === [] ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function ok(Response $response, int $status = 200): mixed
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());

        return json_decode((string) $response->getBody(), true)['data'];
    }

    private function seed(): void
    {
        $pdo = $this->pdo;
        $pdo->exec("INSERT OR IGNORE INTO tenants (id, name, slug) VALUES (0, 'system', 'system')");
        $pdo->exec('INSERT INTO tenants (id, name, slug) VALUES (' . self::A . ", 'Example Bakery', 'bakery'), (" . self::B . ", 'Example Clinic', 'clinic')");
        $stmt = $pdo->prepare("SELECT id FROM roles WHERE name = 'user' AND tenant_id IS NULL");
        $stmt->execute();
        $role = (int) $stmt->fetchColumn();
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser', self::AHMAD => 'Ahmad Khalil'] as $id => $name) {
            $tenant = $id === self::AHMAD ? self::B : self::A;
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}
