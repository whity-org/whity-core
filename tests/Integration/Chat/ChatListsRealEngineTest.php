<?php

declare(strict_types=1);

namespace Tests\Integration\Chat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Chat\Lists\ChatListCopy;
use Whity\Core\Chat\Lists\ChatListRefreshJob;
use Whity\Core\Chat\Lists\ChatListRegistry;
use Whity\Core\Chat\Lists\ChatListsCheckJob;
use Whity\Core\Chat\Lists\HostChatLists;
use Whity\Core\Chat\Lists\PrivateChatRule;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Sdk\Chat\ChatList;
use Whity\Sdk\Chat\ChatListSource;
use Whity\Sdk\Chat\ChatListStaff;
use Whity\Sdk\Chat\ConversationRefused;

/**
 * Plugins' lists and who may chat (WHIT-1741, design section 51 §4, §5).
 *
 * Learnco (1) has two coaches, Carla (10) and Omar (11), and an assistant,
 * Hala (12), who is a learner in other classes. Lina (20) and Sami (21) are
 * learners who are customers; Nour (22) is a learner whose account is a
 * membership with a private role. Example Bakery (2) is another workspace.
 */
final class ChatListsRealEngineTest extends TestCase
{
    private const LEARNCO = 1;
    private const BAKERY = 2;
    private const CARLA = 10;
    private const OMAR = 11;
    private const HALA = 12;
    private const LINA = 20;
    private const SAMI = 21;
    private const NOUR = 22;
    private const CLASS_TYPE = 'acme_classes:class';

    private PDO $pdo;
    private ChatListRegistry $registry;
    private ChatListCopy $copy;
    private PrivateChatRule $rule;

    /** @var array<array-key, ChatList|\Throwable|\Closure(): ?ChatList> what the plugin answers, by list id */
    private array $lists = [];
    private bool $pluginOff = false;

    protected function setUp(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->seed();
        $this->registry = new ChatListRegistry();
        $this->registry->register('Acme Classes', [$this->source(self::CLASS_TYPE)]);
        $this->registry->setWorkspaceGate($this->gate());
        $this->copy = new ChatListCopy($this->pdo, $this->registry);
        $this->rule = new PrivateChatRule($this->pdo, $this->registry);
    }

    protected function tearDown(): void
    {
        McpCallerScope::reset();
        TenantContext::reset();
    }

