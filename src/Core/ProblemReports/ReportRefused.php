<?php

declare(strict_types=1);

namespace Whity\Core\ProblemReports;

/** A report or an answer that can't be taken: an English sentence, a status, and a code screens word themselves. */
final class ReportRefused extends \RuntimeException
{
    /** @param array<string, int|string> $values what the sentence names, for the screens' own wording */
    public function __construct(public readonly string $sentence, public readonly int $status, public readonly string $reason, public readonly array $values = [])
    {
        parent::__construct($sentence);
    }
}
