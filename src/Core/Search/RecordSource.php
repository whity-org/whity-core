<?php

declare(strict_types=1);

namespace Whity\Core\Search;

use PDO;
use Whity\Core\Money\Currency;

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

    protected function isPostgres(): bool
    {
        return $this->db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql';
    }

    /** A day as the moment it starts, written as every other time in the database. */
    protected function startOf(string $day): string
    {
        return $this->isPostgres() ? "CAST({$day} AS TIMESTAMP)" : "{$day} || ' 00:00:00'";
    }

    /** An amount as people write it: 522.00, or 522 in a currency without cents. */
    protected function amount(string $minor, string $currency): string
    {
        $places = [];
        foreach (Currency::exponentExceptions() as $code => $exponent) {
            $places[$exponent][] = "'{$code}'";
        }
        $sql = 'CASE';
        foreach ($places as $exponent => $codes) {
            $sql .= " WHEN {$currency} IN (" . implode(', ', $codes) . ') THEN ' . self::written($minor, $exponent);
        }

        return $sql . ' ELSE ' . self::written($minor, 2) . ' END';
    }

    private static function written(string $minor, int $places): string
    {
        if ($places === 0) {
            return "CAST({$minor} AS TEXT)";
        }
        $one = 10 ** $places;

        // One and the cents, less the one, keeps the noughts in front.
        return "CAST({$minor} / {$one} AS TEXT) || '.' || SUBSTR(CAST({$one} + ABS({$minor}) % {$one} AS TEXT), 2)";
    }

    private function asked(SearchContext $context, SearchQuery $query): SearchableRecords
    {
        $records = $this->records($context);

        return $query->within === null ? $records : $records->within($query->within);
    }

    public function find(SearchContext $context, SearchQuery $query, int $limit): array
    {
        return RecordSearch::find($this->db, $this->asked($context, $query), $query, $limit);
    }

    public function findInside(SearchContext $context, SearchQuery $query, int $limit): array
    {
        return RecordSearch::find($this->db, $this->asked($context, $query), $query, $limit, inside: true);
    }

    public function findNearly(SearchContext $context, SearchQuery $query, int $limit, int $least = 1): array
    {
        return RecordSearch::nearly($this->db, $this->asked($context, $query), $query, $limit, $least);
    }

    public function search(SearchContext $context, string $pattern, int $limit): array
    {
        $query = SearchQuery::read(stripslashes(trim($pattern, '%')));

        return array_map(static fn (SearchMatch $match): SearchHit => $match->hit, $this->find($context, $query, $limit) ?: $this->findNearly($context, $query, $limit));
    }
}
