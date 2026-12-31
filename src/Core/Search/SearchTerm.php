<?php

declare(strict_types=1);

namespace Whity\Core\Search;

/**
 * One thing a person typed, and everything that satisfies it (WHIT-2300): the
 * word itself, words that mean the same, a kind of record, a state, or a time.
 * All words are folded and hold only letters and digits, apart from the spaces
 * of a phrase.
 */
final class SearchTerm
{
    /**
     * @param list<string>                 $same   other words that mean it
     * @param list<string>                 $types  the search types it names
     * @param list<string>                 $states the states it names
     * @param array{string, string}|null   $time   from this moment to before that one, UTC
     */
    public function __construct(
        /** As typed, folded: "invioce". */
        public readonly string $word,
        public readonly array $same = [],
        public readonly array $types = [],
        public readonly array $states = [],
        public readonly ?array $time = null,
        /** Digits typed in groups ("079 555 0142"): the groups may be written together or apart. */
        public readonly bool $number = false,
    ) {
    }

    /** Whether it only describes the record, so it can't be all that fits when words were typed too. */
    public function describes(): bool
    {
        return $this->types !== [] || $this->states !== [] || $this->time !== null;
    }

    /** Short words and numbers are taken as typed: one letter off is another word, another number. */
    public function forgives(): bool
    {
        return mb_strlen($this->word) >= 4 && preg_match('/[\d ]/', $this->word) !== 1;
    }
}
