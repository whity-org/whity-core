<?php

declare(strict_types=1);

namespace Whity\Core\Search;

/**
 * Notes about a record that stand in a table of their own, such as what was
 * written on a deal (WHIT-2300). They are looked for inside the query that
 * holds the record's own rule; $where says which of them this caller may read.
 */
final class SearchNotes
{
    /**
     * @param string $table a table of {@see SearchIndex::TEXTS}, with a `tenant_id`
     * @param string $key   its column that names the record
     * @param string $where the notes that may be read, over the alias `n`
     */
    public function __construct(
        public readonly string $table,
        public readonly string $key,
        public readonly string $where,
    ) {
    }

    /** All of one record's notes in one text, for what is shown of why it was found. */
    public function all(string $id, string $tenantId, bool $postgres): string
    {
        $text = SearchIndex::text($this->table, 'n');
        $join = $postgres ? "STRING_AGG({$text}, ' ')" : "GROUP_CONCAT({$text}, ' ')";

        return "(SELECT SUBSTR({$join}, 1, 100000) FROM {$this->table} n WHERE n.tenant_id = {$tenantId} AND n.{$this->key} = {$id} AND {$this->where})";
    }
}
