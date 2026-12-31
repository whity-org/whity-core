<?php

declare(strict_types=1);

namespace Tests\Api;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\SearchApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Search\MessagesSearchSource;
use Whity\Core\Search\SearchContext;
use Whity\Core\Search\SearchIndex;
use Whity\Core\Search\SearchService;
use Whity\Core\Tenant\TenantContext;

/**
 * Search finds what was written in the chats a person is in, and to customers
 * by those who may read that (WHIT-2300). Nothing else in Chat changes a result.
 */
final class SearchMessagesRealEngineTest extends TestCase
{
    private const ME   = 101;
    private const PEER = 202;
    private const SEARCHES = ['walnut', 'walnut cake', 'walnutt cake', 'orders walnut', 'maya walnut', 'message walnut', 'walnut december', 'pistachio walnut', 'bakers', 'maya', 'maya pistachio'];

    private PDO $pdo;
    private int $next = 1000;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Elsewhere', 'elsewhere')");
        $this->pdo->exec("INSERT INTO roles (id, name, description, tenant_id, created_at) VALUES (301, 'member', '', 0, CURRENT_TIMESTAMP)");
        foreach ([self::ME => 'Rana Example', self::PEER => 'Omar Example'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
            foreach ([1, 2] as $tenant) {
                $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, is_primary, created_at) VALUES (?, ?, 301, 'active', true, CURRENT_TIMESTAMP)")->execute([$id, $tenant]);
            }
        }
        $this->chat(1, 'group', 'Orders', [self::ME, self::PEER]);
        $this->chat(2, 'channel', 'Bakers', [self::ME], visibility: 'public');
        $this->customer(20, 'Maya');
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAPersonFindsWhatWasWrittenWhereTheyAre(): void
    {
        $group    = $this->line(1, 'The pistachio cake is ready');
        $reply    = $this->line(1, 'Pistachio again on Sunday', root: $group);
        $channel  = $this->line(2, 'كيك الفستق جاهز');
        $customer = $this->line(20, 'Is there pistachio in it?', source: 'email', kind: 'inbound');

        self::assertEqualsCanonicalizing([$group, $reply], $this->ids('pistachio')['chat']);
        self::assertSame([$customer], $this->ids('pistachio')['message']);
        self::assertSame([$customer], $this->ids('maya pistachio')['message'], 'by who wrote and what they said');
        self::assertSame([$channel], $this->ids('فستق')['chat']);

        $found = $this->search('pistachio again')[0]['results'][0];
        self::assertSame(['Orders', 'Pistachio again on Sunday', "/chat?c=1&m={$reply}&t={$group}"], [$found['title'], $found['subtitle'], $found['url']]);
        self::assertSame('inside', $found['why'][0]['reason']);
        self::assertSame("/chat?c=20&k=customer&m={$customer}", $this->search('maya pistachio')[0]['results'][0]['url']);

        // Their own gate each.
        self::assertSame(['chat'], array_keys($this->ids('pistachio', [MessagesSearchSource::IN_THE_CHAT])));
        self::assertSame(['message'], array_keys($this->ids('pistachio', [CorePermissions::MESSAGES_READ])));
        self::assertSame([], $this->ids('pistachio', []));
    }

