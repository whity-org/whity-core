<?php

declare(strict_types=1);

namespace Tests\Core\Plugin\Workspace;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Cli\Commands\QueueWorkCommand;
use Whity\Core\Calendar\CalendarPlugins;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Messaging\MessageChannelRegistry;
use Whity\Core\Plugin\PluginTopologyEpoch;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\Plugin\Workspace\PluginWorkspaceGate;
use Whity\Core\PluginLoader;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\PluginJobs;
use Whity\Core\RBAC\PermissionRegistry;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/**
 * WHIT-1123: a plugin switched off for a workspace is gone from every surface
 * there: hooks, queued jobs, MCP toolsets, and what it added to the
 * registries. The surfaces read one gate, which the loader implements.
 */
final class PluginSurfacesGateRealEngineTest extends TestCase
{
    private const BAKERY = 1;
    private const CAFE = 2;

    private static string $dir;

    private PDO $pdo;
    private CodePluginActivation $activation;
    private PluginLoader $loader;
    private HookManager $hooks;

    public static function setUpBeforeClass(): void
    {
        self::$dir = sys_get_temp_dir() . '/whity_ws_surfaces_' . uniqid();
        mkdir(self::$dir . '/WsBakes', 0755, true);
        file_put_contents(self::$dir . '/WsBakes/Plugin.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace WsBakes;

use Whity\Sdk\JobInterface;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\PluginJobsInterface;

final class Plugin implements PluginInterface, PluginJobsInterface
{
    public function getJobs(): array
    {
        return ['bake' => new class implements JobInterface {
            public function handle(array $payload): array
            {
                $GLOBALS['wsbakes_baked'][] = $payload['batch'];
                if (isset($payload['writes'])) {
                    file_put_contents(__DIR__ . '/recipes.php', "<?php\n// {$payload['writes']}\n");
                }

                return [];
            }
        }];
    }
    public function getSubmittableJobs(): array { return []; }
    public function getName(): string { return 'WsBakes'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getMigrations(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getRoutes(): array { return []; }
    public function getHooks(): array
    {
        return [
            'order.placed' => static function (array $data): array {
                $data['seen_by'][] = 'WsBakes';

                return $data;
            },
        ];
    }
}
PHP);
    }

    public static function tearDownAfterClass(): void
    {
        @unlink(self::$dir . '/WsBakes/Plugin.php');
        @rmdir(self::$dir . '/WsBakes');
        @rmdir(self::$dir);
    }

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT OR IGNORE INTO tenants (id, name) VALUES (0, 'system')");
        $this->pdo->exec("INSERT INTO tenants (id, name) VALUES (1, 'example-bakery'), (2, 'example-cafe')");

        $this->activation = new CodePluginActivation($this->pdo);
        $this->activation->setAccess('WsBakes', CodePluginActivation::CHOOSE);
        $this->activation->setEnabled(self::BAKERY, 'WsBakes', true);

        $this->hooks = new HookManager();
        $this->loader = new PluginLoader(self::$dir, new Router(), new PermissionRegistry(), $this->hooks);
        $this->loader->setWorkspaceActivation($this->activation);
        $this->loader->load();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
    }

    public function testAHookListenerRunsOnlyWhereThePluginIsOn(): void
    {
        TenantContext::setTenantId(self::BAKERY);
        $this->assertSame(['WsBakes'], $this->hooks->dispatch('order.placed', [])['seen_by'] ?? null);

        TenantContext::reset();
        TenantContext::setTenantId(self::CAFE);
        $this->assertArrayNotHasKey('seen_by', $this->hooks->dispatch('order.placed', []));
    }

    /** The queue worker loads the plugins itself, and follows the same switches (WHIT-2042). */
    public function testInTheQueueWorkerAListenerRunsOnlyWhereThePluginIsOn(): void
    {
        $hooks = new HookManager();
        $loader = PluginJobs::register(new JobRegistry(), self::$dir, hooks: $hooks, activation: $this->activation);
        $this->assertNotNull($loader);

        TenantContext::setTenantId(self::BAKERY);
        $this->assertSame(['WsBakes'], $hooks->dispatch('order.placed', [])['seen_by'] ?? null);

        TenantContext::reset();
        TenantContext::setTenantId(self::CAFE);
        $this->assertArrayNotHasKey('seen_by', $hooks->dispatch('order.placed', []));
        $this->assertTrue($loader->isPluginOffForWorkspace('WsBakes', self::CAFE));
    }

    /** Off or on for everybody, or updated: the running worker ends and the job waits for the next one. */
    public function testASwitchWhileTheWorkerRunsCountsFromItsNextJob(): void
    {
        $GLOBALS['wsbakes_baked'] = [];
        $epoch = new PluginTopologyEpoch($this->pdo);
        $repo = new JobRepository($this->pdo);
        $start = function () use ($epoch, $repo): QueueWorkCommand {
            return $this->worker($epoch, $repo);
        };
        $enqueue = static fn (string $batch): ?int => $repo->enqueue(self::BAKERY, JobRegistry::canonicalName('WsBakes', 'bake'), ['batch' => $batch]);
        $work = static function (QueueWorkCommand $worker): void {
            $worker->execute(['--once', '--sleep=0', '--memory=0']);
            TenantContext::reset();
        };
        $waiting = function (): int {
            $count = $this->pdo->prepare("SELECT COUNT(*) FROM jobs WHERE status = 'pending' AND available_at <= :now");
            $count->execute([':now' => date('Y-m-d H:i:s')]);

            return (int) $count->fetchColumn();
        };
        // What the web app's own processes do meanwhile.
        $web = new CodePluginActivation($this->pdo);
        $file = self::$dir . '/WsBakes/Plugin.php';
        $source = (string) file_get_contents($file);

        try {
            $worker = $start();
            $enqueue('on');
            $work($worker);
            $web->setEnabled(self::BAKERY, 'WsBakes', false);
            $enqueue('off in the workspace');
            $work($worker);
            $web->setEnabled(self::BAKERY, 'WsBakes', true);
            $enqueue('on in the workspace');
            $work($worker);
            $this->assertSame(['on', 'on in the workspace'], $GLOBALS['wsbakes_baked']);

            $this->assertTrue($this->loader->disablePlugin('WsBakes\\Plugin'));
            $epoch->bump();
            $enqueue('off for everybody');
            $work($worker);
            $this->assertSame(1, $waiting(), 'the old worker ends without taking the job');
            $work($start());
            $this->assertSame(0, $waiting());
            $this->assertSame(['on', 'on in the workspace'], $GLOBALS['wsbakes_baked']);
            $kept = $this->pdo->prepare("SELECT COUNT(*) FROM jobs WHERE status = 'pending'");
            $kept->execute();
            $this->assertSame(1, (int) $kept->fetchColumn(), 'it is looked at again in a while: the plugin may be back by then (WHIT-2144)');

            $this->assertTrue($this->loader->reEnablePlugin('WsBakes\\Plugin'));
            $epoch->bump();
            $worker = $start();
            $enqueue('on for everybody');
            $work($worker);
            $this->assertSame(['on', 'on in the workspace', 'on for everybody'], $GLOBALS['wsbakes_baked']);

            file_put_contents($file, $source . "\n// 1.0.1\n");
            $epoch->bump();
            $enqueue('updated');
            $work($worker);
            $this->assertSame(1, $waiting(), 'an updated plugin never runs with its old code');
        } finally {
            file_put_contents($file, $source);
            @unlink(self::$dir . '/WsBakes/' . PluginLoader::DIR_DISABLED_SENTINEL);
            unset($GLOBALS['wsbakes_baked']);
        }
    }

    /** A plugin that writes `.php` files of its own while it runs must not end one worker after another. */
    public function testAPluginThatWritesItsOwnFilesDoesNotKeepTheWorkerRestarting(): void
    {
        $GLOBALS['wsbakes_baked'] = [];
        $epoch = new PluginTopologyEpoch($this->pdo);
        $epoch->bump();
        $repo = new JobRepository($this->pdo);
        $enqueue = static fn (string $batch): ?int => $repo->enqueue(self::BAKERY, JobRegistry::canonicalName('WsBakes', 'bake'), ['batch' => $batch, 'writes' => str_repeat($batch, 3)]);
        $work = static function (QueueWorkCommand $worker): void {
            $worker->execute(['--once', '--sleep=0', '--memory=0']);
            TenantContext::reset();
        };

        try {
            $worker = $this->worker($epoch, $repo);
            $enqueue('one');
            $enqueue('three');
            $work($worker);
            $enqueue('fifteen');
            $work($worker);
            $this->assertSame(['one', 'three', 'fifteen'], $GLOBALS['wsbakes_baked'], 'its own files end no worker');

            // Something changed for everybody: this worker ends once, and the next one works.
            $epoch->bump();
            $logger = new class extends \Psr\Log\AbstractLogger {
                /** @var list<string> */
                public array $plugins = [];

                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    foreach ($level === 'warning' ? (array) ($context['plugins'] ?? []) : [] as $plugin) {
                        $this->plugins[] = (string) $plugin;
                    }
                }
            };
            $enqueue('two');
            $loadedAt = $epoch->current() - 1;
            $loader = PluginJobs::register(new JobRegistry(), self::$dir, hooks: new HookManager(), activation: $this->activation);
            $this->assertNotNull($loader);
            file_put_contents(self::$dir . '/WsBakes/recipes.php', "<?php\n// changed again\n");
            $this->assertTrue((PluginJobs::outdated($epoch->current(...), $loader, $loadedAt, $logger))());
            $this->assertSame(['WsBakes'], $logger->plugins, 'the log names the plugin');
            $work($worker);
            $this->assertCount(3, $GLOBALS['wsbakes_baked']);
            $work($this->worker($epoch, $repo));
            $this->assertSame(['one', 'three', 'fifteen', 'two'], $GLOBALS['wsbakes_baked']);
        } finally {
            @unlink(self::$dir . '/WsBakes/recipes.php');
            unset($GLOBALS['wsbakes_baked']);
        }
    }

