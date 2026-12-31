<?php

declare(strict_types=1);

namespace Tests\Integration\Queue;

use PDO;
use PHPUnit\Framework\TestCase;
use Database\Migrations\AddStoppedToJobs;
use Tests\Support\JobsTestSeed;
use Tests\Support\SchemaFromMigrations;
use Whity\Api\StoppedJobsApiHandler;
use Whity\Auth\RoleChecker;
use Whity\Cli\Commands\QueueWorkCommand;
use Whity\Core\Audit\AuditLogger;
use Whity\Core\Connectors\ConnectorSyncJob;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Events\EventRelay;
use Whity\Core\Events\FailedEvents;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Queue\CoreJobs;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\StoppedJobs;
use Whity\Core\Queue\StoppedJobsInboxSource;
use Whity\Core\Queue\StoppedJobWords;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\Deletion\WorkspacePurge;
use Whity\Core\Tenant\Deletion\WorkspacePurgeJob;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/** A job that was cut off stays stopped, is seen by the operator, and only they run it again (WHIT-2033). */
final class StoppedJobsRealEngineTest extends TestCase
{
    private const OPERATOR = 9;
    private const EMAIL = 'core.documents.waiting_email';

    private PDO $pdo;
    private JobRepository $repo;
    private JobRegistry $registry;
    private StoppedJobs $stopped;
    /** @var list<string> */
    private array $ran = [];
    private bool $storageWrong = false;
    private bool $broken = false;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery'), (2, 'Example Garage', 'garage')");
        $this->repo = new JobRepository($this->pdo);
        $this->registry = new JobRegistry();
        foreach ([self::EMAIL, 'core.goals.daily', 'core.errors.prune', WorkspacePurgeJob::NAME] as $name) {
            $this->registry->register($name, new class (function () use ($name): void {
                $this->ran[] = $name;
                if ($this->broken) {
                    throw new \RuntimeException('no answer from amira@example.com');
                }
            }) implements JobInterface {
                public function __construct(private readonly \Closure $ran)
                {
                }

                public function handle(array $payload): array
                {
                    ($this->ran)();

                    return [];
                }
            });
        }
        $this->stopped = new StoppedJobs($this->pdo, fn (string $name): bool => $this->registry->get($name) !== null, new AuditLogger($this->pdo), new FailedEvents($this->pdo));
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    /** The stop took longer than the container's stop time: the worker is killed in the middle, and a new one starts. */
    public function testAJobCutOffAfterTheStopTimeIsShownAndTheNextOneRuns(): void
    {
        $id = $this->cutOff(1, self::EMAIL, 'waiting-2026122522');
        $this->repo->enqueue(2, 'core.goals.daily', []);

        $this->work();
        self::assertSame(['core.goals.daily'], $this->ran, 'the next customer\'s job runs, the cut-off one doesn\'t');
        $this->repo->enqueue(1, self::EMAIL, [], ['idempotency_key' => 'waiting-2026122522']);
        $this->work();
        self::assertSame(['core.goals.daily'], $this->ran, 'nor when the scheduler asks again in the same hour');
        $this->repo->enqueue(1, self::EMAIL, [], ['idempotency_key' => 'waiting-2026122523']);
        $this->work();
        self::assertSame(['core.goals.daily', self::EMAIL], $this->ran, 'the next hour\'s runs');

        $line = $this->lines()[0];
        self::assertSame([$id, 'Example Bakery', 1, true], [$line['id'], $line['workspace'], $line['times'], $line['can_run']]);
        self::assertSame('Email about documents that wait', $line['label']['en']);
        self::assertStringContainsString('may get it twice', $line['done']['en']);
        self::assertNotNull($line['started_at']);

        self::assertSame(200, $this->as('run', $id)->getStatusCode());
        self::assertSame(409, $this->as('run', $id)->getStatusCode(), 'pressed twice, run once');
        self::assertSame([], $this->lines());
        $this->work();
        $this->work();
        self::assertSame(['core.goals.daily', self::EMAIL, self::EMAIL], $this->ran);
        self::assertSame(['job.run_again'], $this->audited());
    }

