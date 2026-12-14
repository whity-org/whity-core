<?php

declare(strict_types=1);

namespace Whity\Core\Goals;

use Whity\Sdk\JobInterface;

/**
 * The nightly count (WHIT-1511, design section 48 §7). Queued once an hour by
 * `schedule:run`, because each workspace's day ends at its own hour; a
 * workspace is counted once for each day that ended, also after a night the
 * worker was off.
 */
final class KpiCountJob implements JobInterface
{
    public const NAME = 'core.goals.count_kpis';

    /** @param \Closure(): KpiCounter $counter built when the job runs, once plugins have added their metrics */
    public function __construct(private readonly \Closure $counter)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ($this->counter)()->night();
    }
}
