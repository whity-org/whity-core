<?php

declare(strict_types=1);

namespace Whity\Core\Look;

use Whity\Sdk\JobInterface;

/** Once a day: 30 days after a comparison of looks ended, its totals stay and the people's rows go (WHIT-1819). */
final class LookPutAwayJob implements JobInterface
{
    public const NAME = 'core.looks.put_away';

    public function __construct(private readonly LookResults $results)
    {
    }

    public function handle(array $payload): array
    {
        return ['comparisons' => $this->results->putAway(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))];
    }
}
