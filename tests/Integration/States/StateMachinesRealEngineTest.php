<?php

declare(strict_types=1);

namespace Tests\Integration\States;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\StateMachinesContract;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\States\HostStateMachines;
use Whity\Core\States\StateActor;
use Whity\Core\States\StateMachines;
use Whity\Core\States\StateSubject;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\States\Machine;
use Whity\Sdk\States\StateChange;
use Whity\Sdk\States\StateMachines as SdkStateMachines;
use Whity\Sdk\States\StateRejected;

/**
 * The state machine service on a real database (WHIT-1520, MK.10): the SDK's
 * promises, and what only the host has: guards, vetoes, events, the history
 * written with the state or not at all, one winner of two, and workspaces
 * apart from each other.
 */
final class StateMachinesRealEngineTest extends TestCase
{
    use StateMachinesContract;

    private PDO $pdo;
    private InventoryDb $db;
    private HookManager $hooks;
    private StateMachines $core;
    private ?int $workspace = 1;
    private bool $deliveryOn = true;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'Example Bakery', 'example-bakery'), (2, 'Other', 'other')");
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at) VALUES
             (11, 'Amro Saleh', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP),
             (12, 'Emad Nasser', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec('CREATE TABLE example_orders (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, state VARCHAR(80) NOT NULL)');
        $this->db = new InventoryDb($this->pdo);
        $this->hooks = new HookManager();
        $this->core = $this->service($this->db);
    }

    protected function statesWithOrder(string $state): SdkStateMachines
    {
        $this->pdo->prepare('INSERT INTO example_orders (id, tenant_id, state) VALUES (:id, 1, :state)')->execute([':id' => self::ORDER, ':state' => $state]);

        return new HostStateMachines($this->core, fn (): ?int => $this->workspace);
    }

    public function testTheRecordsOwnRuleRefusesWithItsOwnWords(): void
    {
        $states = $this->statesWithOrder('accepted');
        $this->core->register($this->subject($this->db, guard: 'Too late to cancel: it was accepted an hour ago.'));

        $e = $this->refused(StateRejected::GUARDED, static fn () => $states->take('order', self::ORDER, 'cancelled', self::STAFF));
        self::assertSame(['Too late to cancel: it was accepted an hour ago.', 409], [$e->getMessage(), $e->status]);
        self::assertSame('accepted', $states->state('order', self::ORDER));
    }

    public function testAListenerMayVetoAndHearsWhatHappened(): void
    {
        $states = $this->statesWithOrder('ready');
        /** @var \ArrayObject<int, array<mixed>> $heard */
        $heard = new \ArrayObject();
        /** @var \ArrayObject<string, bool> $order */
        $order = new \ArrayObject(['paid' => false]);
        $this->hooks->listen('order.transitioning', static function (array $data) use ($order): array {
            if (!$order['paid']) {
                throw HookVetoException::forEvent('order.transitioning', 'Not paid yet.');
            }

            return $data;
        });
        $this->hooks->listen('order.transitioned', static function (mixed $data) use ($heard): void {
            self::assertIsArray($data);
            $heard[] = $data;
        });

        $e = $this->refused(StateRejected::VETOED, static fn () => $states->take('order', self::ORDER, 'completed', self::STAFF));
        self::assertSame('Not paid yet.', $e->getMessage());
        self::assertCount(0, $heard);
        self::assertSame([], $states->history('order', self::ORDER));

        $order['paid'] = true;
        $change = $states->take('order', self::ORDER, 'completed', self::STAFF, 'Handed over');
        self::assertCount(1, $heard);
        self::assertEquals([
            'change_id' => $change->id, 'tenant_id' => 1, 'id' => self::ORDER, 'subject' => 'order', 'from' => 'ready', 'to' => 'completed',
            'reason' => 'Handed over', 'by' => StateChange::PERSON, 'acting_profile_id' => self::STAFF, 'agent_id' => null, 'platform_id' => 4, 'number' => 'O-7',
        ], $heard[0]);
        self::assertSame(4, (int) $this->scalar('SELECT platform_id FROM state_changes WHERE tenant_id = 1'));
    }

    public function testAListenerThatFailsAfterwardsDoesNotUndoTheStep(): void
    {
        $states = $this->statesWithOrder('ready');
        $this->hooks->listen('order.transitioned', static fn () => throw new \RuntimeException('printer is off'));

        self::assertSame('completed', $states->take('order', self::ORDER, 'completed', self::STAFF)->to);
        self::assertSame('completed', $states->state('order', self::ORDER));
    }

    public function testTheStateAndItsHistoryAreWrittenTogetherOrNotAtAll(): void
    {
        $states = $this->statesWithOrder('ready');
        $this->core->register($this->subject($this->db, failsAfterWriting: true));

        $this->refused(StateRejected::GUARDED, static fn () => $states->take('order', self::ORDER, 'completed', self::STAFF));
        self::assertSame('ready', $states->state('order', self::ORDER));
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM state_changes'));
    }

    public function testOfTwoPeopleTakingAStepAtOnceOneWins(): void
    {
        $states = $this->statesWithOrder('placed');
        $meanwhile = true;
        // Someone rejects it while the first person's step is on its way.
        $this->hooks->listen('order.transitioning', static function (array $data) use (&$meanwhile, $states): void {
            if ($meanwhile) {
                $meanwhile = false;
                $states->take('order', self::ORDER, 'rejected', self::STAFF, 'Closed today');
            }
        });

        $e = $this->refused(StateRejected::CONFLICT, static fn () => $states->take('order', self::ORDER, 'accepted', self::STAFF));
        self::assertSame(409, $e->status);
        self::assertSame('rejected', $states->state('order', self::ORDER));
        self::assertCount(1, $states->history('order', self::ORDER));
    }

    public function testTheRowIsHeldWhileAStepIsTaken(): void
    {
        if (!$this->db->isPostgres()) {
            self::markTestSkipped('The row lock is a Postgres behaviour; SQLite serialises writers by itself.');
        }
        $this->statesWithOrder('placed');
        $other = $this->secondConnection();
        $second = $this->service(new InventoryDb($other));

        $this->pdo->beginTransaction();
        $this->core->take(1, 'order', self::ORDER, 'accepted', StateActor::person(self::STAFF));
        $other->exec("SET lock_timeout = '300ms'");
        try {
            $second->take(1, 'order', self::ORDER, 'cancelled', StateActor::person(self::STAFF));
            self::fail('The second connection must wait for the first.');
        } catch (\PDOException $e) {
            self::assertStringContainsString('lock', strtolower($e->getMessage()));
        }
        $this->pdo->commit();

        self::assertSame('preparing', $second->take(1, 'order', self::ORDER, 'preparing', StateActor::person(self::STAFF))->to);
        $this->refused(StateRejected::NO_SUCH_STEP, static fn () => $second->take(1, 'order', self::ORDER, 'accepted', StateActor::person(self::STAFF)));
    }

    public function testAnotherWorkspaceCantReadOrChangeIt(): void
    {
        $states = $this->statesWithOrder('placed');
        $states->take('order', self::ORDER, 'accepted', self::STAFF);

        $this->workspace = 2;
        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->state('order', self::ORDER));
        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->available('order', self::ORDER, self::STAFF));
        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->take('order', self::ORDER, 'preparing', self::STAFF));
        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->history('order', self::ORDER));

        $this->workspace = null;
        $this->refused(StateRejected::NO_WORKSPACE, static fn () => $states->state('order', self::ORDER));
        $this->workspace = 1;
        self::assertSame('accepted', $states->state('order', self::ORDER));
    }

    public function testTurningThePluginOffLeavesTheRecordItsWayOut(): void
    {
        $states = $this->statesWithOrder('ready');
        $states->take('order', self::ORDER, 'delivery.assigned', self::COURIER);
        $states->take('order', self::ORDER, 'delivery.on_the_way', self::COURIER);
        $this->deliveryOn = false;

        self::assertNull($states->machine('order')->state('delivery.on_the_way'));
        $this->refused(StateRejected::NO_SUCH_STEP, static fn () => $states->take('order', self::ORDER, 'delivery.assigned', self::COURIER));
        $change = $states->take('order', self::ORDER, 'completed', self::STAFF);
        self::assertSame(['delivery.on_the_way', 'completed'], [$change->from, $change->to]);
    }

    public function testACustomerTakesOnlyTheirOwnSteps(): void
    {
        $this->statesWithOrder('accepted');

        $this->refused(StateRejected::FORBIDDEN, fn () => $this->core->take(1, 'order', self::ORDER, 'preparing', StateActor::customer(12)));
        $change = $this->core->take(1, 'order', self::ORDER, 'cancelled', StateActor::customer(null));
        self::assertSame([StateChange::CUSTOMER, null], [$change->by, $change->profileId]);
    }

    public function testWhatHappenedNeverChangesExceptToForgetAPerson(): void
    {
        $states = $this->statesWithOrder('ready');
        $states->take('order', self::ORDER, 'completed', self::STAFF, 'Handed over');

        foreach (["UPDATE state_changes SET reason = 'x' WHERE tenant_id = 1", 'DELETE FROM state_changes WHERE tenant_id = 1'] as $sql) {
            try {
                $this->pdo->exec($sql);
                self::fail("Should be refused: {$sql}");
            } catch (\PDOException $e) {
                self::assertStringContainsString('never changes', $e->getMessage());
            }
        }
        $this->pdo->exec('UPDATE state_changes SET profile_id = NULL WHERE tenant_id = 1');
        self::assertNull($states->history('order', self::ORDER)[0]->profileId);

        $this->pdo->exec('DELETE FROM tenants WHERE id = 1');
        $this->pdo->exec('DELETE FROM state_changes WHERE tenant_id = 1');
        self::assertSame(0, (int) $this->scalar('SELECT COUNT(*) FROM state_changes'), 'and goes with its workspace');
    }

    private function service(InventoryDb $db): StateMachines
    {
        $service = new StateMachines(
            $db,
            static fn (int $profileId, string $permission, int $tenantId): bool => ($profileId === self::STAFF && $permission === 'orders:write')
                || ($profileId === self::COURIER && $permission === 'delivery:drive'),
            $this->hooks,
            fn (int $tenantId): array => $this->deliveryOn ? [['plugin' => 'delivery', 'permissions' => ['delivery:drive'], 'subjects' => ['order' => self::delivery()]]] : [],
        );
        $service->register($this->subject($db));

        return $service;
    }

    private function subject(InventoryDb $db, ?string $guard = null, bool $failsAfterWriting = false): StateSubject
    {
        return new class ($db, $guard, $failsAfterWriting) implements StateSubject {
            public function __construct(private InventoryDb $db, private ?string $guard, private bool $failsAfterWriting)
            {
            }

            public function machine(): Machine
            {
                return StateMachinesRealEngineTest::orderMachine();
            }

            public function state(int $tenantId, int $id, bool $lock = false): ?string
            {
                $row = $this->db->one(
                    'SELECT state FROM example_orders WHERE tenant_id = :tenant_id AND id = :id' . ($lock && $this->db->isPostgres() ? ' FOR UPDATE' : ''),
                    [':tenant_id' => $tenantId, ':id' => $id]
                );

                return $row === null ? null : (string) $row['state'];
            }

            public function guard(int $tenantId, int $id, string $from, string $to, StateActor $actor): ?string
            {
                return $this->guard;
            }

            public function write(int $tenantId, int $id, string $from, string $to, StateActor $actor): void
            {
                $this->db->run('UPDATE example_orders SET state = :state WHERE tenant_id = :tenant_id AND id = :id', [':state' => $to, ':tenant_id' => $tenantId, ':id' => $id]);
                if ($this->failsAfterWriting) {
                    throw new StateRejected('Nothing left in stock.', 409, StateRejected::GUARDED);
                }
            }

            public function facts(int $tenantId, int $id): array
            {
                return ['platform_id' => 4, 'number' => 'O-' . $id];
            }
        };
    }

    private function scalar(string $sql): mixed
    {
        $stmt = $this->pdo->query($sql);
        self::assertNotFalse($stmt);

        return $stmt->fetchColumn();
    }

    private function secondConnection(): PDO
    {
        $base = (string) ($_ENV['PHPUNIT_PG_DSN'] ?? getenv('PHPUNIT_PG_DSN'));
        $dsn = preg_replace('/dbname=[^;]+/', 'dbname=' . $this->scalar('SELECT current_database()'), $base) ?? $base;
        $other = new PDO(
            $dsn,
            (string) ($_ENV['PHPUNIT_PG_USER'] ?? getenv('PHPUNIT_PG_USER') ?: 'whity'),
            (string) ($_ENV['PHPUNIT_PG_PASSWORD'] ?? getenv('PHPUNIT_PG_PASSWORD') ?: 'whity_dev'),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $other->exec('SET search_path TO "' . $this->scalar('SELECT current_schema()') . '", public');

        return $other;
    }
}
