<?php

declare(strict_types=1);

namespace Whity\Core\Assistant;

use RuntimeException;

/** A hand-off that can't start, with the status to answer and a message for the person. */
final class AssistantRefusedException extends RuntimeException
{
    /** Written by us for the person, so it is safe to show (never an exception's text). */
    public readonly string $reason;

    public function __construct(string $reason, public readonly int $status = 409)
    {
        parent::__construct($reason);
        $this->reason = $reason;
    }
}
