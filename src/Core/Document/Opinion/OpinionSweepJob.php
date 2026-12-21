<?php

declare(strict_types=1);

namespace Whity\Core\Document\Opinion;

use Whity\Sdk\JobInterface;

/**
 * Reminds reviewers before an opinion is due and tells whoever asked when one
 * is late (WHIT-1712). `schedule:run` queues it every five minutes; each notice
 * is claimed when it is sent, so it goes out once however often this runs.
 */
final class OpinionSweepJob implements JobInterface
{
    public const NAME = 'core.documents.opinions_sweep';

    /** @param \Closure(): RouteOpinions $opinions built on the first run */
    public function __construct(private readonly \Closure $opinions)
    {
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        return ($this->opinions)()->sweep();
    }
}
