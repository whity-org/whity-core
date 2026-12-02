<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

/**
 * A feed request, parsed and checked against one dataset's declared columns
 * (WHIT-1469, design section 43 §5.2).
 *
 * - `filters` are ANDed comparisons on filterable columns.
 * - `orderByChange` pages by (`updated_at`, key) instead of by key alone; the
 *   only two orders keyset paging keeps stable (DF.6).
 * - `pageSize` is at most 5,000; `remaining` is what is left of a `$top` that
 *   spans more than one page.
 * - `after` is where the previous page ended, from the signed cursor.
 */
final class FeedQuery
{
    /**
     * @param list<FeedFilter>                     $filters
     * @param list<string>|null                    $select  null for every column
     * @param array{k: int, u: string|null}|null   $after
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly bool $orderByChange = false,
        public readonly int $pageSize = 5000,
        public readonly ?int $remaining = null,
        public readonly ?array $after = null,
        public readonly ?array $select = null,
        public readonly bool $withCount = false,
    ) {
    }

    /** @param array{k: int, u: string|null}|null $after */
    public function withAfter(?array $after): self
    {
        return new self($this->filters, $this->orderByChange, $this->pageSize, $this->remaining, $after, $this->select, $this->withCount);
    }
}
