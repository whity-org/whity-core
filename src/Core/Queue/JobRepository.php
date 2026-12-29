<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

use PDO;

/**
 * Data-access layer for the durable `jobs` queue (WC-queue). All SQL touching
 * `jobs` lives here so the queue service/runner never issue raw queries
 * (project convention).
 *
 * The reserve (claim) is the load-bearing operation: an atomic
 * `UPDATE … WHERE id = (SELECT … LIMIT 1 [FOR UPDATE SKIP LOCKED]) RETURNING`,
 * which on Postgres lets N competing workers each grab a DIFFERENT runnable job
 * with no blocking and no double-claim. `FOR UPDATE SKIP LOCKED` is appended
 * only on the `pgsql` driver — SQLite (the local test engine) serialises all
 * writes, so a plain single-statement claim is already race-free there.
 *
 * TENANT SCOPING: `jobs` is tenant-owned, but the QUEUE mechanics run as system
 * infra ACROSS tenants (a worker processes every tenant's jobs). Those queries
 * carry no `tenant_id` predicate and are annotated `@tenant-guard-ignore`; the
 * job's origin tenant is restored into TenantContext by {@see JobRunner} before
 * the handler's own (tenant-scoped) queries run. Enqueue stamps the tenant_id
 * from the trusted caller.
 */
