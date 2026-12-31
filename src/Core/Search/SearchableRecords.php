<?php

declare(strict_types=1);

namespace Whity\Core\Search;

/**
 * What a source lets a search read (WHIT-2300): which records the caller may
 * see, and what stands on them. {@see RecordSearch} does the matching.
 *
 * $where must hold the workspace AND everything the record's own list checks.
 * It is part of the same query that matches, so a record the caller may not
 * open is never read, counted, compared or hinted at.
 *
 * All SQL here is written by the source, never taken from the caller; values go
 * in $params.
 */
final class SearchableRecords
{
    public const TITLE    = 1.5;
    public const SUBTITLE = 1.1;
    public const DETAIL   = 1.0;
    /** Text a person sees only after opening the record. */
    public const INSIDE   = 0.9;

    /**
     * @param array<string, array{0: string, 1: float, 2?: bool}> $fields by column name: its SQL, how much a match in it counts, and whether it holds JSON of texts
     * @param array<string, int|string>                           $params
     * @param \Closure(array<string, mixed>): SearchHit            $hit    from a row holding `id`, `at`, $fields and $also
     * @param array<string, string>                               $also   more columns for the hit, not searched
     * @param string|null                                         $at     the record's own date, for "last month" and for equal matches
     * @param string|null                                         $states SQL giving the names from {@see SearchWords} the record is in, each between spaces: ' unpaid overdue '
     */
    public function __construct(
        public readonly string $type,
        public readonly string $from,
        public readonly string $id,
        public readonly array $fields,
        public readonly string $where,
        public readonly array $params,
        public readonly \Closure $hit,
        public readonly array $also = [],
        public readonly ?string $at = null,
        public readonly ?string $states = null,
    ) {
    }
}
