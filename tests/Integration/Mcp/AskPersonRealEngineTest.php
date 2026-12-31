<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\AgentQuestionsApiHandler;
use Whity\Api\MeWaitingApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\AgentQuestionRepository;
use Whity\Core\Inbox\InboxSourceRegistry;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Tools\Discovery\DiscoveryTools;
use Whity\Mcp\Tools\Discovery\QuestionTools;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Mcp\Tools\ToolsListHandler;

/**
 * An assistant asks the person it acts for, and reads the answer (WHIT-2274):
 * the tools, the person's list and their answer, on one database.
 */
final class AskPersonRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const PHARMACY = 2;
    private const AMRO = 101;
    private const AWSS = 202;

    private PDO $pdo;
    private int $now;
    private AgentQuestionRepository $questions;
    private DiscoveryTools $discovery;
    private AgentQuestionsApiHandler $api;
    private MeWaitingApiHandler $list;
    private McpPrincipal $caller;
    /** @var list<array{int, int}> who was told */
    private array $told = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Pharmacy', 'pharmacy')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $this->now = time();
        $clock = fn (): int => $this->now;
        $this->questions = new AgentQuestionRepository($this->pdo, $clock);
        $proposals = new AgentProposalRepository($this->pdo);

        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturnCallback(fn (): McpPrincipal => $this->caller);
        $roles = $this->createStub(RoleChecker::class);
        $router = new Router('');
        $deriver = new ToolDeriver([], [], $router, static fn (string $m): null => null);
        $this->discovery = new DiscoveryTools(
            new ToolsListHandler($deriver, $roles, $tokens),
            new ToolsCallHandler($deriver, $router, $roles, $tokens),
            $tokens,
            proposals: $proposals,
            questions: new QuestionTools($this->questions, function (int $tenantId, int $profileId): void {
                $this->told[] = [$tenantId, $profileId];
            }, null, $clock),
        );
        $this->api = new AgentQuestionsApiHandler($this->questions, $proposals);
        $this->list = new MeWaitingApiHandler(new InboxSourceRegistry(), $proposals, questions: $this->questions);
        $this->caller = self::app(self::AMRO, self::BAKERY, 'website');
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testAskAnswerAndReadBack(): void
    {
        $id = $this->ask();
        self::assertSame([[self::BAKERY, self::AMRO]], $this->told);
        self::assertSame('waiting', $this->read()['questions'][0]['status']);

        $row = $this->waiting(self::AMRO)['data'][0];
        self::assertSame(['question:' . $id, 'question', 'agent_questions'], [$row['key'], $row['kind'], $row['source']]);
        self::assertSame(['The cake counter', 'The bread shelf'], $row['question']['options']);
        self::assertSame(1, $row['question']['suggested']);
        self::assertSame('How it looks on a very small phone.', $row['question']['notChecked']);
        self::assertSame('Which photo goes on the new menu page?', $row['item']['title'], 'an app that does not know questions still has something to show');
        self::assertArrayNotHasKey('agent_principal_id', $row['question']);

        self::assertSame(200, $this->answer($id, 1, 'The one from Tuesday')->getStatusCode());
        self::assertSame(0, $this->waiting(self::AMRO)['counts']['total']);

        $read = $this->read()['questions'];
        self::assertSame(['answered', 'The bread shelf', 2, 'The one from Tuesday'], [$read[0]['status'], $read[0]['answer'], $read[0]['option'], $read[0]['note']]);
        self::assertSame([], $this->read()['questions'], 'a read answer is not new again');
        self::assertSame('The bread shelf', $this->read(['id' => $id])['questions'][0]['answer'], 'but it can be looked up');
    }

    public function testAnAnswerCanBeChangedUntilItWasRead(): void
    {
        $id = $this->ask();
        $this->answer($id, 1);
        $changed = $this->json($this->answer($id, 0))['data'];
        self::assertSame([0, null], [$changed['answer'], $changed['readAt']]);

        self::assertSame('The cake counter', $this->read()['questions'][0]['answer']);
        $late = $this->answer($id, 1);
        self::assertSame(409, $late->getStatusCode());
        self::assertSame('already_read', $this->json($late)['code'] ?? $this->json($late)['details']['code'] ?? $late->getBody());

        $shown = $this->json($this->show($id))['data'];
        self::assertSame(0, $shown['answer']);
        self::assertNotNull($shown['readAt']);
        self::assertSame(['question:' . $id], array_column($this->waiting(self::AMRO, 'state=done')['data'], 'key'));
    }

    public function testAFourthQuestionWaitsUntilOneIsAnsweredOrTakenBack(): void
    {
        $first = $this->ask('One?');
        $second = $this->ask('Two?');
        $this->ask('Three?');
        self::assertStringContainsString('three open questions', $this->refused(['question' => 'Four?']));

        $this->answer($first, 0);
        $this->ask('Four?');
        self::assertStringContainsString('three open questions', $this->refused(['question' => 'Five?']));

        self::assertSame('taken_back', $this->call(QuestionTools::READ, ['takeBack' => $second])['status']);
        $this->ask('Five?');
        self::assertSame(3, $this->waiting(self::AMRO)['counts']['questions']);

        $this->caller = self::app(self::AMRO, self::BAKERY, 'another');
        $this->ask('From another assistant?');
        self::assertSame(4, $this->waiting(self::AMRO)['counts']['questions'], 'three for each assistant');
    }

    /** What two calls at the same moment meet: the database itself has no fourth place. */
    public function testTheDatabaseHasNoFourthPlace(): void
    {
        $id = $this->ask('One?');
        $this->ask('Two?');
        $this->ask('Three?');
        $slots = $this->pdo->query('SELECT open_slot FROM agent_questions ORDER BY id');
        self::assertSame([1, 2, 3], array_map(intval(...), $slots === false ? [] : $slots->fetchAll(PDO::FETCH_COLUMN)));

        $this->expectException(\PDOException::class);
        $this->pdo->exec("INSERT INTO agent_questions (tenant_id, agent_principal_id, profile_id, question, options, suggested, status, open_slot, created_at)
                          SELECT tenant_id, agent_principal_id, profile_id, 'Four?', options, suggested, status, 1, created_at FROM agent_questions WHERE id = {$id}");
    }

    public function testTheSameQuestionSentTwiceIsOneQuestion(): void
    {
        self::assertSame($this->ask(), $this->ask());
        self::assertSame(1, $this->waiting(self::AMRO)['counts']['questions']);
        self::assertCount(1, $this->told);
    }

    public function testAnotherPersonAndAnotherWorkspaceSeeNothing(): void
    {
        $id = $this->ask();

        self::assertSame(0, $this->waiting(self::AWSS)['counts']['total']);
        self::assertSame(0, $this->waiting(self::AMRO, tenant: self::PHARMACY)['counts']['total']);
        foreach ([[self::AWSS, self::BAKERY], [self::AMRO, self::PHARMACY]] as [$profile, $tenant]) {
            self::assertSame(404, $this->show($id, $profile, $tenant)->getStatusCode());
            self::assertSame(404, $this->answer($id, 0, null, $profile, $tenant)->getStatusCode());
            self::assertSame(404, $this->later($id, '+1 hour', $profile, $tenant)->getStatusCode());
        }

        $this->answer($id, 0);
        foreach ([self::app(self::AMRO, self::BAKERY, 'another'), self::app(self::AMRO, self::PHARMACY, 'website'), self::app(self::AWSS, self::BAKERY, 'website')] as $other) {
            $this->caller = $other;
            self::assertSame([], $this->read()['questions']);
            self::assertStringContainsString('No question of yours', $this->refused(['id' => $id], QuestionTools::READ));
            self::assertStringContainsString('No open question of yours', $this->refused(['takeBack' => $id], QuestionTools::READ));
        }
        self::assertNull($this->json($this->show($id))['data']['readAt'], 'nobody else marked it as read');
    }

    public function testNoAssistantAnswersNotEvenItsOwnQuestion(): void
    {
        $id = $this->ask();
        foreach (['answer', 'later', 'show'] as $act) {
            $request = $this->request(self::AMRO, ['option' => 0, 'until' => gmdate('Y-m-d\TH:i:s\Z', time() + 3600)]);
            $request->user = (object) ['profile_id' => self::AMRO, 'type' => 'mcp'];
            self::assertSame(403, $this->api->{$act}($request, ['id' => (string) $id])->getStatusCode(), $act);
        }
        self::assertSame('open', $this->json($this->show($id))['data']['status']);
        self::assertSame(['ask_person', 'read_answers'], array_column(QuestionTools::definitions(), 'name'), 'there is no tool that answers');
    }

    public function testLaterLeavesTheListAndComesBack(): void
    {
        $id = $this->ask();
        self::assertSame(200, $this->later($id, '+2 hours')->getStatusCode());
        self::assertSame(0, $this->waiting(self::AMRO)['counts']['total']);
        self::assertSame([], $this->waiting(self::AMRO, 'state=done')['data'], 'put off is not dealt with');
        self::assertSame('waiting', $this->read()['questions'][0]['status']);

        $this->now += 2 * 3600 + 1;
        self::assertSame(1, $this->waiting(self::AMRO)['counts']['questions']);

        self::assertSame(422, $this->later($id, '-1 hour')->getStatusCode());
        self::assertSame(422, $this->later($id, '+40 days')->getStatusCode());
        $this->answer($id, 0);
        self::assertSame(409, $this->later($id, '+1 hour')->getStatusCode());
    }

    public function testAQuestionPutOffCanBeAnsweredAtOnce(): void
    {
        $id = $this->ask();
        $this->later($id, '+2 hours');
        self::assertSame(200, $this->answer($id, 0)->getStatusCode());
        self::assertSame('answered', $this->read()['questions'][0]['status']);
    }

    public function testUrgentComesFirstAndThenTheNewest(): void
    {
        $this->ask('Old?');
        $this->now += 60;
        $this->ask('Urgent?', ['urgent' => true]);
        $this->now += 60;
        $this->ask('New?');

        self::assertSame(['Urgent?', 'New?', 'Old?'], array_map(static fn (array $row): string => $row['question']['question'], $this->waiting(self::AMRO)['data']));
        self::assertSame(['Old?', 'Urgent?', 'New?'], array_map(static fn (array $row): string => $row['question']['question'], $this->waiting(self::AMRO, '')['data']), 'the short list is by age');
    }

    public function testNothingWaitsFromAnAppWhoseAccessWasRemoved(): void
    {
        $apps = new ConnectedApps($this->pdo);
        $apps->admit($this->caller, 'Website assistant', null);
        $id = $this->ask();
        self::assertSame('Website assistant', $this->waiting(self::AMRO)['data'][0]['question']['agent']['name']);

        $app = $apps->list(self::BAKERY, self::AMRO)[0]['id'];
        self::assertTrue($apps->revoke($app, self::BAKERY, self::AMRO, self::AMRO));
        self::assertSame(0, $this->waiting(self::AMRO)['counts']['total']);
        self::assertSame('closed', $this->json($this->show($id))['data']['status']);
        self::assertSame(409, $this->answer($id, 0)->getStatusCode());

        $apps->allow($app, self::BAKERY, self::AMRO, false);
        self::assertSame(1, $this->waiting(self::AMRO)['counts']['total'], 'allowed again, it waits again');
    }

    public function testNothingWaitsFromAnAgentThePersonStoppedUsing(): void
    {
        $agent = (new \Whity\Core\Agent\AgentRepository($this->pdo))->create(self::BAKERY, ['slug' => 'site', 'name' => 'Website assistant', 'name_ar' => 'مساعد الموقع', 'role' => 'Looks after the site', 'tone' => 'plain', 'language' => 'auto'], self::AMRO);
        $assignments = new \Whity\Core\Agent\AgentAssignmentRepository($this->pdo);
        $assignment = $assignments->assign($agent, self::AMRO, self::BAKERY, []);
        $this->caller = new McpPrincipal(self::AMRO, self::AMRO, self::BAKERY, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'key-1', \Whity\Core\Agent\AgentAssignmentRepository::principalId($assignment));
        $this->ask();
        self::assertSame(['name' => 'Website assistant', 'nameAr' => 'مساعد الموقع'], $this->waiting(self::AMRO)['data'][0]['question']['agent']);

        $assignments->revoke($assignment, self::BAKERY, self::AMRO);
        self::assertSame(0, $this->waiting(self::AMRO)['counts']['total']);
    }

    public function testAQuestionGoesWithThePerson(): void
    {
        $this->ask();
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
            $this->pdo->exec('PRAGMA foreign_keys = ON');
        }
        $this->pdo->exec('DELETE FROM profiles WHERE id = ' . self::AMRO);
        $left = $this->pdo->query('SELECT COUNT(*) FROM agent_questions');
        self::assertSame(0, $left === false ? -1 : (int) $left->fetchColumn());
    }

    public function testWhatDoesNotFitIsRefusedInWords(): void
    {
        foreach ([
            'question is missing' => ['question' => "  \n "],
            '2 to 4 options' => ['options' => ['Only one']],
            '2 to 4 option' => ['options' => ['a', 'b', 'c', 'd', 'e']],
            'say the same' => ['options' => ['Yes', 'yes']],
            'counted from 1' => ['suggested' => 3],
            'https://' => ['link' => 'http://example.test/'],
            'no name or password' => ['link' => 'https://amro@example.test/'],
            'full https' => ['link' => 'javascript:alert(1)'],
            'time to come' => ['due' => '2020-01-01T00:00:00Z'],
            'too long' => ['reason' => str_repeat('x', 501)],
        ] as $says => $wrong) {
            self::assertStringContainsString($says, $this->refused($wrong));
        }
        self::assertSame([], $this->told);
        self::assertSame(422, $this->answer($this->ask(), 2)->getStatusCode());
    }

    /** An app that connected before these tools existed has search and call_operation, and nothing else. */
    public function testAnAppWithAnOlderToolListFindsAsksAndReads(): void
    {
        foreach (['ask_person', 'ask a question', 'ask person'] as $words) {
            self::assertContains('ask_person', array_column($this->call(DiscoveryTools::SEARCH, ['query' => $words])['matches'], 'operationId'), $words);
        }
        self::assertContains('read_answers', array_column($this->call(DiscoveryTools::SEARCH, ['query' => 'read answers'])['matches'], 'operationId'));
        $found = $this->call(DiscoveryTools::SEARCH, ['operationId' => 'ask_person']);
        self::assertSame(QuestionTools::definitions()[0]['inputSchema'], $found['inputSchema']);
        self::assertSame([false, false, false], [$found['readOnly'], $found['destructive'], $found['needsApproval']]);

        $id = $this->through(QuestionTools::ASK, self::question())['id'];
        self::assertSame([[self::BAKERY, self::AMRO]], $this->told);
        $this->answer($id, 1);
        self::assertSame('The bread shelf', $this->through(QuestionTools::READ)['questions'][0]['answer']);
        self::assertSame(409, $this->answer($id, 0)->getStatusCode(), 'read is read, whichever way');
    }

    public function testThreeOpenQuestionsAcrossBothWays(): void
    {
        $this->ask('One?');
        $this->through(QuestionTools::ASK, self::question(['question' => 'Two?']));
        $this->ask('Three?');
        self::assertStringContainsString('three open questions', $this->refused(['question' => 'Four?']));
        self::assertStringContainsString('three open questions', $this->refused(['operationId' => QuestionTools::ASK, 'arguments' => self::question(['question' => 'Four?'])], DiscoveryTools::CALL));
        self::assertSame(3, $this->waiting(self::AMRO)['counts']['questions']);
    }

    public function testCallOperationReadsNobodyElsesAnswerAndAnswersNothing(): void
    {
        $id = $this->ask();
        $this->answer($id, 0);
        foreach ([self::app(self::AWSS, self::BAKERY, 'website'), self::app(self::AMRO, self::PHARMACY, 'website'), self::app(self::AMRO, self::BAKERY, 'another')] as $other) {
            $this->caller = $other;
            self::assertSame([], $this->through(QuestionTools::READ)['questions']);
        }
        foreach (['answer_question', 'post_api_me_agent_questions_id_answer'] as $name) {
            self::assertStringContainsString('No operation', $this->refused(['operationId' => $name, 'arguments' => ['id' => $id, 'option' => 0]], DiscoveryTools::CALL));
        }
        self::assertSame([], array_filter(array_keys($this->discovery->ownTools()), static fn (string $name): bool => str_starts_with($name, 'answer')));
    }

    public function testAListTakesNeither(): void
    {
        foreach ([QuestionTools::ASK, QuestionTools::READ] as $tool) {
            self::assertStringContainsString("can't be asked for as a list", $this->refused(['operationId' => $tool, 'items' => [self::question()]], DiscoveryTools::CALL_LIST));
        }
        self::assertSame(0, $this->waiting(self::AMRO)['counts']['total']);
    }

    /** Sessions of one app share a connection (WHIT-2282): each name is an assistant of its own. */
    public function testEachNameHasItsOwnThreeQuestionsAndAnswers(): void
    {
        $marketing = $this->ask('One?', ['name' => 'Marketing']);
        $this->ask('Two?', ['name' => 'marketing']);
        $this->ask('Three?', ['name' => ' Marketing ']);
        self::assertStringContainsString('three open questions', $this->refused(['question' => 'Four?', 'name' => 'Marketing']));
        $stock = $this->ask('One?', ['name' => 'جرد المخزون']);
        self::assertNotSame($marketing, $stock, 'the same words from another assistant are another question');
        $nobody = $this->ask('Four?');
        self::assertSame(5, $this->waiting(self::AMRO)['counts']['questions']);

        $this->answer($marketing, 0);
        $this->answer($stock, 1);
        $this->answer($nobody, 1);
        self::assertStringContainsString('No question of yours', $this->refused(['id' => $marketing], QuestionTools::READ));
        self::assertStringContainsString('No question of yours', $this->refused(['id' => $marketing, 'name' => 'Sales'], QuestionTools::READ));

        $plain = $this->read();
        self::assertSame([$nobody], array_column($plain['questions'], 'id'));
        self::assertSame([2, 2], [$plain['underOtherNames']['waiting'], $plain['underOtherNames']['answered']]);
        foreach ([$marketing, $stock] as $id) {
            self::assertNull($this->json($this->show($id))['data']['readAt'], 'not marked by a reader that did not ask it');
        }

        $own = $this->read(['name' => 'MARKETING']);
        self::assertSame(['answered', 'waiting', 'waiting'], array_reverse(array_column($own['questions'], 'status')));
        self::assertArrayNotHasKey('underOtherNames', $own);
        self::assertNull($this->json($this->show($stock))['data']['readAt']);
        self::assertSame('The bread shelf', $this->read(['name' => 'جرد المخزون', 'id' => $stock])['questions'][0]['answer']);
        self::assertSame(['waiting' => 2, 'answered' => 0], array_diff_key($this->read()['underOtherNames'], ['message' => 1]));
    }

    public function testOnlyTheNameThatAskedTakesAQuestionBack(): void
    {
        $id = $this->ask('One?', ['name' => 'Marketing']);
        foreach ([[], ['name' => 'Sales']] as $other) {
            self::assertStringContainsString('No open question of yours', $this->refused(['takeBack' => $id] + $other, QuestionTools::READ));
        }
        self::assertSame('taken_back', $this->read(['takeBack' => $id, 'name' => 'Marketing'])['status']);
    }

    public function testAConnectionHasSixtyWhateverNamesItUses(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->ask("Question {$i}?", ['name' => 'Desk ' . intdiv($i, 3)]);
        }
        self::assertStringContainsString('60 open questions', $this->refused(['question' => 'One more?', 'name' => 'Desk 99']));
        self::assertStringContainsString('60 open questions', $this->refused(['question' => 'One more?']));
        self::assertSame(60, $this->waiting(self::AMRO)['counts']['questions']);

        $this->read(['takeBack' => $this->read(['name' => 'Desk 7'])['questions'][0]['id'], 'name' => 'Desk 7']);
        $this->ask('One more?', ['name' => 'Desk 99']);

        $this->caller = self::app(self::AMRO, self::BAKERY, 'another');
        $this->ask('Another connection?');
    }

    /** Fifty in the Inbox: urgent first, then the newest, in pages, none lost or twice. */
    public function testFiftyQuestionsComeInPagesUrgentFirst(): void
    {
        for ($i = 0; $i < 50; $i++) {
            $this->now += 60;
            $this->ask("Question {$i}?", ['name' => 'Desk ' . intdiv($i, 3), 'urgent' => $i === 4 || $i === 20]);
        }
        $first = $this->waiting(self::AMRO, 'order=newest&limit=25');
        $second = $this->waiting(self::AMRO, 'order=newest&limit=25&cursor=' . rawurlencode($first['next_cursor']));
        $titles = array_map(static fn (array $row): string => $row['question']['question'], [...$first['data'], ...$second['data']]);
        self::assertSame(['Question 20?', 'Question 4?', 'Question 49?', 'Question 48?'], array_slice($titles, 0, 4));
        self::assertCount(50, array_unique($titles));
        self::assertNull($second['next_cursor']);
        self::assertSame([], $first['truncated']);
    }

    public function testANameIsShownOnlyBesideTheRealApp(): void
    {
        (new ConnectedApps($this->pdo))->admit($this->caller, 'Claude', null);
        $this->ask('One?', ['name' => 'Marketing']);
        $row = $this->waiting(self::AMRO)['data'][0];
        self::assertSame(['Claude', 'Marketing'], [$row['question']['agent']['name'], $row['question']['askedAs']]);
        self::assertSame("Claude (“\u{2068}Marketing\u{2069}”)", $row['item']['subtitle'], 'also in an app that does not know questions');

        foreach (['Whity', 'whity team', 'W.h.i.t.y', "Wh\u{0456}ty", 'Sara”) asks (“', "Mark\u{200B}eting", '<b>Sales</b>', str_repeat('x', 31), '—'] as $wrong) {
            self::assertStringContainsString('name ', $this->refused(['question' => 'Two?', 'name' => $wrong]), $wrong);
        }
        self::assertStringContainsString('name ', $this->refused(['question' => 'Two?', 'name' => 7]));
        self::assertSame(1, $this->waiting(self::AMRO)['counts']['questions']);
    }

    /** What was open before names existed keeps its place, and going back loses no question. */
    public function testTheMigrationKeepsOpenQuestions(): void
    {
        $pdo = $this->pdo;
        $db = \Whity\Database\Database::withFactory(static fn (): PDO => $pdo);
        $db->setMaxLifetimeSeconds(86400);
        $db->setPingIntervalSeconds(86400);
        $db->forceConnect();
        require_once dirname(__DIR__, 3) . '/database/migrations/532_add_agent_question_asker_names.php';
        $old = $this->ask('Old?');
        $this->ask('Named?', ['name' => 'Marketing']);
        \Database\Migrations\AddAgentQuestionAskerNames::down($db);
        \Database\Migrations\AddAgentQuestionAskerNames::up($db);
        \Database\Migrations\AddAgentQuestionAskerNames::up($db);

        self::assertSame(2, $this->waiting(self::AMRO)['counts']['questions']);
        $this->ask('Second?');
        $this->ask('Third?');
        self::assertStringContainsString('three open questions', $this->refused(['question' => 'Fourth?']));
        $this->answer($old, 0);
        self::assertContains('Old?', array_column($this->read()['questions'], 'question'));
    }

    /** The rule for the next new tool: whatever the bare list adds of its own, an older list reaches. */
    public function testEveryToolOfOurOwnIsReachedByAnOlderList(): void
    {
        $own = $this->discovery->ownTools();
        $listed = ($this->discovery->defaultListHandler())([], 'bearer');
        self::assertSame([], array_diff(array_column($listed['tools'], 'name'), array_keys($own)), 'add it to ownTools()');
        foreach (array_diff(array_keys($own), [DiscoveryTools::CALL]) as $name) {
            $this->call(DiscoveryTools::SEARCH, ['operationId' => $name]);
            $said = $this->discovery->call(['name' => DiscoveryTools::CALL, 'arguments' => ['operationId' => $name]], 'bearer')['content'][0]['text'];
            self::assertStringNotContainsString('No operation', $said, $name);
            self::assertStringNotContainsString('call it directly', $said, $name);
        }
    }

    // ----- helpers -----

    /**
     * As an app does that has no such tool in its list.
     *
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function through(string $tool, array $arguments = []): array
    {
        return $this->call(DiscoveryTools::CALL, ['operationId' => $tool, 'arguments' => $arguments]);
    }

    /** @param array<string, mixed> $more */
    private function ask(string $question = 'Which photo goes on the new menu page?', array $more = []): int
    {
        return $this->call(QuestionTools::ASK, self::question(['question' => $question] + $more))['id'];
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function question(array $change = []): array
    {
        return $change + [
            'question' => 'Which photo goes on the new menu page?', 'options' => ['The cake counter', 'The bread shelf'], 'suggested' => 2,
            'why' => 'It stays clear on a small phone.', 'notChecked' => 'How it looks on a very small phone.', 'against' => 'The cakes sell more.',
        ];
    }

    /** @param array<string, mixed> $arguments */
    private function refused(array $arguments, string $tool = QuestionTools::ASK): string
    {
        $result = $this->discovery->call(['name' => $tool, 'arguments' => $tool === QuestionTools::ASK ? self::question($arguments) : $arguments], 'bearer');
        self::assertTrue($result['isError'] ?? false, (string) json_encode($result));

        return $result['content'][0]['text'];
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function call(string $tool, array $arguments): array
    {
        $result = $this->discovery->call(['name' => $tool, 'arguments' => $arguments], 'bearer');
        self::assertArrayNotHasKey('isError', $result, (string) json_encode($result));

        return json_decode($result['content'][0]['text'], true);
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    private function read(array $arguments = []): array
    {
        return $this->call(QuestionTools::READ, $arguments);
    }

    private function show(int $id, int $profile = self::AMRO, int $tenant = self::BAKERY): Response
    {
        return $this->api->show($this->request($profile, null, $tenant), ['id' => (string) $id]);
    }

    private function answer(int $id, int $option, ?string $note = null, int $profile = self::AMRO, int $tenant = self::BAKERY): Response
    {
        return $this->api->answer($this->request($profile, ['option' => $option, 'note' => $note], $tenant), ['id' => (string) $id]);
    }

    private function later(int $id, string $when, int $profile = self::AMRO, int $tenant = self::BAKERY): Response
    {
        return $this->api->later($this->request($profile, ['until' => gmdate('Y-m-d\TH:i:s\Z', (int) strtotime($when))], $tenant), ['id' => (string) $id]);
    }

    /** @return array<string, mixed> */
    private function waiting(int $profile, string $query = 'order=newest', int $tenant = self::BAKERY): array
    {
        $query = $query === 'state=done' ? 'order=newest&state=done' : $query;

        return $this->json($this->list->list($this->request($profile, null, $tenant, '/api/me/waiting?' . $query)));
    }

    /** @param array<string, mixed>|null $body */
    private function request(int $profile, ?array $body = null, int $tenant = self::BAKERY, string $path = '/api/me/agent-questions/1'): Request
    {
        TenantContext::reset();
        TenantContext::setTenantId($tenant);
        $request = new Request($body === null ? 'GET' : 'POST', $path, [], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => $profile];

        return $request;
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        return (array) json_decode($response->getBody(), true);
    }

    private static function app(int $profile, int $tenant, string $client): McpPrincipal
    {
        return new McpPrincipal($profile, $profile, $tenant, 'oauth', ['tools:call'], 'token-' . $client, clientId: $client);
    }
}
