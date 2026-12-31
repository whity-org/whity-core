<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Core\Chat\ChannelRepository;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatSearch;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatThreads;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Request;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Rbac\PermissionResolver;

/**
 * Keeping up on the real schema (design section 47 §6, WHIT-1498; migration
 * 396): search finds what a person could open and nothing else, Threads holds
 * what concerns them, and marking a chat unread is theirs alone.
 */
final class ChatKeepingUpRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    /** Reads customer conversations too. */
    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    /** Works in the other workspace. */
    private const AHMAD = 20;

    private PDO $pdo;
    private ChatService $chat;
    private ChatSearch $search;
    private ChatApiHandler $handler;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $repo = new ChatRepository($this->pdo);
        $this->chat = new ChatService($repo);
        $this->search = new ChatSearch($this->pdo, $this->chat);
        $permissions = $this->createStub(PermissionResolver::class);
        $permissions->method('hasPermission')->willReturnCallback(static fn (int $profileId): bool => $profileId === self::AMRO);
        $this->handler = new ChatApiHandler(
            $this->chat,
            new ChatInbox($this->pdo, $this->chat),
            $permissions,
            channels: new ChatChannels($this->chat, new ChannelRepository($this->pdo, $repo), new TenantSettingsRepository($this->pdo), static fn (): string => 'en'),
            everywhere: $this->search,
            threads: new ChatThreads($this->pdo, $this->chat, $repo),
        );
        $this->in(self::A);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    // ── Search ───────────────────────────────────────────────────────────────

    public function testSearchFindsOnlyWhatThePersonCouldOpen(): void
    {
        $open = $this->channel(self::AWSS, 'delivery', 'public');
        $closed = $this->channel(self::AWSS, 'salaries', 'private');
        $pair = $this->direct(self::AWSS, self::EMAD);
        $this->say(self::AWSS, $open, 'The flour order is late');
        $this->say(self::AWSS, $closed, 'Flour bonus for Emad');
        $this->say(self::EMAD, $pair, 'flour again?');
        $this->customer('Sara', 'Do you sell flour?');

        self::assertSame(['flour again?', 'Flour bonus for Emad', 'The flour order is late'], $this->find(self::AWSS, 'flour'));
        self::assertSame(['flour again?', 'The flour order is late'], $this->find(self::EMAD, 'FLOUR'), 'a private channel stays private');
        self::assertSame(['Do you sell flour?', 'The flour order is late'], $this->find(self::AMRO, 'flour'), 'a public channel not joined, and customers for who reads them');

        $this->in(self::B);
        self::assertSame([], $this->find(self::AHMAD, 'flour'));
    }

    public function testHistoryFromBeforeSomeoneMayReadIsNotFound(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $old = $this->say(self::AWSS, $chat, 'oven one');
        $this->say(self::AWSS, $chat, 'oven two');
        $this->pdo->exec("UPDATE chat_members SET reads_after_message_id = {$old} WHERE conversation_id = {$chat} AND profile_id = " . self::EMAD);
        self::assertSame(['oven two'], $this->find(self::EMAD, 'oven'));

        $this->pdo->exec("UPDATE chat_members SET removed_at = CURRENT_TIMESTAMP WHERE conversation_id = {$chat} AND profile_id = " . self::EMAD);
        self::assertSame([], $this->find(self::EMAD, 'oven'));
    }

    public function testDeletedAndSystemLinesAreNotFound(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $gone = $this->say(self::AWSS, $chat, 'a secret oven');
        $this->ok($this->handler->deleteMessage($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $gone]));
        self::assertSame([], $this->find(self::AWSS, 'oven'));
        self::assertSame([], $this->find(self::AWSS, 'Awss'));
    }

    public function testArabicMatchesWithoutMarksInAnyLetterFormAndInsideWords(): void
    {
        $chat = $this->group(self::AWSS, 'المخبز', [self::EMAD]);
        $this->say(self::AWSS, $chat, 'وصل الطَّحِينُ إلى المدرسة يا أحمد');

        foreach (['طحين', 'الطحين', 'مدرسه', 'احمد', 'الى المدرسة', 'أحمد طحين'] as $q) {
            self::assertCount(1, $this->find(self::EMAD, $q), $q);
        }
        self::assertSame([], $this->find(self::EMAD, 'خبز'));
        self::assertCount(1, $this->ok($this->handler->search($this->get(self::EMAD, '/x?q=' . rawurlencode('مدرسه طحين')), ['id' => (string) $chat])), 'in one chat too');
    }

    public function testTypedOperatorsNarrowTheSearch(): void
    {
        $delivery = $this->channel(self::AWSS, 'delivery', 'public');
        $ovens = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $pair = $this->direct(self::EMAD, self::AWSS);
        $one = $this->say(self::AWSS, $delivery, 'van one');
        $two = $this->say(self::EMAD, $ovens, 'van two is here');
        $this->say(self::EMAD, $pair, 'van three');
        $this->pdo->exec("UPDATE messages SET created_at = '2026-11-01 22:30:00' WHERE id = {$one}");
        $this->pdo->exec("UPDATE messages SET created_at = '2026-11-20 08:00:00' WHERE id = {$two}");

        self::assertSame(['van one'], $this->find(self::AWSS, 'van from:me'));
        self::assertSame(['van three', 'van two is here'], $this->find(self::AWSS, 'van from:@emad'));
        self::assertSame(['van two is here'], $this->find(self::AWSS, 'van from:"Emad Nasser" in:ovens'));
        self::assertSame(['van one'], $this->find(self::AWSS, 'in:#delivery'));
        self::assertSame(['van three'], $this->find(self::AWSS, 'van in:emad'), 'a direct chat goes by the other person');
        self::assertSame(['van one'], $this->find(self::AWSS, 'van before:2026-11-20'));
        self::assertSame(['van two is here'], $this->find(self::AWSS, 'van after:2026-11-20 before:2026-11-21'));
        self::assertSame(['van two is here'], $this->find(self::AWSS, '"two is"'));
        self::assertSame([], $this->find(self::AWSS, '"is two"'));
        self::assertSame(['van two is here'], $this->find(self::AWSS, 'van من:emad في:ovens'));

        // Where the person is, it was already 2 November.
        self::assertSame([], $this->find(self::AWSS, 'van before:2026-11-02', '&tz=Asia/Amman'));
        self::assertSame(['van one'], $this->find(self::AWSS, 'van before:2026-11-02'));

        self::assertSame(422, $this->handler->searchEverywhere($this->get(self::AWSS, '/x?q=' . rawurlencode('van before:tomorrow')))->getStatusCode());
    }

    public function testButtonsAskTheSameAndPagesFollow(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $other = $this->group(self::AWSS, 'Vans', [self::EMAD]);
        $this->say(self::EMAD, $other, 'elsewhere');
        for ($i = 1; $i <= 32; $i++) {
            $last = $this->say(self::EMAD, $chat, "batch {$i}");
        }
        $this->pdo->exec('INSERT INTO chat_attachments (tenant_id, conversation_id, message_id, kind) VALUES (' . self::A . ", {$chat}, {$last}, 'file')");

        self::assertSame(['batch 32'], $this->find(self::AWSS, '', '&has=file'));
        self::assertSame(['batch 32'], $this->find(self::AWSS, 'has:file'));
        self::assertSame(['elsewhere'], $this->find(self::AWSS, '', "&from=12&in={$other}"));
        self::assertSame([], $this->find(self::AWSS, ''), 'nothing asked, nothing found');

        $first = $this->answer(self::AWSS, '/x?q=batch');
        self::assertSame([30, true], [count($first['data']), $first['more']]);
        $rest = $this->answer(self::AWSS, '/x?q=batch&cursor=' . $first['data'][29]['id']);
        self::assertSame([['batch 2', 'batch 1'], false], [array_column($rest['data'], 'body'), $rest['more']]);
        self::assertSame(['id' => $chat, 'kind' => 'team', 'type' => 'group', 'title' => 'Ovens'], [...['id' => 0, 'kind' => '', 'type' => '', 'title' => ''], ...$first['data'][0]['chat']]);
        self::assertSame(['name' => 'Emad Nasser', 'agent' => false], $first['data'][0]['author']);
    }

    public function testWhatIsTypedIsTakenApart(): void
    {
        self::assertSame(
            ['words' => ['late', 'https://example.com/a', 'the van'], 'from' => ['Emad Nasser'], 'in' => ['delivery'], 'before' => [], 'after' => ['2026-01-01'], 'file' => true],
            ChatSearch::parse('late from:"Emad Nasser" in:#delivery https://example.com/a after:2026-01-01 has:file "the van"'),
        );
        self::assertSame(['2026-11-01'], ChatSearch::parse("بعد:\u{2066}2026-11-01\u{2069}")['after']);
        self::assertSame(['has:wings', '%'], ChatSearch::parse('has:wings %')['words']);
    }

    public function testAnAgentCannotSearch(): void
    {
        $this->expectExceptionMessage('Agents can\'t search chats.');
        $this->search->find(self::A, ChatViewer::agent(5, self::AMRO, 'Nora'), true, ['q' => 'x']);
    }

    // ── Threads ──────────────────────────────────────────────────────────────

    public function testAThreadConcernsItsWriterWhoAnsweredAndWhoIsMentioned(): void
    {
        $chat = $this->group(self::AMRO, 'Ovens', [self::AWSS, self::EMAD]);
        $root = $this->say(self::AMRO, $chat, 'Who fixes oven 2?');
        $this->reply(self::AWSS, $chat, $root, 'I will');

        self::assertSame([[1, ['I will']]], $this->threads(self::AMRO), 'under your own message');
        self::assertSame([[0, ['I will']]], $this->threads(self::AWSS), 'you wrote in it, and have read it');
        self::assertSame([], $this->threads(self::EMAD));

        $this->reply(self::AWSS, $chat, $root, 'with @Emad Nasser', [['type' => 'person', 'id' => self::EMAD]]);
        self::assertSame([[1, ['I will', 'with @Emad Nasser']]], $this->threads(self::EMAD), 'mentioned: new from there on');
        self::assertSame(2, $this->threads(self::AMRO)[0][0]);
        self::assertSame([1, 0, 1], array_map(fn (int $p): int => $this->answer($p, '/x', 'inbox')['threads']['unread'], [self::AMRO, self::AWSS, self::EMAD]));
    }

    public function testReadingAndStopping(): void
    {
        $chat = $this->group(self::AMRO, 'Ovens', [self::AWSS, self::EMAD]);
        $root = $this->say(self::AMRO, $chat, 'Who fixes oven 2?');
        $reply = $this->reply(self::AWSS, $chat, $root, 'I will');
        self::assertTrue($this->thread(self::AMRO, $root)['following']);
        self::assertFalse($this->thread(self::EMAD, $root)['following']);
        self::assertLessThan($reply, $this->thread(self::AMRO, $root)['read_to'], 'the answer is still new');
        self::assertNull($this->thread(self::EMAD, $root)['read_to']);

        $this->ok($this->handler->readThread($this->as(self::AMRO, ['message_id' => $reply]), ['id' => (string) $root]));
        self::assertSame(0, $this->threads(self::AMRO)[0][0]);
        self::assertSame($reply, $this->thread(self::AMRO, $root)['read_to']);
        self::assertSame([], $this->threads(self::AMRO, '?unread=1'));

        $this->follow(self::AMRO, $root, false);
        $this->reply(self::AWSS, $chat, $root, 'Done');
        self::assertSame([], $this->threads(self::AMRO), 'another reply does not bring it back');
        $this->reply(self::AMRO, $chat, $root, 'Thanks');
        self::assertSame([[0, ['Done', 'Thanks']]], $this->threads(self::AMRO), 'writing in it does');

        $this->follow(self::EMAD, $reply, true);
        self::assertSame([[0, ['Done', 'Thanks']]], $this->threads(self::EMAD), 'followed from a reply, read so far');
        $this->reply(self::AWSS, $chat, $root, 'And oven 3');
        self::assertCount(1, $this->threads(self::EMAD, '?unread=1'));
    }

    public function testThreadsOfAChatLeftOrArchivedAreGone(): void
    {
        $chat = $this->channel(self::AWSS, 'salaries', 'private', [self::EMAD]);
        $root = $this->say(self::EMAD, $chat, 'When?');
        $this->reply(self::AWSS, $chat, $root, 'Monday');
        self::assertCount(1, $this->threads(self::EMAD));

        $this->pdo->exec("UPDATE chats SET archived_at = CURRENT_TIMESTAMP WHERE conversation_id = {$chat}");
        self::assertSame([], $this->threads(self::EMAD));
        $this->pdo->exec("UPDATE chats SET archived_at = NULL WHERE conversation_id = {$chat}");
        $this->pdo->exec("UPDATE chat_members SET removed_at = CURRENT_TIMESTAMP WHERE conversation_id = {$chat} AND profile_id = " . self::EMAD);
        self::assertSame([], $this->threads(self::EMAD));
        self::assertSame(0, $this->answer(self::EMAD, '/x', 'inbox')['threads']['unread']);
        self::assertSame(404, $this->handler->followThread($this->as(self::EMAD, ['following' => true], 'PUT'), ['id' => (string) $root])->getStatusCode());
        self::assertSame(404, $this->handler->markUnread($this->as(self::EMAD, [], 'POST'), ['id' => (string) $root])->getStatusCode());
    }

    // ── Mark unread ──────────────────────────────────────────────────────────

    public function testMarkUnreadIsThePersonsAlone(): void
    {
        $chat = $this->group(self::AWSS, 'Ovens', [self::EMAD]);
        $this->say(self::AWSS, $chat, 'one');
        $two = $this->say(self::AWSS, $chat, 'two');
        $three = $this->say(self::AWSS, $chat, 'three');
        $this->read(self::EMAD, $chat, $three);
        self::assertSame(0, $this->inbox(self::EMAD)['Ovens']['unread']);

        $this->ok($this->handler->markUnread($this->as(self::EMAD, [], 'POST'), ['id' => (string) $two]));
        self::assertSame(2, $this->inbox(self::EMAD)['Ovens']['unread']);
        $marks = $this->ok($this->handler->state($this->get(self::AWSS, '/x?after=0'), ['id' => (string) $chat]))['read_marks'];
        self::assertSame($three, array_column($marks, 'last_read_message_id', 'profile_id')[self::EMAD], 'Awss still sees it as seen');

        $this->read(self::EMAD, $chat, $three);
        self::assertSame(0, $this->inbox(self::EMAD)['Ovens']['unread'], 'reading again clears it');
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @return list<string> the bodies found, newest first */
    private function find(int $who, string $q, string $more = ''): array
    {
        return array_column($this->answer($who, '/x?q=' . rawurlencode($q) . $more)['data'], 'body');
    }

    /** @return array<string, mixed> */
    private function answer(int $who, string $path, string $of = 'searchEverywhere'): array
    {
        $request = $this->get($who, $path);
        $response = match ($of) {
            'inbox' => $this->handler->inbox($request),
            'threads' => $this->handler->threads($request),
            default => $this->handler->searchEverywhere($request),
        };
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (array) json_decode((string) $response->getBody(), true);
    }

    /**
     * @phpstan-impure
     * @return list<array{0: int, 1: list<string>}> unread and the latest replies of each thread
     */
    private function threads(int $who, string $query = ''): array
    {
        return array_values(array_map(static fn (array $t): array => [(int) $t['unread'], array_column($t['latest'], 'body')], $this->answer($who, '/x' . $query, 'threads')['data']));
    }

    /** @return array<string, mixed> */
    private function thread(int $who, int $root): array
    {
        return $this->ok($this->handler->thread($this->as($who), ['id' => (string) $root]));
    }

    private function follow(int $who, int $message, bool $following): void
    {
        $this->ok($this->handler->followThread($this->as($who, ['following' => $following], 'PUT'), ['id' => (string) $message]));
    }

    private function read(int $who, int $chat, int $message): void
    {
        $this->ok($this->handler->markRead($this->as($who, ['message_id' => $message]), ['id' => (string) $chat]));
    }

    /** @param list<int> $people */
    private function channel(int $who, string $name, string $visibility, array $people = []): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'channel', 'title' => $name, 'visibility' => $visibility, 'people' => $people])), 201)['id'];
    }

    /** @param list<int> $people */
    private function group(int $who, string $name, array $people): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'group', 'title' => $name, 'people' => $people])), 201)['id'];
    }

    private function direct(int $who, int $with): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'direct', 'profile_id' => $with])), 201)['id'];
    }

    private function customer(string $name, string $body): void
    {
        $stmt = $this->pdo->prepare("INSERT INTO conversations (tenant_id, kind, channel, status, contact_name, contact_address)
            VALUES (?, 'customer', 'email', 'open', ?, 'sara@example.com') RETURNING id");
        $stmt->execute([self::A, $name]);
        $id = (int) $stmt->fetchColumn();
        $this->pdo->prepare("INSERT INTO messages (tenant_id, conversation_id, kind, body_text, status) VALUES (?, ?, 'inbound', ?, 'received')")->execute([self::A, $id, $body]);
    }

    private function say(int $who, int $chat, string $body): int
    {
        return (int) $this->ok($this->handler->post($this->as($who, ['body' => $body]), ['id' => (string) $chat]), 201)['id'];
    }

    /** @param list<array{type: string, id: int}> $mentions */
    private function reply(int $who, int $chat, int $root, string $body, array $mentions = []): int
    {
        return (int) $this->ok($this->handler->post($this->as($who, ['body' => $body, 'thread_root' => $root, 'mentions' => $mentions]), ['id' => (string) $chat]), 201)['id'];
    }

    /** @return array<string, array<string, mixed>> the person's list, by name */
    private function inbox(int $who): array
    {
        return array_column($this->answer($who, '/x', 'inbox')['data'], null, 'title');
    }

    private function in(int $tenantId): void
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenantId);
    }

    private function get(int $profileId, string $path): Request
    {
        $request = new Request('GET', $path, [], '');
        $request->user = (object) ['profile_id' => $profileId];

        return $request;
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
