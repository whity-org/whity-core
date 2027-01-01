<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

use Whity\Sdk\JobInterface;

/** Deletes problem reports past their time, with their pictures (WHIT-2180). Queued every hour by `schedule:run`. */
final class ProblemReportsCleanupJob implements JobInterface
{
    public const NAME = 'core.problem_reports.clean_up';

    /** @param \Closure(): ProblemReports $reports built when the job runs: it needs each workspace's storage */
    public function __construct(private readonly \Closure $reports)
    {
    }

    public function handle(array $payload): array
    {
        return ($this->reports)()->cleanUp();
    }
}
