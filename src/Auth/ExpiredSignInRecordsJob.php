<?php

declare(strict_types=1);

namespace Whity\Auth;

use Whity\Sdk\JobInterface;

/** Deletes expired sign-in records (WHIT-1913). Queued once an hour by `schedule:run`; internal. */
final class ExpiredSignInRecordsJob implements JobInterface
{
    public const NAME = 'core.auth.expired-records';

    public function __construct(private readonly ExpiredSignInRecords $records)
    {
    }

    public function handle(array $payload): array
    {
        return $this->records->prune();
    }
}
