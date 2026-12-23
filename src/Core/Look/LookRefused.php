<?php

declare(strict_types=1);

namespace Whity\Core\Look;

/** What was asked can't be done; `fields` says which values to fix, when it is about values. */
final class LookRefused extends \RuntimeException
{
    /** @param array<string, string> $fields field => what to do */
    public function __construct(public readonly string $clientMessage, public readonly int $status = 422, public readonly array $fields = [])
    {
        parent::__construct($clientMessage);
    }
}
