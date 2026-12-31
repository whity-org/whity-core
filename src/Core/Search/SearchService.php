<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Text\SearchText;

/**
 * `GET /api/search` (WHIT-783): one search across every record type the caller
 * may list, for the "search records" MCP tool and the ⌘K palette.
 *
 * A source runs only when the caller holds its permission, so a type the caller
 * can't list contributes nothing, and not even its existence. Each source then
 * applies its own per-record rule, inside the query that matches.
 *
 * The query is read once ({@see SearchQuery}): words in any order, a slip of a
 * letter, English for Arabic and back, "unpaid", "last month" (WHIT-2300).
 */
final class SearchService
{
    public const MIN_QUERY_LENGTH = 2;
    public const DEFAULT_LIMIT    = 5;
    public const MAX_LIMIT        = 20;

    /** @param \Closure(): list<SearchSource> $sources Read on each call, so plugin types registered after construction are included. */
    public function __construct(private readonly \Closure $sources)
    {
    }

    /**
     * Results grouped by type, at most $limit per type: the type with the best
     * result first, and the best first in each. `rank` counts over all types, from 1.
     *
     * @param list<string>|null $types Only these types; null for all.
     * @param SearchPace|null $pace  How long it may take; it says afterwards whether there was time for everything.
     * @param string|null $time Only records of this time, one of {@see SearchQuery::times()}; a type whose records have no date gives none.
     * @return list<array{type: string, label: array{en: string, ar: string}, results: list<array<string, mixed>>}>
     */
    public function search(SearchContext $context, string $query, ?array $types = null, int $limit = self::DEFAULT_LIMIT, ?\DateTimeImmutable $now = null, ?SearchPace $pace = null, ?string $time = null): array
    {
        $folded = SearchText::fold($query);
        if (mb_strlen($folded) < self::MIN_QUERY_LENGTH) {
            return [];
        }
        $read    = SearchQuery::read($query, $now, $time);
        if ($read->terms === []) {
            return [];
        }
        $limit   = max(1, min(self::MAX_LIMIT, $limit));

        $sources = $found = [];
        $nearly  = [];
        foreach (($this->sources)() as $source) {
            if ($types !== null && !in_array($source->type(), $types, true)) {
                continue;
            }
            if (!$context->can($source->permission())) {
                continue;
            }
            // A source written before WHIT-2300 doesn't know its records' dates.
            if ($read->within !== null && !$source instanceof RankedSearchSource) {
                continue;
            }
            if ($pace?->goesOn() === false) {
                break;
            }
            try {
                if ($source instanceof RankedSearchSource) {
                    $nearly[] = $source;
                }
                $matches = $source instanceof RankedSearchSource
                    ? $source->find($context, $read, $limit)
                    : self::wordByWord($source, $context, $read, $limit);
            } catch (\Throwable $e) {
                self::failed($source, $e, $pace);
                continue;
            }
            $sources[$source->type()] = $source;
            array_push($found, ...$matches);
        }
        // Names first: they are what most people type, and quick. The longer texts only when those give too little.
        foreach (count($found) < $limit ? $nearly : [] as $source) {
            if ($pace?->goesOn() === false) {
                break;
            }
            try {
                $known = array_map(static fn (SearchMatch $match): string => $match->hit->type . ' ' . $match->hit->id, $found);
                foreach ($source->findInside($context, $read, $limit) as $match) {
                    if (!in_array($match->hit->type . ' ' . $match->hit->id, $known, true)) {
                        $found[] = $match;
                    }
                }
            } catch (\Throwable $e) {
                self::failed($source, $e, $pace);
            }
        }
        // Nobody has all of it: then a slip, or a word too many. That is the slow part, and next to a real match it is noise.
        foreach ($found === [] ? $nearly : [] as $source) {
            if ($pace?->goesOn() === false) {
                break;
            }
            try {
                array_push($found, ...$source->findNearly($context, $read, $limit, max([1, ...array_map(static fn (SearchMatch $match): int => $match->matched, $found)])));
            } catch (\Throwable $e) {
                self::failed($source, $e, $pace);
            }
        }

        $groups = [];
        foreach (SearchScore::best($found) as $place => $match) {
            $type = $match->hit->type;
            if (!isset($sources[$type])) {
                continue;
            }
            $groups[$type] ??= ['type' => $type, 'label' => $sources[$type]->label(), 'results' => []];
            $groups[$type]['results'][] = $match->hit->toArray() + ['rank' => $place + 1, 'at' => $match->at, 'why' => $match->why, 'words' => $match->words];
        }

        return array_values($groups);
    }

    /** A search on a column that isn't there costs its own group, not everybody's search. */
    private static function failed(SearchSource $source, \Throwable $e, ?SearchPace $pace): void
    {
        $pace?->failed();
        ScrubbedErrorLog::write('[SearchService] ' . $source->type() . ' could not be searched: ' . $e->getMessage());
    }

    /**
     * A source written before WHIT-2300 knows one pattern at a time. It is asked for the whole and for each
     * word, and what it gives is ranked by what a result shows.
     *
     * @return list<SearchMatch>
     */
    private static function wordByWord(SearchSource $source, SearchContext $context, SearchQuery $query, int $limit): array
    {
        $patterns = [$query->folded];
        foreach ($query->terms as $term) {
            array_push($patterns, $term->word, SearchText::stem($term->word), ...array_slice($term->same, 0, 3));
        }
        $matches = [];
        foreach (array_slice(array_unique($patterns), 0, 12) as $pattern) {
            foreach ($source->search($context, SearchText::containsPattern($pattern), self::MAX_LIMIT) as $hit) {
                $matches[$hit->id] ??= SearchScore::of($query, $hit, [
                    'title'    => [$hit->title, SearchableRecords::TITLE],
                    'subtitle' => [(string) $hit->subtitle, SearchableRecords::SUBTITLE],
                ]);
            }
        }

        return array_slice(SearchScore::best(array_values(array_filter($matches))), 0, $limit);
    }

    /**
     * The types this caller could search, for clients that offer a filter.
     *
     * @return list<array{type: string, label: array{en: string, ar: string}}>
     */
    public function typesFor(SearchContext $context): array
    {
        $out = [];
        foreach (($this->sources)() as $source) {
            if ($context->can($source->permission())) {
                $out[] = ['type' => $source->type(), 'label' => $source->label()];
            }
        }
        return $out;
    }
}
