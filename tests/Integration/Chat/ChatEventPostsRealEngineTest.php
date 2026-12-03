<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\GrantedPermissions;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatWebhooksApiHandler;
use Whity\Core\Chat\ChannelRepository;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatEventPosts;
use Whity\Core\Chat\ChatLinks;
use Whity\Core\Chat\ChatRecordLinks;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\ChatWebhooks;
use Whity\Core\Events\PublicEvents;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;

/**
 * Whity events in a channel on the real schema (design section 47 §6,
 * WHIT-1504; migration 402): who chooses them, what a post says to whom, and
 * that an event that comes twice is posted once.
 */
final class ChatEventPostsRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    /** Made the channel, and sees deals. */
    private const AWSS = 11;
    /** In the channel, and sees no deals. */
    private const EMAD = 12;
    private const ADMIN = 13;

    private PDO $pdo;
    private ChatService $chat;
    private ChatWebhooksApiHandler $handler;
    private ChatEventPosts $posts;
    private GrantedPermissions $permissions;
    private int $channel = 0;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::A);
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->permissions = new GrantedPermissions();
        $this->permissions->grants = [self::AWSS => [CorePermissions::DEALS_READ, CorePermissions::DEALS_MANAGE, CorePermissions::QUOTES_READ]];
        $access = $this->permissions->chatRecordAccess($this->pdo);
        $settings = new TenantSettingsRepository($this->pdo);
        $repo = new ChatRepository($this->pdo);
        // Nobody set this Whity's address: the cards need none.
        $links = new ChatLinks($this->pdo, $settings, new ChatRecordLinks($this->pdo, $access, ''));
        $this->chat = new ChatService($repo, isAdmin: static fn (int $tenantId, int $profileId): bool => $profileId === self::ADMIN, links: $links);
        $store = new ArraySharedStore();
        $this->posts = new ChatEventPosts($this->pdo, $this->chat, $access, $store);
        $this->handler = new ChatWebhooksApiHandler(new ChatWebhooks($this->pdo, $this->chat), $repo, $store, $this->posts);
        $channels = new ChatChannels($this->chat, new ChannelRepository($this->pdo, $repo), $settings, static fn (): string => 'en');
        $this->channel = $channels->create(self::A, ChatViewer::person(self::AWSS), 'sales', '', 'public', [self::EMAD]);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAWonDealIsPostedOnceAndEachReaderSeesWhatTheyMay(): void
    {
        self::assertSame(['deal.won'], $this->on($this->ok($this->choose(self::AWSS, ['deal.won']))));
        $this->posts->happened('deal.won', $this->deal(), 'e-1');
        $this->posts->happened('deal.won', $this->deal(), 'e-1');
        $this->posts->happened('deal.lost', $this->deal(), 'e-2');

        $mine = $this->posted(self::AWSS);
        self::assertCount(1, $mine);
        self::assertSame([['type' => 'bot', 'name' => 'Whity'], 'Deal won', 'deal.won', false], [$mine[0]['author'], $mine[0]['body'], $mine[0]['posted'], $mine[0]['can_edit']]);
        self::assertSame(['New ovens', '/sales/deals/3'], [$mine[0]['preview']['title'], $mine[0]['preview']['href']]);

        $theirs = $this->posted(self::EMAD);
        self::assertSame('Deal won', $theirs[0]['body']);
        self::assertNull($theirs[0]['preview']);
        self::assertStringNotContainsString('New ovens', (string) json_encode($theirs));

        // Won again later is another event.
        $this->posts->happened('deal.won', $this->deal(), 'e-3');
        self::assertCount(2, $this->posted(self::AWSS));
    }

    public function testAForwardedPostKeepsItsCard(): void
    {
        $this->ok($this->choose(self::AWSS, ['deal.won']));
        $this->posts->happened('deal.won', $this->deal(), 'e-1');
        $to = $this->chat->createGroup(self::A, ChatViewer::person(self::AWSS), 'Ovens', [self::EMAD], null);
        $sent = $this->chat->forward(self::A, ChatViewer::person(self::AWSS), (int) $this->posted(self::AWSS)[0]['id'], $to);
        self::assertSame(['Whity', 'deal.won', 'New ovens'], [$sent['forwarded_from'], $sent['posted'], $sent['preview']['title'] ?? null]);
    }

    public function testPeopleChooseOnlyWhatTheyMaySeeThemselves(): void
    {
        $names = array_column($this->ok($this->choose(self::AWSS, ['deal.won'])), 'name');
        self::assertContains('quote.accepted', $names);
        self::assertNotContains('invoice.paid', $names);
        self::assertSame(403, $this->choose(self::AWSS, ['deal.won', 'deal.lost', 'invoice.paid'])->getStatusCode());
        self::assertSame(['deal.won'], $this->on($this->ok($this->list(self::AWSS))), 'all or nothing');
        self::assertSame(422, $this->choose(self::AWSS, ['user.deleted'])->getStatusCode());
        self::assertSame(422, $this->choose(self::AWSS, [['deal.won']])->getStatusCode());
        self::assertSame(403, $this->choose(self::EMAD, [])->getStatusCode(), 'they don\'t look after it');
        self::assertSame(403, $this->list(self::EMAD)->getStatusCode());

        // An admin who sees no deals finds it on, and may only turn it off.
        self::assertSame(['deal.won'], array_column($this->ok($this->list(self::ADMIN)), 'name'));
        self::assertSame([], $this->ok($this->choose(self::ADMIN, [])));
        $this->posts->happened('deal.won', $this->deal(), 'e-1');
        self::assertSame([], $this->posted(self::AWSS));
        $said = array_filter($this->lines(self::AWSS), static fn (array $m): bool => ($m['event']['event'] ?? null) === 'news_changed');
        self::assertCount(2, $said);
    }

    public function testWhatIsNotNewsIsNotPosted(): void
    {
        $this->permissions->grants[self::AWSS] = array_values(array_unique(array_column(PublicEvents::ALL, 'permission')));
        $this->ok($this->choose(self::AWSS, array_keys(PublicEvents::ALL)));
        $this->posts->happened('invoice.issued', ['tenant_id' => self::A, 'invoice_id' => 7, 'kind' => 'sale_credit'], 'e-1');
        $this->posts->happened('deal.won', ['tenant_id' => self::B] + $this->deal(), 'e-2');
        $this->posts->happened('item.low', ['tenant_id' => self::A, 'variant_id' => 999], 'e-3');
        self::assertSame([], $this->posted(self::AWSS));
        $this->posts->happened('invoice.issued', ['tenant_id' => self::A, 'invoice_id' => 7, 'kind' => 'sale'], 'e-4');
        self::assertCount(1, $this->posted(self::AWSS));

        $this->pdo->exec("UPDATE chats SET archived_at = CURRENT_TIMESTAMP WHERE conversation_id = {$this->channel}");
        $this->posts->happened('deal.won', $this->deal(), 'e-5');
        self::assertSame(409, $this->choose(self::AWSS, [])->getStatusCode());
        self::assertCount(1, $this->posted(self::AWSS));
    }

    public function testARushStopsAtTheLimit(): void
    {
        $this->ok($this->choose(self::AWSS, ['deal.created']));
        for ($i = 0; $i < 65; $i++) {
            $this->posts->happened('deal.created', $this->deal(), 'e-' . $i);
        }
        $count = $this->pdo->query("SELECT COUNT(*) FROM messages WHERE source = 'chat.webhook'");
        self::assertNotFalse($count);
        self::assertSame(60, (int) $count->fetchColumn());
    }

    /** @return array<string, mixed> */
    private function deal(): array
    {
        return ['tenant_id' => self::A, 'deal_id' => 3, 'title' => 'New ovens', 'status' => 'won'];
    }

    private function list(int $who): Response
    {
        return $this->handler->events($this->as($who), ['id' => (string) $this->channel]);
    }

    /** @param array<array-key, mixed> $events */
    private function choose(int $who, array $events): Response
    {
        return $this->handler->events($this->as($who, ['events' => $events]), ['id' => (string) $this->channel]);
    }

    /**
     * @param list<array{name: string, on: bool}> $events
     * @return list<string>
     */
    private function on(array $events): array
    {
        return array_column(array_filter($events, static fn (array $e): bool => $e['on']), 'name');
    }

    /** @return list<array<string, mixed>> */
    private function lines(int $who): array
    {
        return $this->chat->messages(self::A, ChatViewer::person($who), $this->channel, null, null, 50);
    }

    /** @return list<array<string, mixed>> */
    private function posted(int $who): array
    {
        return array_values(array_filter($this->lines($who), static fn (array $m): bool => ($m['author']['type'] ?? null) === 'bot'));
    }

    /** @param array<string, mixed>|null $body */
    private function as(int $profileId, ?array $body = null): Request
    {
        $request = new Request($body === null ? 'GET' : 'PUT', '/x', ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
    }

    private function ok(Response $response): mixed
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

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
        foreach ([self::AWSS => 'Awss Haddad', self::EMAD => 'Emad Nasser', self::ADMIN => 'Amro Saleh'] as $id => $name) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, " . self::A . ", {$role}, 'active', 'member', CURRENT_TIMESTAMP)");
        }
        $pdo->exec("INSERT INTO crm_pipelines (id, tenant_id, name) VALUES (1, 1, 'Sales')");
        $pdo->exec("INSERT INTO crm_stages (id, tenant_id, pipeline_id, name, position) VALUES (1, 1, 1, 'New', 1)");
        $pdo->exec("INSERT INTO crm_deals (id, tenant_id, number, title, pipeline_id, stage_id, value_minor, currency, owner_profile_id) VALUES (3, 1, 'D-3', 'New ovens', 1, 1, 900, 'USD', " . self::AWSS . ')');
    }
}
