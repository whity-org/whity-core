<?php

declare(strict_types=1);

namespace Tests\Integration\Queue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginInstaller;
use Whity\Core\PluginLoader;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\PluginJobs;
use Whity\Core\Queue\StoppedJobs;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;

/** An update leaves a plugin off until it is turned on; its jobs wait for that (WHIT-2144). */
final class JobsOfATurnedOffPluginRealEngineTest extends TestCase
{
    private PDO $pdo;
    private JobRepository $jobs;
    private string $dir;
    private string $plugin;
    private string $mark;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Northwind', 'northwind')");
        $this->jobs = new JobRepository($this->pdo);
        $this->plugin = 'WaitingJobs' . bin2hex(random_bytes(4));
        $this->dir = sys_get_temp_dir() . '/whity_waiting_' . uniqid();
        mkdir("{$this->dir}/{$this->plugin}", 0777, true);
        $this->mark = "{$this->dir}/{$this->plugin}/" . PluginLoader::DIR_DISABLED_SENTINEL;
        file_put_contents("{$this->dir}/{$this->plugin}/Plugin.php", <<<PHP
<?php

declare(strict_types=1);

namespace {$this->plugin};

final class Plugin implements \\Whity\\Sdk\\PluginInterface, \\Whity\\Sdk\\PluginJobsInterface
{
    public function getName(): string { return '{$this->plugin}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getMigrations(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getRoutes(): array { return []; }
    public function getHooks(): array { return []; }
    public function getSubmittableJobs(): array { return []; }
    public function getJobs(): array
    {
        return ['send' => new class implements \\Whity\\Sdk\\JobInterface {
            public function handle(array \$payload): array { return ['sent' => \$payload['to']]; }
        }];
    }
}
PHP);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        foreach ([$this->mark, "{$this->dir}/{$this->plugin}/Plugin.php"] as $file) {
            if (file_exists($file)) {
                unlink($file);
            }
        }
        rmdir("{$this->dir}/{$this->plugin}");
        rmdir($this->dir);
    }

    public function testAJobWaitsWhileItsPluginIsOffAndRunsWhenItIsOnAgain(): void
    {
        $id = $this->queued('send');
        touch($this->mark);

        self::assertTrue($this->worker()->processNext());
        self::assertSame(['pending', 0], $this->state($id), 'and it is not counted as a try');
        self::assertFalse($this->worker()->processNext(), 'it is not looked at again at once');

        unlink($this->mark);
        $this->pdo->exec("UPDATE jobs SET available_at = '2026-01-01 00:00:00'");
        self::assertTrue($this->worker()->processNext());
        self::assertSame(['completed', 1], $this->state($id));
        self::assertSame(['sent' => 'Sara'], $this->jobs->find(1, $id)['result'] ?? null);
    }

    public function testAPluginThatIsOffForLongerThanADayKeepsNothingWaiting(): void
    {
        $id = $this->queued('send');
        touch($this->mark, time() - 90000);

        $this->worker()->processNext();
        self::assertSame('dead', $this->state($id)[0]);
    }

    /** The plugin is on: maybe this worker is only older than the job, so it waits for the next one, two hours at most. */
    public function testAJobThePluginDoesNotHaveWaitsTwoHours(): void
    {
        $unknown = $this->queued('no_such_job');
        $this->worker()->processNext();
        self::assertSame(['pending', 0], $this->state($unknown));

        $this->pdo->exec("UPDATE jobs SET available_at = '2026-01-01 00:00:00', created_at = '2026-01-01 00:00:00'");
        $this->worker()->processNext();
        self::assertSame('dead', $this->state($unknown)[0]);
    }

    /** Off for a day: how long ago the job was queued doesn't matter then. */
    public function testAnOldJobOfAPluginThatIsOffWaitsToo(): void
    {
        $id = $this->queued('send');
        $this->pdo->exec("UPDATE jobs SET created_at = '2026-01-01 00:00:00'");
        touch($this->mark);

        $this->worker()->processNext();
        self::assertSame(['pending', 0], $this->state($id));
    }

