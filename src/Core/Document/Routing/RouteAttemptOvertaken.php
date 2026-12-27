<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

/** A slow attempt at a final document finds that a newer one has taken over: it keeps nothing. */
final class RouteAttemptOvertaken extends \RuntimeException
{
}
