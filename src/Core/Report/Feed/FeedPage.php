<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

/**
 * One page of a dataset: the rows, and where the page ended when more may
 * follow (null when this was the last page).
 */
final class FeedPage
{
    /**
     * @param list<array<string, mixed>>         $rows
     * @param array{k: int, u: string|null}|null $next
     */
    public function __construct(
        public readonly array $rows,
        public readonly ?array $next,
    ) {
    }
}
