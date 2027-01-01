<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use Whity\Core\Import\ImportWhy;

/** A date or an amount in an export that can't be read, so its row is left out. */
final class UnreadableValue extends \InvalidArgumentException
{
    /** @param array{action: 'skip', reason: string, why: array<string, int|string>} $skip */
    private function __construct(public readonly array $skip)
    {
        parent::__construct($skip['reason']);
    }

    /** @param array<string, int|string> $values */
    public static function because(string $code, array $values): self
    {
        return new self(ImportWhy::skip($code, $values));
    }
}
