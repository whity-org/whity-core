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
    /** @return list<SearchMatch> best first */
    public function find(SearchContext $context, SearchQuery $query, int $limit): array;
}
