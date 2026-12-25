<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

/**
 * A subject whose recorded content can be read on the route page (WHIT-2039):
 * an invoice, a purchase order, a join request. Whoever decides sees what they
 * decide on there, whether or not they may open the record itself.
 *
 * A form submission has its own questions and answers, and a document its pages,
 * so neither implements it.
 */
interface RouteSubjectContentInterface
{
    /**
     * The permission that shows this record's amounts elsewhere in Whity, for
     * stock values and what purchases cost. Somebody asked to decide sees them
     * without it. Null when the amounts are for everyone who may open the route.
     */
    public function valuePermission(): ?string;

    /**
     * Puts what a version recorded on the sheet. Only from `$recorded`, never
     * from the record as it is now: an act is made on that version. A name may
     * be looked up for an id the version recorded.
     *
     * @param array<string, mixed> $recorded what {@see RouteSubjectProviderInterface::snapshot()} answered then
     */
    public function describe(int $tenantId, array $recorded, RouteContentSheet $sheet): void;
}
