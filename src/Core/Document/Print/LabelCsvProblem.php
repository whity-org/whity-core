<?php

declare(strict_types=1);

namespace Whity\Core\Document\Print;

/** Why a CSV can't be printed on labels: the sentence, and the code a screen words it by (#3480). */
final class LabelCsvProblem
{
    /** @param array<string, int|string> $values what the words need, such as `column` */
    public function __construct(
        public readonly string $sentence,
        public readonly string $code,
        public readonly array $values = [],
    ) {
    }
}
