<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Sdk\JobInterface;

/**
 * Runs one sync job of one connection (WHIT-1583). Queued by
 * {@see ConnectorsDueJob} and when a person connects, accepts or asks to sync
 * now; `connector-sync-{connection}-{job}` keeps one queued at a time.
 */
final class ConnectorSyncJob implements JobInterface
{
    public const NAME = 'core.connectors.sync';

    /** @param \Closure(): ConnectorSync $sync built on first use, in the worker */
    public function __construct(private readonly \Closure $sync)
    {
    }

    public static function key(int $connectionId, string $job): string
    {
        return 'connector-sync-' . $connectionId . '-' . $job;
    }

    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $connectionId = (int) ($payload['connection_id'] ?? 0);
        $job = (string) ($payload['job'] ?? '');
        if ($tenantId <= 0 || $connectionId <= 0 || $job === '') {
            return ['skipped' => 'payload'];
        }

        // Never thrown to the queue: a dead-lettered row would keep its key and
        // stop this job being queued again. The job row is untouched, so the
        // next minute's look at what is due tries it again.
        try {
            return ($this->sync)()->run($tenantId, $connectionId, $job);
        } catch (\Throwable $e) {
            return ['error' => $e::class];
        }
    }
}