    /** A worker as it starts: the counter first, then the plugins. */
    private function worker(PluginTopologyEpoch $epoch, JobRepository $repo): QueueWorkCommand
    {
        $loadedAt = $epoch->current();
        $registry = new JobRegistry();
        $loader = PluginJobs::register($registry, self::$dir, hooks: new HookManager(), activation: $this->activation);
        $this->assertNotNull($loader);
        $runner = new JobRunner($repo, $registry);
        $runner->setWorkspaceActivation($this->activation);

        return new QueueWorkCommand($runner, $repo, sleeper: static function (): void {
        }, outdated: PluginJobs::outdated($epoch->current(...), $loader, $loadedAt));
    }

    public function testTheGateAnswersByNameClassAndToolset(): void
    {
        $this->assertFalse($this->loader->isPluginOffForWorkspace('WsBakes', self::BAKERY));
        $this->assertTrue($this->loader->isPluginOffForWorkspace('WsBakes', self::CAFE));
        $this->assertTrue($this->loader->isClassOffForWorkspace('WsBakes\\Orders\\Something', self::CAFE));
        $this->assertFalse($this->loader->isClassOffForWorkspace('Whity\\Core\\Something', self::CAFE));
        $this->assertTrue($this->loader->isToolsetOffForWorkspace('ws-bakes', self::CAFE));
        $this->assertTrue($this->loader->isToolsetOffForWorkspace('ws-bakes.orders', self::CAFE));
        $this->assertFalse($this->loader->isToolsetOffForWorkspace('ws-bakes', self::BAKERY));
        $this->assertFalse($this->loader->isToolsetOffForWorkspace('core.people', self::CAFE));
        $this->assertFalse($this->loader->isToolsetOffForWorkspace('ws-bakes', 0), 'The system workspace sees every plugin on');
    }

