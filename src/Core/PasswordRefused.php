<?php

declare(strict_types=1);

namespace Whity\Core;

/**
 * A new password the policy does not take: its sentence, and the fixed code a
 * screen words in the reader's language (#3480).
 */
final class PasswordRefused extends \InvalidArgumentException
{
    /** @param array{code: string, limit?: int} $details */
    public function __construct(string $message, public readonly array $details)
    {
        parent::__construct($message);
    }
}
