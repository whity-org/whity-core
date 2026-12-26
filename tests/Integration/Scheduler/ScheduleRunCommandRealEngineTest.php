<?php

declare(strict_types=1);

namespace Tests\Integration\Scheduler;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Cli\Commands\ScheduleRunCommand;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Scheduler\ScheduledJobRepository;
use Whity\Core\Scheduler\SchedulerHeartbeat;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Store\ArraySharedStore;

/**
 * Real-engine tests for the `schedule:run` tick (WC-scheduler): a due schedule
 * is enqueued onto the durable queue under its tenant and its next_run_at
 * advances; the exactly-once-per-minute lock stops a second worker from
 * double-firing; and the built-in retention GC prunes old completed jobs.
 *
 * The tick lock uses an in-memory ArraySharedStore so the exactly-once path is
 * deterministic; a no-op sleeper keeps the loop from blocking.
 */
final class ScheduleRunCommandRealEngineTest extends TestCase
{
    private const TENANT = 1;

    private PDO $pdo;
    private ScheduledJobRepository $schedules;
    private JobRepository $jobs;
    private ArraySharedStore $store;
    private ScheduleRunCommand $command;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'a', 'a'), (2, 'b', 'b')");
        $this->schedules = new ScheduledJobRepository($this->pdo);
        $this->jobs = new JobRepository($this->pdo);
        $this->store = new ArraySharedStore();
        $this->command = new ScheduleRunCommand(
            $this->schedules,
            new QueueService($this->jobs),
            $this->store,
            $this->jobs,
            null,
            static function (int $seconds): void {}
        );
    }

    /** Without the settings the hourly, daily and monthly jobs can't be kept, and stopping them must be seen (WHIT-2135). */
    public function testAStartWithoutTheSettingsSaysThatTheDatedJobsStop(): void
    {
        $errors = [];
        $logger = $this->createStub(\Psr\Log\LoggerInterface::class);
        $logger->method('error')->willReturnCallback(static function (string $line) use (&$errors): void {
            $errors[] = $line;
        });
        foreach ([null, new GlobalSettingsRepository($this->pdo)] as $globals) {
            (new ScheduleRunCommand($this->schedules, new QueueService($this->jobs), new ArraySharedStore(), $this->jobs, $logger, static function (int $seconds): void {}, globals: $globals))->execute(['--once']);
        }
        self::assertSame(['[schedule:run] started without the global settings: no hourly, daily or monthly job will be queued'], $errors);
    }

    /** Both ways it is started, `whity-cli` and `public/index.php`, make it with no arguments: then it has the settings. */
    public function testAsProductionStartsItItHasTheSettings(): void
    {
        $dsn = getenv('PHPUNIT_PG_DSN');
        if (!is_string($dsn) || $dsn === '') {
            self::markTestSkipped('The command connects to PostgreSQL by itself.');
        }
        $root = dirname(__DIR__, 3);
        self::assertStringContainsString('new \\Whity\\Cli\\Commands\\ScheduleRunCommand();', (string) file_get_contents($root . '/public/index.php'));
        self::assertStringContainsString("'schedule:run' => 'Whity\\Cli\\Commands\\ScheduleRunCommand'", (string) file_get_contents($root . '/src/Cli/CliRunner.php'));
        self::assertStringContainsString('new $commandClass()', (string) file_get_contents($root . '/src/Cli/CliRunner.php'));
        $before = $_ENV;
        try {
            foreach (['host' => 'DB_HOST', 'port' => 'DB_PORT', 'dbname' => 'DB_NAME'] as $part => $name) {
                if (preg_match("/{$part}=([^;]+)/", $dsn, $m) === 1) {
                    $_ENV[$name] = $m[1];
                }
            }
            $_ENV['DB_USER'] = (string) getenv('PHPUNIT_PG_USER');
            $_ENV['DB_PASSWORD'] = (string) getenv('PHPUNIT_PG_PASSWORD') ?: 'none';
            $command = new ScheduleRunCommand();
        } finally {
            $_ENV = $before;
        }
        self::assertInstanceOf(GlobalSettingsRepository::class, (new \ReflectionProperty($command, 'globals'))->getValue($command));
    }

    public function testTickEnqueuesDueScheduleUnderItsTenantAndAdvancesNextRun(): void
    {
        $id = $this->schedules->register(self::TENANT, 'demo.job', '*/5 * * * *', ['x' => 1]);
        $this->makeDue($id);

        $dispatched = $this->command->tick(300, 86400);
        self::assertSame(1, $dispatched);

        // A job was enqueued onto the durable queue for this tenant.
        $job = $this->fetchOne("SELECT * FROM jobs WHERE name = 'demo.job'");
        self::assertNotNull($job);
        self::assertSame(self::TENANT, (int) $job['tenant_id']);
        self::assertSame(['x' => 1], json_decode((string) $job['payload'], true));
        self::assertSame('pending', $job['status']);

        // next_run_at advanced into the future (won't immediately re-fire).
        $row = $this->schedules->find(self::TENANT, $id);
        self::assertNotNull($row);
        self::assertGreaterThan(gmdate('Y-m-d H:i:s'), (string) $row['next_run_at']);
        self::assertNotNull($row['last_run_at']);
    }

    /**
     * #2205: the scheduler holds the raw connection, so it recycles once it has
     * run as long as a connection may live. Without --once this loop would
     * otherwise never return.
     */
    public function testRecyclesWhenTheDatabaseConnectionLifetimeIsReached(): void
    {
        $this->command->recycleAfterConnectionAge(0);

        self::assertSame(0, $this->command->execute([]));
    }

    /** WHIT-2042: it holds the plugins it read its schedules from. */
    public function testRecyclesWhenThePluginsChanged(): void
    {
        $command = new ScheduleRunCommand(
            $this->schedules,
            new QueueService($this->jobs),
            $this->store,
            $this->jobs,
            null,
            static function (int $seconds): void {},
            outdated: static fn (): bool => true
        );

        self::assertSame(0, $command->execute([]));
    }

    /** WHIT-2135: a pause of 60 seconds after the work made each round a little later, until a minute had none. */
    public function testEachRoundStartsWithTheMinute(): void
    {
        $command = null;
        $starts = [];
        $command = new ScheduleRunCommand($this->schedules, new QueueService($this->jobs), $this->store, $this->jobs, null, static function (int $seconds) use (&$command, &$starts): void {
            $starts[] = [$seconds, (time() + $seconds) % 60];
            $command?->recycleAfterConnectionAge(0);
        });
        $command->execute([]);

        self::assertCount(1, $starts);
        self::assertContains($starts[0][1], [0, 1], 'a second may pass in between');
        self::assertThat($starts[0][0], self::logicalAnd(self::greaterThan(0), self::lessThanOrEqual(60)));
    }

    public function testATickWithNothingDueStillRecordsTheHeartbeat(): void
    {
        // WHIT-1013: no schedules at all, yet the tick is alive and must say so.
        $heartbeat = new SchedulerHeartbeat(new GlobalSettingsRepository($this->pdo));
        $command = new ScheduleRunCommand(
            $this->schedules,
            new QueueService($this->jobs),
            $this->store,
            $this->jobs,
            null,
            static function (int $seconds): void {},
            null,
            null,
            $heartbeat
        );

        self::assertNull($heartbeat->lastTick());
        $before = time();
        self::assertSame(0, $command->tick(300, 86400));

        $last = $heartbeat->lastTick();
        self::assertNotNull($last);
        self::assertGreaterThanOrEqual($before, $last);
    }

    /**
     * #2206: core's billing and dunning runs are started by the tick, but only
     * where the operator turned local billing on; off by default.
     */
    public function testTheLocalBillingRunsStartOnlyWhenTheOperatorTurnsThemOn(): void
    {
        $globals = new GlobalSettingsRepository($this->pdo);
        $tick = function () use ($globals): void {
            (new ScheduleRunCommand(
                $this->schedules,
                new QueueService($this->jobs),
                new ArraySharedStore(),
                $this->jobs,
                null,
                static function (int $seconds): void {},
                null,
                null,
                null,
                $globals
            ))->tick(300, 86400);
        };
        $billingJobs = function (): array {
            $stmt = $this->pdo->query("SELECT name, tenant_id FROM jobs WHERE name IN ('core.billing.run', 'core.billing.dunning') ORDER BY name");
            self::assertNotFalse($stmt);

            return $stmt->fetchAll(PDO::FETCH_ASSOC);
        };

        $tick();
        self::assertSame([], $billingJobs(), 'off by default: nobody is invoiced or locked');

        $globals->set(\Whity\Core\Settings\SettingsRegistry::BILLING_LOCAL_RUNS_ENABLED, 'true');
        $tick();
        $tick();
        $jobs = $billingJobs();
        self::assertSame(['core.billing.dunning', 'core.billing.run'], array_column($jobs, 'name'), 'one of each, however many ticks');
        self::assertSame([0, 0], array_map('intval', array_column($jobs, 'tenant_id')));
    }

    public function testExactlyOnceLockStopsASecondWorkerFromDoubleFiring(): void
    {
        $id = $this->schedules->register(self::TENANT, 'demo.job', '*/5 * * * *');
        $this->makeDue($id);

        // Simulate another worker having already won this minute's tick lock.
        $bucket = gmdate('YmdHi');
        self::assertSame(1, $this->store->increment('scheduler:tick:' . $bucket, 300));

        $dispatched = $this->command->tick(300, 86400);
        self::assertSame(0, $dispatched, 'this worker lost the exactly-once lock and must not fire');
        self::assertSame(0, $this->countJobs(), 'no job enqueued when the tick is not owned');
    }

    public function testTickPrunesExpiredSharedStoreRows(): void
    {
        // WHIT-1229: elapsed windows used to stay in shared_store forever.
        $this->store->increment('push:minute:elapsed', -1);
        $this->store->increment('push:minute:live', 600);

        $this->command->tick(300, 86400);

        self::assertSame(0, $this->store->prune(), 'the tick already removed the elapsed row');
        self::assertSame(1, $this->store->count('push:minute:live'), 'a live window is kept');
    }

    public function testTickPrunesOldCompletedJobs(): void
    {
        // A retained, completed job whose completion is older than the window.
        $jobId = (int) $this->jobs->enqueue(self::TENANT, 'x', [], ['retain_result' => true]);
        $this->jobs->reserve();
        $this->jobs->markCompleted($jobId, []);
        $this->pdo->prepare('UPDATE jobs SET completed_at = :old WHERE id = :id')
            ->execute([':old' => gmdate('Y-m-d H:i:s', time() - 7200), ':id' => $jobId]);

        $this->command->tick(300, 3600); // retention 1h → the 2h-old completed job is pruned

        // Match on the name too: SQLite can give the freed id to a job this same tick
        // enqueues, such as the quarter-hourly store-marks refresh.
        self::assertNull($this->fetchOne("SELECT * FROM jobs WHERE id = {$jobId} AND name = 'x'"), 'old completed job pruned by the tick');
    }

    private function makeDue(int $scheduleId): void
    {
        $this->pdo->prepare('UPDATE scheduled_jobs SET next_run_at = :past WHERE id = :id')
            ->execute([':past' => gmdate('Y-m-d H:i:s', time() - 3600), ':id' => $scheduleId]);
    }

    private function countJobs(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM jobs');

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchOne(string $sql): ?array
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return null;
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }
}
