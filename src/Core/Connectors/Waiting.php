<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

/** A rate limit has no room: the sync job waits this many seconds (WHIT-1583). Never leaves {@see ConnectorSync}. */
final class Waiting extends \RuntimeException
{
    public function __construct(public readonly int $seconds)
    {
        parent::__construct('Waiting ' . $seconds . 's for room under a rate limit.');
    }
}