    public function testAQueuedJobOfAnOffPluginCompletesWithoutRunning(): void
    {
        $ran = new \ArrayObject();
        $registry = new JobRegistry();
        $registry->registerFromSource('WsBakes', ['bake' => new class ($ran) implements JobInterface {
            /** @param \ArrayObject<int, mixed> $ran */
            public function __construct(private readonly \ArrayObject $ran)
            {
            }

            public function handle(array $payload): array
            {
                $this->ran->append($payload['tenant'] ?? null);

                return ['baked' => true];
            }
        }]);
        $repo = new JobRepository($this->pdo);
        $name = array_values(array_filter($registry->names(), static fn (string $n): bool => str_ends_with($n, ":bake")))[0];
        $repo->enqueue(self::CAFE, $name, ['tenant' => self::CAFE]);
        $repo->enqueue(self::BAKERY, $name, ['tenant' => self::BAKERY]);

        $runner = new JobRunner($repo, $registry);
        $runner->setWorkspaceActivation($this->activation);
        $runner->processNext();
        TenantContext::reset();
        $runner->processNext();
        TenantContext::reset();

        $this->assertSame([self::BAKERY], $ran->getArrayCopy());
    }

    public function testRegistriesHideWhatAnOffPluginAdded(): void
    {
        $gate = new class implements PluginWorkspaceGate {
            public function isPluginOffForWorkspace(string $pluginName, ?int $tenantId = null): bool
            {
                return $pluginName === 'WsBakes';
            }

            public function isOffForWorkspace(string $pluginKey, ?int $tenantId = null): bool
            {
                return str_starts_with($pluginKey, 'WsBakes\\');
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

        $calendar = new CalendarPlugins();
        $step = $this->createStub(\Whity\Sdk\Calendar\BookingPaymentStep::class);
        $calendar->offerPaymentStep('WsBakes', $step);
        $this->assertSame($step, $calendar->paymentStep());
        $calendar->setWorkspaceGate($gate);
        $this->assertNull($calendar->paymentStep(), 'An off plugin takes no booking payments');

        $channels = new MessageChannelRegistry();
        $channel = $this->createStub(\Whity\Sdk\Messaging\MessageChannel::class);
        $channel->method('key')->willReturn('sms');
        $channels->register('WsBakes', [$channel]);
        $this->assertNotSame([], $channels->keys());
        $channels->setWorkspaceGate($gate);
        $this->assertSame([], $channels->keys());
        $this->assertNull($channels->get('wsbakes:sms'));
    }
}
