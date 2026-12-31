<?php

declare(strict_types=1);

namespace Tests\Integration\Taskaat;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\TasksApiHandler;
use Whity\Core\Agent\AgentRepository;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Security\EncryptedSecretStore;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Taskaat\TaskaatClient;
use Whity\Core\Taskaat\TaskaatConnection;
use Whity\Core\Taskaat\TaskPeople;
use Whity\Core\Taskaat\TaskRulesSetBy;
use Whity\Core\Taskaat\TaskaatTools;
use Whity\Sdk\Mcp\McpToolContext;
use Whity\Core\Tenant\TenantContext;

/**
 * A10: Tasks and Boards read and write the workspace's Taskaat through its record tools. Real
 * workspace rows (people, memberships, agents, the connection), fake Taskaat.
 */
final class TasksApiRealEngineTest extends TestCase
{
    private const KEY = 'unit-test-encryption-key-please-ignore-0123456789';
    private const BAKERY = 4;
    private const CAFE = 5;
    private const AMRO = 41;
    private const AWSS = 42;
    private const OUTSIDER = 43;

    private PDO $pdo;
    private TasksApiHandler $api;
    private TaskRulesSetBy $setBy;
    private TaskaatTools $tools;
    private TaskaatConnection $connection;
    private int $agentId = 0;

    /** @var list<array{name: string, arguments: array<mixed>}> */
    private array $calls = [];

    /** @var array<string, list<array<mixed>>> scripted MCP results by tool */
    private array $results = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(self::BAKERY);

        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (4, 'Example Bakery', 'example-bakery'), (5, 'Example Cafe', 'example-cafe')");
        foreach ([self::AMRO => 'Amro Saleh', self::AWSS => 'Awss Haddad', self::OUTSIDER => 'Emad Nasser'] as $id => $name) {
            $this->pdo->prepare("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                                 VALUES (?, ?, 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")->execute([$id, $name]);
        }
        $roles = $this->pdo->query('SELECT id FROM roles ORDER BY id LIMIT 1');
        self::assertNotFalse($roles);
        $role = (int) $roles->fetchColumn();
        foreach ([[self::AMRO, self::BAKERY], [self::AWSS, self::BAKERY], [self::OUTSIDER, self::CAFE]] as [$profile, $tenant]) {
            $this->pdo->prepare("INSERT INTO memberships (profile_id, tenant_id, role_id, status, created_at) VALUES (?, ?, ?, 'active', CURRENT_TIMESTAMP)")
                ->execute([$profile, $tenant, $role]);
        }
        SchemaFromMigrations::syncSequences($this->pdo);
        $agents = new AgentRepository($this->pdo);
        $this->pdo->prepare("INSERT INTO agents (tenant_id, slug, name, status, created_at, updated_at) VALUES (?, 'stock', 'Stock assistant', 'active', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)")
            ->execute([self::BAKERY]);
        $agent = $this->pdo->query("SELECT id FROM agents WHERE slug = 'stock'");
        self::assertNotFalse($agent);
        $this->agentId = (int) $agent->fetchColumn();

        $secrets = new EncryptedSecretStore(['v1' => self::KEY], 'v1');
        $settings = new TenantSettingsRepository($this->pdo);
        $now = 2_000_000_000;
        $tokenReplies = [['access_token' => 'at_1', 'refresh_token' => 'rt_1', 'expires_in' => 30 * 86400]];
        $connection = new TaskaatConnection(
            $settings,
            $secrets,
            'https://taskaat.test',
            'https://bakery.example.test/tasks/connect',
            'Whity',
            static fn (string $url, array $headers = []): array => [
                'authorization_endpoint' => 'https://taskaat.test/oauth/authorize',
                'token_endpoint' => 'https://taskaat.test/api/oauth/token',
                'registration_endpoint' => 'https://taskaat.test/api/oauth/register',
            ],
            static function (string $url, array $params) use (&$tokenReplies): ?array {
                return array_shift($tokenReplies);
            },
            static fn (string $url, array $payload): array => ['client_id' => 'c1'],
            static fn (): int => $now,
        );
        parse_str((string) parse_url($connection->start(self::BAKERY, self::AMRO), PHP_URL_QUERY), $query);
        $state = $query['state'] ?? '';
        self::assertIsString($state);
        $connection->complete(self::BAKERY, 'code', $state, self::AMRO);
        $this->connection = $connection;