    /** An update cuts off a clean-up: it runs again after a pause, and the operator sees it only when all tries were cut off. */
    public function testAHarmlessKindRunsAgainByItselfUpToItsTries(): void
    {
        $id = (int) $this->repo->enqueue(1, 'core.errors.prune', []);
        foreach ([60, 300] as $pause) {
            self::assertSame($id, $this->repo->reserve()['id'] ?? null);
            $this->pdo->exec("UPDATE jobs SET reserved_at = '2026-12-25 20:00:00' WHERE id = {$id}");
            self::assertSame([], $this->repo->stopAbandoned(300));
            $job = $this->repo->find(1, $id);
            self::assertSame('pending', $job['status'] ?? null);
            self::assertEqualsWithDelta(time() + $pause, strtotime((string) ($job['available_at'] ?? '')), 5);
            self::assertNull($this->repo->reserve(), 'not at once');
            $this->pdo->exec("UPDATE jobs SET available_at = '2026-12-25 20:00:00' WHERE id = {$id}");
        }
        $this->repo->reserve();
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2026-12-25 20:00:00' WHERE id = {$id}");
        self::assertSame([], $this->repo->stopAbandoned(300));
        self::assertSame('dead', $this->repo->find(1, $id)['status'] ?? null, 'the third time it gives up');
        self::assertSame(['Clean-up of old errors'], array_map(static fn (array $l): string => $l['label']['en'], $this->lines()));
        $this->repo->enqueue(1, 'core.errors.prune', []);
        $this->work();
        self::assertSame([], $this->lines(), 'a later run worked, so there is nothing left to decide');
    }

    /** WHIT-2143: the mail server is away for all three tries. Until now only a line in the log said so. */
    public function testAJobThatFailsOnEveryTryIsShownAndRunsAgainWhenTheOperatorSaysSo(): void
    {
        $this->broken = true;
        $id = $this->failed(1, self::EMAIL);
        $line = $this->lines()[0];
        self::assertSame([$id, 'Example Bakery', 1, true, true], [$line['id'], $line['workspace'], $line['times'], $line['failed'], $line['can_run']]);
        $inbox = (new StoppedJobsInboxSource($this->stopped, static fn (): bool => true))->list(0, self::OPERATOR, true, 10, 0)[0];
        self::assertSame(['job_failed', 'Failed each time: Email about documents that wait'], [$inbox->meta['text'], $inbox->title]);
        self::assertStringNotContainsString('amira', (string) json_encode([$line, $inbox->meta]), 'the error can name a person');
        // The same kind that was cut off is a line of its own, and settling one leaves the other.
        $cutOff = $this->cutOff(1, self::EMAIL, 'b');
        self::assertCount(2, $this->lines());
        self::assertSame(200, $this->as('leave', $cutOff)->getStatusCode());
        self::assertSame([$id], array_column($this->lines(), 'id'), 'what was left is not a failure');

        $this->broken = false;
        $this->ran = [];
        self::assertSame(200, $this->as('run', $id)->getStatusCode());
        self::assertSame(409, $this->as('run', $id)->getStatusCode());
        $this->work();
        self::assertSame([self::EMAIL], $this->ran);
        self::assertSame([], $this->lines());
        self::assertSame(['job.left', 'job.run_again'], $this->audited());
    }

    public function testLeavingAFailedJobEndsItAndAnOldFailureIsHistory(): void
    {
        $this->broken = true;
        $id = $this->failed(1, self::EMAIL);
        self::assertSame(200, $this->as('leave', $id)->getStatusCode());
        self::assertSame([], $this->lines());
        self::assertSame(409, $this->as('run', $id)->getStatusCode());
        $old = $this->failed(1, self::EMAIL);
        $this->pdo->exec("UPDATE jobs SET updated_at = '" . date('Y-m-d H:i:s', time() - 15 * 86400) . "' WHERE id = {$old}");
        self::assertSame([], $this->lines());
        self::assertSame(409, $this->as('run', $old)->getStatusCode());
    }

