<?php

declare(strict_types=1);

namespace Whity\Core\Search;

/**
 * A field that stands on another table's record, such as a deal's customer
 * (WHIT-2300). Its records are looked up first, once for every source that
 * needs them. The table has a `tenant_id`, and `$records->params` its `:tenant_id`.
 */
final class SearchLink
{
    /**
     * @param string       $table  where the text is
     * @param string       $column the text
     * @param string       $key    the column there that $from hold
     * @param list<string> $from   the source's own columns that name it, any of them
     */
    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly string $key,
        public readonly array $from,
    ) {
    }
}
