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
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatSearch;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\ChatWebhooks;
use Whity\Core\Request;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Sdk\Http\Response;

/**
 * Incoming webhooks on the real schema (design section 47 §6, WHIT-1501;
 * migration 399): who makes them, what an address can do, and how what a
 * program posted looks and behaves in the channel.
 */
final class ChatWebhooksRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    private const AWSS = 11;
    private const EMAD = 12;
    /** Works in the other workspace. */
    private const AHMAD = 20;

    private PDO $pdo;
    private ChatService $chat;
    private ChatApiHandler $handler;
    private ChatWebhooksApiHandler $webhooks;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $repo = new ChatRepository($this->pdo);
        $this->chat = new ChatService($repo);
        $this->handler = new ChatApiHandler(
            $this->chat,
            new ChatInbox($this->pdo, $this->chat),
            channels: new ChatChannels($this->chat, new ChannelRepository($this->pdo, $repo), new TenantSettingsRepository($this->pdo), static fn (): string => 'en'),
        );
        $this->webhooks = new ChatWebhooksApiHandler(new ChatWebhooks($this->pdo, $this->chat), $repo, new ArraySharedStore());
        $this->in(self::A);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAProgramPostsUnderItsName(): void
    {
        $chat = $this->channel(self::AWSS, 'orders', 'public', [self::EMAD]);
        $made = $this->make($chat, ' Online  shop ');
        self::assertSame('Online shop', $made['name']);
        self::assertStringContainsString('/api/v1/public/chat-webhooks/wch_', $made['address']);
        self::assertTrue(EnforceTenantIsolation::pathBypassesTenantResolution((string) parse_url($made['address'], PHP_URL_PATH)));
        self::assertFalse(EnforceTenantIsolation::pathBypassesTenantResolution('/api/v1/chat/chats/1/webhooks'));

        $answer = $this->send($made['address'], ['text' => 'Order <https://shop.example/7|7> is *paid* <!channel>', 'username' => 'Awss Haddad', 'channel' => '#general']);
        self::assertSame([200, 'ok'], [$answer->getStatusCode(), (string) $answer->getBody()]);

        $lines = $this->lines(self::EMAD, $chat);
        $last = self::last($lines);
        self::assertSame(['type' => 'bot', 'name' => 'Online shop'], $last['author']);
        self::assertSame('Order 7 (https://shop.example/7) is *paid* @channel', $last['body']);
        self::assertSame([], $last['mentions']);
        self::assertSame(['message', 'posted', false], [$last['kind'], $last['status'], $last['can_edit']]);
        $system = array_values(array_filter($lines, static fn (array $m): bool => ($m['event']['event'] ?? null) === 'webhook_added'));
        self::assertSame('Online shop', $system[0]['event']['title'] ?? null);

        $list = $this->listed(self::AWSS, $chat);
        self::assertSame(['Online shop', 'Awss Haddad'], [$list[0]['name'], $list[0]['made_by']['name']]);
        self::assertNotNull($list[0]['last_used_at']);
        self::assertStringNotContainsString(substr($made['address'], -20), (string) json_encode($list), 'the address is shown once');
        $kept = $this->pdo->query('SELECT secret_hash, prefix FROM chat_webhooks');
        self::assertNotFalse($kept);
        self::assertStringNotContainsString((string) substr($made['address'], -20), (string) json_encode($kept->fetchAll(PDO::FETCH_ASSOC)));
    }

    public function testOnlyThoseWhoLookAfterTheChannelMakeAndDeleteThem(): void
    {
        $chat = $this->channel(self::AWSS, 'orders', 'public', [self::EMAD]);
        $made = $this->make($chat, 'Shop');
        $id = ['id' => (string) $chat];
        self::assertSame(403, $this->webhooks->create($this->as(self::EMAD, ['name' => 'Mine']), $id)->getStatusCode());
        self::assertSame(403, $this->webhooks->list($this->as(self::EMAD), $id)->getStatusCode());
        self::assertSame(403, $this->webhooks->delete($this->as(self::EMAD, [], 'DELETE'), $id + ['webhook' => (string) $made['id']])->getStatusCode());
        self::assertSame(422, $this->webhooks->create($this->as(self::AWSS, ['name' => '  ']), $id)->getStatusCode());

        $agent = $this->as(self::AWSS, ['name' => 'By an agent']);
        $agent->user = (object) ['profile_id' => self::AWSS, 'principal_kind' => McpPrincipal::KIND_AGENT];
        self::assertSame(403, $this->webhooks->create($agent, $id)->getStatusCode());

        $this->in(self::B);
        self::assertSame(404, $this->webhooks->list($this->as(self::AHMAD), $id)->getStatusCode());
        $this->in(self::A);

        for ($i = 2; $i <= ChatWebhooks::MAX_PER_CHANNEL; $i++) {
            $this->make($chat, "Shop {$i}");
        }
        self::assertSame(422, $this->webhooks->create($this->as(self::AWSS, ['name' => 'One more']), $id)->getStatusCode());
    }

    public function testADeletedOrWrongAddressPostsNothing(): void
    {
        $chat = $this->channel(self::AWSS, 'orders', 'public');
        $made = $this->make($chat, 'Shop');
        $this->send($made['address'], ['text' => 'Before']);
        $before = count($this->lines(self::AWSS, $chat));

        $this->ok($this->webhooks->delete($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $chat, 'webhook' => (string) $made['id']]));
        self::assertSame(404, $this->send($made['address'], ['text' => 'After'])->getStatusCode());
        self::assertSame(404, $this->send('/x/wch_' . str_repeat('A', 40), ['text' => 'Guess'])->getStatusCode());
        self::assertSame(404, $this->send('/x/anything', ['text' => 'Guess'])->getStatusCode());

        $lines = $this->lines(self::AWSS, $chat);
        self::assertCount($before, $lines);
        self::assertSame('Shop', self::last($lines)['author']['name'], 'what it posted keeps its name');
    }

    public function testEmptyLongAndTooManyPosts(): void
    {
        $chat = $this->channel(self::AWSS, 'orders', 'public');
        $address = $this->make($chat, 'Shop')['address'];
        self::assertSame(400, $this->send($address, ['text' => '  '])->getStatusCode());
        self::assertSame(400, $this->send($address, ['something' => 'else'])->getStatusCode());
        self::assertSame(200, $this->send($address, ['text' => str_repeat('ن', 5000)])->getStatusCode());
        $lines = $this->lines(self::AWSS, $chat);
        self::assertSame(4000, mb_strlen((string) self::last($lines)['body']));

        for ($i = 4; $i <= 60; $i++) {
            self::assertSame(200, $this->send($address, ['text' => "{$i}"])->getStatusCode());
        }
        self::assertSame(429, $this->send($address, ['text' => 'too many'])->getStatusCode());
        self::assertSame(200, $this->send($this->make($chat, 'Other')['address'], ['text' => 'not held back'])->getStatusCode());
    }

    public function testAnArchivedChannelTakesNothing(): void
    {
        $chat = $this->channel(self::AWSS, 'orders', 'public');
        $address = $this->make($chat, 'Shop')['address'];
        $this->pdo->exec("UPDATE chats SET archived_at = CURRENT_TIMESTAMP WHERE conversation_id = {$chat}");
        $answer = $this->send($address, ['text' => 'Hello']);
        self::assertSame([410, 'This channel is archived.'], [$answer->getStatusCode(), (string) $answer->getBody()]);
    }

    public function testWhatAProgramPostedIsUnreadFoundForwardedAndTidied(): void
    {
        $chat = $this->channel(self::AWSS, 'orders', 'public', [self::EMAD]);
        $address = $this->make($chat, 'Shop')['address'];
        $this->send($address, ['text' => 'Order 7 is paid']);
        $lines = $this->lines(self::EMAD, $chat);
        $id = (int) self::last($lines)['id'];

        self::assertSame(1, (new ChatRepository($this->pdo))->unreadLines(self::A, $chat, $id - 1, self::AWSS), 'also for the person who made it');

        $found = (new ChatSearch($this->pdo, $this->chat))->find(self::A, ChatViewer::person(self::EMAD), false, ['q' => 'paid from:Shop'])['data'];
        self::assertSame([$id], array_column($found, 'id'));
        self::assertSame(['name' => 'Shop', 'agent' => false], $found[0]['author']);

        // Somebody quotes it and passes it on: it keeps its name.
        $reply = $this->ok($this->handler->post($this->as(self::EMAD, ['body' => 'Thanks', 'reply_to' => $id]), ['id' => (string) $chat]), 201);
        self::assertSame('Shop', $reply['reply_to']['author_name']);
        $to = $this->channel(self::EMAD, 'kitchen', 'public');
        $forwarded = $this->ok($this->handler->forward($this->as(self::EMAD, ['chat_id' => $to]), ['id' => (string) $id]), 201);
        self::assertSame('Shop', $forwarded['forwarded_from']);

        // Emad is only in the channel; Awss made it.
        $of = fn (int $who): array => array_column($this->lines($who, $chat), null, 'id')[$id];
        self::assertFalse($of(self::EMAD)['can_delete']);
        self::assertTrue($of(self::AWSS)['can_delete']);
        self::assertSame(403, $this->handler->deleteMessage($this->as(self::EMAD, [], 'DELETE'), ['id' => (string) $id])->getStatusCode());
        self::assertSame(403, $this->handler->edit($this->as(self::AWSS, ['body' => 'Mine now'], 'PATCH'), ['id' => (string) $id])->getStatusCode());
        $this->ok($this->handler->deleteMessage($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $id]));
        self::assertTrue($of(self::EMAD)['deleted']);
    }

    /** @return array{id: int, name: string, address: string} */
    private function make(int $chat, string $name): array
    {
        return $this->ok($this->webhooks->create($this->as(self::AWSS, ['name' => $name]), ['id' => (string) $chat]), 201);
    }

    /**
     * As the program does: no session, no workspace.
     *
     * @param array<string, mixed> $body
     */
    private function send(string $address, array $body): Response
    {
        TenantContext::reset();
        $answer = $this->webhooks->receive(
            new Request('POST', '/x', ['Content-Type' => 'application/json'], (string) json_encode($body)),
            ['secret' => basename($address)],
        );
        $this->in(self::A);

        return $answer;
    }

    /** @return list<array<string, mixed>> */
    private function lines(int $who, int $chat): array
    {
        return $this->chat->messages(self::A, ChatViewer::person($who), $chat, null, null, ChatService::PAGE);
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @return array<string, mixed>
     */
    private static function last(array $lines): array
    {
        self::assertNotSame([], $lines);

        return $lines[count($lines) - 1];
    }

    /** @return list<array<string, mixed>> */
    private function listed(int $who, int $chat): array
    {
        return $this->ok($this->webhooks->list($this->as($who), ['id' => (string) $chat]));
    }

    /** @param list<int> $people */
    private function channel(int $who, string $name, string $visibility, array $people = []): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'channel', 'title' => $name, 'visibility' => $visibility, 'people' => $people])), 201)['id'];
    }

    private function in(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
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
        foreach ([self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser', self::AHMAD => 'Ahmad Khalil'] as $id => $name) {
            $tenant = $id === self::AHMAD ? self::B : self::A;
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, {$tenant}, {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
    }
}