    /** WHIT-2143: what listens to an event fails on all 25 tries. Until now only a line in the log said so. */
    public function testEventsThatFailOnEveryTryAreOneLineForEachWorkspaceAndArea(): void
    {
        $store = new DomainEventStore($this->pdo);
        $hooks = new HookManager();
        $heard = [];
        $hooks->listen('accounting.invoice.paid.async', function (array $data) use (&$heard): array {
            if ($this->broken) {
                throw new \RuntimeException('no answer from amira@example.com');
            }
            $heard[] = $data['invoice_id'];

            return $data;
        });
        $relay = new EventRelay($store, $hooks);
        $this->broken = true;
        $first = $store->append(1, 'accounting.invoice.paid.async', ['invoice_id' => 1]);
        $other = $store->append(1, 'accounting.bill.paid.async', ['invoice_id' => 2]);
        $this->pdo->exec("UPDATE event_outbox SET max_attempts = 1 WHERE event_id = '{$first}'");
        $store->fail($other, 25, 25, 30, 'no answer');
        self::assertTrue($relay->relayNext());
        $garage = $store->append(2, 'crm.deal.won.async', []);
        $store->fail($garage, 25, 25, 30, 'no answer');

        $lines = $this->lines();
        self::assertCount(2, $lines);
        $bakery = array_values(array_filter($lines, static fn (array $l): bool => $l['workspace'] === 'Example Bakery'))[0];
        self::assertSame([max($first, $other), 2, true, true], [$bakery['id'], $bakery['times'], $bakery['failed'], $bakery['can_run']]);
        self::assertSame('What follows a change in: Accounting', $bakery['label']['en']);
        self::assertStringContainsString('may be done twice', $bakery['done']['en']);
        self::assertStringNotContainsString('amira', (string) json_encode($lines));

        self::assertSame(200, $this->as('leave', $garage)->getStatusCode());
        self::assertSame(409, $this->as('run', $garage)->getStatusCode());
        $this->broken = false;
        self::assertSame(200, $this->as('run', $bakery['id'])->getStatusCode());
        self::assertSame(409, $this->as('run', $bakery['id'])->getStatusCode(), 'pressed twice, run once');
        self::assertSame([], $this->lines());
        self::assertSame([true, true, false], [$relay->relayNext(), $relay->relayNext(), $relay->relayNext()]);
        self::assertSame([1], $heard);
        self::assertSame(['job.left', 'job.run_again'], $this->audited());
    }

    /** An app installed since the worker started: its job waits for the next worker, and only then counts as failed. */
    public function testAJobThisWorkerDoesNotKnowWaitsForTheNextOne(): void
    {
        $id = (int) $this->repo->enqueue(1, 'newapp:send', []);
        $this->work();
        $job = $this->repo->find(1, $id);
        self::assertSame(['pending', 0], [$job['status'] ?? null, $job['attempts'] ?? null], 'no try is lost');
        self::assertEqualsWithDelta(time() + 300, strtotime((string) ($job['available_at'] ?? '')), 5);
        self::assertSame([], $this->lines());

        $this->pdo->exec("UPDATE jobs SET available_at = '2026-12-25 20:00:00', created_at = '" . date('Y-m-d H:i:s', time() - 7300) . "' WHERE id = {$id}");
        $this->work();
        self::assertSame('dead', $this->repo->find(1, $id)['status'] ?? null);
        self::assertSame([true, false], [$this->lines()[0]['failed'], $this->lines()[0]['can_run']]);
    }

    /** One that somebody waits for doesn't vanish when it keeps being cut off. */
    public function testAFinalDocumentThatKeepsBeingCutOffIsShownInTheEnd(): void
    {
        $id = (int) $this->repo->enqueue(1, 'core.routes.finalise', [], ['max_attempts' => 1]);
        $this->repo->reserve();
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2026-12-25 20:00:00' WHERE id = {$id}");
        self::assertCount(1, $this->repo->stopAbandoned(300));
        self::assertSame('Final document of an approval', $this->lines()[0]['label']['en']);
    }

    public function testTheKindsThatRunAgainHaveWordsAndMoneyIsNotAmongThem(): void
    {
        foreach (StoppedJobWords::AGAIN as $name) {
            self::assertTrue(StoppedJobWords::knows($name), $name);
            self::assertNotContains(StoppedJobWords::of($name)['done'], [StoppedJobWords::DONE[StoppedJobWords::MONEY], StoppedJobWords::DONE[StoppedJobWords::DELETED]], $name);
        }
    }

