<?php

declare(strict_types=1);

namespace Tests\Integration\Mcp;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\TwoConnections;
use Whity\Api\AgentActionsApiHandler;
use Whity\Api\AgentProposalsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Agent\AgentActionRepository;
use Whity\Core\Agent\AgentProposalRepository;
use Whity\Core\Agent\DecidedSecrets;
use Whity\Core\Agent\DecidedSecretsJob;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;

/** Finished AI app requests don't keep the login details they were sent with (WHIT-2092). */
final class DecidedSecretsRealEngineTest extends TestCase
{
    use TwoConnections;

    private const LONG_AGO = '2026-01-01 00:00:00';

    private PDO $pdo;
    private AgentProposalRepository $proposals;
    private AgentActionRepository $actions;
    private DecidedSecretsJob $job;

    protected function setUp(): void
    {
        TenantContext::reset();
        TenantContext::setTenantId(1);
        $this->pdo = SchemaFromMigrations::make();
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Sunrise', 'sunrise'), (2, 'Orbit', 'orbit') ON CONFLICT DO NOTHING");
        $this->pdo->exec("INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
                          VALUES (101, 'Rana', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)");
        SchemaFromMigrations::syncSequences($this->pdo);
        $marked          = static fn (): array => ['door'];
        $this->proposals = new AgentProposalRepository($this->pdo, secretFields: $marked);
        $this->actions   = new AgentActionRepository($this->pdo, $marked);
        $this->job       = new DecidedSecretsJob(new DecidedSecrets($this->pdo));
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    public function testOnlyARequestThatIsOverIsEmptied(): void
    {
        $now    = gmdate('Y-m-d H:i:s', time() - 60);
        $later  = gmdate('Y-m-d H:i:s', time() + 3600);
        $hours  = gmdate('Y-m-d H:i:s', time() - 7200);
        $before = [
            'waiting'                      => $this->ask([]),
            'just declined'                => $this->ask(['status' => 'declined', 'decided_at' => $now]),
            'being carried out'            => $this->ask(['status' => 'approved', 'decided_at' => $hours]),
            'done and can still be undone' => $this->ask(['status' => 'approved', 'decided_at' => $hours, 'result' => '{}']),
        ];
        $this->did($before['done and can still be undone'], $later);
        $over = [
            'declined'          => $this->ask(['status' => 'declined', 'decided_at' => $hours]),
            'ran out'           => $this->ask(['status' => 'expired', 'expires_at' => $hours]),
            'ran out, unmarked' => $this->ask(['expires_at' => $hours]),
            'done'              => $this->ask(['status' => 'approved', 'decided_at' => $hours, 'result' => '{}']),
            'undone'            => $this->ask(['status' => 'undone', 'decided_at' => $hours, 'result' => '{}']),
            'cut off'           => $this->ask(['status' => 'approved', 'decided_at' => self::LONG_AGO]),
        ];
        $this->did($over['done'], $hours);

        self::assertSame(['cleared' => 7, 'bad' => 0], $this->job->handle([]), 'six requests and the action whose time is over');
        self::assertSame(['cleared' => 0, 'bad' => 0], $this->job->handle([]), 'each once');
        foreach ($before as $what => $id) {
            self::assertStringContainsString('made-up', $this->row('agent_proposals', $id), $what);
        }
        foreach ($over as $what => $id) {
            self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $id), $what);
        }
    }

    /** The conditions stand in the UPDATE too: a row that changed after it was read is left alone. */
    public function testARowThatChangedSinceItWasReadIsLeftAlone(): void
    {
        $id = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        // Between the reading and the writing it waits again.
        $pdo = $this->pdo;
        $racing = new class ($pdo, $id) extends PDO {
            public function __construct(private readonly PDO $real, private readonly int $id)
            {
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_starts_with($query, 'UPDATE agent_proposals')) {
                    $this->real->exec("UPDATE agent_proposals SET status = 'waiting' WHERE id = {$this->id}");
                }

                return $this->real->prepare($query, $options);
            }
        };

