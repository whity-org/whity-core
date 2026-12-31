<?php

declare(strict_types=1);

namespace Whity\Core\Report;

/**
 * A report query value the source cannot use (WHIT-1461). The message is
 * written to be shown, and `field` names the query key at fault. `code` is the
 * fixed code a screen words it by in the reader's language (#3480).
 */
final class InvalidReportQueryException extends \InvalidArgumentException
{
    public function __construct(public readonly string $clientMessage, public readonly string $field, private readonly ?string $why = null)
    {
        parent::__construct($clientMessage);
    }

    /** @return array<string, string> the `details` of the answer */
    public function details(): array
    {
        return ['field' => $this->field] + ($this->why === null ? [] : ['code' => $this->why]);
    }
}
