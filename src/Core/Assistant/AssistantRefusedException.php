<?php

declare(strict_types=1);

namespace Whity\Core\Assistant;

use RuntimeException;

/** A hand-off that can't start, with the status to answer and a message for the person. */
final class AssistantRefusedException extends RuntimeException
{
    public function __construct(string $message, public readonly int $status = 409)
    {
        parent::__construct($message);
    }
}
