<?php

declare(strict_types=1);

namespace Whity\Core\Report;

/**
 * A report query value the source cannot use (WHIT-1461). The message is
 * written to be shown, and `field` names the query key at fault.
 */
final class InvalidReportQueryException extends \InvalidArgumentException
{
    public function __construct(public readonly string $clientMessage, public readonly string $field)
    {
        parent::__construct($clientMessage);
    }
}