    public function testALearnerAndTheirCoachMayWriteAndNobodyElse(): void
    {
        $this->class4b();

        foreach ([self::LINA, self::NOUR] as $learner) {
            $shared = $this->rule->shared(self::LEARNCO, $learner, self::CARLA);
            self::assertSame([['Class 4B', self::CARLA, $learner]], array_map(static fn (array $l): array => [$l['name_en'], $l['staff'], $l['person']], $shared), 'a customer, and a member with a private role');
            self::assertSame($shared, $this->rule->shared(self::LEARNCO, self::CARLA, $learner), 'whoever asks');
        }
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::NOUR), 'two learners never');
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::SAMI), 'Sami is on no list');
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::OMAR), 'Omar takes no private messages here');
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::HALA), 'a helper is a private person too');
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::CARLA, self::OMAR), 'two coaches use team chat');
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::CARLA, self::CARLA));
        self::assertSame([], $this->rule->shared(self::BAKERY, self::LINA, self::CARLA), 'in another workspace');
    }

    public function testWhatEachPersonIsOnTheList(): void
    {
        $id = $this->class4b();

        self::assertSame(PrivateChatRule::MANAGER, $this->rule->roleOn(self::LEARNCO, $id, self::CARLA));
        self::assertSame(PrivateChatRule::HELPER, $this->rule->roleOn(self::LEARNCO, $id, self::HALA), 'the plugin said she manages it; she is a private person');
        self::assertSame(PrivateChatRule::PERSON, $this->rule->roleOn(self::LEARNCO, $id, self::LINA));
        self::assertNull($this->rule->roleOn(self::LEARNCO, $id, self::SAMI));
        self::assertNull($this->rule->roleOn(self::BAKERY, $id, self::CARLA));
    }

    public function testSomebodyOnBothSidesIsStaffAndAStrangerIsLeftOut(): void
    {
        $id = $this->class4b(people: [self::LINA, self::CARLA, 999]);

        self::assertSame(PrivateChatRule::MANAGER, $this->rule->roleOn(self::LEARNCO, $id, self::CARLA));
        self::assertSame(4, $this->rows('chat_list_people'), 'Carla once, and 999 is nobody');
    }

    public function testLeavingTheListOrTheWorkspaceEndsIt(): void
    {
        $id = $this->class4b();
        $this->class4b(people: [self::NOUR]);
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA), 'taken off the list');
        self::assertNull($this->rule->roleOn(self::LEARNCO, $id, self::LINA));
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::NOUR, self::CARLA), 'the others are not touched');

        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::NOUR);
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::NOUR, self::CARLA), 'suspended, still on the list');

        $this->class4b();
        $this->pdo->exec("UPDATE memberships SET status = 'suspended' WHERE profile_id = " . self::CARLA);
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA), 'the coach left');
        self::assertNull($this->rule->roleOn(self::LEARNCO, $id, self::CARLA));
    }

    public function testAListCountsForFourteenDaysAfterItsLastDay(): void
    {
        $this->class4b(endsOn: gmdate('Y-m-d', time() - 14 * 86400));
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));

        $id = $this->class4b(endsOn: gmdate('Y-m-d', time() - 15 * 86400));
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));
        self::assertNull($this->rule->roleOn(self::LEARNCO, $id, self::CARLA));
    }

    public function testAListThePluginNoLongerHasIsGoneUntilItComesBack(): void
    {
        $id = $this->class4b();
        $this->lists = [];
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));
        self::assertSame(0, $this->rows('chat_list_people'));

        self::assertSame($id, $this->class4b(), 'the same list, not a second one');
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));

        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '77');
        self::assertSame(1, $this->rows('chat_lists'), 'a list nobody ever had leaves no row');
    }

    public function testAPluginThatIsOffSuppliesNothingAtOnce(): void
    {
        $id = $this->class4b();
        $this->pluginOff = true;

        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));
        self::assertNull($this->rule->roleOn(self::LEARNCO, $id, self::CARLA));
        self::assertSame([], $this->copy->workspaces());
        self::assertSame(1, $this->rows('chat_lists'), 'the copy is kept');
    }

    public function testAConnectedAppGetsNoForEveryQuestion(): void
    {
        $id = $this->class4b();
        McpCallerScope::runAs((object) ['profile_id' => self::CARLA], function () use ($id): void {
            self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));
            self::assertNull($this->rule->roleOn(self::LEARNCO, $id, self::CARLA));
        });
    }

    public function testAnAnswerThatArrivedLateNeverWritesOverANewerOne(): void
    {
        $this->class4b();
        $asked = 0;
        // While the plugin answers with Lina on the list, somebody takes her
        // off and the refresh that says so finishes first.
        $this->lists['42'] = function () use (&$asked): ChatList {
            if (++$asked === 1) {
                $old = $this->list4b([self::LINA]);
                $this->pdo->exec('UPDATE chat_lists SET version = version + 1');

                return $old;
            }

            return $this->list4b([self::NOUR]);
        };
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');

        self::assertSame(2, $asked);
        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::NOUR, self::CARLA));
    }

    public function testAPluginThatFailsChangesNothingAndDoesNotStopTheOthers(): void
    {
        $this->class4b();
        $this->lists['42'] = new \RuntimeException('database gone');
        $this->lists['43'] = $this->list4b([self::SAMI]);

        self::assertSame(['checked' => 1, 'failed' => 1], $this->copy->check(self::LEARNCO));
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA), 'the copy it had');
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::SAMI, self::CARLA));
    }

    public function testTheNightlyCheckFindsWhatNobodyReported(): void
    {
        $this->class4b();
        $this->lists = ['50' => $this->list4b([self::SAMI])];
        $this->copy->check(self::LEARNCO);

        self::assertSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA), '42 is gone');
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::SAMI, self::CARLA), '50 is new');
    }

    public function testManyChangesAskOnceAndTheJobCopiesTheList(): void
    {
        $host = new HostChatLists($this->registry, $queue = new QueueService(new JobRepository($this->pdo)), $this->pdo);
        $this->reason(static fn () => $host->changed(self::CLASS_TYPE, '42'), ConversationRefused::NO_WORKSPACE);
        TenantContext::setTenantId(self::LEARNCO);
        $this->reason(static fn () => $host->changed('acme_classes:course', '42'), ConversationRefused::INVALID);
        $this->reason(static fn () => $host->changed(self::CLASS_TYPE, 'not an id'), ConversationRefused::INVALID);

        for ($i = 0; $i < 30; $i++) {
            $host->changed(self::CLASS_TYPE, '42');
        }
        self::assertContains($this->rows('jobs'), [1, 2], 'two only when the loop crosses a stretch of 10 seconds');
        self::assertNull($host->group(self::CLASS_TYPE, '42'));

        $this->lists['42'] = $this->list4b([self::LINA]);
        (new ChatListRefreshJob(fn (): ChatListCopy => $this->copy))->handle(['type' => self::CLASS_TYPE, 'id' => '42']);
        self::assertNotSame([], $this->rule->shared(self::LEARNCO, self::LINA, self::CARLA));

        $this->pdo->exec('DELETE FROM jobs');
        $this->pluginOff = true;
        $host->changed(self::CLASS_TYPE, '42');
        self::assertSame(0, $this->rows('jobs'), 'nothing to ask while the plugin is off');

        $this->pluginOff = false;
        TenantContext::reset();
        $check = new ChatListsCheckJob(fn (): ChatListCopy => $this->copy, $queue);
        self::assertSame(['workspaces' => 2], $check->handle([]));
        self::assertSame(2, $this->rows('jobs'), 'one for each workspace');
    }

    public function testNothingRunsWhereNoPluginSuppliesAList(): void
    {
        $copy = new ChatListCopy($this->pdo, new ChatListRegistry());
        $check = new ChatListsCheckJob(static fn (): ChatListCopy => $copy, new QueueService(new JobRepository($this->pdo)));

        self::assertSame(['workspaces' => 0], $check->handle([]));
        self::assertSame(['checked' => 0, 'failed' => 0], $copy->check(self::LEARNCO));
        self::assertSame([0, 0], [$this->rows('jobs'), $this->rows('chat_lists')]);
    }

    public function testAPluginOnlySuppliesItsOwnTypes(): void
    {
        foreach (['other_plugin:class', 'class', 'acme_classes:Class', 'acme_classes:class:x'] as $type) {
            try {
                $this->registry->register('Acme Classes', [$this->source($type)]);
                self::fail("{$type} was taken");
            } catch (\InvalidArgumentException) {
                self::assertSame([self::CLASS_TYPE], $this->registry->types(self::LEARNCO), 'what it had is kept');
            }
        }
    }

    // ── Learnco ──────────────────────────────────────────────────────────────

    /**
     * Class 4B copied, with these learners.
     *
     * @param list<int> $people
     */
    private function class4b(array $people = [self::LINA, self::NOUR], ?string $endsOn = null): int
    {
        $this->lists['42'] = $this->list4b($people, $endsOn);
        $this->copy->refresh(self::LEARNCO, self::CLASS_TYPE, '42');
        $stmt = $this->pdo->query("SELECT id FROM chat_lists WHERE list_key = '42'");

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /** @param list<int> $people */
    private function list4b(array $people, ?string $endsOn = null): ChatList
    {
        return new ChatList(['en' => 'Class 4B', 'ar' => 'الصف 4ب'], [
            new ChatListStaff(self::CARLA),
            new ChatListStaff(self::OMAR, takesPrivateMessages: false),
            new ChatListStaff(self::HALA),
        ], $people, 2, $endsOn, ['everyone_writes' => false]);
    }

    private function source(string $type): ChatListSource
    {
        return new class ($type, fn (string $id): ?ChatList => $this->answer($id), fn (): array => array_map(strval(...), array_keys($this->lists))) implements ChatListSource {
            /**
             * @param \Closure(string): ?ChatList $answer
             * @param \Closure(): list<string> $open
             */
            public function __construct(private readonly string $type, private readonly \Closure $answer, private readonly \Closure $open)
            {
            }

            public function type(): string
            {
                return $this->type;
            }

            public function list(string $id): ?ChatList
            {
                return ($this->answer)($id);
            }

            public function openIds(): iterable
            {
                return ($this->open)();
            }
        };
    }

    private function answer(string $id): ?ChatList
    {
        $answer = $this->lists[$id] ?? null;
        if ($answer instanceof \Throwable) {
            throw $answer;
        }

        return $answer instanceof \Closure ? $answer() : $answer;
    }

    private function gate(): PluginWorkspaceGate
    {
        return new class (fn (): bool => $this->pluginOff) implements PluginWorkspaceGate {
            /** @param \Closure(): bool $off */
            public function __construct(private readonly \Closure $off)
            {
            }

            public function isPluginOffForWorkspace(string $pluginName, ?int $tenantId = null): bool
            {
                return ($this->off)();
            }

            public function isOffForWorkspace(string $pluginKey, ?int $tenantId = null): bool
            {
                return false;
            }

            public function isToolsetOffForWorkspace(?string $toolset, ?int $tenantId = null): bool
            {
                return false;
            }

            public function isClassOffForWorkspace(string $class, ?int $tenantId = null): bool
            {
                return false;
            }

            public function routeRefusal(?string $namespacePrefix, string $method, ?int $tenantId = null): ?\Whity\Sdk\Http\Response
            {
                return null;
            }
        };
    }

    /** @param \Closure(): void $call */
    private function reason(\Closure $call, string $reason): void
    {
        try {
            $call();
            self::fail('it was taken');
        } catch (ConversationRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    private function rows(string $table): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*) FROM {$table}");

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
            self::SAMI => ['Sami Learner', 101, 'customer'], self::NOUR => ['Nour Learner', 101, 'member'],
        ];
        foreach ($people as $id => [$name, $role, $kind]) {
            $pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                        VALUES ({$id}, '{$name}', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
            $pdo->exec("INSERT INTO memberships (profile_id, tenant_id, role_id, status, kind, created_at) VALUES ({$id}, 1, {$role}, 'active', '{$kind}', CURRENT_TIMESTAMP)");
        }
    }
}
