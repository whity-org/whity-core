<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\ChatApiHandler;
use Whity\Core\Chat\ChannelRepository;
use Whity\Core\Chat\ChatChannels;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Response;

/**
 * Channels on the real schema (design section 47 §5, register WC.2–WC.4,
 * WHIT-1496; migration 395): staff find, read and join public ones, nobody else
 * learns a private one is there, #general holds everyone who works here, and
 * only those who look after a channel change it.
 */
final class ChatChannelsRealEngineTest extends TestCase
{
    private const A = 1;
    private const B = 2;
    /** The admin. */
    private const AMRO = 10;
    private const AWSS = 11;
    private const EMAD = 12;
    /** Works in the other workspace. */
    private const AHMAD = 20;

    private PDO $pdo;
    private ChatService $chat;
    private ChatApiHandler $handler;
    private string $language = 'en';

    /** @var list<array{topics: list<string>, data: array<string, mixed>}> */
    private array $sent = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $hub = new RealtimeHub('a_test_secret_of_at_least_32_characters', function (array $topics, string $data): void {
            $this->sent[] = ['topics' => $topics, 'data' => (array) json_decode($data, true)];
        });
        $repo = new ChatRepository($this->pdo);
        $this->chat = new ChatService(
            $repo,
            null,
            new DatabaseSharedStore($this->pdo),
            live: $hub,
            isAdmin: static fn (int $tenantId, int $profileId): bool => $profileId === self::AMRO || $profileId === self::AHMAD,
        );
        $this->handler = new ChatApiHandler(
            $this->chat,
            new ChatInbox($this->pdo, $this->chat),
            live: $hub,
            channels: new ChatChannels($this->chat, new ChannelRepository($this->pdo, $repo), new TenantSettingsRepository($this->pdo), fn (): string => $this->language),
        );
        $this->in(self::A);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    // ── #general ─────────────────────────────────────────────────────────────

    public function testEveryoneWhoWorksHereIsInGeneralFromTheFirstLook(): void
    {
        $general = $this->inbox(self::AWSS)['general'];

        self::assertSame(['channel', 3, 0], [$general['type'], $general['people_count'], $general['unread']]);
        self::assertSame(['public', true, true, true, false], [
            $general['channel_info']['visibility'], $general['channel_info']['general'], $general['channel_info']['joined'],
            $general['channel_info']['can_post'], $general['channel_info']['can_manage'],
        ]);
        $this->inbox(self::AMRO);
        self::assertSame('1', (string) $this->value('SELECT COUNT(*) FROM chats WHERE is_general = TRUE AND tenant_id = ' . self::A));
        self::assertSame('3', (string) $this->value('SELECT COUNT(*) FROM chat_members'), 'looking again adds nobody twice');

        $this->in(self::B);
        self::assertSame(1, $this->inbox(self::AHMAD)['general']['people_count'], 'each workspace has its own');
    }

    public function testAnArabicWorkspaceGetsAnArabicName(): void
    {
        $this->language = 'ar';
        self::assertArrayHasKey('عام', $this->inbox(self::AMRO));
    }

    public function testGeneralIsMadeUnderAnotherNameWhenAChannelHasItsName(): void
    {
        $this->make(self::AWSS, 'general');
        $inbox = $this->inbox(self::AWSS);
        self::assertTrue($inbox['general-1']['channel_info']['general']);
        self::assertFalse($inbox['general']['channel_info']['general']);
    }

    public function testNewStaffJoinGeneralReadAndFormerStaffLeaveEveryChannel(): void
    {
        $general = $this->inbox(self::AMRO)['general']['id'];
        $this->make(self::AMRO, 'sales', people: [self::EMAD]);
        $this->say(self::AMRO, $general, 'Good morning');
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::EMAD);

        $inbox = $this->inbox(self::AMRO);
        self::assertSame([2, 1], [$inbox['general']['people_count'], $inbox['sales']['people_count']]);

