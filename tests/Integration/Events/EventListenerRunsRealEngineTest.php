<?php

declare(strict_types=1);

namespace Tests\Integration\Events;

use Database\Migrations\CreateEventListenerRuns;
use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Events\EventRelay;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Plugin\Workspace\CodePluginActivation;
use Whity\Core\PluginLoader;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\Database;

/** A listener that fails on a queued event gets it again, and only that one (#3445). */
final class EventListenerRunsRealEngineTest extends TestCase
{
    use \Tests\Support\TwoConnections;

    private const EVENT = 'stock.moved.async';

    private PDO $pdo;
    private DomainEventStore $store;
    private HookManager $hooks;
    private EventRelay $relay;
    private string $dir;
    /** A class can be loaded once in a process, so each test has its own. */
    private static int $set = 0;
    /** @var list<string> */
    private array $ran = [];

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'bakery')");
        $this->store = new DomainEventStore($this->pdo);
        $this->hooks = new HookManager();
        $this->relay = new EventRelay($this->store, $this->hooks, null, 0);
        $this->dir = sys_get_temp_dir() . '/whity_listeners_' . uniqid();
        mkdir($this->dir);
        self::$set++;
        $GLOBALS['listener_test'] = function (string $who, bool $fails): void {
            $this->ran[] = $who;
            if ($fails) {
                throw new \RuntimeException('no answer');
            }
        };
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['listener_test']);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
        TenantContext::reset();
    }

    public function testOnlyThePluginThatFailedGetsTheEventAgain(): void
    {
        $this->plugin('ShopA', false);
        $this->plugin('ShopB', true);
        $this->plugin('ShopC', false);
        $loader = $this->load($this->hooks);
        $this->hooks->listen(self::EVENT, function (): void {
            $this->ran[] = 'core';
        }, 50);
        $id = $this->store->append(1, self::EVENT, []);

        $this->next();
        self::assertSame(['ShopA', 'ShopB', 'ShopC', 'core'], $this->ran, 'one that fails keeps it from no other');
        self::assertSame('pending', $this->outbox($id)['status']);
        self::assertStringContainsString('ShopB', (string) $this->outbox($id)['last_error']);
        self::assertSame(3, $this->runs());

        $this->next();
        self::assertSame(['ShopA', 'ShopB', 'ShopC', 'core', 'ShopB'], $this->ran);
        self::assertSame(1, $loader->getLifecycle('Whity\\Plugins\\ShopB' . self::$set)?->getConsecutiveErrors(), 'one event, one error');

        // The next worker, with the plugin repaired.
        $hooks = new HookManager();
        $hooks->listen(self::EVENT, function (): void {
            $this->ran[] = 'ShopB repaired';
        }, 10, ['Whity\\Plugins\\ShopB' . self::$set . '::heard', function (): void {
            $this->ran[] = 'ShopB repaired';
        }]);
        foreach (['ShopA', 'ShopC'] as $name) {
            $hooks->listen(self::EVENT, static fn () => null, 10, ['Whity\\Plugins\\' . $name . self::$set . '::heard', function () use ($name): void {
                $this->ran[] = $name;
            }]);
        }
        $this->ran = [];
        (new EventRelay($this->store, $hooks, null, 0))->relayNext();
        self::assertSame(['ShopB repaired'], $this->ran);
        self::assertSame('relayed', $this->outbox($id)['status']);
        self::assertSame(0, $this->runs(), 'its notes go with it');
    }

    public function testAPluginThatIsGoneHoldsUpNothing(): void
    {
        $this->plugin('ShopA', false);
        $this->plugin('ShopB', true);
        $loader = $this->load($this->hooks);
        $id = $this->store->append(1, self::EVENT, []);
        $this->next();
        unlink($this->dir . '/ShopB' . self::$set . '.php');
        self::assertTrue($loader->reload());

        self::assertTrue($this->next());
        self::assertSame('relayed', $this->outbox($id)['status']);
        self::assertSame(['ShopA', 'ShopB'], $this->ran);
    }

    public function testAPluginSwitchedOffForTheWorkspaceHoldsUpNothing(): void
    {
        $this->plugin('ShopB', true);
        $loader = $this->load($this->hooks);
        $activation = new CodePluginActivation($this->pdo);
        $loader->setWorkspaceActivation($activation);
        $id = $this->store->append(1, self::EVENT, []);
        $this->next();
        self::assertSame('pending', $this->outbox($id)['status']);
        $activation->setAccess('ShopB' . self::$set, CodePluginActivation::CHOOSE);
        $this->next();

        self::assertSame(['ShopB'], $this->ran);
        self::assertSame('relayed', $this->outbox($id)['status']);
    }

    public function testAPluginMarkedFailedIsStillOwedTheEvent(): void
    {
        $this->plugin('ShopA', false);
        $loader = $this->load($this->hooks);
        $loader->getLifecycle('Whity\\Plugins\\ShopA' . self::$set)?->quarantine('failed while loading');
        $id = $this->store->append(1, self::EVENT, []);
        $this->next();

        self::assertSame([], $this->ran);
        self::assertSame('pending', $this->outbox($id)['status']);
    }

    public function testItStopsAtTheLimitAndRunAgainKeepsWhatIsDone(): void
    {
        $this->plugin('ShopA', false);
        $this->plugin('ShopB', true);
        $this->load($this->hooks);
        $id = $this->store->append(1, self::EVENT, []);
        $this->pdo->exec('UPDATE event_outbox SET max_attempts = 3');
        while ($this->next()) {
        }
        self::assertSame(['ShopA', 'ShopB', 'ShopB', 'ShopB'], $this->ran);
        self::assertSame('dead', $this->outbox($id)['status']);

        $failed = new \Whity\Core\Events\FailedEvents($this->pdo);
        self::assertCount(1, $failed->list('2020-01-01 00:00:00', 10), 'the operator sees it');
        self::assertNotNull($failed->settle($id, true, '2020-01-01 00:00:00'));
        $this->next();
        self::assertSame(['ShopA', 'ShopB', 'ShopB', 'ShopB', 'ShopB'], $this->ran);
    }

    public function testAnOpenTransactionCostsOnlyTheListenerThatLeftIt(): void
    {
        $this->hooks->listen(self::EVENT, function (): void {
            $this->ran[] = 'careless';
            $this->pdo->beginTransaction();
            $this->pdo->exec("UPDATE tenants SET name = 'lost' WHERE id = 1");
        });
        $this->hooks->listen(self::EVENT, function (): void {
            $this->ran[] = 'careful';
            $this->pdo->exec("UPDATE tenants SET slug = 'kept' WHERE id = 1");
        });
        if ($this->pdo->inTransaction()) {
            self::markTestSkipped('The harness has a transaction of its own open.');
        }
        $id = $this->store->append(1, self::EVENT, []);
        $this->next();
        $this->next();

        self::assertSame(['careless', 'careful', 'careless'], $this->ran);
        self::assertSame('pending', $this->outbox($id)['status']);
        $tenant = $this->pdo->query('SELECT name, slug FROM tenants WHERE id = 1');
        self::assertNotFalse($tenant);
        self::assertSame(['Example Bakery', 'kept'], $tenant->fetch(PDO::FETCH_NUM));
    }

    /** The first worker's reservation runs out while its listener is still at work. */
    public function testTwoWorkersNeverRunOneListenerTwice(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('Only PostgreSQL has two workers.');
        }
        $id = $this->store->append(1, self::EVENT, []);
        $other = new DomainEventStore($this->secondConnection($this->pdo));
        $second = new EventRelay($other, $this->hooks, null, 0);
        $this->hooks->listen(self::EVENT, function () use ($id, $second): void {
            $this->ran[] = 'slow';
            if (count($this->ran) > 1) {
                return;
            }
            $this->pdo->exec("UPDATE event_outbox SET reserved_at = '2026-01-01 00:00:00'");
            self::assertSame(1, $second->reclaimExpired(300));
            self::assertTrue($second->relayNext(), 'the second worker takes it');
            self::assertSame(['pending', 1], [$this->outbox($id)['status'], (int) $this->outbox($id)['attempts']], 'and gives it back untried');
        });

        $this->next();
        self::assertSame(['slow'], $this->ran);
        self::assertSame('relayed', $this->outbox($id)['status']);
        $second->relayNext();
        self::assertSame(['slow'], $this->ran);
        self::assertTrue($other->hold($id), 'the lock is free again');
    }

    public function testTheUpdateRepeatsNothingThatWasTriedBefore(): void
    {
        $ids = [];
        foreach (['new' => ['pending', 0], 'tried' => ['pending', 2], 'cut off' => ['reserved', 1], 'done' => ['relayed', 1]] as $name => [$status, $attempts]) {
            $ids[] = $id = $this->store->append(1, self::EVENT, ['name' => $name]);
            $this->pdo->prepare('UPDATE event_outbox SET status = ?, attempts = ? WHERE event_id = ?')->execute([$status, $attempts, $id]);
        }
        require_once dirname(__DIR__, 3) . '/database/migrations/529_create_event_listener_runs.php';
        CreateEventListenerRuns::up(Database::withFactory(fn (): PDO => $this->pdo));
        $this->hooks->listen(self::EVENT, function (array $data): void {
            $this->ran[] = (string) $data['name'];
        });
        while ($this->next()) {
        }

        self::assertSame(['new'], $this->ran);
        self::assertSame(['relayed', 'dead', 'dead', 'relayed'], array_map(fn (string $id): string => (string) $this->outbox($id)['status'], $ids));
        self::assertNotEmpty($this->outbox($ids[2])['last_error'], 'so the operator sees it');
    }

    /** The next one that is due; the database's clock may be a moment behind ours. */
    private function next(): bool
    {
        $this->pdo->exec("UPDATE event_outbox SET available_at = '2026-01-01 00:00:00'");

        return $this->relay->relayNext();
    }

    /** @return array<string, mixed> */
    private function outbox(string $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM event_outbox WHERE event_id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);

        return $row;
    }

    private function runs(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM event_listener_runs');
        self::assertNotFalse($stmt);

        return (int) $stmt->fetchColumn();
    }

    private function load(HookManager $hooks): PluginLoader
    {
        $loader = new PluginLoader($this->dir, new Router(''), null, $hooks);
        $loader->load();

        return $loader;
    }

    private function plugin(string $class, bool $fails): void
    {
        $does = $fails ? 'true' : 'false';
        $name = $class . self::$set;
        file_put_contents("{$this->dir}/{$name}.php", <<<PHP
            <?php

            namespace Whity\\Plugins;

            class {$name} implements \\Whity\\Sdk\\PluginInterface
            {
                public function getName(): string { return '{$name}'; }
                public function getVersion(): string { return '1.0.0'; }
                public function getRoutes(): array { return []; }
                public function getPermissions(): array { return []; }
                public function getMigrations(): array { return []; }
                public function getHooks(): array { return ['stock.moved.async' => [\$this, 'heard']]; }
                public function heard(array \$data): array
                {
                    (\$GLOBALS['listener_test'])('{$class}', {$does});

                    return \$data;
                }
            }
            PHP);
    }
}
