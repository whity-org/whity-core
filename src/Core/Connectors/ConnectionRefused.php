<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

/**
 * A person's request about a connection can't be done (WHIT-1583). The
 * sentence is written for them, by core or by the connector as its
 * ConnectorException's sentence, never copied from the other product's
 * answer, so it may be shown as it is.
 */
final class ConnectionRefused extends \RuntimeException
{
    public function __construct(public readonly string $sentence, public readonly int $status = 422)
    {
        parent::__construct($sentence);
    }
}
