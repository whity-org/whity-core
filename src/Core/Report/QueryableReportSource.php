<?php

declare(strict_types=1);

namespace Whity\Core\Report;

/**
 * A report source that takes the reader's choices (WHIT-1461): dates, a
 * branch, a basis. The documents source has none; the money reports have
 * several, and a profit and loss printed for "this month" when the reader was
 * looking at March would be a document that lies.
 *
 * {@see withQuery()} answers a copy bound to the query and never changes the
 * registered source, which every request shares. A value it cannot use is an
 * {@see InvalidReportQueryException}, shown to the caller as it is written.
 */
interface QueryableReportSource extends ReportSourceInterface
{
    /**
     * The query keys this source reads, for the catalogue: `from`, `to`,
     * `as_of`, `ou_id`, `basis`.
     *
     * @return list<string>
     */
    public function queryKeys(): array;

    /**
     * @param array<string, string> $query
     * @param string                $language the reader's, for names the source prints
     * @throws InvalidReportQueryException
     */
    public function withQuery(array $query, string $language): ReportSourceInterface;
}
