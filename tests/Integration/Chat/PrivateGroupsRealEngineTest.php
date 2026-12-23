<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\CustomerPrivateChats;
use Whity\Api\PrivateChatsApiHandler;
use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Chat\ChatException;
use Whity\Core\Chat\ChatInbox;
use Whity\Core\Chat\ChatRepository;
use Whity\Core\Chat\ChatSearch;
use Whity\Core\Chat\ChatService;
use Whity\Core\Chat\ChatViewer;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\HostChatLists;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Chat\PrivateChats\PrivateChatHome;
use Whity\Core\Chat\PrivateChats\PrivateChatModerators;
use Whity\Core\Chat\PrivateChats\PrivateChatNews;
use Whity\Core\Chat\PrivateChats\PrivateChatSettings;
use Whity\Core\Chat\PrivateChats\PrivateChatStaff;
use Whity\Core\Chat\PrivateChats\PrivateDirects;
use Whity\Core\Chat\PrivateChats\PrivateGroups;
use Whity\Core\Messaging\ConversationRepository;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Realtime\RealtimeHub;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\McpExposure;
use Whity\OpenAPI\CoreApiSchemas;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListSource;
use Whity\Sdk\Chat\ChatListStaff;

/**
 * Groups made from a list (WHIT-1742, design section 51 §6, §7, §11).
 *
 * Learnco (1): Carla (10) manages class 4B, Omar (11) is another coach who
 * isn't on it, Hala (12) is a learner who helps there. Lina (20) is a learner
 * and a customer, Nour (22) a learner and a member with a private role. Adam
 * (30) is the administrator. Example Bakery (2) is another workspace.
 */
