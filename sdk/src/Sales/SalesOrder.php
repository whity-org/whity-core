<?php

declare(strict_types=1);

namespace Whity\Sdk\Sales;

/**
 * One sales order as it stands (SDK (working), WHIT-1584). Money is minor units
 * of `currency`; quantities are decimal text in each line's unit.
 */
final class SalesOrder
{
    public const OPEN = 'open';
    public const PARTLY_DELIVERED = 'partly_delivered';
    public const DELIVERED = 'delivered';
    public const INVOICED = 'invoiced';
    public const CANCELLED = 'cancelled';

    /**
     * @param string $number `SO-0042`
     * @param ?int $locationId the place it ships from; null when it keeps no stock
     * @param list<SalesOrderLine> $lines empty in a list
     * @param bool $repeated true when {@see SalesOrders::create()} answered an order made before for the same reference
     */
    public function __construct(
        public readonly int $id,
        public readonly string $number,
        public readonly string $status,
        public readonly int $contactId,
        public readonly ?int $dealId,
        public readonly ?int $quoteId,
        public readonly ?int $locationId,
        public readonly string $orderDate,
        public readonly string $currency,
        public readonly int $subtotalMinor,
        public readonly int $taxMinor,
        public readonly int $totalMinor,
        public readonly string $customerRef,
        public readonly ?string $sourcePlugin,
        public readonly array $lines,
        public readonly bool $repeated = false,
    ) {
    }
}
