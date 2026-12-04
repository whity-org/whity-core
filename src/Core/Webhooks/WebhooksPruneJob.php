<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use Whity\Sdk\JobInterface;

/** Deletes what webhooks were sent more than 30 days ago (WHIT-1505). Queued once a day by `schedule:run`. */
final class WebhooksPruneJob implements JobInterface
{
    public const NAME = 'core.webhooks.prune';

    public function __construct(private readonly WebhookStore $store)
    {
    }

    public function handle(array $payload): array
    {
        return ['pruned' => $this->store->prune(gmdate('Y-m-d H:i:s'))];
    }
}
