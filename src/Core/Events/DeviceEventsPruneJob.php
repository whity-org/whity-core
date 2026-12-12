<?php

declare(strict_types=1);

namespace Whity\Core\Events;

use Whity\Sdk\JobInterface;

/** Deletes the apps' events older than a week (WHIT-1600). Queued once a day by `schedule:run`. */
final class DeviceEventsPruneJob implements JobInterface
{
    public const NAME = 'core.device_events.prune';

    public function __construct(private readonly DeviceEvents $events)
    {
    }

    public function handle(array $payload): array
    {
        return ['pruned' => $this->events->prune(time())];
    }
}