    /** What a person may not open is not found, and changes neither what is, nor its order, nor why. */
    public function testNothingOutOfReachIsFoundOrHintedAt(): void
    {
        $this->line(1, 'The pistachio cake is ready');
        $this->line(20, 'Is there pistachio in it?', source: 'email', kind: 'inbound');
        $before = $this->everything();
        $text   = 'Walnut cake for Maya and the bakers';

        $this->chat(3, 'group', 'Walnut', [self::PEER]);
        $this->chat(4, 'channel', 'Walnut orders', [self::PEER], visibility: 'public');
        $this->chat(5, 'direct', null, [self::ME, self::PEER]);
        $this->chat(6, 'group', 'Walnut bakers', [self::ME, self::PEER]);
        $this->pdo->exec('UPDATE chat_members SET removed_at = CURRENT_TIMESTAMP WHERE conversation_id = 6 AND profile_id = ' . self::ME);
        $this->chat(7, 'group', 'Walnut', [self::ME], tenant: 2);
        $this->pdo->exec("INSERT INTO conversations (id, tenant_id, channel, kind, subject, contact_address, status) VALUES (8, 1, 'chat', 'private', 'Walnut', '', 'open')");
        foreach ([3 => 'a group they are not in', 4 => 'a channel they have not joined', 5 => 'a talk between two', 6 => 'a group they were taken out of', 8 => 'a private chat'] as $chat => $what) {
            $this->line($chat, $text);
            self::assertSame($before, $this->everything(), $what);
        }
        $this->line(7, $text, tenant: 2);
        self::assertSame($before, $this->everything(), 'another workspace');

        $this->line(1, $text, meta: ['held' => ['by' => ['id' => self::PEER]]]);
        self::assertSame($before, $this->everything(), 'a line that waits to be approved');
        $this->line(1, $text, source: 'chat.system');
        self::assertSame($before, $this->everything(), 'a line Whity wrote');
        $gone = $this->line(1, $text);
        self::assertNotSame($before, $this->everything(), 'there, it is found: the rule decides, not the words');
        $this->pdo->exec("UPDATE messages SET deleted_at = CURRENT_TIMESTAMP WHERE id = {$gone}");
        self::assertSame($before, $this->everything(), 'a deleted line');
        $this->line(20, $text, source: 'person', kind: 'note');
        self::assertSame($before, $this->everything(), 'a note about a customer');
    }

    public function testNobodyFindsWhatWasWrittenBeforeTheyMayReadOrAfterTheyLeft(): void
    {
        $early = $this->line(1, 'Early walnut');
        $late  = $this->line(1, 'Late walnut');
        self::assertCount(2, $this->ids('walnut')['chat']);

        $this->pdo->exec("UPDATE chat_members SET reads_after_message_id = {$early} WHERE conversation_id = 1 AND profile_id = " . self::ME);
        self::assertSame([$late], $this->ids('walnut')['chat']);

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE tenant_id = 1 AND profile_id = " . self::ME);
        self::assertArrayNotHasKey('chat', $this->ids('walnut'));
    }

    /** Narrowed by a time: only what is from then, and no time is offered because of what they can't see. */
    public function testATimeLeavesOnlyWhatIsFromThen(): void
    {
        $dated = function (int $chat, string $text, string $when, int $tenant = 1): int {
            $id = $this->line($chat, $text, tenant: $tenant);
            $this->pdo->prepare('UPDATE messages SET created_at = ? WHERE id = ?')->execute([gmdate('Y-m-d H:i:s', (int) strtotime($when)), $id]);

            return $id;
        };
        $new = $dated(1, 'Walnut cake', 'now');
        $dated(1, 'Walnut bread', '-3 years');
        $this->chat(3, 'group', 'Walnut', [self::PEER]);
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $handler = new SearchApiHandler($this->service(), $roles);
        TenantContext::setTenantId(1);
        $ask = static function (string $more) use ($handler): array {
            $request = new Request('GET', "/api/search?q=walnut{$more}", [], '');
            $request->user = (object) ['profile_id' => self::ME, 'type' => 'access'];
            $response = $handler->search($request);
            $body = json_decode($response->getBody(), true);

            return [$response->getStatusCode(), array_map(intval(...), array_column($body['data'][0]['results'] ?? [], 'id')), $body['times'] ?? null];
        };

        [$status, $all, $times] = $ask('');
        self::assertSame([200, 2], [$status, count($all)]);
        self::assertSame(['this_week', 'this_month', 'this_year'], $times);
        self::assertSame([200, [$new], []], $ask('&time=this_month'), 'all of them are from then: nothing more to leave out');
        $dated(3, 'Walnut pie', 'first day of last month');
        self::assertSame($times, $ask('')[2]);
        self::assertSame([200, [], []], $ask('&time=last_month'));
        self::assertSame(422, $ask('&time=someday')[0]);
    }

