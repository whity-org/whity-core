<?php

declare(strict_types=1);

namespace Whity\Core\Ai;

/** No answer at all (WHIT-1631). The message names the host at most, never a header. */
final class AiHttpFailure extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $timedOut = false)
    {
        parent::__construct($message);
    }
}