    public function testTheSameKindInAWorkspaceIsOneLineAndLeavingItEndsIt(): void
    {
        $this->cutOff(1, self::EMAIL, 'a');
        $last = $this->cutOff(1, self::EMAIL, 'b');
        $other = $this->cutOff(2, self::EMAIL, 'a');
        self::assertSame([[$other, 1], [$last, 2]], array_map(static fn (array $l): array => [$l['id'], $l['times']], $this->lines()));

        $inbox = new StoppedJobsInboxSource($this->stopped, static fn (int $profile, string $permission, int $tenant): bool => $profile === self::OPERATOR);
        self::assertSame(2, $inbox->count(0, self::OPERATOR, true));
        self::assertSame(0, $inbox->count(1, self::OPERATOR, true), 'in the operator\'s workspace only');
        self::assertSame(0, $inbox->count(0, 5, true));
        $item = $inbox->list(0, self::OPERATOR, true, 10, 0)[1];
        self::assertSame(['Example Bakery', 2], [$item->meta['workspace'], $item->meta['times']]);

        // One more stops while the operator looks: leaving the line they saw doesn't take it along.
        $later = $this->cutOff(1, self::EMAIL, 'c');
        self::assertSame(200, $this->as('leave', $last)->getStatusCode());
        self::assertSame([$later, $other], array_column($this->lines(), 'id'));
        $this->work();
        self::assertSame([], $this->ran);
        self::assertSame(['job.left'], $this->audited());
    }

    public function testOnlyTheOperatorInPerson(): void
    {
        // Not offered to an AI app at all, and refused below if one asks anyway.
        $offered = array_column(array_filter(
            \Whity\OpenAPI\CoreApiSchemas::routes(),
            static fn (array $r): bool => str_starts_with($r['path'], '/api/platform/stopped-jobs') && ($r['schema']['mcp']['expose'] ?? true) !== false,
        ), 'path');
        self::assertSame([], $offered);
        $id = $this->cutOff(1, self::EMAIL, 'a');
        self::assertSame(403, $this->as('list', null, profile: 5)->getStatusCode(), 'without the permission');
        foreach (['mcp', 'api_key'] as $program) {
            foreach (['list', 'run', 'leave'] as $what) {
                self::assertSame(403, $this->as($what, $id, type: $program)->getStatusCode(), "{$what} by {$program}");
            }
        }
        self::assertSame(403, $this->as('run', $id, tenant: 1)->getStatusCode(), 'from another workspace');
        self::assertCount(1, $this->lines());
    }

    /** What a second run of the deletion does: {@see \Tests\Integration\WorkspacePurgeRealEngineTest::testCutOffInTheMiddleItSaysWhatIsLeftAndFinishes()}. */
    public function testADeletionSaysHowFarItGotAndASyncGoesOnByItself(): void
    {
        $purge = $this->cutOff(1, WorkspacePurgeJob::NAME, 'purge');
        $this->cutOff(1, 'gone:sync', 'x');
        $sync = $this->cutOff(1, ConnectorSyncJob::NAME, 'sync');
        self::assertSame([false, true], array_column($this->lines(), 'can_run'), 'an app that is gone, and a deletion that goes on');
        self::assertSame('It has been finished since. Nothing is left to delete.', $this->lines()[1]['done']['en']);
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'closing', deletion_requested_at = '2026-12-01 08:00:00', deletion_purge_at = '2026-12-15 08:00:00' WHERE id = 2");
        self::assertStringContainsString('nothing is deleted yet', $this->lines()[1]['done']['en']);
        $this->pdo->exec("UPDATE tenants SET lifecycle = 'purging', deletion_progress = '{\"rows\":{\"kpis\":7},\"files\":20}' WHERE id = 2");
        self::assertStringContainsString('Example Garage', $this->lines()[1]['done']['en']);
        self::assertStringContainsString('records deleted: 7, files deleted: at least 20.', $this->lines()[1]['done']['en']);
        $this->storageWrong = true;
        self::assertStringContainsString('Part of the data may be deleted already', $this->lines()[1]['done']['en'], 'the storage is set up wrongly');
        self::assertSame('A job of the app gone', $this->lines()[0]['label']['en']);
        self::assertSame(409, $this->as('leave', $sync)->getStatusCode());
        self::assertSame(200, $this->as('run', $purge)->getStatusCode());
    }