final class PrivateGroupsRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const BAKERY = 2;
    private const CARLA = 10;
    private const OMAR = 11;
    private const HALA = 12;
    private const LINA = 20;
    private const NOUR = 22;
    private const ADAM = 30;
    private const CLASS_TYPE = 'acme_classes:class';
    private const SECRET = 'Kumquat';

    private PDO $pdo;
    private ChatRepository $repo;
    private ChatListRegistry $registry;
    private ChatListCopy $copy;
    private PrivateChatSettings $settings;
    private PrivateGroups $groups;
    private ?ChatList $class = null;
    private bool $pluginOff = false;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->registry = new ChatListRegistry();
        $this->registry->register('Acme Classes', [$this->source()]);
        $gate = $this->createStub(PluginWorkspaceGate::class);
        $gate->method('isPluginOffForWorkspace')->willReturnCallback(fn (): bool => $this->pluginOff);
        $this->registry->setWorkspaceGate($gate);
        $this->copy = new ChatListCopy($this->pdo, $this->registry);
        $this->repo = new ChatRepository($this->pdo);
        $this->settings = $this->settingsWith(static fn (): bool => true);
        $this->groups = $this->build($this->registry);
        $this->class = $this->class4b();
    }

    protected function tearDown(): void
    {
        ActiveApiKey::reset();
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testOffAndOutOfSightUntilAnAdministratorTurnsItOn(): void
    {
        self::assertFalse($this->groups->on(self::LEARNCO));
        self::assertTrue($this->groups->possible(self::LEARNCO));
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
        self::assertSame([], $this->groups->withoutGroup(self::LEARNCO, self::CARLA, false));
        $this->refused(404, fn () => $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42'));

        $id = $this->group();
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => false]);
        self::assertSame([], $this->groups->mine(self::LEARNCO, self::CARLA), 'switched off again');
        $this->refused(404, fn () => $this->groups->messages(self::LEARNCO, self::CARLA, $id, null, null));
    }

    /** One can be named in a report, and private people never handle one, whatever their role says. */
    public function testTurningItOnNeedsTwoOfTheStaffToHandleReports(): void
    {
        foreach ([[self::ADAM], [self::ADAM, self::HALA, self::LINA, self::NOUR]] as $who) {
            $settings = $this->settingsWith(static fn (int $tenantId, int $one): bool => in_array($one, $who, true));
            self::assertSame(1, $settings->moderators(self::LEARNCO));
            $this->refused(409, fn () => $settings->change(self::LEARNCO, self::ADAM, ['enabled' => true]));
            self::assertFalse($settings->get(self::LEARNCO)['enabled']);
            $settings->change(self::LEARNCO, self::ADAM, ['groups_by' => 'admins']);
        }
        $handler = new PrivateChatsApiHandler($this->groups, $this->settingsWith(static fn (int $tenantId, int $one): bool => in_array($one, [self::ADAM, self::CARLA], true)), static fn (): bool => true);
        TenantContext::setTenantId(self::LEARNCO);
        $answer = $this->data($handler->settings($this->request('GET', '/api/private-chats/settings', self::ADAM)));
        self::assertSame([false, 2], [$answer['enabled'], $answer['moderators']]);
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => true]);
        $this->settingsWith(static fn (): bool => false)->change(self::LEARNCO, self::ADAM, ['enabled' => true, 'groups_by' => 'managers']);
        self::assertTrue($this->settings->get(self::LEARNCO)['enabled'], 'it stays on when they leave: the owners hear of a report nobody can handle');
    }

    public function testWhereNoPluginSuppliesAListThereIsNotEvenASwitch(): void
    {
        $groups = $this->build(new ChatListRegistry());
        $handler = new PrivateChatsApiHandler($groups, $this->settings, static fn (): bool => true);
        TenantContext::setTenantId(self::LEARNCO);

        self::assertFalse($groups->possible(self::LEARNCO));
        self::assertSame(404, $handler->settings($this->request('GET', '/api/private-chats/settings', self::ADAM))->getStatusCode());
        self::assertSame(['on' => false, 'groups' => [], 'lists' => [], 'labels' => ['section' => null, 'people' => null]], $this->data($handler->list($this->request('GET', '/api/me/private-chats', self::CARLA))));
    }

    public function testAManagerMakesTheGroupOnce(): void
    {
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => true]);
        foreach ([self::OMAR => 404, self::HALA => 403, self::LINA => 403] as $who => $status) {
            $this->refused($status, fn () => $this->groups->make(self::LEARNCO, $who, false, self::CLASS_TYPE, '42'));
        }
        self::assertSame(['Class 4B'], array_map(static fn (array $l): string => $l['name']['en'], $this->groups->withoutGroup(self::LEARNCO, self::CARLA, false)));
        self::assertSame([], $this->groups->withoutGroup(self::LEARNCO, self::LINA, false));

        $first = $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42');
        $again = $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42');

        self::assertSame([true, false, $first['id']], [$first['created'], $again['created'], $again['id']]);
        self::assertSame([], $this->groups->withoutGroup(self::LEARNCO, self::CARLA, false));
        self::assertSame(1, $this->rows("SELECT COUNT(*) FROM audit_log WHERE action = 'private_chat.group_created'"));
        TenantContext::setTenantId(self::LEARNCO);
        $host = new HostChatLists($this->registry, new QueueService(new JobRepository($this->pdo)), $this->pdo);
        self::assertSame($first['id'], $host->group(self::CLASS_TYPE, '42'));
        self::assertNull($host->group(self::CLASS_TYPE, '43'));
        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);
        self::assertNull($host->group(self::CLASS_TYPE, '42'), 'another workspace\'s group is not found');
    }

    public function testOnlyAdministratorsMakeGroupsWhereTheWorkspaceSaysSo(): void
    {
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => true, 'groups_by' => 'admins']);

        $this->refused(403, fn () => $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42'));
        self::assertSame([], $this->groups->withoutGroup(self::LEARNCO, self::CARLA, false));
        self::assertCount(1, $this->groups->withoutGroup(self::LEARNCO, self::ADAM, true));
        $id = $this->groups->make(self::LEARNCO, self::ADAM, true, self::CLASS_TYPE, '42')['id'];

        $this->refused(404, fn () => $this->groups->messages(self::LEARNCO, self::ADAM, $id, null, null));
        self::assertCount(1, $this->groups->mine(self::LEARNCO, self::CARLA));
    }

    public function testOnlyManagersAndHelpersWriteToBeginWith(): void
    {
        $id = $this->group();
        $this->groups->post(self::LEARNCO, self::CARLA, $id, 'The test is on Sunday.');
        $this->groups->post(self::LEARNCO, self::HALA, $id, 'Bring a pencil.');
        $this->refused(403, fn () => $this->groups->post(self::LEARNCO, self::LINA, $id, 'Hello'));

        $lina = $this->groups->show(self::LEARNCO, self::LINA, $id);
        self::assertSame([false, 'managers_only', 2, 'person'], [$lina['can_write'], $lina['why_not'], $lina['unread'], $lina['my_role']]);
        self::assertSame(['Carla Coach'], array_column($lina['managers'], 'name'));
        self::assertSame(2, $lina['people_count']);
        self::assertArrayNotHasKey('without_account', $lina);
        self::assertSame(3, $this->groups->show(self::LEARNCO, self::CARLA, $id)['without_account']);
    }

    public function testTheManagersLetEveryoneWriteAndTheGroupIsTold(): void
    {
        $id = $this->group();
        foreach ([self::HALA, self::LINA] as $who) {
            $this->refused(403, fn () => $this->groups->change(self::LEARNCO, $who, $id, ['everyone_writes' => true]));
        }
        $after = $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]);
        self::assertSame([true, 'Carla Coach'], [$after['settings']['everyone_writes'], $after['changed_by']]);

        $said = $this->groups->post(self::LEARNCO, self::LINA, $id, 'Which chapter?');
        self::assertSame([true, self::LINA], [$said['mine'], $said['author']['profile_id'] ?? null]);
        $nour = $this->groups->messages(self::LEARNCO, self::NOUR, $id, null, null);
        self::assertSame(['everyone_writes', null], array_column($nour, 'event'));
        self::assertSame([null, 'Lina Learner', 'person'], array_values($nour[1]['author']), 'a name, and not who it belongs to');
        self::assertArrayNotHasKey('seen_by', $nour[1]);
        self::assertSame(self::LINA, $this->groups->messages(self::LEARNCO, self::CARLA, $id, null, null)[1]['author']['profile_id']);
    }

    public function testNamesGoAgainWhenOnlyTheManagersWrite(): void
    {
        $id = $this->group();
        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]);
        $this->groups->post(self::LEARNCO, self::LINA, $id, 'Which chapter?');
        $this->groups->post(self::LEARNCO, self::HALA, $id, 'The third.');
        $names = fn (int $who): array => array_values(array_filter(array_map(
            static fn (array $m): string|false|null => $m['author'] === null ? false : $m['author']['name'],
            $this->groups->messages(self::LEARNCO, $who, $id, null, null)
        ), static fn (string|false|null $name): bool => $name !== false));
        $helper = $names(self::LINA)[1];

        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => false]);
        self::assertSame([null, $helper], $names(self::NOUR), 'an old message too; the helper keeps theirs');
        self::assertSame(['Lina Learner', $helper], $names(self::LINA), 'their own');
        self::assertSame(['Lina Learner', $helper], $names(self::CARLA));
        self::assertSame(['Lina Learner', $helper], $names(self::HALA));

        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]);
        self::assertSame(['Lina Learner', $helper], $names(self::NOUR));
        $this->settings->change(self::LEARNCO, self::ADAM, ['everyone_may_write' => false]);
        self::assertSame([null, $helper], $names(self::NOUR), 'the workspace\'s limit does the same');
    }

    public function testARefusalSaysWhyForThePageToWordIt(): void
    {
        $id = $this->group();
        try {
            $this->groups->post(self::LEARNCO, self::LINA, $id, 'Hello');
            self::fail('Only the managers write.');
        } catch (ChatException $e) {
            self::assertSame(['code' => 'managers_only'], $e->details());
        }
        try {
            $this->groups->post(self::LEARNCO, self::CARLA, $id, str_repeat('a', 5000));
            self::fail('Too long.');
        } catch (ChatException $e) {
            self::assertSame(['code' => 'message_too_long', 'max' => 4000], $e->details());
        }
    }

    public function testAPauseStopsPrivatePeopleAndNobodyElse(): void
    {
        $id = $this->group();
        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]);
        $until = gmdate('Y-m-d\TH:i:s\Z', time() + 3600);
        self::assertSame($until, $this->groups->change(self::LEARNCO, self::CARLA, $id, ['paused_until' => $until])['paused_until']);

        $this->refused(403, fn () => $this->groups->post(self::LEARNCO, self::LINA, $id, 'Hello'));
        self::assertSame('paused', $this->groups->show(self::LEARNCO, self::LINA, $id)['why_not']);
        $this->groups->post(self::LEARNCO, self::CARLA, $id, 'Good luck.');

        $this->pdo->exec("UPDATE private_chats SET paused_until = '2026-01-01 08:00:00'");
        self::assertTrue($this->groups->show(self::LEARNCO, self::LINA, $id)['can_write'], 'it ends by itself');
        foreach (['tomorrow', gmdate('Y-m-d\TH:i:s\Z', time() - 60), gmdate('Y-m-d\TH:i:s\Z', time() + 61 * 86400), 5] as $bad) {
            $this->refused(422, fn () => $this->groups->change(self::LEARNCO, self::CARLA, $id, ['paused_until' => $bad]));
        }
    }

    public function testAWorkspaceLimitWinsAtOnceAndLooseningItBringsTheChoiceBack(): void
    {
        $id = $this->group();
        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]);
        $this->settings->change(self::LEARNCO, self::ADAM, ['everyone_may_write' => false]);

        $this->refused(403, fn () => $this->groups->post(self::LEARNCO, self::LINA, $id, 'Hello'));
        $this->refused(409, fn () => $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]));
        self::assertSame(['everyone_writes', 'show_names'], $this->groups->show(self::LEARNCO, self::CARLA, $id)['locked']);

        $this->settings->change(self::LEARNCO, self::ADAM, ['everyone_may_write' => true]);
        $this->groups->post(self::LEARNCO, self::LINA, $id, 'Hello');
        $this->addToAssertionCount(1);
    }

    public function testNamesStayHiddenUntilBothTheWorkspaceAndTheManagersAllowThem(): void
    {
        $id = $this->group();
        $this->refused(403, fn () => $this->groups->names(self::LEARNCO, self::LINA, $id));
        $this->refused(409, fn () => $this->groups->change(self::LEARNCO, self::CARLA, $id, ['show_names' => true]));
        self::assertCount(4, $this->groups->names(self::LEARNCO, self::CARLA, $id));

        $this->settings->change(self::LEARNCO, self::ADAM, ['may_show_names' => true]);
        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['show_names' => true]);
        $names = $this->groups->names(self::LEARNCO, self::LINA, $id);
        self::assertSame([self::CARLA, null, null, null], array_column($names, 'profile_id'));
        self::assertSame(['Carla Coach', 'Hala Helper', 'Lina Learner', 'Nour Learner'], array_column($names, 'name'));
    }

    public function testManagersSeeHowManyHaveReadIt(): void
    {
        $id = $this->group();
        $message = $this->groups->post(self::LEARNCO, self::CARLA, $id, 'The test is on Sunday.')['id'];
        $this->groups->read(self::LEARNCO, self::LINA, $id, $message + 1000);
        $this->groups->read(self::LEARNCO, self::HALA, $id, $message);

        self::assertSame(1, $this->groups->messages(self::LEARNCO, self::CARLA, $id, null, null)[0]['seen_by'], 'Lina; a helper is not counted');
        self::assertSame(0, $this->groups->show(self::LEARNCO, self::LINA, $id)['unread']);
        $this->groups->post(self::LEARNCO, self::CARLA, $id, 'Room 7.');
        self::assertSame(1, $this->groups->show(self::LEARNCO, self::LINA, $id)['unread'], 'a mark too far hides nothing');
    }

    public function testTheSameMessageSentTwiceIsOneMessage(): void
    {
        $id = $this->group();
        $one = $this->groups->post(self::LEARNCO, self::CARLA, $id, 'The test is on Sunday.', 'abcdefgh-1');
        $two = $this->groups->post(self::LEARNCO, self::CARLA, $id, 'The test is on Sunday.', 'abcdefgh-1');

        self::assertSame($one['id'], $two['id']);
        $this->refused(422, fn () => $this->groups->post(self::LEARNCO, self::CARLA, $id, '  '));
        $this->refused(422, fn () => $this->groups->post(self::LEARNCO, self::CARLA, $id, str_repeat('a', ChatService::MAX_BODY + 1)));
    }

    public function testWhoIsOnTheListIsInTheGroupAndNobodyElse(): void
    {
        $id = $this->group();
        $this->groups->post(self::LEARNCO, self::CARLA, $id, 'The test is on Sunday.');
        $this->refused(404, fn () => $this->groups->show(self::LEARNCO, self::OMAR, $id));
        $this->refused(404, fn () => $this->groups->show(self::BAKERY, self::CARLA, $id));

        $this->class = $this->class4b([self::NOUR]);
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
        $this->refused(404, fn () => $this->groups->messages(self::LEARNCO, self::LINA, $id, null, null));
        self::assertSame([], $this->groups->mine(self::LEARNCO, self::LINA));

        $this->class = $this->class4b([self::NOUR, self::LINA]);
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
        self::assertCount(1, $this->groups->messages(self::LEARNCO, self::LINA, $id, null, null), 'back on the list: from the start, and no line about it');

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::LINA);
        $this->refused(404, fn () => $this->groups->messages(self::LEARNCO, self::LINA, $id, null, null));
    }

    public function testAnEndedListOrAPluginTurnedOffLeavesTheGroupReadOnly(): void
    {
        $id = $this->group();
        $this->groups->post(self::LEARNCO, self::CARLA, $id, 'The test is on Sunday.');

        $this->pluginOff = true;
        $this->readOnly($id);
        $this->pluginOff = false;
        $this->class = $this->class4b(endsOn: gmdate('Y-m-d', time() - 20 * 86400));
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
        $this->readOnly($id);
    }

    public function testANewGroupStartsWithWhatThePluginSuggests(): void
    {
        $this->class = $this->class4b(defaults: ['everyone_writes' => true, 'files' => false, 'show_names' => true]);
        $id = $this->group();

        self::assertSame(
            ['everyone_writes' => true, 'reply_privately' => true, 'show_names' => false, 'files' => false],
            $this->groups->show(self::LEARNCO, self::CARLA, $id)['settings'],
            'the workspace\'s limit on names still wins'
        );
    }

    public function testNoOtherDoorLeadsToItsWordsOrItsPeople(): void
    {
        $id = $this->group();
        $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]);
        $said = $this->groups->post(self::LEARNCO, self::LINA, $id, self::SECRET . ' please')['id'];
        $service = new ChatService($this->repo);

        foreach ([self::CARLA, self::ADAM, self::OMAR] as $staff) {
            $viewer = ChatViewer::person($staff);
            $this->refused(404, fn () => $service->assertMember(self::LEARNCO, $viewer, $id));
            self::assertSame([], (new ChatSearch($this->pdo, $service))->find(self::LEARNCO, $viewer, true, ['q' => self::SECRET])['data'], 'chat search');
            self::assertStringNotContainsString(self::SECRET, (string) json_encode((new ChatInbox($this->pdo, $service))->list(self::LEARNCO, $viewer, true)), 'the inbox');
            $this->refused(404, fn () => (new ChatInbox($this->pdo, $service))->pin(self::LEARNCO, $viewer, $id, true, true));
        }
        $customers = new ConversationRepository($this->pdo);
        self::assertNull($customers->find(self::LEARNCO, $id), 'a customer conversation');
        self::assertSame([], $customers->listForCustomer(self::LEARNCO, self::LINA, 50));
        self::assertNull($this->repo->findChat(self::LEARNCO, $id), 'a team chat');
        self::assertNull($this->repo->message(self::LEARNCO, $said));
    }

    public function testAppsAgentsAndKeysAreRefused(): void
    {
        $id = $this->group();
        $handler = new PrivateChatsApiHandler($this->groups, $this->settings, static fn (int $t, int $p): bool => $p === self::ADAM);
        TenantContext::setTenantId(self::LEARNCO);
        $path = "/api/me/private-chats/{$id}/messages";

        self::assertSame(200, $handler->messages($this->request('GET', $path, self::CARLA), ['id' => (string) $id])->getStatusCode());
        self::assertSame(403, $handler->messages($this->request('GET', $path, self::CARLA, ['type' => 'mcp']), ['id' => (string) $id])->getStatusCode());
        self::assertSame(403, $handler->messages($this->request('GET', $path, self::CARLA, ['principal_kind' => McpPrincipal::KIND_AGENT]), ['id' => (string) $id])->getStatusCode());
        $agent = $this->request('GET', $path, self::CARLA);
        $agent->setAttribute(Request::ATTR_ACTOR_KIND, Request::ACTOR_AGENT);
        self::assertSame(403, $handler->messages($agent, ['id' => (string) $id])->getStatusCode());
        ActiveApiKey::set(new ActiveApiKey(1, self::LEARNCO, self::CARLA, 'personal', 'Reports', [], null));
        self::assertSame(403, $handler->messages($this->request('GET', $path, self::CARLA), ['id' => (string) $id])->getStatusCode());
        ActiveApiKey::reset();
        self::assertSame(401, $handler->list(new Request('GET', '/api/me/private-chats', [], ''))->getStatusCode());
        self::assertSame(403, $handler->settings($this->request('GET', '/api/private-chats/settings', self::CARLA))->getStatusCode());
        self::assertSame(200, $handler->settings($this->request('GET', '/api/private-chats/settings', self::ADAM))->getStatusCode());
    }

    /** A change is told to those in the group, with the chat's id and not a word of it. */
    public function testAnOpenScreenHearsThatTheGroupChanged(): void
    {
        $told = [];
        $hub = new RealtimeHub(str_repeat('k', 32), static function (array $topics, string $data) use (&$told): void {
            $told[] = [array_map(static fn (string $t): int => (int) basename($t), $topics), json_decode($data, true)];
        });
        $rule = new PrivateChatRule($this->pdo, $this->registry);
        $id = $this->group();
        $groups = new PrivateGroups($this->pdo, $this->repo, $rule, $this->settings, $this->registry, $this->copy, changed: (new PrivateChatNews($this->pdo, $rule, $hub))->changed(...));
        $groups->post(self::LEARNCO, self::CARLA, $id, 'Kumquat');

        self::assertCount(1, $told);
        self::assertEqualsCanonicalizing([self::CARLA, self::HALA, self::LINA, self::NOUR], $told[0][0]);
        self::assertSame(['chat' => $id, 'kind' => 'message'], $told[0][1]);
        $groups->change(self::LEARNCO, self::CARLA, $id, ['files' => false]);
        self::assertCount(2, $told, 'a setting too');
    }

    public function testTheCustomerAreaAnswersTheSameCallsAndNoOthers(): void
    {
        $id = $this->group();
        $this->groups->post(self::LEARNCO, self::CARLA, $id, 'Hello all');
        $rule = new PrivateChatRule($this->pdo, $this->registry);
        $staff = new PrivateChatStaff($this->pdo, static fn (): \DateTimeZone => new \DateTimeZone('UTC'));
        $home = new PrivateChatHome($rule, $this->groups, new PrivateDirects($this->pdo, $this->repo, $rule, $this->settings, $staff, $this->groups));
        $handler = new PrivateChatsApiHandler($this->groups, $this->settings, static fn (): bool => true);
        $router = new Router();
        $router->register('GET', '/api/me/private-chats', [$handler, 'list'], null);
        $router->register('GET', '/api/me/private-chats/{id:\d+}/messages', [$handler, 'messages'], null);
        $router->register('GET', '/api/me/private-chats/secret', [$handler, 'list'], null, null, 'settings:read');
        $router->register('GET', '/api/private-chats/settings', [$handler, 'settings'], null);
        $door = new CustomerPrivateChats($router, $home);
        TenantContext::setTenantId(self::LEARNCO);
        $ask = fn (string $rest, int $who, string $method = 'GET'): Response => $door->answer(new Request($method, '/api/v1/customer-area/learnco/private-chats/' . $rest), ['profile_id' => $who, 'type' => 'access'], $rest);

        self::assertSame([$id], array_column($this->data($ask('', self::LINA))['groups'], 'id'));
        self::assertSame(['Hello all'], array_column($this->data($ask("{$id}/messages", self::LINA)), 'body'));
        // Older ones, asked for in the address as a server passes it on and in the path.
        $last = $this->groups->post(self::LEARNCO, self::CARLA, $id, 'Page 12')['id'];
        $older = fn (string $path): array => array_column($this->data($door->answer(new Request('GET', $path), ['profile_id' => self::LINA, 'type' => 'access'], "{$id}/messages")), 'body');
        self::assertSame(['Hello all'], $older("/api/v1/customer-area/learnco/private-chats/{$id}/messages?before={$last}"));
        $_GET = ['before' => (string) $last];
        try {
            self::assertSame(['Hello all'], $older("/api/v1/customer-area/learnco/private-chats/{$id}/messages"));
        } finally {
            $_GET = [];
        }
        self::assertSame(404, $ask("{$id}/messages", self::OMAR)->getStatusCode(), 'not in the group');
        foreach (['secret', 'nothing', '../private-chats/settings', 'settings'] as $not) {
            self::assertSame(404, $ask($not, self::ADAM)->getStatusCode(), $not);
        }
        self::assertSame(404, $ask("{$id}/messages", self::LINA, 'DELETE')->getStatusCode());
        $agent = new Request('GET', '/api/v1/customer-area/learnco/private-chats');
        $agent->setAttribute(Request::ATTR_ACTOR_KIND, Request::ACTOR_AGENT);
        self::assertSame(403, $door->answer($agent, ['profile_id' => self::LINA, 'type' => 'access'], "{$id}/messages")->getStatusCode());

        self::assertSame([1, 1, null, null], array_map(fn (int $who): ?int => $door->waiting(self::LEARNCO, $who), [self::LINA, self::NOUR, self::OMAR, self::ADAM]));
        self::assertSame([true, true, false, false], array_map(static fn (int $who): bool => $home->inMenu($who, self::LEARNCO), [self::LINA, self::HALA, self::CARLA, self::OMAR]));
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => false]);
        self::assertNull($door->waiting(self::LEARNCO, self::LINA));
        self::assertFalse($home->inMenu(self::NOUR, self::LEARNCO));
    }

    public function testConnectedAppsAreNeverOfferedTheseRoutes(): void
    {
        $checked = 0;
        foreach (CoreApiSchemas::routes() as $route) {
            if (str_contains((string) $route['path'], 'private-chats')) {
                // Not even if somebody gives the route a permission one day.
                self::assertFalse(McpExposure::exposes(['requiredPermission' => 'chat:use'] + $route), $route['method'] . ' ' . $route['path']);
                $checked++;
            }
        }
        self::assertSame(54, $checked);
    }

    // ── Learnco ──────────────────────────────────────────────────────────────

    private function readOnly(int $id): void
    {
        foreach ([self::CARLA, self::LINA] as $who) {
            self::assertCount(1, $this->groups->messages(self::LEARNCO, $who, $id, null, null));
            self::assertSame('ended', $this->groups->show(self::LEARNCO, $who, $id)['why_not']);
            $this->refused(403, fn () => $this->groups->post(self::LEARNCO, $who, $id, 'Hello'));
        }
        $this->refused(403, fn () => $this->groups->change(self::LEARNCO, self::CARLA, $id, ['everyone_writes' => true]));
    }

    /** @param \Closure(int, int): bool $moderates */
    private function settingsWith(\Closure $moderates): PrivateChatSettings
    {
        return new PrivateChatSettings($this->pdo, new PrivateChatModerators(new PrivateChatRule($this->pdo, $this->registry), $moderates));
    }

    private function group(): int
    {
        $this->settings->change(self::LEARNCO, self::ADAM, ['enabled' => true]);

        return $this->groups->make(self::LEARNCO, self::CARLA, false, self::CLASS_TYPE, '42')['id'];
    }

    /**
     * @param list<int>           $people
     * @param array<string, bool> $defaults
     */
    private function class4b(array $people = [self::LINA, self::NOUR], ?string $endsOn = null, array $defaults = []): ChatList
    {
        return new ChatList(['en' => 'Class 4B', 'ar' => 'الصف 4ب'], [new ChatListStaff(self::CARLA), new ChatListStaff(self::HALA)], $people, 3, $endsOn, $defaults);
    }

    private function build(ChatListRegistry $registry): PrivateGroups
    {
        return new PrivateGroups($this->pdo, $this->repo, new PrivateChatRule($this->pdo, $registry), $this->settings, $registry, new ChatListCopy($this->pdo, $registry), new AuditLogger($this->pdo));
    }

    private function source(): ChatListSource
    {
        return new class (fn (string $id): ?ChatList => $id === '42' ? $this->class : null) implements ChatListSource {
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
                return ['42'];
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

    /** @param array<string, mixed> $claims */
    private function request(string $method, string $path, int $who, array $claims = []): Request
    {
        $request = new Request($method, $path, [], '');
        $request->user = (object) ($claims + ['profile_id' => $who, 'type' => 'access']);

        return $request;
    }

    private function data(Response $response): mixed
    {
        $body = json_decode($response->getBody(), true);

        return is_array($body) ? $body['data'] ?? null : null;
    }

    private function rows(string $sql): int
    {
        $stmt = $this->pdo->query($sql);

        return $stmt === false ? -1 : (int) $stmt->fetchColumn();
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
            self::NOUR => ['Nour Learner', 101, 'member'], self::ADAM => ['Adam Admin', 100, 'member'],
        ];
        foreach ($people as $id => [$name, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
    }
}