        $this->pdo->exec("UPDATE memberships SET status = 'active' WHERE profile_id = " . self::EMAD);
        $emad = $this->inbox(self::EMAD);
        self::assertSame(0, $emad['general']['unread'], 'what was written before is not new to them');
        self::assertArrayNotHasKey('sales', $emad, 'only channels everyone joins come back by themselves');
    }

    public function testNobodyLeavesOrIsTakenOutOfGeneralAndAnAdminTurnsItOff(): void
    {
        $general = $this->inbox(self::AWSS)['general']['id'];
        $detail = $this->show(self::AMRO, $general);
        foreach ([self::AMRO => self::AWSS, self::AWSS => self::AWSS] as $by => $whom) {
            $this->refused(422, $this->handler->removeMember($this->as($by, [], 'DELETE'), ['id' => (string) $general, 'member' => (string) $this->memberId($detail, $whom)]));
        }
        $this->refused(403, $this->patch(self::AWSS, $general, ['archived' => true]));
        $this->refused(422, $this->patch(self::AMRO, $general, ['visibility' => 'private']));

        $this->ok($this->patch(self::AMRO, $general, ['title' => 'everyone-here']));
        $this->ok($this->patch(self::AMRO, $general, ['archived' => true]));
        self::assertSame([], $this->inbox(self::AWSS), 'turned off: it is not made again');
        $this->ok($this->patch(self::AMRO, $general, ['archived' => false]));
        self::assertArrayHasKey('everyone-here', $this->inbox(self::AWSS));
    }

    // ── Public and private ───────────────────────────────────────────────────

    public function testAPublicChannelIsFoundReadAndJoinedWithoutALine(): void
    {
        $sales = $this->make(self::AMRO, '#Sales Team', 'Deals and quotes');
        $hello = $this->say(self::AMRO, $sales, 'We won the catering deal');
        $found = $this->browse(self::AWSS, 'quotes');
        self::assertSame([['sales-team', 'Deals and quotes', false, 1]], array_map(static fn (array $c): array => [$c['name'], $c['topic'], $c['joined'], $c['people_count']], $found));

        $detail = $this->show(self::AWSS, $sales);
        self::assertNull($detail['my_member_id']);
        self::assertSame([false, false], [$detail['channel_info']['joined'], $detail['channel_info']['can_post']]);
        self::assertContains($hello, array_column($detail['messages'], 'id'));
        self::assertSame([], $this->ok($this->handler->state($this->as(self::AWSS), ['id' => (string) $sales]))['read_marks']);
        self::assertSame([$hello], array_column($this->ok($this->handler->search($this->get(self::AWSS, '/x?q=catering'), ['id' => (string) $sales])), 'id'));
        $this->refused(403, $this->handler->post($this->as(self::AWSS, ['body' => 'Well done']), ['id' => (string) $sales]));
        $this->refused(403, $this->handler->react($this->as(self::AWSS, ['emoji' => '🎉']), ['id' => (string) $hello]));
        self::assertArrayNotHasKey('sales-team', $this->inbox(self::AWSS));

        $before = count($detail['messages']);
        $joined = $this->ok($this->handler->joinChannel($this->as(self::AWSS, [], 'POST'), ['id' => (string) $sales]));
        self::assertTrue($joined['channel_info']['joined']);
        self::assertCount($before, $joined['messages'], 'people come and go: no line about each');
        self::assertSame(0, $this->inbox(self::AWSS)['sales-team']['unread']);
        $this->say(self::AWSS, $sales, 'Well done');

        // Leaving says nothing either, and they can come back.
        $this->ok($this->handler->removeMember($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $sales, 'member' => (string) $this->show(self::AWSS, $sales)['my_member_id']]));
        self::assertCount($before + 1, $this->show(self::AMRO, $sales)['messages']);
        $this->ok($this->handler->joinChannel($this->as(self::AWSS, [], 'POST'), ['id' => (string) $sales]));
    }

    public function testAPrivateChannelIsNotThereForAnyoneElse(): void
    {
        $pay = $this->make(self::AWSS, 'salaries', visibility: 'private', people: [self::EMAD]);
        $id = ['id' => (string) $pay];
        $line = $this->say(self::AWSS, $pay, 'The new salaries');

        // Not even the admin.
        self::assertSame([], $this->browse(self::AMRO, 'salar'));
        foreach ([
            $this->handler->show($this->as(self::AMRO), $id),
            $this->handler->messages($this->as(self::AMRO), $id),
            $this->handler->state($this->as(self::AMRO), $id),
            $this->handler->search($this->get(self::AMRO, '/x?q=new'), $id),
            $this->handler->joinChannel($this->as(self::AMRO, [], 'POST'), $id),
            $this->patch(self::AMRO, $pay, ['title' => 'pay']),
            $this->handler->post($this->as(self::AMRO, ['body' => 'Hi']), $id),
            $this->handler->thread($this->as(self::AMRO), ['id' => (string) $line]),
        ] as $i => $answer) {
            self::assertSame(404, $answer->getStatusCode(), "call {$i}");
            self::assertStringNotContainsString('salaries', (string) $answer->getBody());
        }
        self::assertArrayHasKey('salaries', $this->inbox(self::EMAD));
        $this->refused(403, $this->patch(self::AWSS, $pay, ['visibility' => 'public']));
    }

    public function testAnAdminMakesAPublicChannelPrivateAndNobodyMakesItPublicAgain(): void
    {
        $sales = $this->make(self::AWSS, 'sales');
        $this->refused(403, $this->patch(self::AWSS, $sales, ['visibility' => 'private']));
        $this->ok($this->patch(self::AMRO, $sales, ['default' => true]));
        self::assertArrayHasKey('sales', $this->inbox(self::EMAD));

        $private = $this->ok($this->patch(self::AMRO, $sales, ['visibility' => 'private']));
        self::assertSame(['private', false], [$private['channel_info']['visibility'], $private['channel_info']['default']]);
        $this->refused(422, $this->patch(self::AMRO, $sales, ['visibility' => 'public']));
        $this->refused(422, $this->patch(self::AMRO, $sales, ['default' => true]));
    }

    public function testAnAdminOutsideAChannelIsToldToJoinBeforeMakingItPrivate(): void
    {
        $sales = $this->make(self::AWSS, 'sales');
        $this->refused(409, $this->patch(self::AMRO, $sales, ['visibility' => 'private']));
        self::assertSame('public', $this->show(self::AMRO, $sales)['channel_info']['visibility']);
    }

    public function testTheOtherWorkspaceSeesNothing(): void
    {
        $sales = $this->make(self::AMRO, 'sales');
        $this->in(self::B);
        self::assertSame(['general'], array_column($this->browse(self::AHMAD), 'name'));
        $this->refused(404, $this->handler->show($this->as(self::AHMAD), ['id' => (string) $sales]));
        $this->refused(404, $this->handler->joinChannel($this->as(self::AHMAD, [], 'POST'), ['id' => (string) $sales]));
        self::assertGreaterThan(0, $this->make(self::AHMAD, 'sales'), 'the name is free there');
    }

    public function testAnAgentReadsOnlyTheChannelsItWasAddedTo(): void
    {
        $sales = $this->make(self::AMRO, 'sales');
        $agent = ChatViewer::agent(700, self::AMRO, 'Sami');
        try {
            $this->chat->show(self::A, $agent, $sales);
            self::fail('an agent read a public channel nobody added it to');
        } catch (ChatException $e) {
            self::assertSame(404, $e->status());
        }
        self::assertSame([], $this->chat->list(self::A, $agent));
    }

    // ── Names ────────────────────────────────────────────────────────────────

    public function testANameIsOnePerWorkspaceInLettersOfAnyLanguage(): void
    {
        $this->make(self::AMRO, 'فرع العبدلي');
        self::assertContains('فرع-العبدلي', array_column($this->browse(self::AMRO, 'العبدلي'), 'name'));
        $this->make(self::AWSS, 'board', visibility: 'private');
        foreach (['Board' => 409, '' => 422, '   ' => 422, 'a/b' => 422, 'it works!' => 422, str_repeat('a', 81) => 422] as $name => $status) {
            $this->refused($status, $this->handler->create($this->as(self::AMRO, ['type' => 'channel', 'title' => $name])));
        }
        $sales = $this->make(self::AMRO, 'sales');
        $this->refused(409, $this->patch(self::AMRO, $sales, ['title' => 'BOARD']));
        self::assertSame('sales', $this->show(self::AMRO, $sales)['title']);
        self::assertSame(
            '0',
            (string) $this->value("SELECT COUNT(*) FROM conversations c WHERE c.kind = 'team' AND NOT EXISTS (SELECT 1 FROM chats h WHERE h.conversation_id = c.id)"),
            'a refused name leaves nothing behind',
        );
    }

    // ── Looking after one ────────────────────────────────────────────────────

    public function testItsMakerAndTheAdminsLookAfterAChannel(): void
    {
        $sales = $this->make(self::AWSS, 'sales', people: [self::EMAD]);
        $this->refused(403, $this->patch(self::EMAD, $sales, ['topic' => 'Mine now']));
        $this->ok($this->patch(self::AWSS, $sales, ['topic' => 'Deals']));
        $changed = $this->ok($this->patch(self::AMRO, $sales, ['title' => 'deals', 'topic' => 'Deals we are working on']));
        self::assertSame(['deals', 'Deals we are working on'], [$changed['title'], $changed['channel_info']['topic']]);
        self::assertSame(
            ['created', 'topic', 'renamed', 'topic'],
            array_values(array_filter(array_map(static fn (array $m): ?string => $m['event']['event'] ?? null, $changed['messages']))),
        );

        $detail = $this->show(self::AWSS, $sales);
        $this->refused(403, $this->handler->removeMember($this->as(self::EMAD, [], 'DELETE'), ['id' => (string) $sales, 'member' => (string) $this->memberId($detail, self::AWSS)]));
        $this->ok($this->handler->removeMember($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $sales, 'member' => (string) $this->memberId($detail, self::EMAD)]));
        self::assertArrayNotHasKey('deals', $this->inbox(self::EMAD));
    }

    public function testInAChannelForAnnouncementsOthersAnswerInThreads(): void
    {
        $news = $this->make(self::AWSS, 'news', people: [self::EMAD]);
        $this->ok($this->patch(self::AWSS, $news, ['posting' => 'managers']));
        $line = $this->say(self::AWSS, $news, 'We are closed on Friday');
        $id = ['id' => (string) $news];

        self::assertFalse($this->show(self::EMAD, $news)['channel_info']['can_post']);
        $this->refused(403, $this->handler->post($this->as(self::EMAD, ['body' => 'Why?']), $id));
        $this->refused(403, $this->handler->post($this->as(self::EMAD, ['body' => 'Why?', 'thread_root' => $line, 'also_to_chat' => true]), $id));
        $this->ok($this->handler->post($this->as(self::EMAD, ['body' => 'Why?', 'thread_root' => $line]), $id), 201);

        $mine = $this->make(self::EMAD, 'emad');
        $this->refused(403, $this->handler->forward($this->as(self::EMAD, ['chat_id' => $news]), ['id' => (string) $this->say(self::EMAD, $mine, 'Look')]));
    }

    public function testAnArchivedChannelIsReadOnlyAndCanComeBack(): void
    {
        $old = $this->make(self::AWSS, 'ramadan', people: [self::EMAD]);
        $line = $this->say(self::EMAD, $old, 'Boxes are ready');
        $id = ['id' => (string) $old];
        $this->ok($this->patch(self::AWSS, $old, ['archived' => true]));

        self::assertArrayNotHasKey('ramadan', $this->inbox(self::EMAD));
        self::assertNotContains($old, array_column($this->browse(self::AMRO), 'id'));
        self::assertSame([$old], array_column($this->browse(self::AMRO, '', true), 'id'));
        self::assertContains($line, array_column($this->show(self::AMRO, $old)['messages'], 'id'));
        $message = ['id' => (string) $line];
        foreach ([
            $this->handler->post($this->as(self::EMAD, ['body' => 'One more']), $id),
            $this->handler->edit($this->as(self::EMAD, ['body' => 'Edited']), $message),
            $this->handler->deleteMessage($this->as(self::EMAD, [], 'DELETE'), $message),
            $this->handler->react($this->as(self::EMAD, ['emoji' => '🎉']), $message),
            $this->handler->pinMessage($this->as(self::EMAD, ['pinned' => true]), $message),
            $this->handler->addMember($this->as(self::EMAD, ['profile_id' => self::AMRO]), $id),
            $this->handler->joinChannel($this->as(self::AMRO, [], 'POST'), $id),
            $this->patch(self::AWSS, $old, ['topic' => 'Old']),
        ] as $i => $answer) {
            self::assertSame(409, $answer->getStatusCode(), "call {$i}: " . $answer->getBody());
        }
        $this->refused(403, $this->patch(self::EMAD, $old, ['archived' => false]));
        $this->ok($this->patch(self::AWSS, $old, ['archived' => false]));
        $this->say(self::EMAD, $old, 'One more');
    }

    public function testAdminsChooseWhoMakesChannels(): void
    {
        $this->refused(403, $this->handler->channelSettings($this->as(self::AWSS, ['admins_only' => true], 'PUT')));
        $this->ok($this->handler->channelSettings($this->as(self::AMRO, ['admins_only' => true], 'PUT')));
        $this->refused(403, $this->handler->create($this->as(self::AWSS, ['type' => 'channel', 'title' => 'sales'])));
        $answer = json_decode((string) $this->handler->browseChannels($this->get(self::AWSS, '/x'))->getBody(), true);
        self::assertSame([false, false, true], [$answer['can_create'], $answer['can_administer'], $answer['admins_only']]);
        self::assertGreaterThan(0, $this->make(self::AMRO, 'sales'));
    }

    public function testAnAdminAddsEveryoneAndWhoeverLeftStaysOut(): void
    {
        $news = $this->make(self::AMRO, 'news', people: [self::AWSS]);
        $this->ok($this->handler->removeMember($this->as(self::AWSS, [], 'DELETE'), ['id' => (string) $news, 'member' => (string) $this->show(self::AWSS, $news)['my_member_id']]));
        $this->ok($this->patch(self::AMRO, $news, ['default' => true]));

        self::assertArrayHasKey('news', $this->inbox(self::EMAD));
        self::assertArrayNotHasKey('news', $this->inbox(self::AWSS));
    }

    // ── Messages ─────────────────────────────────────────────────────────────

    public function testAMessageLinksOnlyTheChannelsItsAuthorSees(): void
    {
        $general = $this->inbox(self::AMRO)['general']['id'];
        $sales = $this->make(self::AMRO, 'sales');
        $pay = $this->make(self::AWSS, 'salaries', visibility: 'private');
        $links = [['type' => 'channel', 'id' => $sales], ['type' => 'channel', 'id' => $pay], ['type' => 'everyone', 'id' => 0], ['type' => 'channel', 'id' => 99999]];
        $posted = $this->ok($this->handler->post($this->as(self::AMRO, ['body' => '@everyone see #sales and #salaries', 'mentions' => $links]), ['id' => (string) $general]), 201);
        self::assertSame([['everyone', 'everyone'], ['channel', 'sales']], array_map(static fn (array $m): array => [$m['type'], $m['name']], $posted['mentions']));

        $edited = $this->ok($this->handler->edit($this->as(self::AMRO, ['body' => 'See #sales']), ['id' => (string) $posted['id']]));
        self::assertSame(['sales'], array_column($edited['mentions'], 'name'));
    }

    public function testOnlyThoseInAChannelHearThatItChanged(): void
    {
        $pay = $this->make(self::AWSS, 'salaries', visibility: 'private', people: [self::EMAD]);
        $this->sent = [];
        $this->say(self::AWSS, $pay, 'The new salaries');
        $topics = implode("\n", array_merge([], ...array_column($this->sent, 'topics')));
        self::assertStringContainsString('/people/' . self::EMAD, $topics);
        self::assertStringNotContainsString('/people/' . self::AMRO, $topics);
    }

    // ── A person's own choices ───────────────────────────────────────────────

    public function testALayoutIsAutoUntilChosenAndTheSectionsKeepTheirOrder(): void
    {
        $usual = ['starred', 'channels', 'direct', 'customers', 'agents'];
        $first = $this->ok($this->handler->preferences($this->as(self::AWSS)));
        self::assertSame(['auto', $usual, []], [$first['layout'], $first['sections']['order'], $first['sections']['folded']]);

        $this->ok($this->handler->preferences($this->as(self::AWSS, ['layout' => 'bubbles'], 'PUT')));
        $next = $this->ok($this->handler->preferences($this->as(self::AWSS, ['sections' => ['order' => ['direct', 'nonsense', 'direct', 'channels'], 'folded' => ['agents', 7]]], 'PUT')));
        self::assertSame('bubbles', $next['layout']);
        self::assertSame(['direct', 'channels', 'starred', 'customers', 'agents'], $next['sections']['order']);
        self::assertSame(['agents'], $next['sections']['folded']);
        self::assertSame('auto', $this->ok($this->handler->preferences($this->as(self::AWSS, ['layout' => 'auto'], 'PUT')))['layout']);
        $this->refused(422, $this->handler->preferences($this->as(self::AWSS, ['layout' => 'sideways'], 'PUT')));
        self::assertSame('auto', $this->ok($this->handler->preferences($this->as(self::EMAD)))['layout']);
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /** @param list<int> $people */
    private function make(int $who, string $name, string $topic = '', string $visibility = 'public', array $people = []): int
    {
        return (int) $this->ok($this->handler->create($this->as($who, ['type' => 'channel', 'title' => $name, 'topic' => $topic, 'visibility' => $visibility, 'people' => $people])), 201)['id'];
    }

    private function say(int $who, int $chat, string $body): int
    {
        return (int) $this->ok($this->handler->post($this->as($who, ['body' => $body]), ['id' => (string) $chat]), 201)['id'];
    }

    /** @return array<string, array<string, mixed>> the person's list, by name */
    private function inbox(int $who): array
    {
        return array_column($this->ok($this->handler->inbox($this->as($who))), null, 'title');
    }

    /** @return list<array<string, mixed>> */
    private function browse(int $who, string $q = '', bool $archived = false): array
    {
        return $this->ok($this->handler->browseChannels($this->get($who, '/x?q=' . rawurlencode($q) . ($archived ? '&archived=1' : ''))));
    }

    /** @return array<string, mixed> */
    private function show(int $who, int $chat): array
    {
        return $this->ok($this->handler->show($this->as($who), ['id' => (string) $chat]));
    }

    /** @param array<string, mixed> $changes */
    private function patch(int $who, int $chat, array $changes): Response
    {
        return $this->handler->update($this->as($who, $changes, 'PATCH'), ['id' => (string) $chat]);
    }

    /** @param array<string, mixed> $detail */
    private function memberId(array $detail, int $profileId): int
    {
        return (int) (array_column($detail['members'], 'member_id', 'profile_id')[$profileId] ?? 0);
    }

    private function refused(int $status, Response $response): void
    {
        self::assertSame($status, $response->getStatusCode(), (string) $response->getBody());
    }

    private function value(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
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