    /** An assistant isn't in the person's chats. What it may read of customers follows its own scope. */
    public function testAnAssistantNeverSearchesThePersonsChats(): void
    {
        $this->line(1, 'Walnut cake');
        $this->line(20, 'Walnut?', source: 'email', kind: 'inbound');
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $handler = new SearchApiHandler($this->service(), $roles);
        TenantContext::setTenantId(1);
        $types = static function (array $claims) use ($handler): array {
            $request = new Request('GET', '/api/search?q=walnut', [], '');
            $request->user = (object) (['profile_id' => self::ME] + $claims);

            return [
                array_column(json_decode($handler->search($request)->getBody(), true)['data'], 'type'),
                array_column(json_decode($handler->types($request)->getBody(), true)['data'], 'type'),
            ];
        };

        [$found, $offered] = $types(['type' => 'access']);
        self::assertEqualsCanonicalizing(['chat', 'message'], $found);
        self::assertSame(['message', 'chat'], $offered);
        self::assertSame([['message'], ['message']], $types(['type' => 'mcp', 'principal_kind' => 'user', 'scope' => ['tools:call', 'messages:read']]));
        self::assertSame([[], []], $types(['type' => 'mcp', 'principal_kind' => 'user', 'scope' => ['tools:call', 'documents:read']]));
        self::assertSame([[], []], $types(['type' => 'mcp', 'principal_kind' => 'ai-agent', 'scope' => ['grant:messages:read=off']]));
    }

    public function testTheDatabaseUsesTheIndexThatChatHas(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql' || !SearchIndex::hasText($this->pdo, 'messages')) {
            self::markTestSkipped('PostgreSQL with pg_trgm only.');
        }
        $this->pdo->exec('SET enable_seqscan = off');
        $plan = $this->pdo->query('EXPLAIN SELECT x.id FROM messages x WHERE ' . SearchIndex::foldedText('messages', 'x') . " ~ 'walnut'");
        self::assertNotFalse($plan);
        self::assertStringContainsString('messages_words_idx', implode("\n", $plan->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return list<list<array<string, mixed>>> */
    private function everything(): array
    {
        return array_map(fn (string $typed): array => $this->search($typed), self::SEARCHES);
    }

    /**
     * @param list<string>|null $may
     * @return array<string, list<int>>
     */
    private function ids(string $typed, ?array $may = null): array
    {
        $ids = [];
        foreach ($this->search($typed, $may) as $group) {
            $ids[$group['type']] = array_map(intval(...), array_column($group['results'], 'id'));
        }

        return $ids;
    }

    /**
     * @param list<string>|null $may
     * @return list<array<string, mixed>>
     */
    private function search(string $typed, ?array $may = null): array
    {
        return $this->service()->search(new SearchContext(1, self::ME, static fn (string $p): bool => $may === null || in_array($p, $may, true)), $typed, now: new \DateTimeImmutable('2026-12-31 09:00:00'));
    }

    private function service(): SearchService
    {
        return new SearchService(fn (): array => [new MessagesSearchSource($this->pdo), new MessagesSearchSource($this->pdo, team: true)]);
    }

    /** @param list<int> $people */
    private function chat(int $id, string $type, ?string $name, array $people, int $tenant = 1, string $visibility = 'private'): void
    {
        $this->pdo->prepare("INSERT INTO conversations (id, tenant_id, channel, kind, subject, contact_address, status) VALUES (?, ?, 'chat', 'team', ?, '', 'open')")->execute([$id, $tenant, $name]);
        $this->pdo->prepare('INSERT INTO chats (conversation_id, tenant_id, type, visibility) VALUES (?, ?, ?, ?)')->execute([$id, $tenant, $type, $visibility]);
        foreach ($people as $person) {
            $this->pdo->prepare('INSERT INTO chat_members (tenant_id, conversation_id, profile_id) VALUES (?, ?, ?)')->execute([$tenant, $id, $person]);
        }
    }

    private function customer(int $id, string $name): void
    {
        $this->pdo->prepare("INSERT INTO conversations (id, tenant_id, channel, contact_name, contact_address, status) VALUES (?, 1, 'email', ?, 'maya@sunrise.example', 'open')")->execute([$id, $name]);
    }

    /** @param array<string, mixed> $meta */
    private function line(int $chat, string $text, string $source = 'chat.person', string $kind = 'note', ?int $root = null, array $meta = [], int $tenant = 1): int
    {
        $this->pdo->prepare("INSERT INTO messages (id, tenant_id, conversation_id, kind, author_profile_id, source, body_text, status, chat_meta, thread_root_id, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, '2026-12-20 10:00:00')")
            ->execute([++$this->next, $tenant, $chat, $kind, $kind === 'inbound' ? null : self::PEER, $source, $text, $kind === 'inbound' ? 'received' : 'noted', (string) json_encode((object) $meta), $root]);

        return $this->next;
    }
}