        $client = new TaskaatClient($connection, function (string $url, array $payload, array $headers): array {
            $name = (string) $payload['params']['name'];
            $this->calls[] = ['name' => $name, 'arguments' => (array) $payload['params']['arguments']];
            $queue = $this->results[$name] ?? [];
            $result = array_shift($queue) ?? ['content' => [['type' => 'text', 'text' => 'ok']]];
            $this->results[$name] = $queue;

            return ['jsonrpc' => '2.0', 'id' => 1, 'result' => $result];
        });
        $this->setBy = new TaskRulesSetBy($this->pdo, $client);
        $this->tools = new TaskaatTools($client, $this->setBy);
        $this->api = new TasksApiHandler($client, new TaskPeople($this->pdo, $agents), $this->setBy);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        $_GET = [];
    }

    /** @param array<string, mixed>|null $body */
    private function request(string $method, string $path, ?array $body = null): Request
    {
        $request = new Request($method, $path, ['Content-Type' => 'application/json'], $body === null ? '' : (string) json_encode($body));
        $request->user = (object) ['profile_id' => self::AMRO];

        return $request;
    }

    /** @param array<string, mixed> $structured */
    private function json(string $tool, array $structured): void
    {
        $this->results[$tool][] = ['content' => [['type' => 'text', 'text' => json_encode($structured)]], 'structuredContent' => $structured];
    }

    /** @return array<string, mixed> */
    private static function body(Response $response): array
    {
        $decoded = json_decode($response->getBody(), true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    /** @return array{name: string, arguments: array<mixed>} */
    private function call(string $name): array
    {
        foreach (array_reverse($this->calls) as $call) {
            if ($call['name'] === $name) {
                return $call;
            }
        }
        self::fail("Taskaat's {$name} was not called");
    }

    public function testMyTasksAsksTaskaatForWhatIsWithMe(): void
    {
        $this->json('list_task_records', ['tasks' => [], 'next_cursor' => null]);

        $response = $this->api->list($this->request('GET', '/api/tasks?view=mine'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('whity:4:person:41', $this->call('list_task_records')['arguments']['assignee_ref']);
    }

    public function testAgentsTasksKeepOnlyTasksWithAnAgent(): void
    {
        $this->json('list_task_records', ['tasks' => [
            ['id' => 'a', 'assignee' => ['kind' => 'agent', 'ref' => 'whity:4:agent:1', 'name' => 'Stock assistant']],
            ['id' => 'b', 'assignee' => ['kind' => 'person', 'ref' => 'whity:4:person:42', 'name' => 'Awss Haddad']],
            ['id' => 'c', 'assignee' => null],
        ], 'next_cursor' => null]);

        $data = self::body($this->api->list($this->request('GET', '/api/tasks?view=agents')))['data'];

        self::assertSame(['a'], array_column($data['tasks'], 'id'));
    }

    public function testATaskGivenToAnAgentIsForThePersonWhoGaveIt(): void
    {
        $this->created();
        $response = $this->api->create($this->request('POST', '/api/tasks', [
            'board' => 'BAKE', 'title' => 'Count the flour', 'assignee' => ['kind' => 'agent', 'id' => $this->agentId],
        ]));

        self::assertSame(201, $response->getStatusCode());
        $assignee = $this->call('create_task')['arguments']['assignee'];
        self::assertSame('agent', $assignee['kind']);
        self::assertSame('Stock assistant', $assignee['name']);
        self::assertSame(['ref' => 'whity:4:person:41', 'name' => 'Amro Saleh'], $assignee['for']);
        self::assertSame(['ref' => 'whity:4:person:41', 'name' => 'Amro Saleh'], $assignee['by']);
    }

    public function testSomeoneFromAnotherWorkspaceCannotBeGivenATask(): void
    {
        $response = $this->api->create($this->request('POST', '/api/tasks', [
            'board' => 'BAKE', 'title' => 'Count the flour', 'assignee' => ['kind' => 'person', 'id' => self::OUTSIDER],
        ]));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testMovingToDoneRunsTaskaatsCompletionAndATaskaatRefusalReachesThePerson(): void
    {
        $this->results['complete_task'][] = ['content' => [['type' => 'text', 'text' => 'Error: the check has no passing evidence yet']], 'isError' => true];

        $response = $this->api->update($this->request('PATCH', '/api/tasks/BAKE-3', ['column' => 'done']), ['task' => 'BAKE-3']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('the check has no passing evidence yet', self::body($response)['error']);
    }

    public function testMovingIntoAwaitingReviewByHandIsRefused(): void
    {
        $response = $this->api->update($this->request('PATCH', '/api/tasks/BAKE-3', ['column' => 'review']), ['task' => 'BAKE-3']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testAcceptingPassesEveryRuleAsAHumanVerdict(): void
    {
        $record = ['id' => 'u1', 'checks' => [['id' => 'r1', 'text' => 'Counted', 'status' => 'met'], ['id' => 'r2', 'text' => 'Photo', 'status' => 'pending']]];
        $this->json('get_task_record', $record);
        $this->json('get_task_record', $record + ['gate' => 'accepted']);

        $response = $this->api->review($this->request('POST', '/api/tasks/BAKE-3/review', ['decision' => 'accept']), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        $review = $this->call('submit_task_review')['arguments'];
        self::assertSame('human', $review['validator']);
        self::assertSame([['rule_id' => 'r1', 'status' => 'pass'], ['rule_id' => 'r2', 'status' => 'pass']], $review['results']);
        self::assertSame(['task_id' => 'BAKE-3'], $this->call('complete_task')['arguments']);
    }

    public function testSendingBackNeedsAReasonAndFailsWhatIsNotMet(): void
    {
        self::assertSame(422, $this->api->review($this->request('POST', '/api/tasks/BAKE-3/review', ['decision' => 'send_back']), ['task' => 'BAKE-3'])->getStatusCode());

        $record = ['id' => 'u1', 'checks' => [['id' => 'r1', 'text' => 'Counted', 'status' => 'met'], ['id' => 'r2', 'text' => 'Photo', 'status' => 'pending']]];
        $this->json('get_task_record', $record);
        $this->api->review($this->request('POST', '/api/tasks/BAKE-3/review', ['decision' => 'send_back', 'note' => 'No photo of the shelf']), ['task' => 'BAKE-3']);

        self::assertSame([
            ['rule_id' => 'r1', 'status' => 'pass', 'note' => 'No photo of the shelf'],
            ['rule_id' => 'r2', 'status' => 'fail', 'note' => 'No photo of the shelf'],
        ], $this->call('submit_task_review')['arguments']['results']);
        self::assertNotContains('complete_task', array_column($this->calls, 'name'));
    }

    public function testAnOlderTaskaatSaysItNeedsAnUpdate(): void
    {
        $this->results['list_boards'][] = ['content' => [['type' => 'text', 'text' => 'Error: Unknown tool: list_boards']], 'isError' => true];

        $response = $this->api->boards($this->request('GET', '/api/tasks/boards'));

        self::assertSame(501, $response->getStatusCode());
        self::assertStringContainsString('Taskaat needs an update', self::body($response)['error']);
        // The screens label this state in the reader's language from the code, not the sentence.
        self::assertSame(['code' => 'taskaat_update_needed'], self::body($response)['details']);
    }

    public function testPatchWritesTheDescriptionAsTheTasksDetail(): void
    {
        $this->json('get_task_record', ['id' => 'u1']);

        $response = $this->api->update($this->request('PATCH', '/api/tasks/BAKE-3', ['description' => 'Count shelf two first.']), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['task_id' => 'BAKE-3', 'detail' => 'Count shelf two first.'], $this->call('update_task')['arguments']);
        self::assertSame(422, $this->api->update($this->request('PATCH', '/api/tasks/BAKE-3', ['description' => ['x']]), ['task' => 'BAKE-3'])->getStatusCode());
    }

    public function testChecklistItemsAreAddedTickedAndDeletedByPosition(): void
    {
        $record = ['id' => 'u1', 'milestones' => [['index' => 0, 'text' => 'Count', 'done' => false], ['index' => 1, 'text' => 'Photo', 'done' => true]]];

        $this->json('get_task_record', $record);
        self::assertSame(201, $this->api->addCheckItem($this->request('POST', '/x', ['text' => ' Weigh ']), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertSame(['task_id' => 'BAKE-3', 'text' => 'Weigh'], $this->call('add_milestone')['arguments']);
        self::assertSame(422, $this->api->addCheckItem($this->request('POST', '/x', ['text' => '  ']), ['task' => 'BAKE-3'])->getStatusCode());

        $this->json('get_task_record', $record);
        $this->api->updateCheckItem($this->request('PATCH', '/x', ['done' => true]), ['task' => 'BAKE-3', 'index' => '0']);
        self::assertSame(['task_id' => 'BAKE-3', 'index' => 0], $this->call('complete_milestone')['arguments']);

        $this->json('get_task_record', $record);
        $this->api->updateCheckItem($this->request('PATCH', '/x', ['done' => false]), ['task' => 'BAKE-3', 'index' => '1']);
        self::assertSame(['task_id' => 'BAKE-3', 'index' => 1], $this->call('uncomplete_milestone')['arguments']);

        $this->json('get_task_record', $record);
        self::assertSame(404, $this->api->deleteCheckItem($this->request('DELETE', '/x'), ['task' => 'BAKE-3', 'index' => '5'])->getStatusCode());
        $this->json('get_task_record', $record);
        $this->api->deleteCheckItem($this->request('DELETE', '/x'), ['task' => 'BAKE-3', 'index' => '0']);
        self::assertSame(['task_id' => 'BAKE-3', 'index' => 0], $this->call('delete_milestone')['arguments']);
    }

    public function testRenamingAnItemRewritesItAndTheOnesAfterItKeepingTicks(): void
    {
        $this->json('get_task_record', ['milestones' => [
            ['index' => 0, 'text' => 'Count', 'done' => true],
            ['index' => 1, 'text' => 'Photo', 'done' => true],
            ['index' => 2, 'text' => 'Sign', 'done' => false],
        ]]);

        $this->api->updateCheckItem($this->request('PATCH', '/x', ['text' => 'Photo of shelf']), ['task' => 'BAKE-3', 'index' => '1']);

        $sequence = array_map(
            static fn (array $c): string => $c['name'] . ':' . ($c['arguments']['index'] ?? $c['arguments']['text'] ?? ''),
            array_values(array_filter($this->calls, static fn (array $c): bool => $c['name'] !== 'get_task_record')),
        );
        self::assertSame([
            'delete_milestone:2', 'delete_milestone:1',
            'add_milestone:Photo of shelf', 'complete_milestone:1', 'add_milestone:Sign',
        ], $sequence);
    }

    public function testCommentsAreListedAndAddedUnderThePersonsName(): void
    {
        $this->json('get_task_activity', ['sessions' => []]);
        self::assertSame(200, $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3'])->getStatusCode());

        $this->json('get_task_activity', ['sessions' => []]);
        $response = $this->api->addComment($this->request('POST', '/x', ['body' => 'Counted twice.']), ['task' => 'BAKE-3']);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(
            ['task_id' => 'BAKE-3', 'type' => 'progress', 'body' => 'Counted twice.', 'actor' => 'Amro Saleh'],
            $this->call('append_session_activity')['arguments'],
        );
        self::assertSame(422, $this->api->addComment($this->request('POST', '/x', ['body' => '']), ['task' => 'BAKE-3'])->getStatusCode());
    }

    /**
     * What get_task_activity answers without `format: json`, and all an older Taskaat can say.
     * Written line by line as Taskaat's MCP server builds it (`# Agent sessions — <title>`, a `▸ Session`
     * line per session, newest first, then `  [type] body` per entry, oldest first).
     */
    private const ACTIVITY_TEXT = "# Agent sessions — Count the shelves\n"
        . "\n▸ Session by Amro Saleh · active · opened 2026-12-20T09:15:02.123456+00:00\n"
        . "  [progress] Counted twice.\n"
        . "  [question] Which shelf first?\n"
        . "\n▸ Session by Claude Code · complete · opened 2026-12-18T16:40:00+00:00\n"
        . "  [result] Shelves A to C done.\nShelf D still to count.";

    /** An entry of the JSON answer, as Taskaat's task_activity.ts builds it. */
    private const JSON_ENTRY = [
        'id' => '7d0f6a52-1c1e-4a55-9a3b-0d6f0a7f1c11', 'type' => 'progress', 'body' => 'Counted twice.',
        'actor' => 'Awss Haddad', 'author_recorded' => true, 'created_at' => '2026-12-21T08:30:00.5+00:00',
        'session_id' => 's-1', 'session_opened_at' => '2026-12-20T09:15:02+00:00', 'session_state' => 'active',
    ];

    private const NO_FORMAT = 'Error: Error: Unknown argument(s) provided: format. Allowed arguments are: task_id, limit.';

    /** @return list<array<mixed>> the arguments of every call to one tool, in order */
    private function argumentsOf(string $tool): array
    {
        return array_values(array_map(
            static fn (array $c): array => $c['arguments'],
            array_filter($this->calls, static fn (array $c): bool => $c['name'] === $tool),
        ));
    }

    public function testCommentsCarryEachEntrysOwnTimeAndAuthor(): void
    {
        $this->json('get_task_activity', ['sessions' => [], 'activity' => [self::JSON_ENTRY], 'has_more' => false]);
        $response = $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([['task_id' => 'BAKE-3', 'limit' => 100, 'format' => 'json']], $this->argumentsOf('get_task_activity'));
        self::assertSame([self::JSON_ENTRY], self::body($response)['data']['activity']);
    }

    public function testAnOlderTaskaatThatRefusesTheFormatIsAskedOnceMoreWithoutIt(): void
    {
        $this->text('get_task_activity', self::NO_FORMAT, true);
        $this->text('get_task_activity', self::ACTIVITY_TEXT);
        $response = $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame([
            ['task_id' => 'BAKE-3', 'limit' => 100, 'format' => 'json'],
            ['task_id' => 'BAKE-3', 'limit' => 100],
        ], $this->argumentsOf('get_task_activity'));
        $first = self::body($response)['data']['activity'][0];
        self::assertSame(['Which shelf first?', 'Amro Saleh', null], [$first['body'], $first['actor'], $first['created_at']]);
    }

    public function testOnlyARefusalOfTheFormatItselfIsAskedAgain(): void
    {
        // `format` among the allowed arguments is not a refusal of it.
        $this->text('get_task_activity', 'Error: Unknown argument(s) provided: limit. Allowed arguments are: task_id, format.', true);
        self::assertSame(422, $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertCount(1, $this->argumentsOf('get_task_activity'));

        // Refused again without it: the answer is the refusal, not a third try.
        $this->calls = [];
        $this->text('get_task_activity', self::NO_FORMAT, true);
        $this->text('get_task_activity', self::NO_FORMAT, true);
        self::assertSame(422, $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertCount(2, $this->argumentsOf('get_task_activity'));
    }

    public function testAddingACommentOnAnOlderTaskaatPostsItOnce(): void
    {
        $this->text('append_session_activity', 'Logged progress on "Count the shelves". Session state: active.');
        $this->text('get_task_activity', self::NO_FORMAT, true);
        $this->text('get_task_activity', self::ACTIVITY_TEXT);
        $response = $this->api->addComment($this->request('POST', '/x', ['body' => 'Counted twice.']), ['task' => 'BAKE-3']);

        self::assertSame(201, $response->getStatusCode());
        self::assertCount(3, self::body($response)['data']['activity']);
        self::assertCount(1, $this->argumentsOf('append_session_activity'));
        self::assertCount(2, $this->argumentsOf('get_task_activity'));
    }

    public function testARefusedCommentIsNeverPostedAgain(): void
    {
        $this->text('append_session_activity', 'Error: Unknown argument(s) provided: actor. Allowed arguments are: task_id, type, body.', true);
        self::assertSame(501, $this->api->addComment($this->request('POST', '/x', ['body' => 'Counted twice.']), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertCount(1, $this->argumentsOf('append_session_activity'));
    }

    public function testArchivedBoardsAreListedOnlyWhenAskedFor(): void
    {
        $bakery = ['id' => 'p-1', 'slug' => 'bakery', 'prefix' => 'BAKE', 'name' => 'Bakery', 'open_count' => 2, 'done_count' => 5, 'url' => 'u'];
        $old = ['id' => 'p-2', 'slug' => 'old', 'prefix' => 'OLD', 'name' => 'Old ovens', 'open_count' => 0, 'done_count' => 9, 'url' => 'u', 'archived_at' => '2026-12-20T10:00:00+00:00'];

        foreach (['', '?include_archived=false'] as $query) {
            $this->calls = [];
            $this->json('list_boards', ['boards' => [$bakery]]);
            $response = $this->api->boards($this->request('GET', '/api/tasks/boards' . $query));
            self::assertSame(['boards' => [$bakery]], self::body($response)['data'], $query);
            self::assertSame([[]], $this->argumentsOf('list_boards'), $query);
        }

        $this->calls = [];
        $this->json('list_boards', ['boards' => [$bakery, $old]]);
        $response = $this->api->boards($this->request('GET', '/api/tasks/boards?include_archived=true'));
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['archived_included' => true, 'boards' => [$bakery, $old]], self::body($response)['data']);
        self::assertSame([['include_archived' => true]], $this->argumentsOf('list_boards'));
    }

    public function testAnOlderTaskaatStillListsTheBoardsInUse(): void
    {
        $this->text('list_boards', 'Error: Error: Unknown argument(s) provided: include_archived. Allowed arguments are: .', true);
        $this->json('list_boards', ['boards' => []]);
        $response = $this->api->boards($this->request('GET', '/api/tasks/boards?include_archived=true'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['archived_included' => false, 'boards' => []], self::body($response)['data']);
        self::assertSame([['include_archived' => true], []], $this->argumentsOf('list_boards'));
    }

    public function testCommentsReadTaskaatsTextAnswerIntoTheActivityList(): void
    {
        $this->text('get_task_activity', self::ACTIVITY_TEXT);
        $response = $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        $data = self::body($response)['data'];
        self::assertIsArray($data);
        self::assertSame([
            ['Which shelf first?', 'Amro Saleh', '2026-12-20T09:15:02.123456+00:00'],
            ['Counted twice.', 'Amro Saleh', '2026-12-20T09:15:02.123456+00:00'],
            ["Shelves A to C done.\nShelf D still to count.", 'Claude Code', '2026-12-18T16:40:00+00:00'],
        ], array_map(static fn (array $a): array => [$a['body'], $a['actor'], $a['session_opened_at']], $data['activity']));
        self::assertCount(2, $data['sessions']);
    }

    public function testATaskWithNothingLoggedHasNoCommentsRatherThanAnError(): void
    {
        $this->text('get_task_activity', 'No agent sessions on "Count the shelves" yet.');
        $response = $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['sessions' => [], 'activity' => []], self::body($response)['data']);
    }

    public function testCommentsOnAMissingTaskAreNotFound(): void
    {
        $this->text('get_task_activity', 'Task not found.');
        self::assertSame(404, $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3'])->getStatusCode());
    }

    public function testAddingACommentIsASuccessWhenTaskaatAnswersInText(): void
    {
        $this->text('append_session_activity', 'Logged progress on "Count the shelves". Session state: active.');
        $this->text('get_task_activity', self::ACTIVITY_TEXT);
        $response = $this->api->addComment($this->request('POST', '/x', ['body' => 'Counted twice.']), ['task' => 'BAKE-3']);

        self::assertSame(201, $response->getStatusCode());
        $data = self::body($response)['data'];
        self::assertIsArray($data);
        self::assertSame('Which shelf first?', $data['activity'][0]['body']);
    }

    public function testAddingACommentToAMissingTaskIsNotFound(): void
    {
        $this->text('append_session_activity', 'Task not found.');
        self::assertSame(404, $this->api->addComment($this->request('POST', '/x', ['body' => 'Counted twice.']), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertSame([], array_values(array_filter($this->calls, static fn (array $c): bool => $c['name'] === 'get_task_activity')));
    }

    public function testASavedCommentStaysASuccessWhenTheThreadCannotBeReadBack(): void
    {
        $this->text('append_session_activity', 'Logged progress on "Count the shelves". Session state: active.');
        $this->text('get_task_activity', 'Something Whity has never seen.');
        $response = $this->api->addComment($this->request('POST', '/x', ['body' => 'Counted twice.']), ['task' => 'BAKE-3']);

        self::assertSame(201, $response->getStatusCode());
        $data = self::body($response)['data'];
        self::assertIsArray($data);
        self::assertSame(['Counted twice.', 'Amro Saleh'], [$data['activity'][0]['body'], $data['activity'][0]['actor']]);
    }

    public function testAnUnreadableActivityAnswerIsNotShownAsTheThread(): void
    {
        $this->text('get_task_activity', 'Something Whity has never seen.');
        $response = $this->api->comments($this->request('GET', '/x'), ['task' => 'BAKE-3']);

        self::assertSame(502, $response->getStatusCode());
        self::assertStringNotContainsString('never seen', $response->getBody());
    }

    public function testMovingToAnotherBoardSetsTheColumnOnTheNewShortId(): void
    {
        $this->json('get_task_record', ['short_id' => 'OVEN-9']);
        $this->json('get_task_record', ['short_id' => 'OVEN-9']);

        $response = $this->api->move($this->request('POST', '/x', ['board' => 'OVEN', 'section' => 'sec-1', 'column' => 'doing']), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['task_id' => 'BAKE-3', 'target_project_id' => 'OVEN', 'target_section_id' => 'sec-1'], $this->call('move_task_to_project')['arguments']);
        self::assertSame(['task_id' => 'OVEN-9', 'status' => 'in_progress'], $this->call('update_task')['arguments']);
        self::assertSame(422, $this->api->move($this->request('POST', '/x', ['column' => 'todo']), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertSame(422, $this->api->move($this->request('POST', '/x', ['board' => 'OVEN', 'column' => 'done']), ['task' => 'BAKE-3'])->getStatusCode());
    }

    public function testANewBoardIsATaskaatProjectAndComesBackFromTheList(): void
    {
        $this->json('list_boards', ['boards' => [
            ['id' => 'p-1', 'slug' => 'bakery', 'prefix' => 'BAKE', 'name' => 'Bakery', 'url' => 'https://taskaat.test/p/bakery'],
            ['id' => 'p-2', 'slug' => 'ovens', 'prefix' => 'OVEN', 'name' => 'Ovens', 'url' => 'https://taskaat.test/p/ovens'],
        ]]);

        $response = $this->api->createBoard($this->request('POST', '/api/tasks/boards', ['name' => '  Ovens ', 'prefix' => 'OVEN']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['name' => 'Ovens', 'prefix' => 'OVEN'], $this->call('create_project')['arguments']);
        $data = self::body($response)['data'];
        self::assertTrue($data['created']);
        self::assertSame('p-2', $data['board']['id']);
    }

    public function testANewBoardWithoutAPrefixIsFoundByName(): void
    {
        $this->json('list_boards', ['boards' => [['id' => 'p-3', 'slug' => 'deliveries', 'prefix' => 'DELI', 'name' => 'Deliveries', 'url' => 'u']]]);

        $response = $this->api->createBoard($this->request('POST', '/api/tasks/boards', ['name' => 'Deliveries']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['name' => 'Deliveries'], $this->call('create_project')['arguments']);
        self::assertSame('p-3', self::body($response)['data']['board']['id']);
    }

    public function testABoardNeedsANameAndAWellFormedPrefix(): void
    {
        self::assertSame(422, $this->api->createBoard($this->request('POST', '/x', ['name' => ' ']))->getStatusCode());
        self::assertSame(422, $this->api->createBoard($this->request('POST', '/x', ['name' => str_repeat('a', 201)]))->getStatusCode());
        self::assertSame(422, $this->api->createBoard($this->request('POST', '/x', ['name' => 'Ovens', 'prefix' => 'ov']))->getStatusCode());
        self::assertSame(422, $this->api->createBoard($this->request('POST', '/x', ['name' => 'Ovens', 'prefix' => 'TOOLONG']))->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testATaskaatRefusalOfANewBoardReachesThePerson(): void
    {
        $this->results['create_project'][] = ['content' => [['type' => 'text', 'text' => 'Error: prefix OVEN is already used']], 'isError' => true];

        $response = $this->api->createBoard($this->request('POST', '/x', ['name' => 'Ovens', 'prefix' => 'OVEN']));

        self::assertSame(422, $response->getStatusCode());
        self::assertSame('prefix OVEN is already used', self::body($response)['error']);
    }

    public function testRenamingABoardUpdatesTheProjectAndAnswersTheBoard(): void
    {
        $this->json('get_board', ['project' => ['id' => 'p-2', 'slug' => 'ovens', 'name' => 'Ovens and trays'], 'columns' => [], 'tasks' => []]);

        $response = $this->api->updateBoard($this->request('PATCH', '/x', ['name' => 'Ovens and trays']), ['board' => 'OVEN']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['project_id' => 'OVEN', 'name' => 'Ovens and trays'], $this->call('update_project')['arguments']);
        self::assertSame(['project_id' => 'OVEN'], $this->call('get_board')['arguments']);
        self::assertSame('Ovens and trays', self::body($response)['data']['project']['name']);
    }

    public function testANewPrefixFindsTheBoardUnderItUnlessAskedByItsId(): void
    {
        $this->api->updateBoard($this->request('PATCH', '/x', ['prefix' => 'OVN']), ['board' => 'OVEN']);
        self::assertSame(['project_id' => 'OVEN', 'prefix' => 'OVN'], $this->call('update_project')['arguments']);
        self::assertSame(['project_id' => 'OVN'], $this->call('get_board')['arguments']);

        $id = '0b6f2c1e-4a7d-4f3e-9a51-2d8c7e6b5a40';
        $this->api->updateBoard($this->request('PATCH', '/x', ['prefix' => 'OVN']), ['board' => $id]);
        self::assertSame(['project_id' => $id], $this->call('get_board')['arguments']);
    }

    public function testABoardChangeNeedsSomethingToChangeAndAKnownBoard(): void
    {
        self::assertSame(422, $this->api->updateBoard($this->request('PATCH', '/x', []), ['board' => 'OVEN'])->getStatusCode());
        self::assertSame(422, $this->api->updateBoard($this->request('PATCH', '/x', ['name' => '']), ['board' => 'OVEN'])->getStatusCode());
        self::assertSame(422, $this->api->updateBoard($this->request('PATCH', '/x', ['prefix' => 'a b']), ['board' => 'OVEN'])->getStatusCode());
        self::assertSame(404, $this->api->updateBoard($this->request('PATCH', '/x', ['name' => 'Ovens']), ['board' => '../x'])->getStatusCode());
        self::assertSame([], $this->calls);
    }

    private const SECTION = '5d1c9a2e-7b3f-4e8a-9c6d-1a2b3c4d5e6f';
    private const LABEL = '8e2f4a6b-1c3d-4e5f-8a9b-0c1d2e3f4a5b';

    /** @param list<array<string, string>> $sections */
    private function board(array $sections): void
    {
        $this->json('get_board', ['project' => ['id' => 'p-1', 'slug' => 'bakery', 'name' => 'Bakery'], 'columns' => [], 'sections' => $sections, 'labels' => [], 'tasks' => []]);
    }

    private function text(string $tool, string $text, bool $error = false): void
    {
        $this->results[$tool][] = ['content' => [['type' => 'text', 'text' => $text]]] + ($error ? ['isError' => true] : []);
    }

    /** Taskaat's plain-text answer to a create_task that made the task. */
    private function created(): void
    {
        $this->text('create_task', "Created task BAKE-12 — \"Count the flour\"\nid: 0b6f2c1e-3d4a-4b5c-8d9e-0f1a2b3c4d5e");
    }

    public function testANewTaskIsReportedAsCreated(): void
    {
        $this->created();

        $response = $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour']));

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['created' => true, 'task' => 'BAKE-12'], self::body($response)['data']);

        // Taskaat's similar-task note under a created task, and a title naming the guard, are still a success.
        $this->text('create_task', "Created task BAKE-13 — \"Reword the DUPLICATE GUARD notice\"\nid: 1b6f2c1e-3d4a-4b5c-8d9e-0f1a2b3c4d5e\n\n"
            . "⧉ Similar existing task(s) — READ these before assuming this is new:\n  • BAKE-7 [pending] \"Count the flour\" (61% match)");
        self::assertSame(201, $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Reword the DUPLICATE GUARD notice']))->getStatusCode());
    }

    public function testANewTaskGoesIntoASectionOfItsBoard(): void
    {
        $this->board([['id' => self::SECTION, 'name' => 'Oven']]);
        $this->created();
        $new = fn (mixed $section): \Whity\Core\Response => $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour', 'section' => $section]));

        self::assertSame(201, $new(self::SECTION)->getStatusCode());
        self::assertSame(self::SECTION, $this->call('create_task')['arguments']['section_id']);

        // A section of another board, and something that is no section id, make no task.
        $this->calls = [];
        $this->board([['id' => self::SECTION, 'name' => 'Oven']]);
        self::assertSame(404, $new(self::LABEL)->getStatusCode());
        self::assertSame(422, $new('Oven')->getStatusCode());
        self::assertSame(['get_board'], array_column($this->calls, 'name'));
    }

    public function testATaskTaskaatsDuplicateGuardRefusesIsAConflictNamingTheOpenTask(): void
    {
        $this->text('create_task', "⧉ DUPLICATE GUARD — \"Count the flour\" has the same title as an existing OPEN task:\n"
            . "  • BAKE-7 [pending] \"Count the flour\" (100% match)\n\n"
            . "Converge, don't fork: work the existing task, or merge_task_as_duplicate(duplicate_task_id, canonical_task_id) to fold copies into one. If this really is distinct, pass allow_duplicate: true to create it anyway.");

        $response = $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour']));

        self::assertSame(409, $response->getStatusCode());
        $body = self::body($response);
        self::assertArrayNotHasKey('data', $body);
        self::assertSame(['code' => 'task_duplicate', 'existing_task' => 'BAKE-7'], $body['details']);
        self::assertStringContainsString('already has an open task with that title: BAKE-7', $body['error']);
        self::assertStringNotContainsString('allow_duplicate', $body['error']);
    }

    public function testATaskaatThatAnswersTooLateIsA504TheAppsCanWord(): void
    {
        // The wait ran out: no JSON, and the clock moved past the timeout meanwhile.
        $now = 0;
        $client = new TaskaatClient(
            $this->connection,
            static function () use (&$now): ?array {
                $now += TaskaatClient::TIMEOUT_SECONDS * 1_000_000_000;

                return null;
            },
            static function () use (&$now): int {
                return $now;
            },
        );
        $api = new TasksApiHandler($client, new TaskPeople($this->pdo, new AgentRepository($this->pdo)), new TaskRulesSetBy($this->pdo, $client));

        $response = $api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour']));

        self::assertSame(504, $response->getStatusCode());
        $body = self::body($response);
        self::assertSame(['code' => 'taskaat_timeout'], $body['details']);
        self::assertStringContainsString('may have been made anyway', $body['error']);
        self::assertLessThan(30, TaskaatClient::TIMEOUT_SECONDS, "under PHP's 30-second limit");
    }

    public function testATaskaatThatFailsAtOnceIsStillNotAnswering(): void
    {
        $client = new TaskaatClient($this->connection, static fn (): ?array => null, static fn (): int => 0);
        $api = new TasksApiHandler($client, new TaskPeople($this->pdo, new AgentRepository($this->pdo)), new TaskRulesSetBy($this->pdo, $client));

        $response = $api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour']));

        self::assertSame(502, $response->getStatusCode());
        self::assertSame(['code' => 'taskaat_not_answering'], self::body($response)['details'] ?? null);
    }

    public function testADuplicateRefusalWithoutAShortIdIsStillAConflict(): void
    {
        // Taskaat's database-side guard can name the open task by its title alone.
        $this->text('create_task', "⧉ DUPLICATE GUARD — \"Count the flour\" has the same title as an existing OPEN task:\n"
            . "  • Count the flour \"Count the flour\" (97% match)\n\nConverge, don't fork.");

        $response = $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour']));

        self::assertSame(409, $response->getStatusCode());
        self::assertSame(['code' => 'task_duplicate'], self::body($response)['details']);
    }

    public function testAnyOtherPlainTextAnswerToACreateIsNotReportedAsCreated(): void
    {
        $this->text('create_task', 'Project "NOPE" not found.');
        self::assertSame(404, $this->api->create($this->request('POST', '/api/tasks', ['board' => 'NOPE', 'title' => 'Count the flour']))->getStatusCode());

        $this->text('create_task', 'Refused: the title reads like a tool result, not a task.');
        $response = $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour']));
        self::assertSame(422, $response->getStatusCode());
        self::assertSame('Refused: the title reads like a tool result, not a task.', self::body($response)['error']);
    }

    public function testANewSectionIsCreatedOnTheBoardAndComesBackWithItsId(): void
    {
        $this->text('create_section', "Created section \"Shelves\" in \"Bakery\"\nid: " . self::SECTION);
        $this->board([['id' => self::SECTION, 'name' => 'Shelves']]);

        $response = $this->api->createSection($this->request('POST', '/x', ['name' => ' Shelves ']), ['board' => 'BAKE']);

        self::assertSame(201, $response->getStatusCode());
        self::assertSame(['project_id' => 'BAKE', 'name' => 'Shelves'], $this->call('create_section')['arguments']);
        $data = self::body($response)['data'];
        self::assertSame(['id' => self::SECTION, 'name' => 'Shelves'], $data['section']);
        self::assertSame('p-1', $data['board']['project']['id']);
    }

    public function testASectionNameTheBoardAlreadyHasIsRefused(): void
    {
        $this->text('create_section', 'Nothing created: "Bakery" already has "Shelves".');

        $response = $this->api->createSection($this->request('POST', '/x', ['name' => 'Shelves']), ['board' => 'BAKE']);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(['code' => 'section_exists'], self::body($response)['details']);
        self::assertNotContains('get_board', array_column($this->calls, 'name'));
    }

    public function testASectionOnAnUnknownBoardIsNotFoundAndANameIsNeeded(): void
    {
        $this->text('create_section', 'Project "NOPE" not found.');
        self::assertSame(404, $this->api->createSection($this->request('POST', '/x', ['name' => 'Shelves']), ['board' => 'NOPE'])->getStatusCode());

        $this->calls = [];
        self::assertSame(422, $this->api->createSection($this->request('POST', '/x', ['name' => '  ']), ['board' => 'BAKE'])->getStatusCode());
        self::assertSame(422, $this->api->createSection($this->request('POST', '/x', ['name' => str_repeat('a', 201)]), ['board' => 'BAKE'])->getStatusCode());
        self::assertSame(404, $this->api->createSection($this->request('POST', '/x', ['name' => 'Shelves']), ['board' => '../x'])->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testRenamingASectionChecksItIsOnTheBoardFirst(): void
    {
        $this->board([['id' => self::SECTION, 'name' => 'Shelves']]);
        $this->text('rename_section', 'Renamed section "Shelves" → "Top shelves" in "Bakery".');
        $this->board([['id' => self::SECTION, 'name' => 'Top shelves']]);

        $response = $this->api->updateSection($this->request('PATCH', '/x', ['name' => 'Top shelves']), ['board' => 'BAKE', 'section' => self::SECTION]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['project_id' => 'BAKE', 'section_id' => self::SECTION, 'name' => 'Top shelves'], $this->call('rename_section')['arguments']);
        self::assertSame('Top shelves', self::body($response)['data']['section']['name']);
    }

    public function testASectionOfAnotherBoardIsNotFoundAndNothingIsWritten(): void
    {
        $this->board([['id' => 'aaaaaaaa-0000-4000-8000-000000000000', 'name' => 'Elsewhere']]);

        self::assertSame(404, $this->api->updateSection($this->request('PATCH', '/x', ['name' => 'Top']), ['board' => 'BAKE', 'section' => self::SECTION])->getStatusCode());
        $this->board([]);
        self::assertSame(404, $this->api->deleteSection($this->request('DELETE', '/x'), ['board' => 'BAKE', 'section' => self::SECTION])->getStatusCode());
        self::assertSame(404, $this->api->deleteSection($this->request('DELETE', '/x'), ['board' => 'BAKE', 'section' => 'not-a-uuid'])->getStatusCode());
        self::assertSame(['get_board', 'get_board'], array_column($this->calls, 'name'));
    }

    public function testDeletingASectionWithTasksIsRefusedUnlessTheTasksGoToo(): void
    {
        $this->board([['id' => self::SECTION, 'name' => 'Shelves']]);
        $this->text('delete_section', 'Section "Shelves" still has 2 tasks. Move them to another section first, or pass delete_tasks: true to delete the section together with its tasks.');

        $refused = $this->api->deleteSection($this->request('DELETE', '/x'), ['board' => 'BAKE', 'section' => self::SECTION]);

        self::assertSame(422, $refused->getStatusCode());
        self::assertSame(['code' => 'section_not_empty'], self::body($refused)['details']);
        self::assertSame(['project_id' => 'BAKE', 'section_id' => self::SECTION], $this->call('delete_section')['arguments']);

        $this->board([['id' => self::SECTION, 'name' => 'Shelves']]);
        $this->text('delete_section', 'Deleted section "Shelves" and its 2 tasks.');
        $this->board([]);

        $response = $this->api->deleteSection($this->request('DELETE', '/x?with_tasks=true'), ['board' => 'BAKE', 'section' => self::SECTION]);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['project_id' => 'BAKE', 'section_id' => self::SECTION, 'delete_tasks' => true], $this->call('delete_section')['arguments']);
        self::assertSame([], self::body($response)['data']['sections']);
    }

    public function testLabelsAreSentToTaskaatOnPatchAndOnCreate(): void
    {
        $this->json('get_task_record', ['id' => 'u1']);

        $response = $this->api->update($this->request('PATCH', '/x', ['labels' => [strtoupper(self::LABEL), self::LABEL]]), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['task_id' => 'BAKE-3', 'labels' => [self::LABEL]], $this->call('update_task')['arguments']);

        $this->api->update($this->request('PATCH', '/x', ['labels' => []]), ['task' => 'BAKE-3']);
        self::assertSame(['task_id' => 'BAKE-3', 'labels' => []], $this->call('update_task')['arguments']);

        $this->created();
        self::assertSame(201, $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour', 'labels' => [self::LABEL]]))->getStatusCode());
        self::assertSame([self::LABEL], $this->call('create_task')['arguments']['labels']);
    }

    /** WHIT-2195 */
    public function testATaskSaysWhatItWaitsForAndWhatAnOlderTaskaatCanNot(): void
    {
        $rows = [
            ['hidden' => false, 'id' => 'u2', 'short_id' => 'BAKE-2', 'title' => 'Order flour', 'status' => 'pending', 'enforced' => true],
            ['hidden' => true, 'id' => null, 'short_id' => null, 'title' => null, 'status' => null, 'enforced' => false],
        ];
        $this->json('get_task_record', ['id' => 'u1', 'blocked_by' => $rows, 'agent_ready' => false, 'contract' => null]);
        $this->json('get_task_record', ['id' => 'u1']);

        $data = self::body($this->api->show($this->request('GET', '/x'), ['task' => 'BAKE-3']))['data'];
        self::assertSame($rows, $data['blocked_by']);
        self::assertSame([], $data['needs_update']);

        $old = self::body($this->api->show($this->request('GET', '/x'), ['task' => 'BAKE-3']))['data'];
        self::assertArrayNotHasKey('blocked_by', $old);
        self::assertSame(['links', 'ready', 'done_means'], $old['needs_update']);
    }

    public function testTheTasksItWaitsForAreSetAndClearedTogether(): void
    {
        foreach ([1, 2, 3, 4, 5, 6] as $ignored) {
            $this->json('get_task_record', ['id' => 'u1', 'blocked_by' => []]);
        }

        self::assertSame(200, $this->api->update($this->request('PATCH', '/x', ['blocked_by' => ['BAKE-1', 'BAKE-2', 'BAKE-1'], 'enforce_blocked_by' => true]), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertSame(['task_id' => 'BAKE-3', 'enforce_blocked_by' => true, 'blocked_by' => ['BAKE-1', 'BAKE-2']], $this->call('update_task')['arguments']);

        $this->api->update($this->request('PATCH', '/x', ['blocked_by' => [], 'enforce_blocked_by' => false]), ['task' => 'BAKE-3']);
        self::assertSame(['task_id' => 'BAKE-3', 'enforce_blocked_by' => false, 'blocked_by' => []], $this->call('update_task')['arguments']);

        $this->api->update($this->request('PATCH', '/x', ['enforce_blocked_by' => true]), ['task' => 'BAKE-3']);
        self::assertSame(['task_id' => 'BAKE-3', 'enforce_blocked_by' => true], $this->call('update_task')['arguments']);
    }

    public function testMalformedLinksAreRefusedBeforeTaskaat(): void
    {
        foreach ([['blocked_by' => ['BAKE-1']], ['blocked_by' => ['BAKE-1'], 'enforce_blocked_by' => 'yes'], ['enforce_blocked_by' => null],
            ...array_map(static fn (mixed $ids): array => ['blocked_by' => $ids, 'enforce_blocked_by' => true], ['BAKE-1', null, [7], ['a b'], ['x' => 'BAKE-1'], array_fill(0, 51, 'BAKE-1')])] as $body) {
            self::assertSame(422, $this->api->update($this->request('PATCH', '/x', $body), ['task' => 'BAKE-3'])->getStatusCode());
        }
        self::assertSame([], $this->calls);
    }

    /** It would take the list and drop what it can't find without a word. */
    public function testAnOlderTaskaatIsNotGivenLinks(): void
    {
        $this->json('get_task_record', ['id' => 'u1']);

        $response = $this->api->update($this->request('PATCH', '/x', ['title' => 'Count', 'blocked_by' => ['BAKE-1'], 'enforce_blocked_by' => true]), ['task' => 'BAKE-3']);

        self::assertSame(501, $response->getStatusCode());
        self::assertSame(['code' => 'taskaat_update_needed'], self::body($response)['details']);
        self::assertSame(['get_task_record'], array_column($this->calls, 'name'));
    }

    public function testALinkTaskaatRefusesIsSaidInPlainWords(): void
    {
        foreach ([
            "blocked_by_circle: BAKE-3 > hidden > BAKE-3\nThese tasks block each other. Nothing was saved." => ['taskaat_link_circle', 'none could start: BAKE-3 > hidden > BAKE-3. Nothing'],
            'blocked_by_circle' => ['taskaat_link_circle', 'none could start. '],
            "blocked_by_self\nA task cannot be blocked by itself. Nothing was saved." => ['taskaat_link_self', 'wait for itself'],
            "blocked_by_not_found: BAKE-99, x\nNot found: BAKE-99, x. Nothing was saved." => ['taskaat_link_not_found', 'open here: BAKE-99, x. Nothing'],
        ] as $refusal => [$code, $words]) {
            $this->json('get_task_record', ['id' => 'u1', 'blocked_by' => []]);
            $this->text('update_task', 'Error: ' . $refusal, true);

            $response = $this->api->update($this->request('PATCH', '/x', ['blocked_by' => ['BAKE-7'], 'enforce_blocked_by' => true]), ['task' => 'BAKE-3']);

            self::assertSame(422, $response->getStatusCode());
            self::assertSame(['code' => $code], self::body($response)['details']);
            self::assertStringContainsString($words, self::body($response)['error']);
            self::assertStringNotContainsString('blocked_by', self::body($response)['error']);
        }
    }

    /** WHIT-2196 */
    public function testAPersonMarksATaskReadyForARunnerAndTakesItBack(): void
    {
        foreach ([true, false] as $ready) {
            $this->json('get_task_record', ['id' => 'u1', 'agent_ready' => !$ready]);
            $this->json('get_task_record', ['id' => 'u1', 'agent_ready' => $ready]);

            $response = $this->api->update($this->request('PATCH', '/x', ['agent_ready' => $ready]), ['task' => 'BAKE-3']);

            self::assertSame($ready, self::body($response)['data']['agent_ready']);
            self::assertSame(['task_id' => 'BAKE-3', 'agent_ready' => $ready], $this->call('update_task')['arguments']);
        }
        self::assertSame(422, $this->api->update($this->request('PATCH', '/x', ['agent_ready' => 1]), ['task' => 'BAKE-3'])->getStatusCode());
    }

    public function testNoAppOrKeyMarksATaskReady(): void
    {
        foreach (['mcp', 'api_key'] as $type) {
            $request = $this->request('PATCH', '/x', ['title' => 'Count', 'agent_ready' => true]);
            $request->user = (object) ['profile_id' => self::AMRO, 'type' => $type];

            self::assertSame(403, $this->api->update($request, ['task' => 'BAKE-3'])->getStatusCode());
        }
        self::assertSame([], $this->calls);
    }

    public function testAnOlderTaskaatSaysItNeedsAnUpdateForReady(): void
    {
        $this->json('get_task_record', ['id' => 'u1']);

        $response = $this->api->update($this->request('PATCH', '/x', ['agent_ready' => true]), ['task' => 'BAKE-3']);

        self::assertSame(501, $response->getStatusCode());
        self::assertSame(['code' => 'taskaat_update_needed'], self::body($response)['details']);
        self::assertSame(['get_task_record'], array_column($this->calls, 'name'));
    }

    /** WHIT-2200 */
    public function testAPersonChangesWhatDoneMeansAlsoOnceTheTaskHasStarted(): void
    {
        $saved = ['rules' => [['id' => 'r2', 'label' => 'Counted', 'rule' => 'Every shelf is counted.', 'description' => null, 'kind' => 'judgment', 'severity' => 'blocker']], 'confirmed' => false, 'confirmed_by' => null, 'confirmed_at' => null, 'edited_at' => 'T1'];
        $this->json('get_task_record', ['id' => 'u1', 'status' => 'in_progress', 'contract' => $saved]);
        $this->json('get_task_record', ['id' => 'u1', 'status' => 'in_progress', 'contract' => ['edited_at' => 'T2'] + $saved]);

        $response = $this->api->doneMeans($this->request('PUT', '/x', ['edited_at' => 'T1', 'rules' => [
            ['rule' => ' A photo of each shelf. ', 'label' => '', 'kind' => 'check', 'severity' => 'warning'],
            $saved['rules'][0],
            ['rule' => 'Signed.'],
        ]]), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('T2', self::body($response)['data']['contract']['edited_at']);
        self::assertSame(['task_id' => 'BAKE-3', 'contract' => ['rules' => [
            ['id' => 'r1', 'rule' => 'A photo of each shelf.', 'kind' => 'check', 'severity' => 'warning'],
            ['id' => 'r2', 'label' => 'Counted', 'rule' => 'Every shelf is counted.', 'kind' => 'judgment', 'severity' => 'blocker'],
            ['id' => 'r3', 'rule' => 'Signed.', 'kind' => 'judgment', 'severity' => 'blocker'],
        ]]], $this->call('set_output_contract')['arguments']);
    }

    public function testRulesSomebodyElseChangedAreNotWrittenOver(): void
    {
        foreach ([[['edited_at' => 'T2', 'rules' => []], 'T1'], [['edited_at' => 'T2', 'rules' => []], null], [null, 'T1']] as [$contract, $read]) {
            $this->calls = [];
            $this->json('get_task_record', ['id' => 'u1', 'status' => 'pending', 'contract' => $contract]);

            $response = $this->api->doneMeans($this->request('PUT', '/x', ['rules' => [], 'edited_at' => $read]), ['task' => 'BAKE-3']);

            self::assertSame(409, $response->getStatusCode());
            self::assertSame(['code' => 'taskaat_rules_changed'], self::body($response)['details']);
            self::assertSame(['get_task_record'], array_column($this->calls, 'name'));
        }
    }

    public function testAKeyCannotChangeTheRulesOfATaskThatStarted(): void
    {
        foreach ([[['status' => 'in_progress'], 403], [['status' => 'done'], 403], [['status' => 'pending', 'started_at' => 'T0'], 403], [['status' => 'pending', 'started_at' => null], 200]] as [$state, $status]) {
            $this->json('get_task_record', ['id' => 'u1', 'contract' => null] + $state);
            if ($status === 200) {
                $this->json('get_task_record', ['id' => 'u1', 'contract' => null] + $state);
            }
            $request = $this->request('PUT', '/x', ['rules' => [], 'edited_at' => null]);
            $request->user = (object) ['profile_id' => self::AMRO, 'type' => 'api_key'];

            self::assertSame($status, $this->api->doneMeans($request, ['task' => 'BAKE-3'])->getStatusCode());
        }
    }

    /**
     * @param list<string> $rules
     * @return array<string, mixed>
     */
    private static function ruled(array $rules, ?string $at = 'T1', string $task = 'u1'): array
    {
        $held = [];
        foreach ($rules as $i => $rule) {
            $held[] = ['id' => 'r' . ($i + 1), 'label' => mb_substr($rule, 0, 40), 'rule' => $rule, 'description' => null, 'kind' => 'judgment', 'severity' => 'blocker'];
        }

        return ['id' => $task, 'status' => 'pending', 'started_at' => null, 'contract' => ['rules' => $held, 'confirmed' => false, 'confirmed_by' => null, 'confirmed_at' => null, 'edited_at' => $at]];
    }

    /**
     * @param array<string, mixed> $record
     * @return array{state: string, name: string|null, at: string|null}|null
     */
    private function rulesSet(array $record): ?array
    {
        $this->json('get_task_record', $record);

        return self::body($this->api->show($this->request('GET', '/x'), ['task' => 'BAKE-3']))['data']['rules_set'];
    }

    /**
     * @param list<string>         $rules
     * @param array<string, mixed> $after what Taskaat holds after the save
     */
    private function saveRules(array $rules, array $after, string $type = 'access'): Response
    {
        $this->json('get_task_record', ['id' => 'u1', 'status' => 'pending', 'contract' => null]);
        $this->json('get_task_record', $after);
        $request = $this->request('PUT', '/x', ['edited_at' => null, 'rules' => array_map(static fn (string $rule): array => ['rule' => $rule], $rules)]);
        $request->user = (object) ['profile_id' => self::AMRO, 'type' => $type];

        return $this->api->doneMeans($request, ['task' => 'BAKE-3']);
    }

    public function testAPersonsRulesCarryTheirNameUntilAnythingAboutThemChanges(): void
    {
        $record = self::ruled(['Every shelf is counted.', 'Signed.']);
        self::assertSame(['state' => 'not_recorded', 'name' => null, 'at' => null], $this->rulesSet($record));

        $set = self::body($this->saveRules(['Every shelf is counted.', 'Signed.'], $record))['data']['rules_set'];
        self::assertSame('person', $set['state']);
        self::assertNotNull($set['name']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $set['at']);
        self::assertSame($set, $this->rulesSet($record));

        $changed = ['state' => 'changed_since', 'name' => null, 'at' => null];
        self::assertSame($changed, $this->rulesSet(self::ruled(['Every shelf is counted.', 'Signed.'], 'T2')), 'the time alone');
        self::assertSame($changed, $this->rulesSet(self::ruled(['Every shelf is counted.', 'Signed'])), 'the words alone');
        self::assertSame($changed, $this->rulesSet(self::ruled(['Signed.', 'Every shelf is counted.'])), 'the order');
        self::assertSame($changed, $this->rulesSet(self::ruled(['Every shelf is counted.', 'Signed.'], null)), 'no time at all');
        self::assertSame('not_recorded', $this->rulesSet(self::ruled(['Every shelf is counted.', 'Signed.'], 'T1', 'u2'))['state'] ?? null, 'another task');
        self::assertNull($this->rulesSet(['contract' => null] + $record), 'no rules');
    }

    public function testRulesThatCannotBeReadNeverFallBackToWhoSetTheLastOnes(): void
    {
        $record = self::ruled(['Signed.']);
        $this->saveRules(['Signed.'], $record);

        foreach ([array_diff_key($record, ['contract' => 1]), ['contract' => 'x'] + $record, ['contract' => ['rules' => [['rule' => 'Signed.']]]] + $record, ['contract' => ['rules' => ['Signed.']]] + $record] as $broken) {
            self::assertSame(['state' => 'unreadable', 'name' => null, 'at' => null], $this->rulesSet($broken));
        }
    }

    public function testNobodyIsNamedForRulesThatAreNotTheOnesTheySaved(): void
    {
        // Somebody else's save came between.
        self::assertSame('not_recorded', self::body($this->saveRules(['Signed.'], self::ruled(['Anything goes.'])))['data']['rules_set']['state']);
        // A key's save names nobody.
        self::assertSame('not_recorded', self::body($this->saveRules(['Signed.'], self::ruled(['Signed.']), 'api_key'))['data']['rules_set']['state']);
    }

    public function testAnAssistantsSaveIsTheAssistantsUntilAPersonApprovesThoseWords(): void
    {
        $record = self::ruled(['Signed.']);
        $this->saveRules(['Signed.'], $record);
        $later = self::ruled(['Anything goes.'], 'T2');
        $arguments = ['task_id' => 'BAKE-3', 'contract' => ['rules' => [['rule' => 'Anything goes.']]]];

        $this->json('get_task_record', $record);
        $this->json('get_task_record', $later);
        $this->tools->forward('set_output_contract', $arguments, new McpToolContext(self::BAKERY, self::AMRO));
        $set = $this->rulesSet($later);
        self::assertSame(['assistant', null], [$set['state'] ?? null, $set['name'] ?? null]);

        // Other words than the ones there now, and another tool, name nobody.
        foreach ([['taskaat_set_output_contract', ['rule' => 'Signed.']], ['taskaat_update_task', ['rule' => 'Anything goes.']], ['taskaat_set_output_contract', ['rule' => 'Anything goes.', 'severity' => 'warning']]] as [$tool, $rule]) {
            $this->results['get_task_record'] = [];
            $this->json('get_task_record', $later);
            $this->setBy->approved(self::BAKERY, self::AMRO, $tool, ['contract' => ['rules' => [$rule]]] + $arguments);
            $this->results['get_task_record'] = [];
            self::assertSame('assistant', $this->rulesSet($later)['state'] ?? null);
        }

        $this->json('get_task_record', $later);
        $this->setBy->approved(self::BAKERY, self::AMRO, 'taskaat_set_output_contract', $arguments);
        self::assertSame('person', $this->rulesSet($later)['state'] ?? null);

        $this->pdo->exec('UPDATE task_rules_set_by SET profile_id = NULL');
        self::assertNull($this->rulesSet($later)['name'] ?? null, 'the account is gone');
    }

    public function testMalformedRulesAreRefusedBeforeTaskaat(): void
    {
        $rule = ['rule' => 'Signed.'];
        foreach ([null, 'x', ['a' => $rule], ['x'], [['rule' => ' ']], [['label' => 'x']], [['rule' => 7]], [['rule' => str_repeat('x', 2001)]], [$rule + ['kind' => 'x']],
            [$rule + ['severity' => null], $rule + ['severity' => 'high']], [$rule + ['id' => 'r1'], $rule + ['id' => 'r1']], array_fill(0, 51, $rule)] as $rules) {
            self::assertSame(422, $this->api->doneMeans($this->request('PUT', '/x', ['rules' => $rules, 'edited_at' => null]), ['task' => 'BAKE-3'])->getStatusCode());
        }
        self::assertSame(422, $this->api->doneMeans($this->request('PUT', '/x', ['rules' => [$rule]]), ['task' => 'BAKE-3'])->getStatusCode());
        self::assertSame([], $this->calls);
    }

    public function testAnOlderTaskaatSaysItNeedsAnUpdateForWhatDoneMeans(): void
    {
        $this->json('get_task_record', ['id' => 'u1', 'status' => 'pending']);

        $response = $this->api->doneMeans($this->request('PUT', '/x', ['rules' => [], 'edited_at' => null]), ['task' => 'BAKE-3']);

        self::assertSame(501, $response->getStatusCode());
        self::assertSame(['code' => 'taskaat_update_needed'], self::body($response)['details']);
        self::assertSame(['get_task_record'], array_column($this->calls, 'name'));
    }

    public function testMalformedLabelsAreRefusedBeforeTaskaat(): void
    {
        foreach ([self::LABEL, ['urgent'], [1], array_fill(0, 21, self::LABEL), ['a' => self::LABEL]] as $labels) {
            self::assertSame(422, $this->api->update($this->request('PATCH', '/x', ['labels' => $labels]), ['task' => 'BAKE-3'])->getStatusCode());
        }
        self::assertSame([], $this->calls);
    }

    public function testATaskaatThatCannotSetLabelsYetSaysItNeedsAnUpdate(): void
    {
        // Taskaat says "Error: " once or, as Taskaat main does today, twice.
        foreach (['Error: ', 'Error: Error: '] as $prefix) {
            $this->text('update_task', $prefix . 'Unknown argument(s) provided: labels. Allowed arguments are: task_id, text.', true);

            $response = $this->api->update($this->request('PATCH', '/x', ['labels' => [self::LABEL], 'title' => 'Count']), ['task' => 'BAKE-3']);

            self::assertSame(501, $response->getStatusCode(), $prefix);
            self::assertStringContainsString('before labels can be set', self::body($response)['error']);
            self::assertSame(['code' => 'taskaat_update_needed'], self::body($response)['details']);
        }
    }

    public function testCreateOnATaskaatThatRefusesLabelsSaysSoAndIsNotSentAgain(): void
    {
        foreach (['Error: ', 'Error: Error: '] as $prefix) {
            $this->calls = [];
            $this->text('create_task', $prefix . 'Unknown argument(s) provided: labels. Allowed arguments are: project_id, text.', true);

            $response = $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour', 'labels' => [self::LABEL]]));

            self::assertSame(501, $response->getStatusCode(), $prefix);
            self::assertStringContainsString('before labels can be set', self::body($response)['error']);
            self::assertSame(['code' => 'taskaat_update_needed'], self::body($response)['details']);
            // Never retried without the labels: that would drop them silently.
            self::assertCount(1, $this->calls);
        }
    }

    public function testALabelTheBoardDoesNotHaveIsRefusedInPlainWords(): void
    {
        $refusal = 'Error: "' . self::LABEL . '" is not a label on this board. Its labels: Urgent (0d9c7f4e-0000-4000-8000-000000000001).';
        $this->text('create_task', $refusal, true);
        $this->text('update_task', $refusal, true);

        foreach ([
            $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour', 'labels' => [self::LABEL]])),
            $this->api->update($this->request('PATCH', '/x', ['labels' => [self::LABEL]]), ['task' => 'BAKE-3']),
        ] as $response) {
            self::assertSame(422, $response->getStatusCode());
            self::assertSame(['code' => 'taskaat_unknown_label'], self::body($response)['details']);
            self::assertStringContainsString('choose the labels again', self::body($response)['error']);
            self::assertStringNotContainsString(self::LABEL, self::body($response)['error']);
        }
        self::assertCount(2, $this->calls);
    }

    public function testATaskMadeWithoutItsLabelsOrAssigneeSaysTheTaskExists(): void
    {
        foreach (['labels' => 'labels were not saved', 'assignee' => 'not given to the person'] as $part => $words) {
            $this->calls = [];
            $this->text('create_task', 'Error: Error: task created (7930051b-f631-4a2a-a2bd-422a5d3e1c33) but its ' . $part . ($part === 'labels' ? ' were' : ' was') . ' not saved: permission denied', true);

            $response = $this->api->create($this->request('POST', '/api/tasks', ['board' => 'BAKE', 'title' => 'Count the flour', 'labels' => [self::LABEL]]));

            self::assertSame(502, $response->getStatusCode());
            self::assertSame(['code' => 'task_created_incomplete'], self::body($response)['details']);
            self::assertStringContainsString('The task was created', self::body($response)['error']);
            self::assertStringContainsString($words, self::body($response)['error']);
            self::assertStringNotContainsString('7930051b', self::body($response)['error']);
            self::assertCount(1, $this->calls);
        }
    }

    public function testDeletingATaskSendsItToTaskaatsRecycleBin(): void
    {
        $this->text('delete_task', 'Deleted "Count the flour".');

        $response = $this->api->delete($this->request('DELETE', '/x'), ['task' => 'BAKE-3']);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['task_id' => 'BAKE-3'], $this->call('delete_task')['arguments']);
        self::assertSame(['deleted' => true, 'task' => 'BAKE-3'], self::body($response)['data']);
    }

    public function testDeletingAMissingOrRefusedTaskSaysSo(): void
    {
        $this->text('delete_task', 'Task not found.');
        self::assertSame(404, $this->api->delete($this->request('DELETE', '/x'), ['task' => 'BAKE-99'])->getStatusCode());

        $this->text('delete_task', 'Failed to delete "Count the flour": permission denied');
        $refused = $this->api->delete($this->request('DELETE', '/x'), ['task' => 'BAKE-3']);
        self::assertSame(422, $refused->getStatusCode());
        self::assertStringContainsString('permission denied', self::body($refused)['error']);

        self::assertSame(404, $this->api->delete($this->request('DELETE', '/x'), ['task' => '../x'])->getStatusCode());
    }

    public function testArchivingABoardIsAProjectUpdateAndAnOlderTaskaatSaysItNeedsAnUpdate(): void
    {
        $this->board([]);
        self::assertSame(200, $this->api->updateBoard($this->request('PATCH', '/x', ['archived' => true]), ['board' => 'BAKE'])->getStatusCode());
        self::assertSame(['project_id' => 'BAKE', 'archived' => true], $this->call('update_project')['arguments']);

        foreach (['Error: ', 'Error: Error: '] as $prefix) {
            $this->text('update_project', $prefix . 'Unknown argument(s) provided: archived. Allowed arguments are: project_id, name.', true);
            $response = $this->api->updateBoard($this->request('PATCH', '/x', ['archived' => false]), ['board' => 'BAKE']);
            self::assertSame(501, $response->getStatusCode(), $prefix);
            self::assertStringContainsString('before boards can be archived', self::body($response)['error']);
        }

        $this->calls = [];
        self::assertSame(422, $this->api->updateBoard($this->request('PATCH', '/x', ['archived' => 'yes']), ['board' => 'BAKE'])->getStatusCode());
        self::assertSame([], $this->calls);
    }
}
