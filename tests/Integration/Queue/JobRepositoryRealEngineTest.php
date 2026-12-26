<?php

declare(strict_types=1);

namespace Tests\Integration\Queue;

use PDO;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Tests\Support\TwoConnections;
use Whity\Core\Queue\JobRepository;
use Whity\Core\Queue\StoppedJobs;

/**
 * Real-engine tests for {@see JobRepository} (WC-queue): idempotent enqueue, the
 * atomic reserve/claim (ordering, due-time, once-only), retry-with-backoff,
 * dead-letter, and lease-expiry reclaim. Runs against the migration-built schema
 * (SQLite locally, Postgres in the postgres-integration CI job — where the
 * reserve additionally exercises FOR UPDATE SKIP LOCKED).
 */
final class JobRepositoryRealEngineTest extends TestCase
{
    use TwoConnections;

    private const TENANT_A = 1;
    private const TENANT_B = 2;

    private PDO $pdo;
    private JobRepository $repo;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'a', 'a'), (2, 'b', 'b')");
        $this->repo = new JobRepository($this->pdo);
    }

    public function testEnqueueThenReserveClaimsTheJobWithItsPayloadAndTenant(): void
    {
        $id = $this->repo->enqueue(self::TENANT_A, 'send.email', ['to' => 'x@y.z']);
        self::assertNotNull($id);

        $job = $this->repo->reserve();
        self::assertNotNull($job);
        self::assertSame($id, $job['id']);
        self::assertSame(self::TENANT_A, $job['tenant_id']);
        self::assertSame('send.email', $job['name']);
        self::assertSame(['to' => 'x@y.z'], $job['payload']);
        self::assertSame(1, $job['attempts']); // incremented on claim

        // A reserved job is not claimable again.
        self::assertNull($this->repo->reserve());
    }

    public function testEnqueueIsIdempotentPerTenantKey(): void
    {
        self::assertNotNull($this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'k1']));
        // Same (tenant, key) → deduped.
        self::assertNull($this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'k1']));
        // Same key, different tenant → allowed.
        self::assertNotNull($this->repo->enqueue(self::TENANT_B, 'x', [], ['idempotency_key' => 'k1']));
        // Keyless enqueues are never deduped.
        self::assertNotNull($this->repo->enqueue(self::TENANT_A, 'x', []));
        self::assertNotNull($this->repo->enqueue(self::TENANT_A, 'x', []));
    }

    /** WHIT-2033: a job longer than its lease was started by a second worker while the first was on it. */
    public function testAJobStaysWithItsWorkerForAsLongAsThatWorkerLives(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The lock is PostgreSQL\'s.');
        }
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'long', []);
        $connection = $this->secondConnection($this->pdo);
        $worker = new JobRepository($connection);
        self::assertSame($id, $worker->reserve()['id'] ?? null);
        self::assertTrue($worker->hold($id));
        self::assertSame([], $this->repo->stopAbandoned(300), 'just taken');
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2020-01-01 00:00:00'");

        self::assertSame([], $this->repo->stopAbandoned(300), 'its worker is still on it');
        self::assertFalse($this->repo->hold($id));
        self::assertNull($this->repo->reserve());

        // The worker is gone: the database lets go by itself.
        unset($worker, $connection);
        $until = microtime(true) + 5;
        while (($stopped = $this->repo->stopAbandoned(300)) === [] && microtime(true) < $until) {
            usleep(50000);
        }
        self::assertSame([['id' => $id, 'name' => 'long']], $stopped);
        self::assertNull($this->repo->reserve(), 'nobody runs it by itself');
        self::assertTrue($this->repo->hold($id));
        $this->repo->letGo($id);
    }

    /** The worker on the job is killed: the idle one never takes it by itself, and once when the operator says so. */
    public function testAKilledWorkersJobStopsAndRunsAgainOnlyWhenAsked(): void
    {
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'pgsql') {
            self::markTestSkipped('The lock is PostgreSQL\'s.');
        }
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'long', []);
        $connection = $this->secondConnection($this->pdo);
        $worker = new JobRepository($connection);
        self::assertSame($id, $worker->reserve()['id'] ?? null);
        self::assertTrue($worker->hold($id));
        $own = $connection->prepare('SELECT pg_backend_pid()');
        $own->execute();
        $pid = (int) $own->fetchColumn();
        $living = $this->pdo->prepare('SELECT COUNT(*) FROM pg_stat_activity WHERE pid = :pid');
        $this->pdo->exec("SELECT pg_terminate_backend({$pid})");
        $until = microtime(true) + 5;
        do {
            usleep(50000);
            $living->execute([':pid' => $pid]);
            $alive = (int) $living->fetchColumn();
        } while ($alive > 0 && microtime(true) < $until);
        self::assertSame(0, $alive);

        self::assertSame([], $this->repo->stopAbandoned(300), 'the reservation still stands');
        self::assertNull($this->repo->reserve(), 'so nobody gets it');

        $this->pdo->exec("UPDATE jobs SET reserved_at = '2020-01-01 00:00:00'");
        self::assertCount(1, $this->repo->stopAbandoned(300));
        self::assertSame([], $this->repo->stopAbandoned(300));
        self::assertNull($this->repo->reserve(), 'nor afterwards: the operator decides');
        self::assertTrue((new StoppedJobs($this->pdo, static fn (): bool => true))->runAgain((string) $id, 1));
        $again = $this->repo->reserve();
        self::assertNotNull($again);
        self::assertSame([$id, 2], [$again['id'], $again['attempts']]);
        self::assertTrue($this->repo->hold($id));
        self::assertNull($this->repo->reserve(), 'once');
        self::assertTrue($this->repo->markCompleted($id, [], 2));
        $this->repo->letGo($id);
    }

    /** Taking a job another worker is still on is no try: it must not end dead through that alone. */
    public function testAJobGivenBackKeepsItsTries(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'long', [], ['max_attempts' => 2]);
        for ($i = 0; $i < 5; $i++) {
            self::assertSame(1, $this->repo->reserve()['attempts'] ?? null);
            self::assertTrue($this->repo->giveBack($id, 1, 60));
            self::assertFalse($this->repo->giveBack($id, 1, 60), 'only while it is ours');
            self::assertNull($this->repo->reserve(), 'not before the minute is over');
            $this->pdo->exec("UPDATE jobs SET available_at = '2020-01-01 00:00:00'");
        }
        self::assertSame(['id' => $id, 'attempts' => 1], array_intersect_key((new JobRepository($this->pdo))->reserve() ?? [], ['id' => 1, 'attempts' => 1]));
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2020-01-01 00:00:00'");
        self::assertCount(1, $this->repo->stopAbandoned(300));
        self::assertSame('stopped', $this->repo->find(self::TENANT_A, $id)['status'] ?? null);
    }

    public function testAWorkerThatLostItsJobCannotFinishIt(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'long', [], ['retain_result' => true]);
        self::assertSame(1, $this->repo->reserve()['attempts'] ?? null);
        $this->pdo->exec("UPDATE jobs SET reserved_at = '2020-01-01 00:00:00'");
        self::assertCount(1, $this->repo->stopAbandoned(300));
        self::assertFalse($this->repo->markCompleted($id, [], 1), 'taken from it');
        self::assertTrue((new StoppedJobs($this->pdo, static fn (): bool => true))->runAgain((string) $id, 1));
        self::assertSame(2, $this->repo->reserve()['attempts'] ?? null);

        self::assertFalse($this->repo->markCompleted($id, [], 1));
        self::assertFalse($this->repo->retry($id, 5, 'late', 1));
        self::assertFalse($this->repo->deadLetter($id, 'late', 1));
        self::assertSame('reserved', $this->repo->find(self::TENANT_A, $id)['status'] ?? null);
        self::assertTrue($this->repo->markCompleted($id, ['ok' => true], 2));
        self::assertSame('completed', $this->repo->find(self::TENANT_A, $id)['status'] ?? null);
    }

    public function testAStoppedJobGivesItsKeyFreeOnlyWhenAskedAndOnlyWhenDead(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'k1']);
        $this->repo->enqueue(self::TENANT_B, 'x', [], ['idempotency_key' => 'k1']);
        self::assertFalse($this->repo->releaseStopped(self::TENANT_A, 'k1', 0), 'waiting');
        self::assertNotNull($this->repo->reserve());
        self::assertFalse($this->repo->releaseStopped(self::TENANT_A, 'k1', 0), 'running');

        $this->repo->deadLetter($id, 'gone');
        self::assertNull($this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'k1']), 'an hour\'s or a day\'s key stays taken');
        self::assertFalse($this->repo->releaseStopped(self::TENANT_A, 'k1', 900), 'too soon');
        $this->pdo->exec("UPDATE jobs SET updated_at = '2020-01-01 00:00:00' WHERE id = {$id}");
        self::assertTrue($this->repo->releaseStopped(self::TENANT_A, 'k1', 900));
        self::assertSame('dead', $this->repo->find(self::TENANT_A, $id)['status'] ?? null, 'the stopped job stays');
        self::assertNotNull($this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'k1']));
        self::assertNotNull($this->repo->findByIdempotencyKey(self::TENANT_B, 'k1'), 'the other workspace\'s is untouched');
    }

    public function testReserveReturnsNullWhenEmptyOrNotYetDue(): void
    {
        self::assertNull($this->repo->reserve(), 'empty queue');

        $this->repo->enqueue(self::TENANT_A, 'later', [], ['delay' => 3600]);
        self::assertNull($this->repo->reserve(), 'delayed job is not yet due');
    }

    public function testReserveClaimsEachJobExactlyOnceInEnqueueOrder(): void
    {
        $a = (int) $this->repo->enqueue(self::TENANT_A, 'first', []);
        $b = (int) $this->repo->enqueue(self::TENANT_A, 'second', []);

        self::assertSame($a, (int) ($this->repo->reserve()['id'] ?? 0));
        self::assertSame($b, (int) ($this->repo->reserve()['id'] ?? 0));
        self::assertNull($this->repo->reserve());
    }

    public function testLowerPriorityNumberIsClaimedFirst(): void
    {
        $low = (int) $this->repo->enqueue(self::TENANT_A, 'low', [], ['priority' => 10]);
        $high = (int) $this->repo->enqueue(self::TENANT_A, 'high', [], ['priority' => 0]);

        self::assertSame($high, (int) ($this->repo->reserve()['id'] ?? 0));
        self::assertSame($low, (int) ($this->repo->reserve()['id'] ?? 0));
    }

    public function testQueuesAreIsolated(): void
    {
        $this->repo->enqueue(self::TENANT_A, 'x', [], ['queue' => 'emails']);
        self::assertNull($this->repo->reserve('default'), 'a job on another queue is not claimed');
        self::assertNotNull($this->repo->reserve('emails'));
    }

    public function testMarkCompletedRemovesATransientJob(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', []);
        $this->repo->reserve();
        $this->repo->markCompleted($id);
        self::assertSame(0, $this->countJobs(), 'a fire-and-forget job leaves no row');
    }

    public function testMarkCompletedRetainsAResultJobAsCompleted(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', [], ['retain_result' => true]);
        $this->repo->reserve();
        $this->repo->markCompleted($id, ['answer' => 42]);

        $job = $this->repo->find(self::TENANT_A, $id);
        self::assertNotNull($job, 'a retained job is kept, not deleted');
        self::assertSame('completed', $job['status']);
        self::assertSame(100, $job['progress']);
        self::assertSame(['answer' => 42], $job['result']);
        self::assertNotNull($job['completed_at']);
        self::assertNull($this->repo->reserve(), 'a completed job is not re-claimable');
    }

    public function testFindIsTenantScopedAndDoesNotLeakAcrossTenants(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', ['a' => 1], ['retain_result' => true]);

        $own = $this->repo->find(self::TENANT_A, $id);
        self::assertNotNull($own);
        self::assertSame(['a' => 1], $own['payload']);

        self::assertNull($this->repo->find(self::TENANT_B, $id), "another tenant's job is invisible (no cross-tenant leak)");
        self::assertNull($this->repo->find(self::TENANT_A, 999999), 'a missing id is null');
    }

    public function testFindByIdempotencyKeyIsTenantScoped(): void
    {
        $this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'k-1', 'retain_result' => true]);

        $found = $this->repo->findByIdempotencyKey(self::TENANT_A, 'k-1');
        self::assertNotNull($found);

        self::assertNull($this->repo->findByIdempotencyKey(self::TENANT_B, 'k-1'), 'key lookup is tenant-scoped');
        self::assertNull($this->repo->findByIdempotencyKey(self::TENANT_A, 'nope'));
    }

    public function testListAndCountAreTenantScopedAndFilterAndPaginate(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->repo->enqueue(self::TENANT_A, 'x', ['i' => $i], ['queue' => 'emails']);
        }
        $this->repo->enqueue(self::TENANT_A, 'x', [], ['queue' => 'default']);
        $this->repo->enqueue(self::TENANT_B, 'x', []); // another tenant — must never appear

        self::assertSame(6, $this->repo->countForTenant(self::TENANT_A, null, null));
        self::assertSame(5, $this->repo->countForTenant(self::TENANT_A, 'emails', null));
        self::assertSame(6, $this->repo->countForTenant(self::TENANT_A, null, 'pending'));

        // Newest first (id DESC), page size 2.
        $page1 = $this->repo->listForTenant(self::TENANT_A, null, null, 2, 0);
        self::assertCount(2, $page1);
        self::assertGreaterThan($page1[1]['id'], $page1[0]['id'], 'ordered newest-first');

        $page2 = $this->repo->listForTenant(self::TENANT_A, null, null, 2, 2);
        self::assertCount(2, $page2);
        self::assertLessThan($page1[1]['id'], $page2[0]['id']);

        // Tenant B sees only its own.
        self::assertSame(1, $this->repo->countForTenant(self::TENANT_B, null, null));
    }

    public function testPruneCompletedRemovesOnlyOldCompletedJobs(): void
    {
        $old = (int) $this->repo->enqueue(self::TENANT_A, 'x', [], ['retain_result' => true]);
        $this->repo->reserve();
        $this->repo->markCompleted($old, []);
        // Age the completion well past the retention window.
        $this->pdo->prepare('UPDATE jobs SET completed_at = :old WHERE id = :id')
            ->execute([':old' => date('Y-m-d H:i:s', time() - 7200), ':id' => $old]);

        $fresh = (int) $this->repo->enqueue(self::TENANT_A, 'x', [], ['retain_result' => true]);
        $this->repo->reserve();
        $this->repo->markCompleted($fresh, []); // completed just now

        $pending = (int) $this->repo->enqueue(self::TENANT_A, 'x', []); // still pending

        self::assertSame(1, $this->repo->pruneCompleted(3600), 'only the old completed job is pruned');
        self::assertNull($this->repo->find(self::TENANT_A, $old), 'the aged completed job is gone');
        self::assertNotNull($this->repo->find(self::TENANT_A, $fresh), 'a recently completed job is kept');
        self::assertNotNull($this->repo->find(self::TENANT_A, $pending), 'a pending job is never pruned');
    }

    public function testRetryReschedulesPendingWithBackoffAndError(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', []);
        $this->repo->reserve();
        $this->repo->retry($id, 3600, 'boom');

        // Back to pending but delayed → not immediately claimable.
        self::assertNull($this->repo->reserve());
        $row = $this->row($id);
        self::assertSame('pending', $row['status']);
        self::assertSame('boom', $row['last_error']);
        self::assertNull($row['reserved_at']);
    }

    public function testDeadLetterMarksDeadAndUnclaimable(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', []);
        $this->repo->reserve();
        $this->repo->deadLetter($id, 'fatal');

        self::assertNull($this->repo->reserve());
        $row = $this->row($id);
        self::assertSame('dead', $row['status']);
        self::assertSame('fatal', $row['last_error']);
    }

    public function testAJobWhoseWorkerIsGoneStaysStoppedWithItsKey(): void
    {
        $id = (int) $this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'x-2026122522']);
        $this->repo->reserve(); // reserved now

        // A fresh lease is left alone.
        self::assertSame([], $this->repo->stopAbandoned(60));

        // Simulate a crashed worker: age the lease well past the window.
        $this->pdo->prepare('UPDATE jobs SET reserved_at = :old WHERE id = :id')
            ->execute([':old' => date('Y-m-d H:i:s', time() - 7200), ':id' => $id]);

        self::assertSame([['id' => $id, 'name' => 'x']], $this->repo->stopAbandoned(3600));
        self::assertNull($this->repo->reserve(), 'nothing runs it by itself');
        self::assertNull($this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'x-2026122522']), 'the scheduler asks again in the same hour');
        self::assertNotNull($this->repo->enqueue(self::TENANT_A, 'x', [], ['idempotency_key' => 'x-2026122523']), 'the next hour has its own');
    }

    private function countJobs(): int
    {
        $stmt = $this->pdo->query('SELECT COUNT(*) FROM jobs');

        return $stmt === false ? 0 : (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    private function row(int $id): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? [] : $row;
    }
}
