<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\Sales\SalesOrder;
use Whity\Sdk\Sales\SalesOrderLine;
use Whity\Sdk\Sales\SalesOrderRefused;
use Whity\Sdk\Sales\SalesOrders;

/**
 * Sales orders in memory, for a plugin's tests (SDK (working)). The host's
 * promises: one order per reference, `SO-0001` numbers, totals worked out per
 * line (no tax rounding by rate, no stock):
 *
 *     $orders = new FakeSalesOrders(customers: [41]);
 *     $order = $orders->create(['contactId' => 41, 'lines' => [
 *         ['description' => 'Gift box', 'quantity' => '2', 'priceMinor' => 1500],
 *     ]], actingProfileId: 7, externalRef: 'till-981');
 *
 * People: pass `$writers` (profile ids holding `sales_orders:write`) to check
 * who may act; without it anyone may. Only contacts in `$customers` are
 * customers; empty means every contact is.
 */
final class FakeSalesOrders implements SalesOrders
{
    /** @var array<int, SalesOrder> */
    private array $orders = [];
    /** @var array<string, int> reference => order id */
    private array $refs = [];
    private int $next = 1;

    /**
     * @param list<int> $customers
     * @param list<int>|null $writers
     */
    public function __construct(
        private readonly array $customers = [],
        private readonly ?array $writers = null,
        private readonly string $currency = 'USD',
        private readonly string $today = '2026-12-10',
    ) {
    }

    public function list(array $filter = [], int $limit = 50, int $offset = 0): array
    {
        $out = array_values(array_filter(array_reverse($this->orders, true), static fn (SalesOrder $o): bool =>
            (!isset($filter['status']) || $o->status === $filter['status'])
            && (!isset($filter['contactId']) || $o->contactId === $filter['contactId'])
            && (!isset($filter['dealId']) || $o->dealId === $filter['dealId'])
            && (!isset($filter['quoteId']) || $o->quoteId === $filter['quoteId'])));

        return array_map(
            static fn (SalesOrder $o): SalesOrder => new SalesOrder(
                $o->id, $o->number, $o->status, $o->contactId, $o->dealId, $o->quoteId, $o->locationId, $o->orderDate, $o->currency,
                $o->subtotalMinor, $o->taxMinor, $o->totalMinor, $o->customerRef, $o->sourcePlugin, []
            ),
            array_slice($out, max(0, $offset), max(1, min(200, $limit)))
        );
    }

    public function get(int $orderId): ?SalesOrder
    {
        return $this->orders[$orderId] ?? null;
    }

    public function create(array $data, int $actingProfileId, string $externalRef): SalesOrder
    {
        if ($this->writers !== null && !in_array($actingProfileId, $this->writers, true)) {
            throw new SalesOrderRefused('You need permission to take sales orders', SalesOrderRefused::NOT_ALLOWED);
        }
        if ($externalRef === '' || strlen($externalRef) > 100) {
            throw new SalesOrderRefused('externalRef is text of up to 100 characters', SalesOrderRefused::INVALID, 'externalRef');
        }
        if (isset($this->refs[$externalRef])) {
            $o = $this->orders[$this->refs[$externalRef]];

            return new SalesOrder(
                $o->id, $o->number, $o->status, $o->contactId, $o->dealId, $o->quoteId, $o->locationId, $o->orderDate, $o->currency,
                $o->subtotalMinor, $o->taxMinor, $o->totalMinor, $o->customerRef, $o->sourcePlugin, $o->lines, true
            );
        }
        $contactId = $data['contactId'] ?? null;
        if (!is_int($contactId) || ($this->customers !== [] && !in_array($contactId, $this->customers, true))) {
            throw new SalesOrderRefused('contactId is a customer here', SalesOrderRefused::INVALID, 'contactId');
        }
        $raw = $data['lines'] ?? null;
        if (!is_array($raw) || $raw === [] || !array_is_list($raw)) {
            throw new SalesOrderRefused('lines is a list of 1 to 300 lines', SalesOrderRefused::INVALID, 'lines');
        }
        $id = $this->next++;
        $lines = [];
        $subtotal = 0;
        $tax = 0;
        foreach ($raw as $i => $l) {
            $description = is_array($l) && is_string($l['description'] ?? null) ? $l['description'] : '';
            $variant = is_array($l) && is_int($l['variantId'] ?? null) ? $l['variantId'] : null;
            if ($description === '' && $variant === null) {
                throw new SalesOrderRefused('lines[' . $i . '] needs an item or a description', SalesOrderRefused::INVALID, 'lines');
            }
            $quantity = is_string($l['quantity'] ?? null) ? $l['quantity'] : '1';
            $price = is_int($l['priceMinor'] ?? null) ? $l['priceMinor'] : 0;
            $discount = is_int($l['discountBp'] ?? null) ? $l['discountBp'] : 0;
            $taxBp = is_int($l['taxBp'] ?? null) ? $l['taxBp'] : 0;
            $gross = (int) round((float) $quantity * $price);
            $net = $gross - intdiv($gross * $discount + 5000, 10000);
            $subtotal += $net;
            $tax += intdiv($net * $taxBp + 5000, 10000);
            $lines[] = new SalesOrderLine(
                $id * 1000 + $i + 1, $variant, is_string($l['unit'] ?? null) ? $l['unit'] : null, $description !== '' ? $description : 'Item ' . $variant,
                $quantity, '0', '0', $variant !== null, $price, $discount, $taxBp, $net
            );
        }
        $this->orders[$id] = new SalesOrder(
            $id, sprintf('SO-%04d', $id), SalesOrder::OPEN, $contactId,
            is_int($data['dealId'] ?? null) ? $data['dealId'] : null, null,
            is_int($data['locationId'] ?? null) ? $data['locationId'] : null,
            is_string($data['orderDate'] ?? null) ? $data['orderDate'] : $this->today,
            is_string($data['currency'] ?? null) ? strtoupper($data['currency']) : $this->currency,
            $subtotal, $tax, $subtotal + $tax, is_string($data['customerRef'] ?? null) ? $data['customerRef'] : '', null, $lines,
        );
        $this->refs[$externalRef] = $id;

        return $this->orders[$id];
    }
}
