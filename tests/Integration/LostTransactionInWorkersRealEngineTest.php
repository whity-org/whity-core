<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Cli\Commands\EventRelayCommand;
use Whity\Cli\Commands\QueueWorkCommand;
use Whity\Cli\Commands\ScheduleRunCommand;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Events\EventRelay;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Queue\QueueService;
use Whity\Core\Scheduler\ScheduledJobRepository;
use Whity\Core\Store\ArraySharedStore;
use Whity\Core\Tenant\TenantContext;
use Whity\Database\ConnectionException;
use Whity\Database\Database;
use Whity\Sdk\JobInterface;

/**
 * A job that loses its connection inside a transaction, and goes on as if nothing
 * were wrong, saves nothing. The next one in the same worker is not held up by it
 * (WHIT-2088). On Postgres the connection is really cut.
 */
final class LostTransactionInWorkersRealEngineTest extends TestCase
{
    /** The workers' own tables, on a connection that stays. */
    private PDO $pdo;
    private Database $db;
    /** @var list<string> what the rows say, in order */
    private array $told = [];
    /** @var \Closure(): void */
    private \Closure $cut;
    /** @var \Closure(): list<string> */
    private \Closure $rows;
    private ?string $file = null;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'a', 'a')");
        $dsn = $_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN') ?: null;
        is_string($dsn) ? $this->onPostgres($dsn) : $this->onSqlite();
        // Checked before every statement, so a new connection is there at once.
        $this->db->setPingIntervalSeconds(0);
    }

    protected function tearDown(): void
    {
        $this->db->disconnect();
        if ($this->file !== null) {
            @unlink($this->file);
        }
        TenantContext::reset();
    }

    public function testTheQueueWorker(): void
    {
        $repo = new JobRepository($this->pdo);
        $registry = new JobRegistry();
        $registry->register('work', new class (fn (string $name) => $this->work($name)) implements JobInterface {
            public function __construct(private readonly \Closure $work)
            {
            }

            public function handle(array $payload): array
            {
                ($this->work)((string) $payload['name']);

                return [];
            }
        });
        $repo->enqueue(1, 'work', ['name' => 'first']);
        $repo->enqueue(1, 'work', ['name' => 'second']);
        $command = new QueueWorkCommand(new JobRunner($repo, $registry), $repo, null, static function (int $seconds): void {});
        $command->resetAfterEach($this->db);

        self::assertSame(0, $command->execute(['--once', '--memory=0']));
        $this->assertOnlyTheSecondSaved();
    }

    public function testTheScheduler(): void
    {
        $jobs = new JobRepository($this->pdo);
        $command = null;
        $command = new ScheduleRunCommand(
            new ScheduledJobRepository($this->pdo),
            new QueueService($jobs),
            new ArraySharedStore(),
            $jobs,
            null,
            // Between two ticks: the next one's work.
            function () use (&$command): void {
                $this->work('second');
                $command?->recycleAfterConnectionAge(0);
            },
            null,
            fn () => $this->work('first')
        );
        $command->resetAfterEach($this->db);

        self::assertSame(0, $command->execute([]));
        $this->assertOnlyTheSecondSaved();
    }

    public function testTheRelay(): void
    {
        $store = new DomainEventStore($this->pdo);
        $hooks = new HookManager();
        $hooks->listen('work.async', function (array $data): void {
            $this->work((string) $data['name']);
        });
        $store->append(1, 'work.async', ['name' => 'first']);
        $store->append(1, 'work.async', ['name' => 'second']);
        $command = new EventRelayCommand(new EventRelay($store, $hooks), null, static function (int $seconds): void {});
        $command->resetAfterEach($this->db);

        ob_start();
        try {
            self::assertSame(0, $command->execute(['--once']));
        } finally {
            ob_end_clean();
        }
        $this->assertOnlyTheSecondSaved();
    }

    /** Whichever comes first is cut inside its transaction, and carries on regardless. */
    private function work(string $name): void
    {
        if ($this->told !== []) {
            $this->db->exec("INSERT INTO lost_transaction_test (a) VALUES ('saved')");
            $this->told[] = 'saved';

            return;
        }
        $this->told[] = $name . ' cut';
        $this->db->getPdo()->beginTransaction();
        $this->db->exec("INSERT INTO lost_transaction_test (a) VALUES ('in the transaction')");
        ($this->cut)();
        for ($i = 0; $i < 3; $i++) {
            try {
                $this->db->exec("INSERT INTO lost_transaction_test (a) VALUES ('alone')");
                $this->told[] = 'went through';
            } catch (PDOException|ConnectionException) {
                // It goes on, as a careless caller would.
            }
        }
    }

    private function assertOnlyTheSecondSaved(): void
    {
        self::assertCount(2, $this->told, implode(', ', $this->told));
        self::assertSame('saved', $this->told[1]);
        self::assertSame(['saved'], ($this->rows)());
    }

    private function onPostgres(string $dsn): void
    {
        $user = (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER'));
        $password = (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD'));
        $open = static fn (): PDO => new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $other = $open();
        $other->exec('DROP TABLE IF EXISTS lost_transaction_test');
        $other->exec('CREATE TABLE lost_transaction_test (a TEXT)');
        $this->db = Database::withFactory($open);
        $this->cut = function () use ($other): void {
            $pid = (int) $this->db->query('SELECT pg_backend_pid()')->fetchColumn();
            $other->exec("SELECT pg_terminate_backend({$pid})");
            $until = microtime(true) + 5;
            do {
                usleep(20_000);
                $still = $other->query("SELECT COUNT(*) FROM pg_stat_activity WHERE pid = {$pid}");
            } while ($still !== false && (int) $still->fetchColumn() > 0 && microtime(true) < $until);
        };
        $this->rows = static fn (): array => self::read($other);
    }

    /** SQLite has no connection to cut: one that says so in Postgres's words, once, and rolls back. */
    private function onSqlite(): void
    {
        $file = $this->file = (string) tempnam(sys_get_temp_dir(), 'lost');
        $open = static fn (): LosablePdo => new LosablePdo('sqlite:' . $file, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $open()->exec('CREATE TABLE lost_transaction_test (a TEXT)');
        $this->db = Database::withFactory($open);
        $this->cut = function (): void {
            $pdo = $this->db->getPdo();
            self::assertInstanceOf(LosablePdo::class, $pdo);
            $pdo->rollBack();
            $pdo->lost = true;
        };
        $this->rows = static fn (): array => self::read($open());
    }

    /** @return list<string> */
    private static function read(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT a FROM lost_transaction_test');

        return $stmt === false ? [] : array_values(array_map(strval(...), $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }
}

/** As a Postgres connection that is gone: every statement fails, and it says it is in a transaction. */
final class LosablePdo extends PDO
{
    public bool $lost = false;

    public function exec(string $statement): int|false
    {
        return $this->lost ? throw new PDOException('SQLSTATE[HY000]: General error: 7 no connection to the server') : parent::exec($statement);
    }

    public function inTransaction(): bool
    {
        return $this->lost || parent::inTransaction();
    }

    public function rollBack(): bool
    {
        return $this->lost ? throw new PDOException('There is no active transaction') : parent::rollBack();
    }
}
