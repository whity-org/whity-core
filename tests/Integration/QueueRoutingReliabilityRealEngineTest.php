<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Events\DomainEventStore;
use Whity\Core\Queue\JobRegistry;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\JobRunner;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\JobInterface;

/**
 * Reliability regressions for queue/outbox poison-pill reclaim, aborted
 * transaction recovery, PostgreSQL SAVEPOINT dedup in routing recipients,
 * and staging backup script pipefail (#2534, #2571, #2574, #2575).
 */
final class QueueRoutingReliabilityRealEngineTest extends TestCase
{
    private PDO $pdo;

    protected function setUp(): void
    {
        TenantContext::reset();
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'T1', 't1')");
    }

    public function testJobReclaimExpiredDeadLettersExhaustedPoisonPills(): void
    {
        $repo = new JobRepository($this->pdo);
        $exhaustedId = $repo->enqueue(1, 'demo.crash', ['x' => 1], ['max_attempts' => 2]);
        $retriableId = $repo->enqueue(1, 'demo.crash', ['x' => 2], ['max_attempts' => 3]);
        self::assertNotNull($exhaustedId);
        self::assertNotNull($retriableId);

        // Simulate both jobs reserved in the past; one already at max_attempts (2/2), one at 1/3.
        $expiredAt = date('Y-m-d H:i:s', time() - 600);
        $this->pdo->prepare("UPDATE jobs SET status = 'reserved', attempts = 2, reserved_at = :at WHERE id = :id")
            ->execute([':at' => $expiredAt, ':id' => $exhaustedId]);
        $this->pdo->prepare("UPDATE jobs SET status = 'reserved', attempts = 1, reserved_at = :at WHERE id = :id")
            ->execute([':at' => $expiredAt, ':id' => $retriableId]);

        $count = $repo->reclaimExpired(300);
        self::assertSame(2, $count);

        $stmt = $this->pdo->prepare('SELECT status FROM jobs WHERE id = :id');
        $stmt->execute([':id' => $exhaustedId]);
        // Exhausted poison-pill job must be dead-lettered, not re-queued (#2574).
        self::assertSame('dead', $stmt->fetchColumn());

        $stmt->execute([':id' => $retriableId]);
        // Under-limit job returns to pending.
        self::assertSame('pending', $stmt->fetchColumn());
    }

    public function testDomainEventStoreReclaimExpiredDeadLettersExhaustedPoisonPills(): void
    {
        $store = new DomainEventStore($this->pdo);
        $exhaustedEventId = $store->append(1, 'demo.event', ['k' => 1]);
        $retriableEventId = $store->append(1, 'demo.event', ['k' => 2]);

        $expiredAt = date('Y-m-d H:i:s', time() - 600);
        $this->pdo->prepare(
            "UPDATE event_outbox SET status = 'reserved', attempts = max_attempts, reserved_at = :at WHERE event_id = :id"
        )->execute([':at' => $expiredAt, ':id' => $exhaustedEventId]);
        $this->pdo->prepare(
            "UPDATE event_outbox SET status = 'reserved', attempts = 1, max_attempts = 5, reserved_at = :at WHERE event_id = :id"
        )->execute([':at' => $expiredAt, ':id' => $retriableEventId]);

        $count = $store->reclaimExpired(300);
        self::assertSame(2, $count);

        $stmt = $this->pdo->prepare('SELECT status FROM event_outbox WHERE event_id = :id');
        $stmt->execute([':id' => $exhaustedEventId]);
        self::assertSame('dead', $stmt->fetchColumn());

        $stmt->execute([':id' => $retriableEventId]);
        self::assertSame('pending', $stmt->fetchColumn());
    }

    public function testJobRunnerRecoversFromHandlerAbortedTransaction(): void
    {
        $repo = new JobRepository($this->pdo);
        $registry = new JobRegistry();
        $pdo = $this->pdo;

        $registry->register('demo.abort_tx', new class ($pdo) implements JobInterface {
            public function __construct(private readonly PDO $pdo)
            {
            }

            public function handle(array $payload): array
            {
                $this->pdo->beginTransaction();
                // Trigger a real SQL error inside the transaction (leaves PG in 25P02 aborted state).
                $this->pdo->exec('SELECT * FROM definitely_nonexistent_table_xyz');

                return [];
            }
        });

        $id = $repo->enqueue(1, 'demo.abort_tx', [], ['max_attempts' => 2]);
        self::assertNotNull($id);
        $runner = new JobRunner($repo, $registry);

        // Must not crash the worker with 25P02; must roll back and record retry (#2575).
        self::assertTrue($runner->processNext('default'));
        self::assertFalse($this->pdo->inTransaction());

        $stmt = $this->pdo->prepare('SELECT status, last_error FROM jobs WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertSame('pending', $row['status']);
        self::assertNotEmpty($row['last_error']);
    }

    public function testRouteRecipientCreateInsideTransactionDoesNotAbortPostgresTransaction(): void
    {
        $this->pdo->exec(
            "INSERT INTO profiles (id, display_name, password_hash, two_factor_enabled, two_factor_backup_codes_version, token_epoch, created_at, updated_at)
             VALUES (11, 'Alice', 'x', false, 0, 0, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO document_routes (id, tenant_id, document_id, title, created_by, created_at)
             VALUES (1, 1, NULL, 'R1', 11, CURRENT_TIMESTAMP)"
        );
        $this->pdo->exec(
            "INSERT INTO document_route_steps (id, tenant_id, route_id, position, rule_kind, rule_config)
             VALUES (1, 1, 1, 1, 'explicit', '{}')"
        );
        $this->pdo->exec(
            "INSERT INTO document_route_events (id, tenant_id, route_id, step_id, actor_profile_id, action, occurred_at)
             VALUES (1, 1, 1, 1, 11, 'issued', CURRENT_TIMESTAMP)"
        );

        $repo = new RouteRecipientRepository($this->pdo);

        $this->pdo->beginTransaction();
        try {
            $first = $repo->create(1, [
                'document_id' => null,
                'route_id' => 1,
                'step_id' => 1,
                'profile_id' => 11,
                'created_by_event_id' => 1,
            ]);
            self::assertNotNull($first);

            // Second call returns null without aborting the surrounding transaction (#2534).
            $second = $repo->create(1, [
                'document_id' => null,
                'route_id' => 1,
                'step_id' => 1,
                'profile_id' => 11,
                'created_by_event_id' => 1,
            ]);
            self::assertNull($second);

            // Subsequent query in the same transaction must succeed (no 25P02).
            $stmt = $this->pdo->query('SELECT COUNT(*) FROM document_route_recipients WHERE tenant_id = 1');
            self::assertNotFalse($stmt);
            self::assertSame(1, (int) $stmt->fetchColumn());
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function testStagingBackupScriptEnablesPipefailAndVerifiesDumpFooter(): void
    {
        $ps1 = file_get_contents(dirname(__DIR__, 2) . '/ops/backup-staging-db.ps1');
        self::assertIsString($ps1);
        self::assertStringContainsString('bash -o pipefail -c', $ps1);
        self::assertStringContainsString('PostgreSQL database dump complete', $ps1);
    }
}
