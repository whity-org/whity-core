<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Cli\Commands\HealthWatchCommand;
use Whity\Cli\Commands\MigrationsCommand;
use Whity\Cli\Commands\ScheduleRunCommand;
use Whity\Core\PluginLoader;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\QueueService;
use Whity\Core\Scheduler\ScheduledJobRepository;
use Whity\Core\Store\DatabaseSharedStore;
use Whity\Database\Database;

/**
 * A plugin a signed list has blocked doesn't run anywhere (WHIT-1338): not in
 * the commands that load the plugins themselves either (WHIT-2129).
 */
final class BlockedPluginCodeRealEngineTest extends TestCase
{
    private PDO $pdo;
    private string $dir;
    private string $heartbeat;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->dir = sys_get_temp_dir() . '/whity_blocked_' . uniqid();
        mkdir($this->dir);
        $this->heartbeat = $this->dir . '/heartbeat';
        $GLOBALS['blocked_plugin_ran'] = 0;
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $file) {
            unlink($file);
        }
        foreach (glob($this->dir . '/*') ?: [] as $entry) {
            is_dir($entry) ? rmdir($entry) : unlink($entry);
        }
        rmdir($this->dir);
        unset($GLOBALS['blocked_plugin_ran']);
    }

    public function testTheHealthCheckDoesNotLoadIt(): void
    {
        $this->plugin('BlockedBefore');
        $this->block('BlockedBefore');

        self::assertSame(0, $this->health(static fn (): null => null)->execute(['--once']));

        self::assertSame(0, $GLOBALS['blocked_plugin_ran']);
    }

    public function testTheHealthCheckEndsWhenOneItHasLoadedIsBlocked(): void
    {
        $this->plugin('BlockedLater');
        $slept = 0;
        $command = $this->health(function () use (&$slept): void {
            if (++$slept === 1) {
                $this->block('BlockedLater');
            } elseif ($slept > 2) {
                throw new \RuntimeException('it goes on with the blocked plugin');
            }
        });

        self::assertSame(0, $command->execute(['--interval=60']));
        self::assertSame(1, $slept);
        self::assertSame(1, $GLOBALS['blocked_plugin_ran']);

        // The one that starts next leaves it out, and stays.
        $slept = 1;
        try {
            $this->health(static function () use (&$slept): void {
                if (++$slept > 2) {
                    throw new \RuntimeException('it stays');
                }
            })->execute(['--interval=60']);
            self::fail('it ended again');
        } catch (\RuntimeException $e) {
            self::assertSame('it stays', $e->getMessage());
        }
    }

    public function testItsMigrationsDoNotRun(): void
    {
        self::assertStringContainsString('HelloWorld', $this->migrations());
        $this->block('HelloWorld');
        self::assertStringNotContainsString('HelloWorld', $this->migrations());
    }

    public function testTheSchedulerDoesNotLoadIt(): void
    {
        self::assertContains('HelloWorld', $this->scheduled());
        $this->block('HelloWorld');
        self::assertNotContains('HelloWorld', $this->scheduled());
    }

    private function health(\Closure $sleeper): HealthWatchCommand
    {
        return new HealthWatchCommand($this->pdo, $sleeper, null, static function (string $line): void {
        }, $this->heartbeat, pluginDir: $this->dir);
    }

    private function migrations(): string
    {
        $pdo = $this->pdo;
        ob_start();
        try {
            (new MigrationsCommand(Database::withFactory(static fn (): PDO => $pdo, 86400, 86400), null, $this->dir))->execute(['status']);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    /** @return list<string> the plugins the scheduler reads schedules from */
    private function scheduled(): array
    {
        $jobs = new JobRepository($this->pdo);
        $schedules = new ScheduledJobRepository($this->pdo);
        $command = new ScheduleRunCommand($schedules, new QueueService($jobs), new DatabaseSharedStore($this->pdo), $jobs);
        $sync = (new \ReflectionMethod($command, 'pluginScheduleSync'))->invoke($command, $schedules, $this->pdo);
        self::assertInstanceOf(\Closure::class, $sync);
        $sync();
        $loader = (new \ReflectionFunction($sync))->getStaticVariables()['loader'];
        self::assertInstanceOf(PluginLoader::class, $loader);

        return array_map(static fn ($plugin): string => $plugin->getName(), array_values($loader->getPlugins()));
    }

    private function block(string $plugin): void
    {
        $payload = base64_encode((string) json_encode(['revoked' => [['plugin' => $plugin, 'version' => null, 'action' => 'kill']]]));
        $this->pdo->prepare('INSERT INTO plugin_revocation_state (id, sequence, issued_at, expires_at, body, applied_at) VALUES (1, 1, 1, 1, ?, NOW())')
            ->execute([json_encode(['key' => 'k', 'payload' => $payload, 'signature' => 's'])]);
    }

    private function plugin(string $name): void
    {
        mkdir("{$this->dir}/{$name}");
        file_put_contents("{$this->dir}/{$name}/Plugin.php", <<<PHP
<?php

declare(strict_types=1);

namespace {$name};

\$GLOBALS['blocked_plugin_ran']++;

final class Plugin implements \\Whity\\Sdk\\PluginInterface
{
    public function getName(): string { return '{$name}'; }
    public function getVersion(): string { return '1.0.0'; }
    public function getMigrations(): array { return []; }
    public function getPermissions(): array { return []; }
    public function getRoutes(): array { return []; }
    public function getHooks(): array { return []; }
}
PHP);
    }
}