    /** An update that asks for new access can wait for days: the plugin is off from when it lands. */
    public function testAnUpdateThatWaitedTwoDaysStillKeepsTheJobsWaiting(): void
    {
        $id = $this->queued('send');
        $pending = $this->dir . '/' . PluginInstaller::PENDING_DIR;
        $sha = hash('sha256', 'the update');
        $staged = "{$pending}/{$this->plugin}@{$sha}";
        mkdir($staged, 0777, true);
        copy("{$this->dir}/{$this->plugin}/Plugin.php", "{$staged}/Plugin.php");
        touch($staged . '/' . PluginLoader::DIR_DISABLED_SENTINEL, time() - 172800);
        (new PluginInstaller($this->dir))->applyStagedUpdate($this->plugin, $sha);
        rmdir($pending);

        $this->worker()->processNext();
        self::assertSame(['pending', 0], $this->state($id));
    }

    public function testTheJobsOfARemovedPluginAreNotKeptWaiting(): void
    {
        $other = $this->jobs->enqueue(1, 'other_plugin:send', [], ['retain_result' => true]);
        self::assertNotNull($other);
        $this->worker()->processNext();
        self::assertSame('dead', $this->state($other)[0]);
        self::assertCount(1, (new StoppedJobs($this->pdo, static fn (): bool => false))->list(), 'one line for the operator');
    }

    public function testTheJobsOfABlockedPluginAreNotKeptWaiting(): void
    {
        $id = $this->queued('send');
        touch($this->mark);

        $this->worker(fn (string $name): bool => $name === $this->plugin)->processNext();
        self::assertSame('dead', $this->state($id)[0], 'also when it is turned off');
    }

    /** Blocked after this worker loaded its code: not skipped in silence, as for a workspace that turned it off. */
    public function testAPluginBlockedWhileTheWorkerRunsIsNotSkippedInSilence(): void
    {
        $id = $this->queued('send');
        $worker = $this->worker();
        $worker->setWorkspaceActivation(new CodePluginActivation($this->pdo));
        $list = ['revoked' => [['plugin' => $this->plugin, 'version' => null, 'action' => 'kill']]];
        $this->pdo->prepare('INSERT INTO plugin_revocation_state (id, sequence, issued_at, expires_at, body) VALUES (1, 1, ?, ?, ?)')
            ->execute([time(), time() + 86400, (string) json_encode(['payload' => base64_encode((string) json_encode($list))])]);

        $worker->processNext();
        self::assertSame('dead', $this->state($id)[0]);
    }

    public function testAPluginOfOneFileIsKnownByItsName(): void
    {
        $loader = new PluginLoader($this->dir, new Router(''));
        $file = $this->dir . '/OneFile.php.disabled';
        file_put_contents($file, '<?php');
        try {
            self::assertEqualsWithDelta(time() + 86400, $loader->jobsWaitUntil('onefile'), 60);
            self::assertSame(0, $loader->jobsWaitUntil('one'));
            self::assertNull($loader->jobsWaitUntil(strtolower($this->plugin)), 'here, and on');
        } finally {
            unlink($file);
        }
        self::assertSame(0, $loader->jobsWaitUntil('onefile'));
    }

    /** The shipped worker needs a live database to be built, so its source is read, as WorkerAuditWiringTest does. */
    public function testTheShippedWorkerAsks(): void
    {
        self::assertStringContainsString(
            '$runner->setPluginJobsWaitUntil(static fn (string $slug): ?int => $loaded->loader?->jobsWaitUntil($slug));',
            (string) file_get_contents(dirname(__DIR__, 3) . '/src/Cli/Commands/QueueWorkCommand.php'),
        );
    }

    private function queued(string $job): int
    {
        $id = $this->jobs->enqueue(1, strtolower($this->plugin) . ':' . $job, ['to' => 'Sara'], ['retain_result' => true]);
        self::assertNotNull($id);

        return $id;
    }

    /** A worker as it is after it started again. */
    private function worker(?\Closure $blocked = null): JobRunner
    {
        $registry = new JobRegistry();
        $loader = PluginJobs::register($registry, $this->dir, killSwitch: $blocked);
        self::assertNotNull($loader);
        $runner = new JobRunner($this->jobs, $registry);
        $runner->setPluginJobsWaitUntil($loader->jobsWaitUntil(...));

        return $runner;
    }

    /** @return array{string, int} */
    private function state(int $id): array
    {
        $job = $this->jobs->find(1, $id);
        self::assertNotNull($job);

        return [(string) $job['status'], (int) $job['attempts']];
    }
}