    public function testGoingBackAVersionRunsNothing(): void
    {
        $id = $this->cutOff(1, self::EMAIL, 'a');
        $waiting = $this->repo->enqueue(1, 'core.goals.daily', []);
        require_once dirname(__DIR__, 3) . '/database/migrations/503_add_stopped_to_jobs.php';
        $db = JobsTestSeed::wrap($this->pdo);
        AddStoppedToJobs::down($db);
        AddStoppedToJobs::up($db);
        self::assertSame('dead', $this->repo->find(1, $id)['status'] ?? null);
        self::assertSame($waiting, $this->repo->reserve()['id'] ?? null, 'the others are still there');
        $this->cutOff(1, self::EMAIL, 'b');
    }

    public function testEveryJobOfCoreHasWords(): void
    {
        $registry = new JobRegistry();
        CoreJobs::register($registry, $this->pdo);
        $names = array_keys((new \ReflectionProperty($registry, 'handlers'))->getValue($registry));
        self::assertGreaterThan(40, count($names));
        self::assertSame([], array_values(array_filter($names, static fn (int|string $name): bool => !StoppedJobWords::knows((string) $name))));
    }

    /** Fails on all three tries. */
    private function failed(int $tenantId, string $name): int
    {
        $id = (int) $this->repo->enqueue($tenantId, $name, []);
        for ($try = 0; $try < 3; $try++) {
            $this->pdo->exec("UPDATE jobs SET available_at = '2026-12-25 20:00:00' WHERE id = {$id}");
            $this->work();
        }
        self::assertSame('dead', $this->repo->find($tenantId, $id)['status'] ?? null);

        return $id;
    }

    private function cutOff(int $tenantId, string $name, string $key): int
    {
        $id = (int) $this->repo->enqueue($tenantId, $name, [], ['idempotency_key' => $key, 'priority' => -1]);
        self::assertSame($id, $this->repo->reserve()['id'] ?? null);
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2026-12-25 20:00:00' WHERE id = {$id}");
        self::assertSame([['id' => $id, 'name' => $name]], $this->repo->stopAbandoned(300));

        return $id;
    }

    private function work(): void
    {
        (new QueueWorkCommand(new JobRunner($this->repo, $this->registry), $this->repo, null, static fn (int $s): null => null))->execute(['--once', '--memory=0']);
    }

    /** @return list<array<string, mixed>> */
    private function lines(): array
    {
        $response = $this->as('list');
        self::assertSame(200, $response->getStatusCode());

        // A job's id as the number the tests got; an event's stays a text.
        return array_values(array_map(static fn (array $l): array => ['id' => ctype_digit($l['id']) ? (int) $l['id'] : $l['id']] + $l, json_decode($response->getBody(), true)['data']));
    }

    private function as(string $what, int|string|null $id = null, int $profile = self::OPERATOR, string $type = 'access', int $tenant = 0): Response
    {
        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturnCallback(static fn (int $p, string $permission, ?int $t = null): bool => $p === self::OPERATOR && $permission === 'settings:manage');
        $files = $this->createStub(\Whity\Storage\StorageDriverInterface::class);
        $handler = new StoppedJobsApiHandler($this->stopped, $roles, fn (): WorkspacePurge => $this->storageWrong ? throw new \RuntimeException('no bucket') : new WorkspacePurge($this->pdo, $files, static fn (): array => [], new \Whity\Core\Hooks\HookManager()));
        TenantContext::setTenantId($tenant);
        $request = new Request($what === 'list' ? 'GET' : 'POST', '/api/platform/stopped-jobs');
        $request->user = (object) ['profile_id' => $profile, 'type' => $type];
        try {
            return $id === null || $what === 'list' ? $handler->list($request) : $handler->{$what}($request, ['id' => (string) $id]);
        } finally {
            TenantContext::reset();
        }
    }

    /** @return list<string> */
    private function audited(): array
    {
        $stmt = $this->pdo->query("SELECT action FROM audit_log WHERE action LIKE 'job.%' ORDER BY id");
        self::assertNotFalse($stmt);

        return array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}
