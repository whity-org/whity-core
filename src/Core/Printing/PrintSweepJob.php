<?php

declare(strict_types=1);

namespace Whity\Core\Printing;

use Closure;
use Whity\Sdk\JobInterface;

/**
 * Every five minutes: end the print jobs that ran out of time, with their
 * documents, and forget those that ended 30 days ago (WHIT-2155,
 * {@see PrintJobs::sweep()}). Internal: only `schedule:run` queues it.
 */
final class PrintSweepJob implements JobInterface
{
    public const NAME = 'core.printing.sweep';

    /** @param Closure(): PrintJobs $jobs */
    public function __construct(private readonly Closure $jobs)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ['ended' => ($this->jobs)()->sweep()];
    }
}
