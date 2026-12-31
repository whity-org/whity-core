<?php

declare(strict_types=1);

namespace Whity\Sdk\Sales;

/**
 * Sales orders, for a plugin (SDK 1.218, WHIT-1584, design section 31 §3.8).
 * A till, an online shop or a booking plugin reads the workspace's orders and
 * takes new ones; core then reserves the goods, and people deliver and
 * invoice them in parts on the order's page.
 *
 * Get it from {@see \Whity\Sdk\Context\PluginScope::sales()} (SDK 1.293):
 *
 *     $order = \Whity\app(PluginContext::class)->for($this)->sales()->create($data, $profileId, 'till-981');
 *
 * There the reference in {@see create()} is your plugin's own. The older way,
 * the container (`\Whity\app(SalesOrders::class)`), can't tell plugins apart:
 * two that use the same reference there share one order.
 *
 * It works in the workspace the call runs in; with none, it throws
 * {@see SalesOrderRefused} `no_workspace`.
 */
interface SalesOrders
{
    /**
     * Newest first, without lines. `filter`: `status` (`open`,
     * `partly_delivered`, `delivered`, `invoiced`, `cancelled`), `contactId`,
     * `dealId`, `quoteId`.
     *
     * @param array{status?: string, contactId?: int, dealId?: int, quoteId?: int} $filter
     * @return list<SalesOrder>
     * @throws SalesOrderRefused
     */
    public function list(array $filter = [], int $limit = 50, int $offset = 0): array;

    /** The order with its lines, or null when there is none here. */
    public function get(int $orderId): ?SalesOrder;

    /**
     * Takes an order, as a person holding `sales_orders:write`. `data`:
     * `contactId` (a customer), `dealId`, `locationId` (the place it ships
     * from; null for no stock; the workspace's only place when left out),
     * `orderDate`, `expectedOn`, `currency`, `pricesIncludeTax`,
     * `customerRef`, `notes`, and `lines` (each `variantId` or `description`,
     * `quantity` as text such as "2.5", `unit`, `priceMinor`, `discountBp`,
     * `taxBp`, `taxCategory`). `externalRef` makes it idempotent: the same
     * reference again answers the order it made. From
     * {@see \Whity\Sdk\Context\PluginScope::sales()} that is your plugin's
     * order, never another plugin's, and `sourcePlugin` names your plugin. An
     * order you took through the container isn't known there, because nobody
     * noted whose it was: retry it the way you took it.
     *
     * @param array<string, mixed> $data
     * @throws SalesOrderRefused
     */
    public function create(array $data, int $actingProfileId, string $externalRef): SalesOrder;
}
