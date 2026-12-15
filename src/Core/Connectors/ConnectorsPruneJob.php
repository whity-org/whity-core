<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use Whity\Sdk\JobInterface;

/** Deletes connections' sync log older than 30 days (WHIT-1583). Queued once a day by `schedule:run`. */
final class ConnectorsPruneJob implements JobInterface
{
    public const NAME = 'core.connectors.prune';

    public function __construct(private readonly ConnectionStore $store)
    {
    }

    public function handle(array $payload): array
    {
        return ['pruned' => $this->store->prune(gmdate('Y-m-d H:i:s'))];
    }
}
