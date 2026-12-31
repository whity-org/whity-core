<?php

declare(strict_types=1);

namespace Whity\Core\Search;

/**
 * A source that finds records from what a person half remembers, best first
 * (WHIT-2300). A source with only {@see SearchSource::search()} keeps working:
 * {@see SearchService} asks it word by word and ranks what it gives.
 */
interface RankedSearchSource extends SearchSource
{
    /** @return list<SearchMatch> the records with everything that was typed, best first */
    public function find(SearchContext $context, SearchQuery $query, int $limit): array;

    /** @return list<SearchMatch> the same, with the longer texts inside the records too; asked only when find() gave too little */
    public function findInside(SearchContext $context, SearchQuery $query, int $limit): array;

    /**
     * @param int $least how many of the words another source has found on one record: fewer than that is noise beside it
     * @return list<SearchMatch> those with a slip or without a word, best first; asked only when no source found anything
     */
    public function findNearly(SearchContext $context, SearchQuery $query, int $limit, int $least = 1): array;
}
