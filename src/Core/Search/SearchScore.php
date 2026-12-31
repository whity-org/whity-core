<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\Text\SearchText;

/**
 * How well one record fits what was typed (WHIT-2300). The database only picks
 * likely records; this decides, so every engine and every source ranks alike.
 */
final class SearchScore
{
    /** A record that fits this much less than the best one is noise. */
    private const NOISE = 0.35;

    /** @var \WeakMap<SearchTerm, \ArrayObject<string, array{float, bool}>>|null */
    private static ?\WeakMap $judged = null;

    /**
     * @param array<string, array{0: string, 1: float}> $fields its texts, and how much a match in each counts
     * @param list<string>                              $states the names of the states it is in
     * @param bool                                      $whole  whether nothing typed may be missing
     */
    public static function of(SearchQuery $query, SearchHit $hit, array $fields, array $states = [], ?string $at = null, bool $whole = false): ?SearchMatch
    {
        $texts = [];
        foreach ($fields as [$text, $weight]) {
            $folded = SearchText::fold($text);
            if ($folded !== '') {
                $texts[] = [$folded, SearchText::words($folded), $weight];
            }
        }

        $total = 0.0;
        $matched = $plain = $plainMatched = $describing = $describingMatched = 0;
        $kinds = $kindMatched = false;
        $why = $words = [];
        foreach ($query->terms as $term) {
            $best = self::inTexts($term, $texts);
            $fits = 0.0;
            if ($term->states !== [] || $term->time !== null) {
                $inState = array_intersect($term->states, $states) !== [];
                $inTime = $term->time !== null && $at !== null && $at >= $term->time[0] && $at < $term->time[1];
                $fits = $inState || $inTime ? 1.0 : 0.0;
            }
            $isKind = in_array($hit->type, $term->types, true);
            if ($fits > 0 && $fits >= $best['score']) {
                $why[] = ['reason' => SearchMatch::FITS, 'word' => $term->word];
                $best = ['score' => $fits, 'word' => null, 'reason' => null];
            } elseif ($best['reason'] !== null && !($isKind && $best['reason'] === SearchMatch::MEANS)) {
                $why[] = ['reason' => $best['reason'], 'word' => (string) $best['word']];
            }
            if ($best['word'] !== null) {
                $words[] = $best['word'];
            }
            // The kind of record alone says little: every invoice is an invoice.
            $score = max($best['score'], $isKind ? 0.7 : 0.0);

            $total += $score;
            $matched += $score > 0 ? 1 : 0;
            if (!$term->describes()) {
                $plain++;
                $plainMatched += $score > 0 ? 1 : 0;
            } elseif ($term->types !== [] && $term->states === []) {
                $kinds = true;
                $kindMatched = $kindMatched || $score > 0;
            } else {
                $describing++;
                $describingMatched += $score > 0 ? 1 : 0;
            }
        }
        if ($matched === 0 || ($whole && $matched < count($query->terms))) {
            return null;
        }
        // Half of the words is enough, but a word has to be there. With descriptions alone, all of them count.
        $enough = $plain > 0
            ? $plainMatched >= (int) ceil($plain / 2) && $matched >= $query->enough()
            : $describingMatched === $describing && (!$kinds || $kindMatched);
        if (!$enough) {
            return null;
        }

        $score = $total * $matched / count($query->terms);
        // The very words in a row, and a title that says little else, are what was meant.
        [$title, $titleWords] = $texts[0] ?? ['', []];
        if (count($query->terms) > 1 && str_contains($title, $query->folded)) {
            $score += 0.5;
        }
        if ($titleWords !== []) {
            $score += 0.2 * count(array_intersect($titleWords, $words)) / count($titleWords);
        }

        return new SearchMatch($hit, $score, self::once($why), array_values(array_unique($words)), $at, $matched);
    }

    /**
     * Best first, without what is far behind the best.
     *
     * @param list<SearchMatch> $matches
     * @return list<SearchMatch>
     */
    public static function best(array $matches): array
    {
        usort($matches, SearchMatch::compare(...));
        $least = ($matches[0]->score ?? 0.0) * self::NOISE;

        return array_values(array_filter($matches, static fn (SearchMatch $match): bool => $match->score >= $least));
    }

    /**
     * @param list<array{string, list<string>, float}> $texts
     * @return array{score: float, word: ?string, reason: ?string}
     */
    private static function inTexts(SearchTerm $term, array $texts): array
    {
        $best = ['score' => 0.0, 'word' => null, 'reason' => null];
        $keep = static function (float $score, ?string $word, ?string $reason) use (&$best): void {
            if ($score > $best['score']) {
                $best = ['score' => $score, 'word' => $word, 'reason' => $reason];
            }
        };
        foreach ($texts as [$text, $words, $weight]) {
            $inside = $weight <= SearchableRecords::INSIDE ? SearchMatch::INSIDE : null;
            foreach ($inside !== null && !self::mayHold($text, $term->word) ? [] : $words as $word) {
                [$score, $close] = self::word($term, $word, $inside === null);
                if ($score > 0) {
                    $keep($score * $weight, $word, $close ? SearchMatch::CLOSE : $inside);
                }
            }
            if ($term->number || self::isCode($term->word)) {
                $plain = (string) preg_replace('/[^\p{L}\p{N}]+/u', '', $text);
                if (str_contains($plain, str_replace(' ', '', $term->word))) {
                    $keep(0.95 * $weight, null, $inside);
                }
            } elseif (str_contains($term->word, ' ') && self::holds($text, $term->word)) {
                $keep(1.0 * $weight, null, $inside);
            }
            foreach ($term->same as $same) {
                if (self::holds($text, $same)) {
                    $keep(0.9 * $weight, $same, SearchMatch::MEANS);
                }
            }
        }

        return $best;
    }