        self::assertSame(['cleared' => 0, 'bad' => 0], (new DecidedSecrets($racing))->clear());
        self::assertStringContainsString('made-up', $this->row('agent_proposals', $id));
    }

    public function testEveryCopyGoesAndTheStoryStays(): void
    {
        $id = $this->ask([
            'status' => 'approved', 'decided_at' => self::LONG_AGO, 'decided_by_profile_id' => 101,
            'diff' => '[{"label":"Password","before":"old-made-up","after":"made-up-1"},{"label":"Note","before":null,"after":"now made-up-1"},{"label":"Name","before":null,"after":"Main"}]',
            'result' => '{"content":[{"type":"text","text":"made-up-1 and made-up-2 were refused"}],"isError":true}',
            'summary' => 'Save Main with made-up-1', 'decline_reason' => 'not made-up-2',
            'item_list' => '{"app":"a1","appName":"Helper","items":[{"status":"done","name":"One","arguments":{"api_key":"done","n":1},"diff":[{"field":"api_key","before":null,"after":"done"}],"message":"made-up-1 done"}]}',
        ]);
        $action = $this->did($id, self::LONG_AGO, [
            'operation' => 'put_api_boxes', 'arguments' => ['name' => 'Main', 'password' => 'old-made-up'],
            'read' => ['operation' => 'get_api_boxes', 'arguments' => ['id' => 4]], 'watch' => ['/data/door' => 'made-up-3', '/data/name' => 'Main'],
        ]);
        $this->pdo->exec("UPDATE agent_actions SET undo_result = '{\"text\":\"old-made-up is wrong\"}', summary = 'Save Main with made-up-1'");

        self::assertSame(['cleared' => 2, 'bad' => 0], $this->job->handle([]));
        self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $id) . $this->row('agent_actions', $action));

        $row = $this->proposals->find($id, 1) ?? [];
        self::assertEquals(['name' => 'Main', 'password' => '•••', 'door' => '•••'], $row['arguments']);
        self::assertSame(
            ['post_api_boxes', 'jti-helper', 101, 101, 'approved', 'Save Main with •••', 'not •••'],
            [$row['tool'], $row['agent_principal_id'], $row['on_behalf_of_profile_id'], $row['decided_by_profile_id'], $row['status'], $row['summary'], $row['decline_reason']],
        );
        self::assertStringStartsWith('2026-01-01', $row['decided_at']);
        self::assertSame('Main', $row['diff'][2]['after']);
        self::assertSame('••• and ••• were refused', $row['result']['content'][0]['text']);
        self::assertTrue($row['result']['isError']);
        self::assertSame('done', $row['item_list']['items'][0]['status'], 'a secret that happens to be a word of ours changes no state');
        self::assertEquals(['api_key' => '•••', 'n' => 1], $row['item_list']['items'][0]['arguments']);
        $undo = $this->actions->find($action, 1)['inverse'] ?? [];
        self::assertEquals(['/data/door' => '•••', '/data/name' => 'Main'], $undo['watch']);
        self::assertEquals(['name' => 'Main', 'password' => '•••'], $undo['arguments']);
    }

    public function testAnEmptiedOneIsNeverRunOrUndoneAgain(): void
    {
        $id     = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        $action = $this->did(null, self::LONG_AGO);
        $this->job->handle([]);
        // Even if the row said again that it waits, or that there is time.
        $this->pdo->exec("UPDATE agent_proposals SET status = 'waiting', expires_at = '2099-01-01 00:00:00'");
        $this->pdo->exec("UPDATE agent_actions SET undoable_until = '2099-01-01 00:00:00'");

        $ran    = 0;
        $router = new Router('');
        $router->registerUnversioned('POST', '/api/boxes', static function () use (&$ran): \Whity\Sdk\Http\Response {
            $ran++;

            return \Whity\Sdk\Http\Response::json([]);
        }, null, null, 'boxes:manage');
        $call = new ToolsCallHandler(new ToolDeriver([], [], $router, static fn (string $m): null => null), $router, $this->createStub(RoleChecker::class), $this->createStub(TokenValidator::class), proposals: $this->proposals, actions: $this->actions);

        $approve = (new AgentProposalsApiHandler($this->proposals, $call))->approve($this->rana(), ['id' => (string) $id]);
        self::assertSame([409, 'hidden_values_removed'], self::refusal($approve));
        self::assertStringContainsString('its hidden values were removed. Ask the app to send it again.', $approve->getBody());
        $undo = (new AgentActionsApiHandler($this->actions, $call, $this->proposals))->undo($this->rana(), ['id' => (string) $action]);
        self::assertSame(409, $undo->getStatusCode());
        self::assertStringContainsString('the hidden values it needs were removed', $undo->getBody());

        self::assertFalse($this->proposals->decide($id, 1, 101, 'approved'));
        self::assertFalse($this->actions->markUndone($action, 1, 101, []));
        self::assertSame(0, $ran);
    }

    public function testCutOffHalfwayTheNextRunGoesOn(): void
    {
        foreach (range(1, 205) as $_) {
            $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        }
        $cut = new class ($this->pdo) extends PDO {
            private int $left = 203;

            public function __construct(private readonly PDO $real)
            {
            }

            /** @param array<int, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_starts_with($query, 'UPDATE') && $this->left-- === 0) {
                    throw new \PDOException('made-up-1 can not be stored');
                }

                return $this->real->prepare($query, $options);
            }
        };
        try {
            (new DecidedSecretsJob(new DecidedSecrets($cut)))->handle([]);
            self::fail('It was cut off.');
        } catch (\RuntimeException $e) {
            self::assertStringNotContainsString('made-up', $e->getMessage() . $e->getPrevious()?->getMessage(), 'and the log gets no value');
        }

        self::assertSame(['cleared' => 2, 'bad' => 0], $this->job->handle([]), 'the rest, and more than one batch');
        self::assertStringNotContainsString('made-up', $this->row('agent_proposals'));
    }

    public function testRowsFromBeforeAreEmptiedByNameAndWorkspacesStayApart(): void
    {
        $old   = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO, 'covered_fields' => null]);
        $mine  = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        $other = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO, 'summary' => 'made-up-9 is text here'], 2);
        // An action of another workspace that names this request holds nothing back.
        $this->did($mine, '2099-01-01 00:00:00', tenant: 2);

        self::assertSame(['cleared' => 3, 'bad' => 0], $this->job->handle([]));

        self::assertEquals(['name' => 'Main', 'password' => '•••', 'door' => 'made-up-2'], $this->proposals->find($old, 1)['arguments'] ?? null, 'only its names say what is secret');
        self::assertEquals(['name' => 'Main', 'password' => '•••', 'door' => '•••'], $this->proposals->find($mine, 1)['arguments'] ?? null);
        self::assertNull($this->proposals->find($other, 1));
        self::assertSame('made-up-9 is text here', $this->proposals->find($other, 2)['summary'] ?? null);
    }

    public function testTwoRunsAtTheSameInstantEmptyARowOnce(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $id     = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        $theirs = $this->secondConnection($this->pdo);
        $this->pdo->beginTransaction();
        self::assertSame(['cleared' => 1, 'bad' => 0], $this->job->handle([]));
        $this->waits($theirs, static fn () => (new DecidedSecrets($theirs))->clear());
        $this->pdo->commit();

        self::assertSame(['cleared' => 0, 'bad' => 0], (new DecidedSecrets($theirs))->clear());
        self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $id));
    }

    public function testAnUndoAndTheCleanUpAtTheSameInstantNeverBothHappen(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: a row lock between two connections.');
        }
        $theirs = $this->secondConnection($this->pdo);
        $undoes = new AgentActionRepository($theirs);

        // The clean-up is first: the undo finds the mark, whatever the dates say by then.
        $id = $this->did(null, self::LONG_AGO);
        $this->pdo->beginTransaction();
        self::assertSame(['cleared' => 1, 'bad' => 0], $this->job->handle([]));
        $this->pdo->exec("UPDATE agent_actions SET undoable_until = '2099-01-01 00:00:00' WHERE id = {$id}");
        self::assertFalse($undoes->markUndone($id, 1, 101, []), 'what is old enough to be emptied is too old to be undone');
        $this->pdo->commit();
        self::assertFalse($undoes->markUndone($id, 1, 101, []));

        // The undo is first: the clean-up doesn't touch what it uses.
        $id = $this->did(null, gmdate('Y-m-d H:i:s', time() + 600));
        $theirs->beginTransaction();
        self::assertTrue($undoes->markUndone($id, 1, 101, []));
        self::assertSame(['cleared' => 0, 'bad' => 0], $this->job->handle([]));
        $theirs->commit();
        self::assertSame(['cleared' => 0, 'bad' => 0], $this->job->handle([]), 'just undone');
        self::assertSame('made-up-old', $this->actions->find($id, 1)['inverse']['arguments']['password'] ?? null);

        // Both hold the same row: the second waits for the first.
        $id = $this->did(null, self::LONG_AGO);
        $theirs->beginTransaction();
        $theirs->exec("UPDATE agent_actions SET undoable_until = '2099-01-01 00:00:00' WHERE id = {$id}");
        $this->waits($this->pdo, fn () => (new DecidedSecrets($this->pdo))->clear());
        $theirs->commit();
        self::assertSame(['cleared' => 0, 'bad' => 0], $this->job->handle([]));
        self::assertNotNull($this->actions->find($id, 1)['inverse'] ?? null);
    }

    public function testAListThatStoppedHalfwayWaitsADay(): void
    {
        $hours = gmdate('Y-m-d H:i:s', time() - 7200);
        $list  = static fn (string $second): string => '{"items":[{"status":"done","arguments":{"password":"made-up-4"}},{"status":"' . $second . '","arguments":{"password":"made-up-5"}}]}';
        $over  = ['status' => 'approved', 'decided_at' => $hours, 'result' => '{}'];
        $left  = [$this->ask($over + ['item_list' => $list('waiting')]), $this->ask($over + ['item_list' => $list('started')])];
        $ended = $this->ask($over + ['item_list' => $list('refused')]);

        self::assertSame(['cleared' => 1, 'bad' => 0], $this->job->handle([]));
        self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $ended));
        $this->pdo->exec("UPDATE agent_proposals SET decided_at = '" . self::LONG_AGO . "'");
        self::assertSame(['cleared' => 2, 'bad' => 0], $this->job->handle([]));
        foreach ($left as $id) {
            self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $id));
            // Nothing can write a run into it any more.
            $this->proposals->saveItems($id, 1, ['items' => []]);
            self::assertCount(2, $this->proposals->find($id, 1)['item_list']['items'] ?? []);
        }
    }

    public function testABadRowIsLeftAndCountedAndTheOthersGoOn(): void
    {
        $first = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        // An item that is no object: valid to the database, and nothing the clean-up understands.
        $bad   = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO, 'item_list' => '{"items":["made-up-6"]}']);
        $last  = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        $was   = $this->row('agent_proposals', $bad);
        $broken = null;
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            // PostgreSQL never stores text that isn't JSON here.
            $broken = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO, 'result' => '{made-up-7']);
        }
        $logger = new class extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            /** @param array<array-key, mixed> $context */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = $message . json_encode($context);
            }
        };

        $run = (new DecidedSecretsJob(new DecidedSecrets($this->pdo, $logger)))->handle([]);

        $rows = $broken === null ? [$bad] : [$bad, $broken];
        self::assertSame(['cleared' => 2, 'bad' => count($rows)], $run);
        self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $first) . $this->row('agent_proposals', $last));
        self::assertSame($was, $this->row('agent_proposals', $bad), 'as it was, and without the mark');
        self::assertSame(array_map(static fn (int $id): string => "[agents] the secret fields of agent_proposals {$id} could not be emptied[]", $rows), $logger->lines);
    }

    public function testObjectsStayObjects(): void
    {
        $id = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO, 'arguments' => '{"password":"made-up-1","none":{},"list":[],"deep":[{"a":{},"n":1.0}]}']);
        self::assertSame(['cleared' => 1, 'bad' => 0], $this->job->handle([]));

        $stored = $this->pdo->query("SELECT arguments FROM agent_proposals WHERE id = {$id}");
        self::assertNotFalse($stored);
        self::assertEquals(json_decode('{"password":"•••","none":{},"list":[],"deep":[{"a":{},"n":1.0}]}'), json_decode((string) $stored->fetchColumn()));
    }

    public function testTheMigrationGoesBackAndForthAndBringsNothingBack(): void
    {
        $id = $this->ask(['status' => 'declined', 'decided_at' => self::LONG_AGO]);
        $this->job->handle([]);
        $db = $this->createStub(\Whity\Database\Database::class);
        $db->method('exec')->willReturnCallback(fn (string $sql): int => (int) $this->pdo->exec($sql));
        require_once __DIR__ . '/../../../database/migrations/508_add_emptied_at_to_agent_requests.php';

        \Database\Migrations\AddEmptiedAtToAgentRequests::down($db);
        \Database\Migrations\AddEmptiedAtToAgentRequests::down($db);
        self::assertStringNotContainsString('emptied_at', $this->row('agent_proposals', $id));
        self::assertStringNotContainsString('made-up', $this->row('agent_proposals', $id), 'the values do not come back');
        \Database\Migrations\AddEmptiedAtToAgentRequests::up($db);
        \Database\Migrations\AddEmptiedAtToAgentRequests::up($db);
        self::assertSame(['cleared' => 0, 'bad' => 0], $this->job->handle([]), 'looked at once more, and nothing is left');
        self::assertNotNull($this->proposals->find($id, 1));
    }

    /** Emptied rows are out of the index, so the hourly run reads only what is left. */
    public function testTheHourlyRunUsesTheIndexOfWhatIsLeft(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Needs PostgreSQL: its query plan.');
        }
        $this->pdo->exec("INSERT INTO agent_proposals (tenant_id, agent_principal_id, on_behalf_of_profile_id, tool, status, expires_at, emptied_at)
                          SELECT 1, 'jti-helper', 101, 'post_api_boxes', 'declined', NOW(), NOW() FROM generate_series(1, 5000)");
        $this->ask([]);
        $this->pdo->exec('ANALYZE agent_proposals');
        $plan = $this->pdo->query('EXPLAIN SELECT id FROM agent_proposals WHERE emptied_at IS NULL AND id > 0 ORDER BY id LIMIT 200');
        self::assertNotFalse($plan);
        self::assertStringContainsString('idx_agent_proposals_not_emptied', (string) json_encode($plan->fetchAll()));
    }

    /** @param array<string, mixed> $as columns as they stand now */
    private function ask(array $as, int $tenant = 1): int
    {
        $id = $this->proposals->create($tenant, 'jti-helper', 101, 'post_api_boxes', ['name' => 'Main', 'password' => 'made-up-1', 'door' => 'made-up-2'], ['tools:call'], ['boxes:manage'], 'Save a box');
        if ($as !== []) {
            $this->pdo->prepare('UPDATE agent_proposals SET ' . implode(', ', array_map(static fn (string $c): string => "{$c} = :{$c}", array_keys($as))) . " WHERE id = {$id}")->execute($as);
        }

        return $id;
    }

    /** @param array<string, mixed> $inverse */
    private function did(?int $proposal, string $undoableUntil, array $inverse = ['operation' => 'post_api_boxes', 'arguments' => ['password' => 'made-up-old']], int $tenant = 1): int
    {
        $id = $this->actions->record($tenant, 'jti-helper', 101, $proposal, 'post_api_boxes', ['name' => 'Main', 'password' => 'made-up-1', 'door' => 'made-up-3'], 'Save a box', [], $inverse, 1800);
        $this->pdo->prepare('UPDATE agent_actions SET created_at = ?, undoable_until = ? WHERE id = ?')->execute([self::LONG_AGO, $undoableUntil, $id]);

        return $id;
    }

    /** The whole row, or the whole table, as it is stored. */
    private function row(string $table, ?int $id = null): string
    {
        $rows = $this->pdo->query("SELECT * FROM {$table}" . ($id !== null ? " WHERE id = {$id}" : ''));
        self::assertNotFalse($rows);

        return (string) json_encode($rows->fetchAll(PDO::FETCH_ASSOC), JSON_UNESCAPED_UNICODE);
    }

    private function rana(): Request
    {
        $request = new Request('POST', '/x', [], '{}');
        $request->user = (object) ['user_id' => 101, 'profile_id' => 101, 'tenant_id' => 1, 'token_use' => 'session'];

        return $request;
    }

    /**
     * Its status and the fixed code a screen words in the reader's language.
     *
     * @return array{int, ?string}
     */
    private static function refusal(\Whity\Core\Response $answer): array
    {
        return [$answer->getStatusCode(), json_decode($answer->getBody(), true)['details']['code'] ?? null];
    }
}
