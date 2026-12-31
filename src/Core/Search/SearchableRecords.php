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
    /** Longer text, seen only after opening the record. Its words must be there as typed: in a long text a slip fits something everywhere. */
    public const INSIDE   = 0.9;

    /**
     * @param array<string, array{0: string, 1: float, 2?: bool|\Closure(mixed, array<string, mixed>): string}> $fields by column name: its SQL, how much a match in it counts,
     *     and whether it holds JSON of texts. Where it holds more than everybody who may open the record can read there: what they can read, from the value and its row.
     *     Then a match in the database is only a guess, and nothing is found, counted or left out by it before that is looked at.
     * @param array<string, int|string>                           $params
     * @param \Closure(array<string, mixed>): SearchHit            $hit    from a row holding `id`, `at`, $fields and $also
     * @param array<string, string>                               $also   more columns for the hit, not searched
     * @param string|null                                         $at     the record's own date, for "last month" and for equal matches
     * @param array<string, string>                               $states by a name of {@see SearchWords}: the SQL that is true for a record in it
     * @param array<string, SearchLink>                           $links  the $fields that stand on another table's record, by the same name
     * @param array{0: string, 1: string}|null                    $table  a table of {@see SearchIndex} and its name in $from, when the other fields are exactly its columns. The fields that count as {@see self::INSIDE} are its {@see SearchIndex::TEXTS}
     * @param array<string, SearchNotes>                          $notes  the $fields that are notes in a table of their own, by the same name
     * @param array<string, string>                               $amounts the $fields that are an amount, by the same name: the column with its minor units
     * @param string                                              $newest the order that puts the newest first, when an index has one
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
        public readonly array $states = [],
        public readonly array $links = [],
        public readonly ?array $table = null,
        public readonly array $amounts = [],
        public readonly array $notes = [],
        public readonly string $newest = 'at DESC, id DESC',
    ) {
    }

    /**
     * Only those of a time. A record without a date is of none.
     *
     * @param array{string, string} $time from and until
     */
    public function within(array $time): self
    {
        $at = $this->at ?? 'NULL';

        return new self(...array_merge(get_object_vars($this), [
            'where'  => $this->at === null ? 'FALSE' : "({$this->where}) AND {$at} >= :within_from AND {$at} < :within_until",
            'params' => $this->params + ($this->at === null ? [] : [':within_from' => $time[0], ':within_until' => $time[1]]),
        ]));
    }
}