final class JobRepository
{
    /** First half of the lock a worker holds on the job it runs; the second is the job's id. */
    private const HOLD = 0x57484A42; // 'WHJB'
    private const HOLD_IDS = 2147483647;
    /** Seconds before a job that was cut off runs again: after its first try, its second, and later ones. */
    private const PAUSES = [60, 300, 1800];

    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    /**
     * A tenant's jobs whose name begins with $prefix, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function listByNamePrefix(int $tenantId, string $prefix, int $limit): array
    {
        // Escaped: a plugin slug can hold `_`, which LIKE would read as any character.
        $pattern = addcslashes($prefix, '\\%_') . '%';
        $stmt = $this->pdo->prepare(
            "SELECT * FROM jobs WHERE tenant_id = :tenant_id AND name LIKE :pattern ESCAPE '\\' ORDER BY id DESC LIMIT " . max(1, $limit)
        );
        $stmt->execute([':tenant_id' => $tenantId, ':pattern' => $pattern]);
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $row): array => self::mapJob($row), $rows);
    }

    /**
     * Enqueue a job for a tenant. Returns the new id, or null when a live job
     * with the same (tenant, idempotency_key) already exists (deduped).
     *
     * @param array<string, mixed> $payload
     * @param array{queue?: string, priority?: int, max_attempts?: int, delay?: int, idempotency_key?: string|null, retain_result?: bool} $opts
     */
    public function enqueue(int $tenantId, string $name, array $payload, array $opts = []): ?int
    {
        // WHIT-991: no jobs from a proposal preview.
        \Whity\Core\Sandbox\SideEffectGuard::assertAllowed('Queueing a job');
        $queue = (string) ($opts['queue'] ?? 'default');
        $priority = (int) ($opts['priority'] ?? 0);
        $maxAttempts = max(1, (int) ($opts['max_attempts'] ?? 3));
        $delaySeconds = max(0, (int) ($opts['delay'] ?? 0));
        $idempotencyKey = isset($opts['idempotency_key']) && (string) $opts['idempotency_key'] !== ''
            ? (string) $opts['idempotency_key']
            : null;
        $availableAt = date('Y-m-d H:i:s', time() + $delaySeconds);
        // Retain-on-complete opt-in (API-submitted, pollable jobs). Injected as a
        // SQL boolean LITERAL (not a bound param) so it types correctly on both
        // Postgres (native boolean) and the SQLite test engine — it is a trusted
        // derived flag, never user text.
        $retainResult = !empty($opts['retain_result']) ? 'TRUE' : 'FALSE';

        // A NULL idempotency_key is excluded by the partial unique index, so the
        // ON CONFLICT clause is a no-op for keyless jobs and this one statement
        // serves both the deduped and the plain-insert paths.
        $stmt = $this->pdo->prepare(
            "INSERT INTO jobs (tenant_id, queue, name, payload, idempotency_key, status, priority, attempts, max_attempts, retain_result, available_at, created_at, updated_at)
             VALUES (:tenant_id, :queue, :name, :payload, :idempotency_key, 'pending', :priority, 0, :max_attempts, {$retainResult}, :available_at, NOW(), NOW())
             ON CONFLICT (tenant_id, idempotency_key) WHERE idempotency_key IS NOT NULL DO NOTHING
             RETURNING id"
        );
        $stmt->execute([
            ':tenant_id'       => $tenantId,
            ':queue'           => $queue,
            ':name'            => $name,
            ':payload'         => self::encode($payload),
            ':idempotency_key' => $idempotencyKey,
            ':priority'        => $priority,
            ':max_attempts'    => $maxAttempts,
            ':available_at'    => $availableAt,
        ]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : (int) $row['id'];
    }

    /**
     * Atomically claim the next runnable job on a queue, or null when none is
     * due. `attempts` is incremented on claim, and tells one worker's turn
     * from the next ({@see stillMine()}). The returned array carries the decoded
     * payload + attempt counters the runner needs.
     *
     * @return array<string, mixed>|null
     */
    public function reserve(string $queue = 'default'): ?array
    {
        // Two complete literals (rather than concatenating the lock clause into
        // one) so each carries the tenant-guard annotation adjacently: on
        // Postgres FOR UPDATE SKIP LOCKED gives contention-free parallel claims;
        // SQLite has no such clause but serialises writes, so the plain form is
        // already race-free there.
        // A workspace that is closing: its rows wait, untouched (WHIT-1368).
        $open = \Whity\Core\Tenant\WorkspaceLifecycle::openForJob('jobs');
        if ($this->driver() === 'pgsql') {
            // @tenant-guard-ignore: the queue worker claims the next runnable job ACROSS all
            // tenants (system infra); the job's origin tenant is restored per-handler via
            // TenantContext before user code runs.
            $sql = "UPDATE jobs
                        SET status = 'reserved', reserved_at = NOW(), attempts = attempts + 1, updated_at = NOW()
                      WHERE id = (
                          SELECT id FROM jobs
                           WHERE status = 'pending' AND queue = :queue AND available_at <= NOW()
                             AND {$open}
                           ORDER BY priority ASC, available_at ASC, id ASC
                           LIMIT 1 FOR UPDATE SKIP LOCKED
                      )
                      RETURNING id, tenant_id, queue, name, payload, attempts, max_attempts";
        } else {
            // @tenant-guard-ignore: the queue worker claims the next runnable job ACROSS all
            // tenants (system infra; single-writer SQLite); the job's origin tenant is
            // restored per-handler via TenantContext before user code runs.
            $sql = "UPDATE jobs
                        SET status = 'reserved', reserved_at = NOW(), attempts = attempts + 1, updated_at = NOW()
                      WHERE id = (
                          SELECT id FROM jobs
                           WHERE status = 'pending' AND queue = :queue AND available_at <= NOW()
                             AND {$open}
                           ORDER BY priority ASC, available_at ASC, id ASC
                           LIMIT 1
                      )
                      RETURNING id, tenant_id, queue, name, payload, attempts, max_attempts";
        }

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([':queue' => $queue]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::normalizeRow($row);
    }

    /**
     * Complete a job. A job that opted into result retention (`retain_result`,
     * set by the submission API) is KEPT as status 'completed' with its result +
     * progress 100 so a caller can poll it; a transient fire-and-forget job is
     * DELETED — the queue leaves no row for it (audit/history live elsewhere).
     * The two guarded statements are mutually exclusive (a row matches exactly
     * one branch by its `retain_result` flag), so the caller need not know it.
     *
     * @param array<string, mixed> $result The handler's return value (stored for retained jobs).
     */
    public function markCompleted(int $id, array $result = [], ?int $attempt = null): bool
    {
        // @tenant-guard-ignore: worker completes a retained job by id (system infra; cross-tenant queue).
        $retain = $this->pdo->prepare(
            "UPDATE jobs
                SET status = 'completed', progress = 100, result = :result, completed_at = NOW(), reserved_at = NULL, updated_at = NOW()
              WHERE id = :id AND retain_result = TRUE" . self::stillMine($attempt)
        );
        $retain->execute([':result' => self::encode($result), ':id' => $id]);

        // @tenant-guard-ignore: worker removes a transient completed job by id (system infra; cross-tenant queue).
        $discard = $this->pdo->prepare('DELETE FROM jobs WHERE id = :id AND retain_result = FALSE' . self::stillMine($attempt));
        $discard->execute([':id' => $id]);

        return $retain->rowCount() + $discard->rowCount() > 0;
    }

    /**
     * Read one job scoped to a tenant (the status API). Returns null for a
     * missing id OR another tenant's job — never leaking cross-tenant existence.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $tenantId, int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs WHERE id = :id AND tenant_id = :tenant_id');
        $stmt->execute([':id' => $id, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::mapJob($row);
    }

    /**
     * Find a tenant's job by its idempotency key (the submit API's dedupe
     * response), or null if none. Tenant-scoped, so it cannot surface another
     * tenant's job even on a key collision across tenants.
     *
     * @return array<string, mixed>|null
     */
    public function findByIdempotencyKey(int $tenantId, string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM jobs WHERE tenant_id = :tenant_id AND idempotency_key = :key');
        $stmt->execute([':tenant_id' => $tenantId, ':key' => $key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row === false ? null : self::mapJob($row);
    }

    /**
     * List a tenant's jobs, newest first, optionally filtered by queue/status,
     * with limit/offset for pagination.
     *
     * @return list<array<string, mixed>>
     */
    public function listForTenant(int $tenantId, ?string $queue, ?string $status, int $limit, int $offset): array
    {
        [$filterSql, $params] = self::tenantFilter($tenantId, $queue, $status);
        // tenant_id lives in the SQL LITERAL (not a builder var) so the static
        // ci-tenant-predicate-guard scanner can see the tenant scope; optional
        // filters are appended after it.
        $stmt = $this->pdo->prepare(
            'SELECT * FROM jobs WHERE tenant_id = :tenant_id' . $filterSql . ' ORDER BY id DESC LIMIT :limit OFFSET :offset'
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', max(0, $limit), PDO::PARAM_INT);
        $stmt->bindValue(':offset', max(0, $offset), PDO::PARAM_INT);
        $stmt->execute();
        /** @var list<array<string, mixed>> $rows */
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        return array_map(static fn (array $r): array => self::mapJob($r), $rows);
    }

    /**
     * Count a tenant's jobs matching the same optional filters (pagination total).
     */
    public function countForTenant(int $tenantId, ?string $queue, ?string $status): int
    {
        [$filterSql, $params] = self::tenantFilter($tenantId, $queue, $status);
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM jobs WHERE tenant_id = :tenant_id' . $filterSql);
        $stmt->execute($params);
        $count = $stmt->fetchColumn();

        return $count === false ? 0 : (int) $count;
    }

    /**
     * Delete completed jobs whose `completed_at` is older than `$olderThanSeconds`
     * — retention GC the scheduler runs so retained jobs do not accumulate
     * forever. Returns how many were pruned.
     */
    public function pruneCompleted(int $olderThanSeconds): int
    {
        $cutoff = date('Y-m-d H:i:s', time() - max(0, $olderThanSeconds));
        // @tenant-guard-ignore: retention GC prunes terminal completed jobs across all tenants (system infra).
        $stmt = $this->pdo->prepare(
            "DELETE FROM jobs WHERE status = 'completed' AND completed_at IS NOT NULL AND completed_at <= :cutoff"
        );
        $stmt->execute([':cutoff' => $cutoff]);

        return $stmt->rowCount();
    }

    /**
     * Build the OPTIONAL filter SQL — appended AFTER the caller's literal
     * `WHERE tenant_id = :tenant_id` — plus the bound params for list/count. The
     * tenant_id predicate itself stays in the caller's SQL literal so the static
     * tenant-guard scanner (scripts/ci-tenant-predicate-guard.php) can see the
     * tenant scope; keeping it here in a builder array hid it from the scanner.
     *
     * @return array{0: string, 1: array<string, string|int>}
     */
    private static function tenantFilter(int $tenantId, ?string $queue, ?string $status): array
    {
        $sql = '';
        $params = [':tenant_id' => $tenantId];
        if ($queue !== null && $queue !== '') {
            $sql .= ' AND queue = :queue';
            $params[':queue'] = $queue;
        }
        if ($status !== null && $status !== '') {
            $sql .= ' AND status = :status';
            $params[':status'] = $status;
        }

        return [$sql, $params];
    }

    /**
     * Reschedule a failed job for another attempt after `backoffSeconds`.
     */
    public function retry(int $id, int $backoffSeconds, string $error, ?int $attempt = null): bool
    {
        $availableAt = date('Y-m-d H:i:s', time() + max(0, $backoffSeconds));
        // @tenant-guard-ignore: worker reschedules a failed job by id (system infra; cross-tenant queue).
        $stmt = $this->pdo->prepare(
            "UPDATE jobs
                SET status = 'pending', reserved_at = NULL, available_at = :available_at, last_error = :error, updated_at = NOW()
              WHERE id = :id" . self::stillMine($attempt)
        );
        $stmt->execute([':available_at' => $availableAt, ':error' => self::clampError($error), ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Dead-letter an exhausted job (kept for inspection/replay).
     */
    public function deadLetter(int $id, string $error, ?int $attempt = null): bool
    {
        // @tenant-guard-ignore: worker dead-letters an exhausted job by id (system infra; cross-tenant queue).
        $stmt = $this->pdo->prepare(
            "UPDATE jobs SET status = 'dead', reserved_at = NULL, last_error = :error, updated_at = NOW() WHERE id = :id" . self::stillMine($attempt)
        );
        $stmt->execute([':error' => self::clampError($error), ':id' => $id]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Mark jobs whose worker was gone before they finished as `stopped`
     * (WHIT-2033): killed, out of memory, no power, or cut off when a stop took
     * longer than the container's stop time. Nobody knows how far such a job
     * got, so it isn't run again by itself; {@see StoppedJobs} shows it to the
     * operator. It keeps its key, or the scheduler would queue the same hour or
     * day again. A job whose worker still lives is left alone, see {@see hold()}.
     *
     * The kinds that are safe to run twice ({@see StoppedJobWords::AGAIN}) do run
     * again, up to their number of tries, after a pause that grows.
     *
     * @return list<array{id: int, name: string}> the ones that stay stopped
     */
    public function stopAbandoned(int $visibilitySeconds): array
    {
        $free = $this->driver() !== 'pgsql' ? '' : " AND NOT EXISTS (
            SELECT 1 FROM pg_locks l
             WHERE l.locktype = 'advisory' AND l.granted AND l.objsubid = 2
               AND l.database = (SELECT d.oid FROM pg_database d WHERE d.datname = current_database())
               AND l.classid::bigint = " . self::HOLD . ' AND l.objid::bigint = jobs.id % ' . self::HOLD_IDS . ')';
        $cutoff = date('Y-m-d H:i:s', time() - max(1, $visibilitySeconds));
        $again = implode(',', array_fill(0, count(StoppedJobWords::AGAIN), '?'));
        // @tenant-guard-ignore: looks for jobs without a worker across all tenants (system infra).
        $harmless = $this->pdo->prepare(
            "SELECT id, name, attempts, max_attempts FROM jobs WHERE status = 'reserved' AND reserved_at <= ?{$free} AND name IN ({$again})"
        );
        $harmless->execute([$cutoff, ...StoppedJobWords::AGAIN]);
        foreach ($harmless->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $attempts = (int) $row['attempts'];
            if ($attempts < (int) $row['max_attempts']) {
                $this->retry((int) $row['id'], self::PAUSES[max(1, min($attempts, count(self::PAUSES))) - 1], 'The worker was gone before it finished', $attempts);
            } elseif (StoppedJobWords::sendsNothing((string) $row['name'])) {
                $this->deadLetter((int) $row['id'], 'The worker was gone before it finished, each time', $attempts);
            }
        }

        // @tenant-guard-ignore: marks jobs without a worker across all tenants (system infra).
        $stmt = $this->pdo->prepare(
            "UPDATE jobs SET status = 'stopped', updated_at = NOW()
              WHERE status = 'reserved' AND reserved_at <= :cutoff{$free} RETURNING id, name"
        );
        $stmt->execute([':cutoff' => $cutoff]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['id'], 'name' => (string) $r['name']], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Give free the key of a job that ended dead or stopped, and say whether there was one
     * (WHIT-2036). Only for a key that means "one at a time": a key made of an
     * hour or a day must stay taken, or the scheduler queues that run again. The
     * dead row stays, and `$quietSeconds` must have passed since it was given
     * up, because a slow worker can still be on it.
     */
    public function releaseStopped(int $tenantId, string $key, int $quietSeconds): bool
    {
        $stmt = $this->pdo->prepare(
            "UPDATE jobs SET idempotency_key = NULL, status = 'dead', reserved_at = NULL, result = '{\"settled\":\"queued_again\"}'
              WHERE tenant_id = :tenant_id AND idempotency_key = :key AND status IN ('dead', 'stopped') AND updated_at <= :cutoff"
        );
        $stmt->execute([':tenant_id' => $tenantId, ':key' => $key, ':cutoff' => date('Y-m-d H:i:s', time() - max(0, $quietSeconds))]);

        return $stmt->rowCount() > 0;
    }

    /**
     * Give free the key of a plugin's job that has ended: done, out of tries, or stopped
     * for `$quietSeconds`. A plugin's key holds back a LIVE job only
     * ({@see \Whity\Sdk\Jobs\JobQueue}). The row stays, so its status can still be read.
     */
    public function releaseEnded(int $tenantId, string $key, int $quietSeconds): void
    {
        $this->pdo->prepare(
            "UPDATE jobs SET idempotency_key = NULL
              WHERE tenant_id = :tenant_id AND idempotency_key = :key AND status IN ('completed', 'dead')"
        )->execute([':tenant_id' => $tenantId, ':key' => $key]);
        $this->releaseStopped($tenantId, $key, $quietSeconds);
    }

    /**
     * Hold a job for as long as this worker works on it, however long that is
     * (WHIT-2033). The lock lives in the worker's own database session: when the
     * worker is gone the database lets go of it, and nothing has to be renewed
     * in the middle of a slow job. Until then {@see stopAbandoned()} leaves the
     * job alone. False when another worker is still on it.
     */
    public function hold(int $id): bool
    {
        if ($this->driver() !== 'pgsql') {
            return true;
        }
        // A machine that lost its power says no goodbye: ask after a minute of silence.
        $this->pdo->query("SELECT set_config('tcp_keepalives_idle', '60', false), set_config('tcp_keepalives_interval', '10', false), set_config('tcp_keepalives_count', '6', false)");
        $stmt = $this->pdo->prepare('SELECT CASE WHEN pg_try_advisory_lock(:ns, :id) THEN 1 ELSE 0 END');
        $stmt->execute([':ns' => self::HOLD, ':id' => $id % self::HOLD_IDS]);

        return (int) $stmt->fetchColumn() === 1;
    }

    /**
     * Put back a job this worker took and couldn't {@see hold()}. It never ran
     * here, so the try that {@see reserve()} counted is given back: a job must
     * not end dead only because another worker is still on it. With `$youngerThan`
     * only a job queued less than so many seconds ago.
     */
    public function giveBack(int $id, int $attempt, int $seconds, ?int $youngerThan = null): bool
    {
        // @tenant-guard-ignore: worker puts back a job it never started, by id (system infra; cross-tenant queue).
        $stmt = $this->pdo->prepare(
            "UPDATE jobs
                SET status = 'pending', reserved_at = NULL, attempts = attempts - 1, available_at = :available_at, updated_at = NOW()
              WHERE id = :id" . self::stillMine($attempt) . ($youngerThan === null ? '' : ' AND created_at > :since')
        );
        $stmt->execute([':available_at' => date('Y-m-d H:i:s', time() + max(0, $seconds)), ':id' => $id] + ($youngerThan === null ? [] : [':since' => date('Y-m-d H:i:s', time() - $youngerThan)]));

        return $stmt->rowCount() > 0;
    }

    /** A later run did what the earlier ones of this kind could not: the operator needn't hear of those ({@see StoppedJobs}). */
    public function recovered(int $tenantId, string $name): void
    {
        $this->pdo->prepare("UPDATE jobs SET result = :result, updated_at = NOW() WHERE tenant_id = :tenant_id AND name = :name AND status = 'dead' AND result IS NULL")
            ->execute([':result' => self::encode(['settled' => 'later_run']), ':tenant_id' => $tenantId, ':name' => $name]);
    }

    public function letGo(int $id): void
    {
        if ($this->driver() === 'pgsql') {
            $this->pdo->prepare('SELECT pg_advisory_unlock(:ns, :id)')->execute([':ns' => self::HOLD, ':id' => $id % self::HOLD_IDS]);
        }
    }

    /**
     * A job is finished only by the worker that has it now: each time it is
     * taken `attempts` goes up, so an older worker's number no longer fits.
     */
    private static function stillMine(?int $attempt): string
    {
        return $attempt === null ? '' : " AND status = 'reserved' AND attempts = " . $attempt;
    }

    public function inTransaction(): bool
    {
        return $this->pdo->inTransaction();
    }

    public function rollBack(): void
    {
        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function driver(): string
    {
        $name = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

        return is_string($name) ? $name : '';
    }

    /**
     * @param array<string, mixed> $payload
     */
    private static function encode(array $payload): string
    {
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}';
    }

    private static function clampError(string $error): string
    {
        return mb_substr($error, 0, 2000);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function normalizeRow(array $row): array
    {
        $decoded = json_decode((string) $row['payload'], true);

        return [
            'id'           => (int) $row['id'],
            'tenant_id'    => (int) $row['tenant_id'],
            'queue'        => (string) $row['queue'],
            'name'         => (string) $row['name'],
            'payload'      => is_array($decoded) ? $decoded : [],
            'attempts'     => (int) $row['attempts'],
            'max_attempts' => (int) $row['max_attempts'],
        ];
    }

    /**
     * Map a full `jobs` row to the status-API shape (typed; JSON decoded). The
     * internal `idempotency_key` / `retain_result` columns are intentionally not
     * exposed.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function mapJob(array $row): array
    {
        $payload = json_decode((string) ($row['payload'] ?? '{}'), true);
        $result = isset($row['result'])
            ? json_decode((string) $row['result'], true)
            : null;

        return [
            'id'           => (int) $row['id'],
            'tenant_id'    => (int) $row['tenant_id'],
            'queue'        => (string) $row['queue'],
            'name'         => (string) $row['name'],
            'status'       => (string) $row['status'],
            'progress'     => (int) ($row['progress'] ?? 0),
            'attempts'     => (int) $row['attempts'],
            'max_attempts' => (int) $row['max_attempts'],
            'payload'      => is_array($payload) ? $payload : [],
            'result'       => is_array($result) ? $result : null,
            'last_error'   => isset($row['last_error']) ? (string) $row['last_error'] : null,
            'available_at' => isset($row['available_at']) ? (string) $row['available_at'] : null,
            'completed_at' => isset($row['completed_at']) ? (string) $row['completed_at'] : null,
            'created_at'   => isset($row['created_at']) ? (string) $row['created_at'] : null,
        ];
    }
}
