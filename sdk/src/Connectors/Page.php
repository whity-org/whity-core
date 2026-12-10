<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/** One page of changes from {@see Connector::pull()} (SDK 1.214). */
final class Page
{
    /**
     * @param list<OutsideRecord> $records
     * @param string|null         $cursor  what to ask with next time; null keeps the one asked with
     * @param bool                $more    whether another page is ready now
     */
    public function __construct(
        public readonly array $records,
        public readonly ?string $cursor,
        public readonly bool $more = false,
    ) {
    }
}