    /** Whether a long text can have the word at all, before each of its words is compared. Those keep the first letters. */
    private static function mayHold(string $text, string $typed): bool
    {
        return ctype_digit($typed)
            || str_contains($text, mb_substr($typed, 0, 3))
            || str_contains($text, mb_substr(SearchText::stem($typed), 0, 3));
    }

    /** @return array{float, bool} how well, and whether it is only close */
    private static function word(SearchTerm $term, string $word, bool $slips): array
    {
        // The same words stand on many records.
        self::$judged ??= new \WeakMap();
        $known = self::$judged[$term] ??= new \ArrayObject();
        $key = ($slips ? '~' : '=') . $word;
        if (!isset($known[$key])) {
            $known[$key] = self::compare($term, $word, $slips);
        }

        return $known[$key];
    }

    /** @return array{float, bool} */
    private static function compare(SearchTerm $term, string $word, bool $slips): array
    {
        $typed = $term->word;
        if ($typed === $word) {
            return [1.0, false];
        }
        if (ctype_digit($typed)) {
            // 114 is 0114; and part of a long number, but not of another short one.
            return match (true) {
                ctype_digit($word) && ltrim($typed, '0') === ltrim($word, '0') => [0.95, false],
                strlen($typed) >= 3 && str_contains($word, $typed)              => [0.5, false],
                default                                                         => [0.0, false],
            };
        }
        $a = SearchText::stem($typed);
        $b = SearchText::stem($word);
        if ($a === $b) {
            return [0.97, false];
        }
        if (mb_strlen($typed) >= 2 && (str_starts_with($word, $typed) || str_starts_with($b, $a))) {
            return [0.9, false];
        }
        if (mb_strlen($b) >= 4 && str_starts_with($a, $b)) {
            return [0.8, false];
        }
        if ($slips && $term->forgives() && self::isClose($a, $b)) {
            return [0.65, true];
        }

        // In the middle of a word: "house" in "lighthouse", but not "paid" in "unpaid". Arabic writes small words onto the next one.
        $least = preg_match('/\p{Arabic}/u', $typed) === 1 ? 3 : 5;

        return mb_strlen($typed) >= $least && str_contains($word, $typed) ? [0.5, false] : [0.0, false];
    }

    /** One slip in a short word, two in a long one. Two letters swapped is one slip. */
    private static function isClose(string $a, string $b): bool
    {
        $x = mb_str_split($a);
        $y = mb_str_split($b);
        $shorter = min(count($x), count($y));
        if ($shorter < 3 || max(count($x), count($y)) < 4) {
            return false;
        }
        $allowed = $shorter >= 7 ? 2 : 1;
        // A slip is rarely the first letter, and in a short word that makes another word: rice, price.
        if ($shorter < 5 && $x[0] !== $y[0]) {
            return false;
        }
        if (abs(count($x) - count($y)) > $allowed) {
            return false;
        }
        $before = [];
        $row = range(0, count($y));
        foreach ($x as $i => $letter) {
            $next = [$i + 1];
            foreach ($y as $j => $other) {
                $next[] = min($row[$j + 1] + 1, $next[$j] + 1, $row[$j] + ($letter === $other ? 0 : 1));
                if ($i > 0 && $j > 0 && $letter === $y[$j - 1] && $x[$i - 1] === $other) {
                    $next[$j + 1] = min($next[$j + 1], $before[$j - 1] + 1);
                }
            }
            $before = $row;
            $row = $next;
        }

        return $row[count($y)] <= $allowed;
    }

    /** Whether the text holds these words as words, with or without "the" written onto them. */
    private static function holds(string $text, string $words): bool
    {
        return preg_match('/(?<![\p{L}\p{N}])(?:[وبلك]?ال|لل)?' . preg_quote($words, '/') . '(?![\p{L}\p{N}])/u', $text) === 1;
    }

    /** Letters and digits in one word: "but5" is BUT-5. */
    private static function isCode(string $word): bool
    {
        return preg_match('/\p{L}\d|\d\p{L}/u', $word) === 1 || (ctype_digit($word) && strlen($word) >= 6);
    }

    /**
     * @param list<array{reason: string, word: string}> $why
     * @return list<array{reason: string, word: string}>
     */
    private static function once(array $why): array
    {
        $once = [];
        foreach ($why as $one) {
            $once[$one['reason'] . "\n" . $one['word']] ??= $one;
        }

        return array_values($once);
    }
}
