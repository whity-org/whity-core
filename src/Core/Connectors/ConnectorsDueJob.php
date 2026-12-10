<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Core\Queue\QueueService;
use Whity\Sdk\JobInterface;

/** Queues every connection's sync job that is due (WHIT-1583). `schedule:run` queues this each minute. */
final class ConnectorsDueJob implements JobInterface
{
    public const NAME = 'core.connectors.due';

    public function __construct(private readonly ConnectionStore $store, private readonly QueueService $queue)
    {
    }

    public function handle(array $payload): array
    {
        $queued = 0;
        foreach ($this->store->due(gmdate('Y-m-d H:i:s')) as $due) {
            $queued += self::queue($this->queue, $due['tenant_id'], $due['connection_id'], $due['job']) ? 1 : 0;
        }

        return ['queued' => $queued];
    }

    public static function queue(QueueService $queue, int $tenantId, int $connectionId, string $job): bool
    {
        return $queue->dispatch(ConnectorSyncJob::NAME, ['tenant_id' => $tenantId, 'connection_id' => $connectionId, 'job' => $job], [
            'tenant_id' => $tenantId,
            'idempotency_key' => ConnectorSyncJob::key($connectionId, $job),
            'max_attempts' => 1,
        ]) !== null;
    }
}
