<?php

declare(strict_types=1);

namespace Whity\Core\Search;

/** A record found, how well it fits, and what made it fit (WHIT-2300). */
final class SearchMatch
{
    /** One letter off: "invioce" for "invoice". */
    public const CLOSE = 'close';
    /** Another word for it, or the same one in the other language. */
    public const MEANS = 'means';
    /** Not on the record's line in a list, but in it. */
    public const INSIDE = 'inside';
    /** It is in that state, or from that time. */
    public const FITS = 'fits';

    /**
     * @param list<array{reason: string, word: string}> $why   only what isn't plain to see; `word` is as the record has it, for `fits` as it was typed
     * @param list<string>                              $words the record's own words that matched, folded, to mark them
     */
    public function __construct(
        public readonly SearchHit $hit,
        public readonly float $score,
        public readonly array $why = [],
        public readonly array $words = [],
        public readonly ?string $at = null,
        /** How many of the words typed it has. */
        public readonly int $matched = 1,
    ) {
    }

    /** Better first; of two equal ones the newer. */
    public static function compare(self $a, self $b): int
    {
        return [round($b->score, 4), (string) $b->at, (int) $b->hit->id] <=> [round($a->score, 4), (string) $a->at, (int) $a->hit->id];
    }
}
