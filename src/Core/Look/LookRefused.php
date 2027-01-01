<?php

declare(strict_types=1);

namespace Whity\Core\Look;

/** What was asked can't be done; `fields` says which values to fix, when it is about values. */
final class LookRefused extends \RuntimeException
{
    /** @param array<string, string> $fields field => what to do */
    public function __construct(public readonly string $clientMessage, public readonly int $status = 422, public readonly array $fields = [], private readonly string $why = '')
    {
        parent::__construct($clientMessage);
    }

    /** The fixed code a screen words it by in the reader's language (#3480): of the first value to fix, or of the refusal. */
    public function why(): ?string
    {
        $field = array_key_first($this->fields);

        return $field !== null ? 'fix_' . $field : ($this->why === '' ? null : $this->why);
    }
}
