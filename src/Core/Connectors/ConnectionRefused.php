<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

/** A person's request about a connection can't be done; the message is for them (WHIT-1583). */
final class ConnectionRefused extends \RuntimeException
{
    public function __construct(string $message, public readonly int $status = 422)
    {
        parent::__construct($message);
    }
}
