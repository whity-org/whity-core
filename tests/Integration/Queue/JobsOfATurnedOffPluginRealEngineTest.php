<?php

declare(strict_types=1);

namespace Tests\Integration\Queue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\PluginLoader;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\PluginJobs;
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

    public function testAJobNobodyDeclaresDoesNotWait(): void
    {
        $unknown = $this->queued('no_such_job');
        $this->worker()->processNext();
        self::assertSame('dead', $this->state($unknown)[0], 'its plugin is on and has no such job');

        touch($this->mark);
        $other = $this->jobs->enqueue(1, 'other_plugin:send', [], ['retain_result' => true]);
        self::assertNotNull($other);
        $this->worker()->processNext();
        self::assertSame('dead', $this->state($other)[0], 'another plugin, that is not here');
    }

    public function testAPluginOfOneFileIsKnownByItsName(): void
    {
        $loader = new PluginLoader($this->dir, new \Whity\Core\Router(''));
        $file = $this->dir . '/OneFile.php.disabled';
        file_put_contents($file, '<?php');
        try {
            self::assertEqualsWithDelta(time(), $loader->turnedOffSince('onefile'), 60);
            self::assertNull($loader->turnedOffSince('one'));
        } finally {
            unlink($file);
        }
        self::assertNull($loader->turnedOffSince('onefile'));
    }

    /** The shipped worker needs a live database to be built, so its source is read, as WorkerAuditWiringTest does. */
    public function testTheShippedWorkerAsks(): void
    {
        self::assertStringContainsString(
            '$runner->setTurnedOff(static fn (string $slug): ?int => $loaded->loader?->turnedOffSince($slug));',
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
    private function worker(): JobRunner
    {
        $registry = new JobRegistry();
        $loader = PluginJobs::register($registry, $this->dir);
        self::assertNotNull($loader);
        $runner = new JobRunner($this->jobs, $registry);
        $runner->setTurnedOff($loader->turnedOffSince(...));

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
