<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;

/**
 * A source over one table or join: it says what may be read, and
 * {@see RecordSearch} finds and ranks (WHIT-2300).
 */
abstract class RecordSource implements RankedSearchSource
{
    public function __construct(protected readonly PDO $db)
    {
    }

    /** What this caller may search, with the record's own visibility rule inside its `where`. */
    abstract protected function records(SearchContext $context): SearchableRecords;

    public function find(SearchContext $context, SearchQuery $query, int $limit): array
    {
        return RecordSearch::find($this->db, $this->records($context), $query, $limit);
    }

    public function search(SearchContext $context, string $pattern, int $limit): array
    {
        $typed = stripslashes(trim($pattern, '%'));

        return array_map(static fn (SearchMatch $match): SearchHit => $match->hit, $this->find($context, SearchQuery::read($typed), $limit));
    }
}
