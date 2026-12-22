<?php

declare(strict_types=1);

namespace Whity\Core\Observability\Jobs;

use Closure;
use Whity\Core\Observability\ErrorGroupRepository;
use Whity\Core\Observability\ErrorReferenceRepository;
use Whity\Sdk\JobInterface;

/**
 * Deletes errors nobody has met for `error_tracking.retention_days`, and
 * references older than that (WHIT-1761). Queued once a day by `schedule:run`.
 */
final class PruneErrorsJob implements JobInterface
{
    public const NAME = 'core.errors.prune';

    /** @param Closure(): int $days */
    public function __construct(
        private readonly ErrorGroupRepository $groups,
        private readonly ErrorReferenceRepository $references,
        private readonly Closure $days,
    ) {
    }

    public function handle(array $payload): array
    {
        $cutoff = gmdate('Y-m-d H:i:s', time() - max(1, ($this->days)()) * 86400);

        return [
            'references' => $this->references->pruneOlderThan($cutoff),
            'errors' => $this->groups->pruneOlderThan($cutoff),
        ];
    }
}
