<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Core\Queue\QueueService;
use Whity\Sdk\JobInterface;

/**
 * Queues every connection's sync job that is due (WHIT-1583). `schedule:run`
 * queues this each minute. A sync whose worker was gone half way counts as a
 * failed run and waits its turn like one; before WHIT-2036 it held its key and
 * the connection never synced again.
 */
final class ConnectorsDueJob implements JobInterface
{
    public const NAME = 'core.connectors.due';

    /** Longer than any run whose worker still lives, after the queue gave the job up. */
    public const QUIET_SECONDS = 900;

    public function __construct(private readonly ConnectionStore $store, private readonly QueueService $queue)
    {
    }

    public function handle(array $payload): array
    {
        $queued = 0;
        foreach ($this->store->due(gmdate('Y-m-d H:i:s')) as $due) {
            if ($this->queue->releaseStopped($due['tenant_id'], ConnectorSyncJob::key($due['connection_id'], $due['job']), self::QUIET_SECONDS)) {
                $this->cutOff($due['tenant_id'], $due['connection_id'], $due['job']);
                continue;
            }
            $queued += self::queue($this->queue, $due['tenant_id'], $due['connection_id'], $due['job']) ? 1 : 0;
        }

        return ['queued' => $queued];
    }

    private function cutOff(int $tenantId, int $connectionId, string $job): void
    {
        $now = gmdate('Y-m-d H:i:s');
        $why = 'The sync was stopped before it finished. It goes on from there at the next run.';
        $failures = ($this->store->job($tenantId, $connectionId, $job)['failures'] ?? 0) + 1;
        $this->store->jobFailed($tenantId, $connectionId, $job, $why, ConnectionStore::later($now, ConnectorSync::pause($failures)), $now);
        $this->store->log($tenantId, $connectionId, $job, 'run', 'error', $why, $now);
        $status = $this->store->get($tenantId, $connectionId)['status'] ?? null;
        if ($failures >= ConnectorSync::FAILING_AFTER && $status === ConnectionStore::ACTIVE) {
            $this->store->setStatus($tenantId, $connectionId, ConnectionStore::FAILING, $why, $now);
        }
    }

    public static function queue(QueueService $queue, int $tenantId, int $connectionId, string $job): bool
    {
        $queue->releaseStopped($tenantId, ConnectorSyncJob::key($connectionId, $job), self::QUIET_SECONDS);

        return $queue->dispatch(ConnectorSyncJob::NAME, ['tenant_id' => $tenantId, 'connection_id' => $connectionId, 'job' => $job], [
            'tenant_id' => $tenantId,
            'idempotency_key' => ConnectorSyncJob::key($connectionId, $job),
            'max_attempts' => 1,
        ]) !== null;
    }
}
