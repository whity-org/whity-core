<?php

declare(strict_types=1);

namespace Whity\Core\Sales;

use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\Invoices;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Crm\DealViewer;
use Whity\Core\Db\DbBool;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Inventory\InventoryWorkspace;
use Whity\Core\Inventory\ItemService;
use Whity\Core\Inventory\Reservations;
use Whity\Core\Inventory\StockLedger;
use Whity\Core\Inventory\UnitCatalog;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\Inventory\Quantity;
use Whity\Sdk\Sql\SequenceAllocator;

/**
 * Sales orders: what a customer ordered, between the quote and the invoice
 * (WHIT-1584, design section 31 §3.8, register IV.9 and IV.13).
 *
 * 1. Taken: from an accepted quote ({@see SalesOrderQuoteConversion}) or
 *    directly. Lines are an item variant or a free line, as on a quote. The
 *    order names its customer, the deal and quote it came from, and the place
 *    it ships from. With a place (inventory on), every goods line reserves
 *    its quantity there at once.
 * 2. Delivered, in one go or in parts: each delivery is a note (`DN-0001`).
 *    Goods lines from a place post `place → customer` moves in one batch and
 *    use the reservation. Free and service lines need no delivery.
 * 3. Invoiced, in one go or in parts: each invoice is a draft in core
 *    accounting, made from what is delivered and not yet invoiced (or the
 *    quantities asked for). A cancelled draft gives its lines back.
 * 4. Status follows from the lines: `open`, `partly_delivered`, `delivered`,
 *    `invoiced` (everything delivered and invoiced) or `cancelled`. An order
 *    with nothing delivered or invoiced can be cancelled; that releases what
 *    it holds.
 *
 * QUANTITIES are whole steps of each line's own unit (IV.3); `base_quantity`
 * is the ordered amount in the item's base unit, and each delivery records
 * how much base it moved, the last one taking what rounding leaves.
 *
 * MONEY is minor units in the order's currency (CU.1-CU.4), worked out as on
 * a quote ({@see Quotes::lineAmount()}, {@see Quotes::totals()}).
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class SalesOrders
{
    public const STATUSES = ['open', 'partly_delivered', 'delivered', 'invoiced', 'cancelled'];
    public const MAX_LINES = 300;
    /** What a reservation and a stock move name as their source. */
    public const SOURCE = 'sales_order';
    public const DELIVERY_SOURCE = 'sales_delivery';
    /** Free lines keep up to three decimals ("2.5 hours"), as on a quote. */
    private const FREE_DECIMALS = 3;

    private const COLUMNS = 'o.id, o.number, o.status, o.contact_id, o.deal_id, o.quote_id, o.location_id, o.order_date, o.expected_on, o.currency,
        o.prices_include_tax, o.subtotal_minor, o.tax_minor, o.total_minor, o.customer_ref, o.notes, o.source_plugin, o.created_by_profile_id,
        o.agent_id, o.on_behalf_of_profile_id, o.cancelled_by_profile_id, o.cancel_reason, o.delivered_at, o.invoiced_at, o.cancelled_at,
        o.created_at, o.updated_at';

    private ?Invoices $invoices = null;

    /**
     * @param \Closure(int): string $defaultCurrency the workspace's currency
     * @param \Closure(int): \DateTimeImmutable|null $clock
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly InventoryWorkspace $workspace,
        private readonly ItemService $items,
        private readonly UnitCatalog $units,
        private readonly StockLedger $ledger,
        private readonly Reservations $reservations,
        private readonly SequenceAllocator $sequences,
        private readonly \Closure $defaultCurrency,
        private readonly ?HookManager $hooks = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /** Core accounting, wired once it is built: invoicing from an order needs it. */
    public function useInvoices(Invoices $invoices): void
    {
        $this->invoices = $invoices;
    }

    public function canInvoice(): bool
    {
        return $this->invoices !== null;
    }

    // ── taking an order ──────────────────────────────────────────────────

    /**
     * Takes an order directly.
     *
     * @param array<string, mixed> $data `contact_id`, `deal_id`, `location_id` (null for no stock; left out, the workspace's
     *     only place when it has one), `order_date`, `expected_on`, `currency`, `prices_include_tax`, `customer_ref`, `notes`,
     *     `lines` (each `variant_id` or `description`, `quantity`, `unit`, `price_minor`, `discount_bp`, `tax_bp`, `tax_category`)
     * @param array{agent_id?: ?int, on_behalf_of?: ?int, idempotency_key?: ?string, source_plugin?: ?string, quote_id?: ?int, quote_line_ids?: list<?int>} $meta
     * @param ?DealViewer $viewer which deals the person choosing `deal_id` sees; all when left out
     * @return array{order: array<string, mixed>, repeated: bool}
     */
    public function create(int $tenantId, ?int $actor, array $data, array $meta = [], ?DealViewer $viewer = null): array
    {
        $key = $meta['idempotency_key'] ?? null;
        if ($key !== null && ($key === '' || strlen($key) > 128)) {
            throw SalesRejectedException::field('idempotency_key', 'idempotency_key is text of up to 128 characters');
        }
        if (is_string($key) && ($done = $this->idByKey($tenantId, $key)) !== null) {
            return ['order' => $this->get($tenantId, $done), 'repeated' => true];
        }
        $lines = $this->lines($tenantId, $data['lines'] ?? null);
        $head = $this->head($tenantId, $data, $lines, $viewer);
        $quoteLines = $meta['quote_line_ids'] ?? [];

        try {
            $id = $this->db->transaction(function () use ($tenantId, $actor, $head, $lines, $meta, $key, $quoteLines): int {
                $number = sprintf('SO-%04d', $this->sequences->next($tenantId, 'sales:order'));
                $id = $this->db->insert(
                    "INSERT INTO sales_orders (tenant_id, number, status, contact_id, deal_id, quote_id, location_id, order_date, expected_on, currency,
                            prices_include_tax, customer_ref, notes, idempotency_key, source_plugin, created_by_profile_id, agent_id, on_behalf_of_profile_id)
                     VALUES (:tenant_id, :number, 'open', :contact_id, :deal_id, :quote_id, :location_id, :order_date, :expected_on, :currency,
                            :inclusive, :customer_ref, :notes, :key, :plugin, :actor, :agent_id, :on_behalf_of)",
                    [
                        ':tenant_id' => $tenantId, ':number' => $number, ':contact_id' => $head['contact_id'], ':deal_id' => $head['deal_id'],
                        ':quote_id' => InventoryDb::int($meta['quote_id'] ?? null), ':location_id' => $head['location_id'],
                        ':order_date' => $head['order_date'], ':expected_on' => $head['expected_on'], ':currency' => $head['currency'],
                        ':inclusive' => $head['prices_include_tax'], ':customer_ref' => $head['customer_ref'], ':notes' => $head['notes'],
                        ':key' => $key, ':plugin' => is_string($meta['source_plugin'] ?? null) ? $meta['source_plugin'] : null, ':actor' => $actor,
                        ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null), ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
                    ]
                );
                $this->writeLines($tenantId, $id, $lines, $head['prices_include_tax'], $quoteLines);
                $this->reserveAll($tenantId, $id, $head['location_id'], $actor);
                $this->event(Events::SALES_ORDER_CREATED, $tenantId, $id, $actor);

                return $id;
            });
        } catch (\PDOException $e) {
            if (is_string($key) && InventoryDb::isUniqueViolation($e) && ($done = $this->idByKey($tenantId, $key)) !== null) {
                return ['order' => $this->get($tenantId, $done), 'repeated' => true];
            }
            throw $e;
        }

        return ['order' => $this->get($tenantId, $id), 'repeated' => false];
    }

    /**
     * Takes an order from an accepted quote: its customer, deal, currency and
     * lines. Called by {@see SalesOrderQuoteConversion} inside the quote's
     * conversion transaction; the place is the workspace's only one, if any.
     *
     * @return array<string, mixed> the order
     */
    public function fromQuote(int $tenantId, int $quoteId, ?int $actor): array
    {
        $quote = $this->db->one(
            'SELECT id, number, contact_id, deal_id, currency, prices_include_tax, notes FROM sales_quotes WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $quoteId]
        ) ?? throw SalesRejectedException::notFound('Quote');
        $rows = $this->db->all(
            'SELECT l.id, l.variant_id, l.description, l.quantity, l.quantity_decimals, l.price_minor, l.discount_bp, l.tax_category, l.tax_bp, u.code AS unit
               FROM sales_quote_lines l LEFT JOIN inv_units u ON u.tenant_id = l.tenant_id AND u.id = l.unit_id
              WHERE l.tenant_id = :tenant_id AND l.quote_id = :quote_id ORDER BY l.position, l.id',
            [':tenant_id' => $tenantId, ':quote_id' => $quoteId]
        );
        $lines = [];
        $quoteLines = [];
        foreach ($rows as $r) {
            $line = [
                'description' => (string) $r['description'],
                'quantity' => (new Quantity((int) $r['quantity'], (int) $r['quantity_decimals']))->toDecimal(),
                'price_minor' => (int) $r['price_minor'], 'discount_bp' => (int) $r['discount_bp'],
                'tax_category' => (string) $r['tax_category'], 'tax_bp' => (int) $r['tax_bp'],
            ];
            if ($r['variant_id'] !== null) {
                $line['variant_id'] = (int) $r['variant_id'];
                $line['unit'] = is_string($r['unit']) ? $r['unit'] : null;
            }
            $lines[] = $line;
            $quoteLines[] = (int) $r['id'];
        }

        return $this->create($tenantId, $actor, [
            'contact_id' => (int) $quote['contact_id'],
            'deal_id' => InventoryDb::int($quote['deal_id']),
            'currency' => (string) $quote['currency'],
            'prices_include_tax' => DbBool::of($quote['prices_include_tax']),
            'customer_ref' => '',
            'notes' => trim('Quote ' . $quote['number'] . "\n" . $quote['notes']),
            'lines' => $lines,
        ], ['quote_id' => $quoteId, 'quote_line_ids' => $quoteLines, 'idempotency_key' => 'quote:' . $quoteId])['order'];
    }

    /**
     * Changes an order nothing has been delivered or invoiced against: any
     * head field, and its lines (the whole list). Reservations follow.
     *
     * @param array<string, mixed> $changes
     * @param ?DealViewer $viewer which deals the person choosing `deal_id` sees; all when left out
     * @return array<string, mixed>
     */
    public function update(int $tenantId, int $id, ?int $actor, array $changes, ?DealViewer $viewer = null): array
    {
        return $this->db->transaction(function () use ($tenantId, $id, $actor, $changes, $viewer): array {
            $order = $this->locked($tenantId, $id);
            if ($order['status'] !== 'open' || $this->started($tenantId, $id)) {
                throw new SalesRejectedException(
                    $order['status'] === 'cancelled' ? 'This order was cancelled' : 'Part of this order has been delivered or invoiced, so it can\'t be changed',
                    409,
                    ['code' => $order['status'] === 'cancelled' ? 'order_cancelled' : 'started']
                );
            }
            $lines = array_key_exists('lines', $changes) ? $this->lines($tenantId, $changes['lines']) : null;
            $current = [
                'contact_id' => (int) $order['contact_id'], 'deal_id' => InventoryDb::int($order['deal_id']),
                'location_id' => InventoryDb::int($order['location_id']), 'order_date' => substr((string) $order['order_date'], 0, 10),
                'expected_on' => is_string($order['expected_on']) ? substr($order['expected_on'], 0, 10) : null,
                'currency' => (string) $order['currency'], 'prices_include_tax' => DbBool::of($order['prices_include_tax']),
                'customer_ref' => (string) $order['customer_ref'], 'notes' => (string) $order['notes'],
            ];
            // The deal it is already on stays, also when this person doesn't see it.
            $sameDeal = ($changes['deal_id'] ?? null) === $current['deal_id'] || !array_key_exists('deal_id', $changes);
            $head = $this->head($tenantId, $changes + $current, $lines ?? $this->storedLines($tenantId, $id), $sameDeal ? null : $viewer);
            $this->db->run(
                'UPDATE sales_orders SET contact_id = :contact_id, deal_id = :deal_id, location_id = :location_id, order_date = :order_date,
                        expected_on = :expected_on, currency = :currency, prices_include_tax = :inclusive, customer_ref = :customer_ref, notes = :notes,
                        updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id',
                [
                    ':contact_id' => $head['contact_id'], ':deal_id' => $head['deal_id'], ':location_id' => $head['location_id'],
                    ':order_date' => $head['order_date'], ':expected_on' => $head['expected_on'], ':currency' => $head['currency'],
                    ':inclusive' => $head['prices_include_tax'], ':customer_ref' => $head['customer_ref'], ':notes' => $head['notes'],
                    ':tenant_id' => $tenantId, ':id' => $id,
                ]
            );
            $this->reservations->release($tenantId, self::SOURCE, $id);
            if ($lines !== null) {
                $this->db->run('DELETE FROM sales_order_lines WHERE tenant_id = :tenant_id AND order_id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
                $this->writeLines($tenantId, $id, $lines, $head['prices_include_tax'], []);
            } else {
                $this->writeTotals($tenantId, $id, $head['prices_include_tax']);
            }
            $this->reserveAll($tenantId, $id, $head['location_id'], $actor);

            return $this->get($tenantId, $id);
        });
    }

    // ── delivering ───────────────────────────────────────────────────────

    /**
     * Delivers some or all of what is left. With no `lines`, everything left
     * of every goods line goes.
     *
     * @param list<mixed>|null $rawLines each `line_id` and `quantity` (decimal, in the line's unit)
     * @param array{agent_id?: ?int, on_behalf_of?: ?int, idempotency_key?: ?string} $meta
     * @return array{order: array<string, mixed>, delivery: array<string, mixed>, repeated: bool}
     */
    public function deliver(int $tenantId, int $id, ?int $actor, ?array $rawLines = null, string $note = '', ?string $deliveredOn = null, array $meta = []): array
    {
        $key = $meta['idempotency_key'] ?? null;
        if ($key !== null && ($key === '' || strlen($key) > 128)) {
            throw SalesRejectedException::field('idempotency_key', 'idempotency_key is text of up to 128 characters');
        }
        $on = $this->date($deliveredOn, 'delivered_on') ?? $this->today($tenantId);

        try {
            return $this->db->transaction(function () use ($tenantId, $id, $actor, $rawLines, $note, $on, $meta, $key): array {
                $order = $this->locked($tenantId, $id);
                if (is_string($key) && ($done = $this->db->one(
                    'SELECT id FROM sales_deliveries WHERE tenant_id = :tenant_id AND idempotency_key = :key',
                    [':tenant_id' => $tenantId, ':key' => $key]
                )) !== null) {
                    return ['order' => $this->get($tenantId, $id), 'delivery' => $this->delivery($tenantId, (int) $done['id']), 'repeated' => true];
                }
                if ($order['status'] === 'cancelled') {
                    throw new SalesRejectedException('This order was cancelled', 409, ['code' => 'order_cancelled']);
                }
                $lines = $this->lineRows($tenantId, $id);
                $byId = [];
                foreach ($lines as $l) {
                    $byId[$l['id']] = $l;
                }
                $wanted = [];
                if ($rawLines === null || $rawLines === []) {
                    foreach ($lines as $l) {
                        if ($l['needs_delivery'] && $l['quantity'] > $l['delivered']) {
                            $wanted[$l['id']] = $l['quantity'] - $l['delivered'];
                        }
                    }
                    if ($wanted === []) {
                        throw new SalesRejectedException('Everything on this order has been delivered', 409, ['code' => 'all_delivered']);
                    }
                } else {
                    if (count($rawLines) > self::MAX_LINES) {
                        throw SalesRejectedException::field('lines', 'Deliver 1 to ' . self::MAX_LINES . ' lines');
                    }
                    foreach ($rawLines as $i => $raw) {
                        $field = 'lines[' . $i . ']';
                        $lineId = is_array($raw) ? ($raw['line_id'] ?? null) : null;
                        $line = is_int($lineId) ? ($byId[$lineId] ?? null) : null;
                        if ($line === null) {
                            throw SalesRejectedException::field($field, $field . '.line_id is not a line of this order', 422, 'line_gone');
                        }
                        if (!$line['needs_delivery']) {
                            throw SalesRejectedException::field($field, $field . ': ' . $line['description'] . ' needs no delivery', 422, 'needs_no_delivery', ['name' => (string) $line['description']]);
                        }
                        $steps = $this->steps($raw['quantity'] ?? null, $line['quantity_decimals'], $field . '.quantity', (string) $line['description']);
                        if ($steps === 0) {
                            continue;
                        }
                        $after = $line['delivered'] + ($wanted[$line['id']] ?? 0) + $steps;
                        if ($after > $line['quantity']) {
                            throw new SalesRejectedException(
                                $field . ': that is more ' . $line['description'] . ' than is left to deliver',
                                409,
                                ['field' => $field . '.quantity', 'code' => 'over_delivery', 'name' => (string) $line['description']]
                            );
                        }
                        $wanted[$line['id']] = ($wanted[$line['id']] ?? 0) + $steps;
                    }
                    if ($wanted === []) {
                        throw SalesRejectedException::field('lines', 'Deliver more than 0 of at least one line', 422, 'nothing_chosen');
                    }
                }

                $number = sprintf('DN-%04d', $this->sequences->next($tenantId, 'sales:delivery'));
                $locationId = InventoryDb::int($order['location_id']);
                $deliveryId = $this->db->insert(
                    'INSERT INTO sales_deliveries (tenant_id, order_id, number, location_id, delivered_on, note, idempotency_key, created_by_profile_id,
                            agent_id, on_behalf_of_profile_id)
                     VALUES (:tenant_id, :order_id, :number, :location_id, :on, :note, :key, :actor, :agent_id, :on_behalf_of)',
                    [
                        ':tenant_id' => $tenantId, ':order_id' => $id, ':number' => $number, ':location_id' => $locationId, ':on' => $on,
                        ':note' => mb_substr(trim($note), 0, 1000), ':key' => $key, ':actor' => $actor,
                        ':agent_id' => InventoryDb::int($meta['agent_id'] ?? null), ':on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
                    ]
                );
                $moves = [];
                foreach ($wanted as $lineId => $steps) {
                    $line = $byId[$lineId];
                    $base = null;
                    if ($line['variant_id'] !== null && $line['base_quantity'] !== null) {
                        // The last delivery takes what rounding left, so the base moved adds up to the base ordered.
                        $base = $line['delivered'] + $steps >= $line['quantity']
                            ? $line['base_quantity'] - $line['base_delivered']
                            : intdiv($steps * $line['base_quantity'], max(1, $line['quantity']));
                    }
                    $this->db->run(
                        'INSERT INTO sales_delivery_lines (tenant_id, delivery_id, order_line_id, quantity, base_quantity)
                         VALUES (:tenant_id, :delivery_id, :line_id, :quantity, :base)',
                        [':tenant_id' => $tenantId, ':delivery_id' => $deliveryId, ':line_id' => $lineId, ':quantity' => $steps, ':base' => $base]
                    );
                    $this->db->run(
                        'UPDATE sales_order_lines SET delivered_quantity = delivered_quantity + :steps, updated_at = CURRENT_TIMESTAMP
                          WHERE tenant_id = :tenant_id AND order_id = :order_id AND id = :id',
                        [':steps' => $steps, ':tenant_id' => $tenantId, ':order_id' => $id, ':id' => $lineId]
                    );
                    if ($locationId !== null && $base !== null && $base > 0) {
                        $this->reservations->use($tenantId, self::SOURCE, $id, $lineId, $base);
                        $moves[] = [
                            'variant_id' => (int) $line['variant_id'], 'from_location_id' => $locationId, 'to_location_id' => $this->customerPlace($tenantId),
                            'steps' => $base, 'entered_unit_id' => $line['unit_id'], 'entered_quantity' => $steps, 'note' => '',
                            'source_line_id' => $lineId, 'reason_code' => '',
                        ];
                    }
                }
                if ($moves !== []) {
                    try {
                        $posted = $this->ledger->postSteps($tenantId, $actor, $moves, [
                            'source_type' => self::DELIVERY_SOURCE, 'source_id' => $deliveryId, 'note' => $order['number'] . ' ' . $number,
                            // Far east of UTC, noon today is more than a day ahead just after midnight, which stock refuses as the future.
                            'occurred_at' => $on === $this->today($tenantId) && $on . ' 12:00:00' > gmdate('Y-m-d H:i:s', time() + 86400) ? null : $on . ' 12:00:00',
                            'agent_id' => InventoryDb::int($meta['agent_id'] ?? null), 'on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
                        ]);
                    } catch (InventoryRejectedException $e) {
                        throw new SalesRejectedException($e->clientMessage, $e->status, $e->extra);
                    }
                    $this->db->run(
                        'UPDATE sales_deliveries SET batch_key = :batch WHERE tenant_id = :tenant_id AND id = :id',
                        [':batch' => $posted['batch_key'], ':tenant_id' => $tenantId, ':id' => $deliveryId]
                    );
                }
                $this->settle($tenantId, $id);
                $this->event(Events::SALES_ORDER_DELIVERED, $tenantId, $id, $actor, ['delivery_id' => $deliveryId, 'delivery_number' => $number]);

                return ['order' => $this->get($tenantId, $id), 'delivery' => $this->delivery($tenantId, $deliveryId), 'repeated' => false];
            });
        } catch (HookVetoException $e) {
            throw new SalesRejectedException($e->reason(), 409, ['code' => 'vetoed']);
        }
    }

    // ── invoicing ────────────────────────────────────────────────────────

    /**
     * Makes a draft invoice from the order. With no `lines`: what is
     * delivered and not yet invoiced of each goods line, and what is not yet
     * invoiced of each line that needs no delivery.
     *
     * @param list<mixed>|null $rawLines each `line_id` and `quantity` (decimal, in the line's unit)
     * @param array{agent_id?: ?int, on_behalf_of?: ?int, idempotency_key?: ?string} $meta
     * @return array{order: array<string, mixed>, invoice: array<string, mixed>, repeated: bool}
     */
    public function invoice(int $tenantId, int $id, ?int $actor, ?array $rawLines = null, array $meta = []): array
    {
        $invoices = $this->invoices ?? throw new SalesRejectedException('Invoicing is not available in this workspace', 409, ['code' => 'no_invoicing']);
        $key = $meta['idempotency_key'] ?? null;
        if ($key !== null && ($key === '' || strlen($key) > 100)) {
            throw SalesRejectedException::field('idempotency_key', 'idempotency_key is text of up to 100 characters');
        }

        try {
            return $this->db->transaction(function () use ($tenantId, $id, $actor, $rawLines, $meta, $key, $invoices): array {
                $order = $this->locked($tenantId, $id);
                $external = is_string($key) ? 'sales_order:' . $id . ':' . $key : null;
                if ($external !== null && ($done = $this->db->one(
                    'SELECT id FROM acc_invoices WHERE tenant_id = :tenant_id AND external_ref = :ref',
                    [':tenant_id' => $tenantId, ':ref' => $external]
                )) !== null) {
                    return ['order' => $this->get($tenantId, $id), 'invoice' => $invoices->get($tenantId, (int) $done['id']), 'repeated' => true];
                }
                if ($order['status'] === 'cancelled') {
                    throw new SalesRejectedException('This order was cancelled', 409, ['code' => 'order_cancelled']);
                }
                $base = strtoupper($invoices->baseCurrency($tenantId));
                if (strtoupper((string) $order['currency']) !== $base) {
                    throw new SalesRejectedException("This order is in {$order['currency']}, but the workspace's books are in {$base}", 409, ['code' => 'currency', 'currency' => (string) $order['currency'], 'books' => $base]);
                }
                $this->refreshInvoiced($tenantId, $id);
                $lines = $this->lineRows($tenantId, $id);
                $byId = [];
                foreach ($lines as $l) {
                    $byId[$l['id']] = $l;
                }
                $wanted = [];
                if ($rawLines === null || $rawLines === []) {
                    foreach ($lines as $l) {
                        $ready = ($l['needs_delivery'] ? $l['delivered'] : $l['quantity']) - $l['invoiced'];
                        if ($ready > 0) {
                            $wanted[$l['id']] = $ready;
                        }
                    }
                    if ($wanted === []) {
                        throw new SalesRejectedException(
                            $this->anythingLeftToInvoice($lines) ? 'Nothing delivered is waiting to be invoiced; deliver first, or choose the lines to invoice' : 'Everything on this order has been invoiced',
                            409,
                            ['code' => 'nothing_to_invoice'] + ($this->anythingLeftToInvoice($lines) ? [] : ['all' => true])
                        );
                    }
                } else {
                    if (count($rawLines) > self::MAX_LINES) {
                        throw SalesRejectedException::field('lines', 'Invoice 1 to ' . self::MAX_LINES . ' lines');
                    }
                    foreach ($rawLines as $i => $raw) {
                        $field = 'lines[' . $i . ']';
                        $lineId = is_array($raw) ? ($raw['line_id'] ?? null) : null;
                        $line = is_int($lineId) ? ($byId[$lineId] ?? null) : null;
                        if ($line === null) {
                            throw SalesRejectedException::field($field, $field . '.line_id is not a line of this order', 422, 'line_gone');
                        }
                        $steps = $this->steps($raw['quantity'] ?? null, $line['quantity_decimals'], $field . '.quantity', (string) $line['description']);
                        if ($steps === 0) {
                            continue;
                        }
                        if ($line['invoiced'] + ($wanted[$line['id']] ?? 0) + $steps > $line['quantity']) {
                            throw new SalesRejectedException(
                                $field . ': that is more ' . $line['description'] . ' than is left to invoice',
                                409,
                                ['field' => $field . '.quantity', 'code' => 'over_invoice', 'name' => (string) $line['description']]
                            );
                        }
                        $wanted[$line['id']] = ($wanted[$line['id']] ?? 0) + $steps;
                    }
                    if ($wanted === []) {
                        throw SalesRejectedException::field('lines', 'Invoice more than 0 of at least one line', 422, 'nothing_chosen');
                    }
                }

                $invoiceLines = [];
                foreach ($wanted as $lineId => $steps) {
                    $l = $byId[$lineId];
                    try {
                        // The rate the customer accepted, never one guessed from the category (#3460).
                        $taxCode = $invoices->acceptedTaxCode($tenantId, $l['tax_category'], $l['tax_bp'], (string) $l['description']);
                    } catch (AccountingRejectedException $e) {
                        throw new SalesRejectedException($e->clientMessage, $e->status, $e->extra);
                    }
                    $invoiceLine = [
                        'description' => $l['description'],
                        'quantity' => (new Quantity($steps, $l['quantity_decimals']))->toDecimal(),
                        'unit_price_minor' => $l['price_minor'],
                        'discount_bp' => $l['discount_bp'],
                        'tax_code' => $taxCode,
                    ];
                    if ($l['variant_id'] !== null) {
                        $invoiceLine['variant_id'] = $l['variant_id'];
                        if ($l['unit'] !== null) {
                            $invoiceLine['unit'] = $l['unit'];
                        }
                    }
                    $invoiceLines[] = $invoiceLine;
                }
                try {
                    $invoice = $invoices->create($tenantId, $actor, [
                        'contact_id' => (int) $order['contact_id'],
                        'prices_include_tax' => DbBool::of($order['prices_include_tax']),
                        'notes' => trim('Order ' . $order['number'] . ($order['customer_ref'] !== '' ? ' (' . $order['customer_ref'] . ')' : '')),
                        'lines' => $invoiceLines,
                    ], [
                        'external_ref' => $external, 'quote_id' => InventoryDb::int($order['quote_id']),
                        'agent_id' => InventoryDb::int($meta['agent_id'] ?? null), 'on_behalf_of' => InventoryDb::int($meta['on_behalf_of'] ?? null),
                    ])['invoice'];
                } catch (AccountingRejectedException $e) {
                    throw new SalesRejectedException($e->clientMessage, $e->status, $e->extra);
                }
                $invoiceId = (int) $invoice['id'];
                $this->db->run(
                    'UPDATE acc_invoices SET sales_order_id = :order_id, deal_id = COALESCE(deal_id, :deal_id) WHERE tenant_id = :tenant_id AND id = :id',
                    [':order_id' => $id, ':deal_id' => InventoryDb::int($order['deal_id']), ':tenant_id' => $tenantId, ':id' => $invoiceId]
                );
                foreach ($wanted as $lineId => $steps) {
                    $this->db->run(
                        'INSERT INTO sales_order_invoice_lines (tenant_id, order_id, order_line_id, invoice_id, quantity)
                         VALUES (:tenant_id, :order_id, :line_id, :invoice_id, :quantity)',
                        [':tenant_id' => $tenantId, ':order_id' => $id, ':line_id' => $lineId, ':invoice_id' => $invoiceId, ':quantity' => $steps]
                    );
                }
                $this->settle($tenantId, $id);
                $this->event(Events::SALES_ORDER_INVOICED, $tenantId, $id, $actor, ['invoice_id' => $invoiceId]);

                return ['order' => $this->get($tenantId, $id), 'invoice' => $invoices->get($tenantId, $invoiceId), 'repeated' => false];
            });
        } catch (HookVetoException $e) {
            throw new SalesRejectedException($e->reason(), 409, ['code' => 'vetoed']);
        }
    }

    // ── cancelling ───────────────────────────────────────────────────────

    /**
     * Cancels an order nothing has been delivered or invoiced against, and
     * releases what it holds.
     *
     * @return array<string, mixed>
     */
    public function cancel(int $tenantId, int $id, ?int $actor, string $reason = ''): array
    {
        return $this->db->transaction(function () use ($tenantId, $id, $actor, $reason): array {
            $order = $this->locked($tenantId, $id);
            if ($order['status'] === 'cancelled') {
                throw new SalesRejectedException('This order is already cancelled', 409, ['code' => 'order_cancelled']);
            }
            $this->refreshInvoiced($tenantId, $id);
            if ($this->started($tenantId, $id)) {
                throw new SalesRejectedException('Part of this order has been delivered or invoiced, so it can\'t be cancelled', 409, ['code' => 'started']);
            }
            $this->reservations->release($tenantId, self::SOURCE, $id);
            $this->db->run(
                "UPDATE sales_orders SET status = 'cancelled', cancelled_at = CURRENT_TIMESTAMP, cancelled_by_profile_id = :actor,
                        cancel_reason = :reason, updated_at = CURRENT_TIMESTAMP
                  WHERE tenant_id = :tenant_id AND id = :id",
                [':actor' => $actor, ':reason' => mb_substr(trim($reason), 0, 500), ':tenant_id' => $tenantId, ':id' => $id]
            );
            $this->event(Events::SALES_ORDER_CANCELLED, $tenantId, $id, $actor);

            return $this->get($tenantId, $id);
        });
    }

    // ── reading ──────────────────────────────────────────────────────────

    /**
     * Newest first, without lines.
     *
     * @param array{status?: ?string, contact_id?: ?int, deal_id?: ?int, quote_id?: ?int} $filter
     * @param string $theirs ` AND …` for the orders of one person's branches, under the alias `o`
     * @return list<array<string, mixed>>
     */
    public function list(int $tenantId, array $filter = [], int $limit = 50, int $offset = 0, string $theirs = ''): array
    {
        $where = [];
        $params = [':tenant_id' => $tenantId];
        if (($filter['status'] ?? null) !== null) {
            if (!in_array($filter['status'], self::STATUSES, true)) {
                throw SalesRejectedException::field('status', 'status is one of ' . implode(', ', self::STATUSES));
            }
            $where[] = 'o.status = :status';
            $params[':status'] = $filter['status'];
        }
        foreach (['contact_id' => 'o.contact_id', 'deal_id' => 'o.deal_id', 'quote_id' => 'o.quote_id'] as $k => $column) {
            if (($filter[$k] ?? null) !== null) {
                $where[] = $column . ' = :' . $k;
                $params[':' . $k] = (int) $filter[$k];
            }
        }
        $rows = $this->db->all(
            'SELECT ' . self::COLUMNS . ', c.name AS contact_name
               FROM sales_orders o JOIN contacts c ON c.tenant_id = o.tenant_id AND c.id = o.contact_id
              WHERE o.tenant_id = :tenant_id' . ($where === [] ? '' : ' AND ' . implode(' AND ', $where)) . $theirs . '
              ORDER BY o.id DESC LIMIT :limit OFFSET :offset',
            $params + [':limit' => max(1, min(200, $limit)), ':offset' => max(0, $offset)]
        );
        $progress = [];
        if ($rows !== []) {
            $ids = implode(',', array_map(static fn (array $r): int => (int) $r['id'], $rows));
            foreach ($this->db->all(
                'SELECT order_id, COUNT(*) AS n,
                        SUM(CASE WHEN needs_delivery THEN quantity ELSE 0 END) AS to_deliver,
                        SUM(CASE WHEN needs_delivery THEN delivered_quantity ELSE 0 END) AS delivered,
                        SUM(line_total_minor) AS total,
                        SUM(CASE WHEN quantity > 0 THEN (line_total_minor * invoiced_quantity) / quantity ELSE 0 END) AS invoiced
                   FROM sales_order_lines WHERE tenant_id = :tenant_id AND order_id IN (' . $ids . ') GROUP BY order_id',
                [':tenant_id' => $tenantId]
            ) as $p) {
                $progress[(int) $p['order_id']] = [(int) $p['n'], (int) $p['to_deliver'], (int) $p['delivered'], (int) $p['total'], (int) $p['invoiced']];
            }
        }

        return array_map(function (array $r) use ($progress): array {
            [$n, $toDeliver, $delivered, $total, $invoiced] = $progress[(int) $r['id']] ?? [0, 0, 0, 0, 0];

            return $this->present($r) + [
                'line_count' => $n,
                'delivered_percent' => $toDeliver > 0 ? (int) floor($delivered * 100 / $toDeliver) : null,
                'invoiced_percent' => $total > 0 ? (int) floor($invoiced * 100 / $total) : 0,
            ];
        }, $rows);
    }

    /**
     * An order as this person sees it: without the title of a deal they don't.
     *
     * @param array<string, mixed> $order
     * @return array<string, mixed>
     */
    public function seenBy(int $tenantId, array $order, DealViewer $viewer): array
    {
        return array_replace($order, ['deal_title' => $viewer->dealTitle($this->db, $tenantId, $order['deal_id'])]);
    }

    /** @return array<string, mixed> */
    public function get(int $tenantId, int $id): array
    {
        $row = $this->db->one(
            'SELECT ' . self::COLUMNS . ', c.name AS contact_name, c.email AS contact_email
               FROM sales_orders o JOIN contacts c ON c.tenant_id = o.tenant_id AND c.id = o.contact_id
              WHERE o.tenant_id = :tenant_id AND o.id = :id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ) ?? throw SalesRejectedException::notFound('Sales order');
        if ($row['status'] !== 'cancelled' && $this->refreshInvoiced($tenantId, $id)) {
            $this->settle($tenantId, $id);
            $row = $this->db->one(
                'SELECT ' . self::COLUMNS . ', c.name AS contact_name, c.email AS contact_email
                   FROM sales_orders o JOIN contacts c ON c.tenant_id = o.tenant_id AND c.id = o.contact_id
                  WHERE o.tenant_id = :tenant_id AND o.id = :id',
                [':tenant_id' => $tenantId, ':id' => $id]
            ) ?? throw SalesRejectedException::notFound('Sales order');
        }
        $order = $this->present($row);
        $order['contact_email'] = (string) ($row['contact_email'] ?? '');
        $locationId = InventoryDb::int($row['location_id']);
        $held = $this->reservations->heldByLine($tenantId, self::SOURCE, $id);
        $order['location_name'] = $locationId === null ? null : $this->placeName($tenantId, $locationId);
        $rates = $this->items->saleTaxRates($tenantId, $this->today($tenantId));
        $order['lines'] = array_map(function (array $l) use ($tenantId, $locationId, $held, $rates): array {
            $dec = static fn (int $steps): string => (new Quantity($steps, $l['quantity_decimals']))->toDecimal();
            $stock = null;
            if ($locationId !== null && $l['needs_delivery'] && $l['variant_id'] !== null) {
                $decimals = (int) ($l['base_decimals'] ?? 0);
                $stock = [
                    'reserved' => (new Quantity($held[$l['id']] ?? 0, $decimals))->toDecimal(),
                    'available' => (new Quantity($this->ledger->availableSteps($tenantId, (int) $l['variant_id'], $locationId), $decimals))->toDecimal(),
                    'base_unit' => $l['base_unit'],
                ];
            }

            return [
                'id' => $l['id'], 'variant_id' => $l['variant_id'], 'item_id' => $l['item_id'], 'sku' => $l['sku'], 'unit' => $l['unit'],
                'description' => $l['description'], 'quantity' => $dec($l['quantity']), 'delivered' => $dec($l['delivered']),
                'invoiced' => $dec($l['invoiced']), 'to_deliver' => $l['needs_delivery'] ? $dec(max(0, $l['quantity'] - $l['delivered'])) : '0',
                'to_invoice' => $dec(max(0, $l['quantity'] - $l['invoiced'])), 'needs_delivery' => $l['needs_delivery'],
                'price_minor' => $l['price_minor'], 'discount_bp' => $l['discount_bp'], 'tax_category' => $l['tax_category'],
                'tax_bp' => $l['tax_bp'], 'item_tax_bp' => Taxes::rateOf($rates, $l['item_tax_category']),
                'line_total_minor' => $l['line_total_minor'], 'stock' => $stock,
            ];
        }, $this->lineRows($tenantId, $id));
        $order['deliveries'] = array_map(
            fn (array $d): array => $this->delivery($tenantId, (int) $d['id']),
            $this->db->all('SELECT id FROM sales_deliveries WHERE tenant_id = :tenant_id AND order_id = :id ORDER BY id', [':tenant_id' => $tenantId, ':id' => $id])
        );
        $order['invoices'] = array_map(static fn (array $i): array => [
            'id' => (int) $i['id'], 'number' => is_string($i['number']) ? $i['number'] : null, 'status' => (string) $i['status'],
            'issue_date' => is_string($i['issue_date']) ? substr($i['issue_date'], 0, 10) : null, 'currency' => (string) $i['currency'],
            'total_minor' => (int) $i['total_minor'],
        ], $this->db->all(
            'SELECT id, number, status, issue_date, currency, total_minor FROM acc_invoices WHERE tenant_id = :tenant_id AND sales_order_id = :id ORDER BY id',
            [':tenant_id' => $tenantId, ':id' => $id]
        ));
        $order['quote_number'] = $order['quote_id'] === null ? null : (is_string($q = $this->db->one(
            'SELECT number FROM sales_quotes WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $order['quote_id']]
        )['number'] ?? null) ? $q : null);
        $order['deal_title'] = DealViewer::everyone()->dealTitle($this->db, $tenantId, $order['deal_id']);
        $order['delivered_percent'] = $this->deliveredPercent($order['lines']);
        $order['invoiced_minor'] = array_sum(array_map(static fn (array $i): int => $i['status'] === 'cancelled' ? 0 : $i['total_minor'], $order['invoices']));
        $order['can_change'] = $order['status'] === 'open' && !$this->started($tenantId, $id);

        return $order;
    }

    /**
     * What the customer sees in their area: no notes for the team, no people.
     *
     * @return array<string, mixed>
     */
    public function customerView(int $tenantId, int $id): array
    {
        $o = $this->get($tenantId, $id);

        return [
            'id' => $o['id'], 'number' => $o['number'], 'status' => $o['status'], 'order_date' => $o['order_date'], 'expected_on' => $o['expected_on'],
            'customer_ref' => $o['customer_ref'], 'currency' => $o['currency'], 'prices_include_tax' => $o['prices_include_tax'],
            'subtotal_minor' => $o['subtotal_minor'], 'tax_minor' => $o['tax_minor'], 'total_minor' => $o['total_minor'],
            'quote_number' => $o['quote_number'],
            'lines' => array_map(static fn (array $l): array => array_intersect_key($l, array_flip([
                'description', 'quantity', 'unit', 'delivered', 'needs_delivery', 'price_minor', 'discount_bp', 'tax_bp', 'line_total_minor',
            ])), $o['lines']),
            'deliveries' => array_map(static fn (array $d): array => array_intersect_key($d, array_flip(['number', 'delivered_on', 'lines'])), $o['deliveries']),
            'invoices' => array_values(array_filter(
                array_map(static fn (array $i): array => array_intersect_key($i, array_flip(['id', 'number', 'status', 'issue_date', 'currency', 'total_minor'])), $o['invoices']),
                static fn (array $i): bool => !in_array($i['status'], ['draft', 'waiting_approval', 'cancelled'], true)
            )),
        ];
    }

    /** @return array<string, mixed> one delivery note with its lines */
    public function delivery(int $tenantId, int $deliveryId): array
    {
        $d = $this->db->one(
            'SELECT d.id, d.order_id, d.number, d.location_id, d.delivered_on, d.batch_key, d.note, d.document_id, d.created_by_profile_id, d.created_at, p.display_name
               FROM sales_deliveries d LEFT JOIN profiles p ON p.id = d.created_by_profile_id
              WHERE d.tenant_id = :tenant_id AND d.id = :id',
            [':tenant_id' => $tenantId, ':id' => $deliveryId]
        ) ?? throw SalesRejectedException::notFound('Delivery');

        return [
            'id' => (int) $d['id'], 'order_id' => (int) $d['order_id'], 'number' => (string) $d['number'],
            'location_id' => InventoryDb::int($d['location_id']), 'delivered_on' => substr((string) $d['delivered_on'], 0, 10),
            'batch_key' => is_string($d['batch_key']) ? $d['batch_key'] : null, 'note' => (string) $d['note'],
            'document_id' => InventoryDb::int($d['document_id']), 'created_by_name' => is_string($d['display_name']) ? $d['display_name'] : null,
            'created_at' => (string) $d['created_at'],
            'lines' => array_map(static fn (array $l): array => [
                'order_line_id' => (int) $l['order_line_id'], 'description' => (string) $l['description'],
                'quantity' => (new Quantity((int) $l['quantity'], (int) $l['quantity_decimals']))->toDecimal(),
                'unit' => is_string($l['unit']) ? $l['unit'] : null,
            ], $this->db->all(
                'SELECT dl.order_line_id, dl.quantity, l.description, l.quantity_decimals, u.code AS unit
                   FROM sales_delivery_lines dl
                   JOIN sales_order_lines l ON l.tenant_id = dl.tenant_id AND l.id = dl.order_line_id
                   LEFT JOIN inv_units u ON u.tenant_id = l.tenant_id AND u.id = l.unit_id
                  WHERE dl.tenant_id = :tenant_id AND dl.delivery_id = :id ORDER BY l.position, dl.id',
                [':tenant_id' => $tenantId, ':id' => $deliveryId]
            )),
        ];
    }

    /** @return array<string, mixed>|null */
    public function row(int $tenantId, int $id): ?array
    {
        return $this->db->one('SELECT ' . self::COLUMNS . ' FROM sales_orders o WHERE o.tenant_id = :tenant_id AND o.id = :id', [':tenant_id' => $tenantId, ':id' => $id]);
    }

    // ── helpers ──────────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $data
     * @param list<array<string, mixed>> $lines
     * @return array{contact_id: int, deal_id: ?int, location_id: ?int, order_date: string, expected_on: ?string, currency: string, prices_include_tax: bool, customer_ref: string, notes: string}
     */
    private function head(int $tenantId, array $data, array $lines, ?DealViewer $viewer = null): array
    {
        $contactId = $data['contact_id'] ?? null;
        $contact = is_int($contactId) ? $this->db->one(
            'SELECT id, name, is_customer, archived_at FROM contacts WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $contactId]
        ) : null;
        if ($contact === null || $contact['archived_at'] !== null) {
            throw SalesRejectedException::field('contact_id', 'contact_id is a customer here', 422, 'customer_gone');
        }
        if (!DbBool::of($contact['is_customer'])) {
            throw SalesRejectedException::field('contact_id', $contact['name'] . ' is not marked as a customer; mark them as one on their contact page first', 422, 'not_a_customer', ['name' => (string) $contact['name']]);
        }
        $dealId = $data['deal_id'] ?? null;
        if ($dealId !== null) {
            if (!is_int($dealId) || ($viewer ?? DealViewer::everyone())->dealTitle($this->db, $tenantId, $dealId) === null) {
                throw SalesRejectedException::field('deal_id', 'deal_id is a deal here', 422, 'deal_gone');
            }
        }
        $needsStock = array_filter($lines, static fn (array $l): bool => $l['needs_delivery']) !== [];
        $locationId = array_key_exists('location_id', $data) ? $data['location_id'] : ($needsStock ? $this->onlyPlace($tenantId) : null);
        if ($locationId !== null) {
            $place = is_int($locationId) ? $this->db->one(
                'SELECT id, kind, is_active FROM inv_locations WHERE tenant_id = :tenant_id AND id = :id',
                [':tenant_id' => $tenantId, ':id' => $locationId]
            ) : null;
            if ($place === null || $place['kind'] === 'virtual' || !DbBool::of($place['is_active'])) {
                throw SalesRejectedException::field('location_id', 'location_id is a place here, where the order ships from, or null for no stock', 422, 'place_gone');
            }
        }
        $currency = is_string($data['currency'] ?? null) && $data['currency'] !== '' ? strtoupper($data['currency']) : ($this->defaultCurrency)($tenantId);
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw SalesRejectedException::field('currency', 'currency is a 3-letter code', 422, 'currency_invalid');
        }
        $inclusive = $data['prices_include_tax'] ?? false;
        if (!is_bool($inclusive)) {
            throw SalesRejectedException::field('prices_include_tax', 'prices_include_tax is true or false');
        }

        return [
            'contact_id' => (int) $contact['id'],
            'deal_id' => is_int($dealId) ? $dealId : null,
            'location_id' => is_int($locationId) ? $locationId : null,
            'order_date' => $this->date($data['order_date'] ?? null, 'order_date') ?? $this->today($tenantId),
            'expected_on' => $this->date($data['expected_on'] ?? null, 'expected_on'),
            'currency' => $currency,
            'prices_include_tax' => $inclusive,
            'customer_ref' => is_string($data['customer_ref'] ?? null) ? mb_substr(trim($data['customer_ref']), 0, 100) : '',
            'notes' => is_string($data['notes'] ?? null) ? mb_substr(trim($data['notes']), 0, 2000) : '',
        ];
    }

    /**
     * Lines as given, checked, converted and priced.
     *
     * @return list<array<string, mixed>>
     */
    private function lines(int $tenantId, mixed $raw): array
    {
        if (!is_array($raw) || !array_is_list($raw) || $raw === [] || count($raw) > self::MAX_LINES) {
            throw SalesRejectedException::field('lines', 'lines is a list of 1 to ' . self::MAX_LINES . ' {variant_id or description, quantity, price_minor}', 422, 'lines_count', ['limit' => self::MAX_LINES]);
        }
        $out = [];
        foreach ($raw as $i => $line) {
            $field = 'lines[' . $i . ']';
            if (!is_array($line)) {
                throw SalesRejectedException::field($field, $field . ' must be an object');
            }
            $quantity = is_string($line['quantity'] ?? null) || is_int($line['quantity'] ?? null) ? trim((string) $line['quantity']) : '1';
            $description = is_string($line['description'] ?? null) ? mb_substr(trim($line['description']), 0, 500) : '';
            $variantId = $line['variant_id'] ?? null;
            if ($variantId !== null) {
                $out[] = $this->itemLine($tenantId, $field, $variantId, $line, $quantity, $description);
                continue;
            }
            if ($description === '') {
                throw SalesRejectedException::field($field, $field . ' needs an item (variant_id) or a description', 422, 'line_empty');
            }
            try {
                $q = Quantity::parse($quantity, self::FREE_DECIMALS);
            } catch (\InvalidArgumentException) {
                throw SalesRejectedException::field($field, $field . '.quantity is a number with up to 3 decimals, such as 2.5', 422, 'quantity_decimals', ['limit' => self::FREE_DECIMALS]);
            }
            if ($q->steps <= 0) {
                throw SalesRejectedException::field($field, $field . '.quantity must be more than 0', 422, 'quantity_zero');
            }
            $out[] = [
                'variant_id' => null, 'unit_id' => null, 'description' => $description, 'quantity' => $q->steps,
                'quantity_decimals' => self::FREE_DECIMALS, 'base_quantity' => null, 'needs_delivery' => false,
                'price_minor' => self::price($field, $line['price_minor'] ?? null, 0),
            ] + self::rates($field, $line, '');
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $line
     * @return array<string, mixed>
     */
    private function itemLine(int $tenantId, string $field, mixed $variantId, array $line, string $quantity, string $description): array
    {
        $this->workspace->ensure($tenantId);
        $found = is_int($variantId) ? $this->items->variantForStock($tenantId, $variantId) : null;
        if ($found === null || $found['item']['archived_at'] !== null || $found['variant']['archived_at'] !== null) {
            throw SalesRejectedException::field($field, $field . '.variant_id is not an item here', 422, 'item_gone');
        }
        $itemId = (int) $found['item']['id'];
        $unitCode = is_string($line['unit'] ?? null) && $line['unit'] !== '' ? $line['unit'] : (string) $found['unit']['code'];
        try {
            $steps = $this->units->toBaseSteps($tenantId, $itemId, $found['unit'], $quantity, $unitCode, $field . '.quantity');
        } catch (InventoryRejectedException $e) {
            throw new SalesRejectedException($e->clientMessage, $e->status, $e->extra);
        }
        if ($steps['steps'] <= 0) {
            throw SalesRejectedException::field($field, $field . '.quantity must be more than 0', 422, 'quantity_zero');
        }
        $variantPrice = $this->db->one(
            'SELECT sale_price_minor FROM inv_variants WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => (int) $variantId]
        )['sale_price_minor'] ?? null;
        $default = $steps['unit_id'] === (int) $found['unit']['id']
            ? (InventoryDb::int($variantPrice) ?? InventoryDb::int($found['item']['sale_price_minor']) ?? 0)
            : 0;

        return [
            'variant_id' => (int) $variantId, 'unit_id' => $steps['unit_id'],
            'description' => $description !== '' ? $description : (string) $found['item']['name'],
            'quantity' => $steps['entered_steps'],
            'quantity_decimals' => (int) ($this->units->row($tenantId, $steps['unit_id'])['decimals'] ?? 0),
            'base_quantity' => $steps['steps'],
            'needs_delivery' => $found['item']['kind'] !== 'service',
            'price_minor' => self::price($field, $line['price_minor'] ?? null, $default),
        ] + self::rates(
            $field,
            $line,
            (string) ($found['item']['tax_category'] ?? ''),
            function (string $category) use ($tenantId, $field, $description, $found): ?int {
                $today = $this->today($tenantId);
                if ($this->items->saleTaxOver($tenantId, $category, $today)) {
                    $name = $description !== '' ? $description : (string) $found['item']['name'];
                    throw SalesRejectedException::field($field, $field . ': the tax of "' . $name . '" is archived or not valid today; give a tax_bp', 422, 'item_tax_over', ['name' => $name]);
                }

                return Taxes::rateOf($this->items->saleTaxRates($tenantId, $today), $category);
            }
        );
    }

    private static function price(string $field, mixed $price, int $default): int
    {
        $price ??= $default;
        if (!is_int($price) || $price < 0) {
            throw SalesRejectedException::field($field, $field . '.price_minor is the price of one, in minor units, 0 or more', 422, 'price_invalid');
        }

        return $price;
    }

    /**
     * @param array<string, mixed> $line
     * @param (\Closure(string): ?int)|null $own an item's own rate from its category, for a tax left out; null for a free line
     * @return array{discount_bp: int, tax_bp: int, tax_category: string}
     */
    private static function rates(string $field, array $line, string $category, ?\Closure $own = null): array
    {
        foreach (['discount_bp', 'tax_bp'] as $bp) {
            $v = $line[$bp] ?? 0;
            if (!is_int($v) || $v < 0 || $v > 10000) {
                throw SalesRejectedException::field($field, $field . '.' . $bp . ' is basis points, 0 to 10000', 422, 'percent_invalid');
            }
        }
        $given = $line['tax_category'] ?? null;
        $category = is_string($given) ? mb_substr(trim($given), 0, 40) : $category;

        return [
            'discount_bp' => (int) ($line['discount_bp'] ?? 0),
            // Left out isn't 0: an item then has its own tax, and a typed 0 stays 0.
            'tax_bp' => (int) ($line['tax_bp'] ?? ($own === null ? 0 : $own($category)) ?? 0),
            'tax_category' => $category,
        ];
    }

    /**
     * @param list<array<string, mixed>> $lines
     * @param list<?int> $quoteLines the quote line each came from, by position
     */
    private function writeLines(int $tenantId, int $orderId, array $lines, bool $inclusive, array $quoteLines): void
    {
        foreach ($lines as $i => $l) {
            $amount = Quotes::lineAmount((int) $l['quantity'], (int) $l['quantity_decimals'], (int) $l['price_minor'], (int) $l['discount_bp']);
            $this->db->run(
                'INSERT INTO sales_order_lines (tenant_id, order_id, position, variant_id, unit_id, description, quantity, quantity_decimals, base_quantity,
                        needs_delivery, price_minor, discount_bp, tax_category, tax_bp, line_total_minor, quote_line_id)
                 VALUES (:tenant_id, :order_id, :position, :variant_id, :unit_id, :description, :quantity, :decimals, :base_quantity,
                        :needs_delivery, :price, :discount, :category, :tax, :total, :quote_line_id)',
                [
                    ':tenant_id' => $tenantId, ':order_id' => $orderId, ':position' => $i + 1, ':variant_id' => $l['variant_id'], ':unit_id' => $l['unit_id'],
                    ':description' => $l['description'], ':quantity' => (int) $l['quantity'], ':decimals' => (int) $l['quantity_decimals'],
                    ':base_quantity' => $l['base_quantity'], ':needs_delivery' => DbBool::of($l['needs_delivery']), ':price' => (int) $l['price_minor'],
                    ':discount' => (int) $l['discount_bp'], ':category' => (string) $l['tax_category'], ':tax' => (int) $l['tax_bp'], ':total' => $amount,
                    ':quote_line_id' => $quoteLines[$i] ?? null,
                ]
            );
        }
        $this->writeTotals($tenantId, $orderId, $inclusive);
    }

    private function writeTotals(int $tenantId, int $orderId, bool $inclusive): void
    {
        $byRate = [];
        foreach ($this->db->all(
            'SELECT tax_bp, SUM(line_total_minor) AS amount FROM sales_order_lines WHERE tenant_id = :tenant_id AND order_id = :id GROUP BY tax_bp',
            [':tenant_id' => $tenantId, ':id' => $orderId]
        ) as $r) {
            $byRate[(int) $r['tax_bp']] = (int) $r['amount'];
        }
        [$subtotal, $tax] = Quotes::totals($byRate, $inclusive);
        $this->db->run(
            'UPDATE sales_orders SET subtotal_minor = :subtotal, tax_minor = :tax, total_minor = :total, updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            [':subtotal' => $subtotal, ':tax' => $tax, ':total' => $subtotal + $tax, ':tenant_id' => $tenantId, ':id' => $orderId]
        );
    }

    /** @return list<array<string, mixed>> lines as stored, as {@see head()} reads them */
    private function storedLines(int $tenantId, int $orderId): array
    {
        return array_map(static fn (array $l): array => ['needs_delivery' => $l['needs_delivery']], $this->lineRows($tenantId, $orderId));
    }

    /** Reserves what is left to deliver of every goods line at the place, when there is one. */
    private function reserveAll(int $tenantId, int $orderId, ?int $locationId, ?int $actor): void
    {
        if ($locationId === null) {
            return;
        }
        foreach ($this->lineRows($tenantId, $orderId) as $l) {
            if (!$l['needs_delivery'] || $l['variant_id'] === null || $l['base_quantity'] === null) {
                continue;
            }
            $left = $l['base_quantity'] - $l['base_delivered'];
            if ($left > 0) {
                $this->reservations->reserve($tenantId, (int) $l['variant_id'], $locationId, $left, self::SOURCE, $orderId, $l['id'], $actor);
            }
        }
    }

    /**
     * Sets each line's invoiced quantity from its invoices that are not
     * cancelled. Answers whether anything changed.
     */
    private function refreshInvoiced(int $tenantId, int $orderId): bool
    {
        $truth = [];
        foreach ($this->db->all(
            "SELECT il.order_line_id, SUM(il.quantity) AS invoiced
               FROM sales_order_invoice_lines il
               JOIN acc_invoices i ON i.tenant_id = il.tenant_id AND i.id = il.invoice_id
              WHERE il.tenant_id = :tenant_id AND il.order_id = :order_id AND i.status <> 'cancelled'
              GROUP BY il.order_line_id",
            [':tenant_id' => $tenantId, ':order_id' => $orderId]
        ) as $r) {
            $truth[(int) $r['order_line_id']] = (int) $r['invoiced'];
        }
        $changed = false;
        foreach ($this->db->all(
            'SELECT id, invoiced_quantity FROM sales_order_lines WHERE tenant_id = :tenant_id AND order_id = :order_id',
            [':tenant_id' => $tenantId, ':order_id' => $orderId]
        ) as $l) {
            $is = $truth[(int) $l['id']] ?? 0;
            if ($is !== (int) $l['invoiced_quantity']) {
                $this->db->run(
                    'UPDATE sales_order_lines SET invoiced_quantity = :q, updated_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND id = :id',
                    [':q' => $is, ':tenant_id' => $tenantId, ':id' => (int) $l['id']]
                );
                $changed = true;
            }
        }

        return $changed;
    }

    /** Status from the lines, after a delivery or an invoice. */
    private function settle(int $tenantId, int $orderId): void
    {
        $order = $this->row($tenantId, $orderId);
        if ($order === null || $order['status'] === 'cancelled') {
            return;
        }
        $lines = $this->lineRows($tenantId, $orderId);
        $goods = array_values(array_filter($lines, static fn (array $l): bool => $l['needs_delivery']));
        $allDelivered = array_filter($goods, static fn (array $l): bool => $l['delivered'] < $l['quantity']) === [];
        $anyDelivered = array_filter($goods, static fn (array $l): bool => $l['delivered'] > 0) !== [];
        $allInvoiced = $lines !== [] && array_filter($lines, static fn (array $l): bool => $l['invoiced'] < $l['quantity']) === [];
        $status = match (true) {
            $allDelivered && $allInvoiced => 'invoiced',
            $goods !== [] && $allDelivered => 'delivered',
            $anyDelivered => 'partly_delivered',
            default => 'open',
        };
        if ($allDelivered && $goods !== []) {
            // Nothing is left to go: let go of anything still held (a rounding remainder).
            $this->reservations->release($tenantId, self::SOURCE, $orderId);
        }
        $this->db->run(
            'UPDATE sales_orders SET status = :status,
                    delivered_at = ' . ($allDelivered && $goods !== [] ? 'COALESCE(delivered_at, CURRENT_TIMESTAMP)' : 'NULL') . ',
                    invoiced_at = ' . ($allInvoiced ? 'COALESCE(invoiced_at, CURRENT_TIMESTAMP)' : 'NULL') . ',
                    updated_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND id = :id',
            [':status' => $status, ':tenant_id' => $tenantId, ':id' => $orderId]
        );
    }

    /** Whether anything has been delivered or invoiced (invoices not cancelled). */
    private function started(int $tenantId, int $orderId): bool
    {
        $row = $this->db->one(
            'SELECT COUNT(*) AS n FROM sales_order_lines WHERE tenant_id = :tenant_id AND order_id = :id AND (delivered_quantity > 0 OR invoiced_quantity > 0)',
            [':tenant_id' => $tenantId, ':id' => $orderId]
        );

        return (int) ($row['n'] ?? 0) > 0;
    }

    /** @param list<array<string, mixed>> $lines */
    private function anythingLeftToInvoice(array $lines): bool
    {
        return array_filter($lines, static fn (array $l): bool => $l['invoiced'] < $l['quantity']) !== [];
    }

    /** @param list<array<string, mixed>> $lines as {@see get()} shows them */
    private function deliveredPercent(array $lines): ?int
    {
        $ordered = 0;
        $delivered = 0;
        foreach ($lines as $l) {
            if (!$l['needs_delivery']) {
                continue;
            }
            $ordered += (float) $l['quantity'];
            $delivered += (float) $l['delivered'];
        }

        return $ordered > 0 ? (int) floor($delivered * 100 / $ordered) : null;
    }

    /**
     * @return list<array{id: int, variant_id: ?int, unit_id: ?int, item_id: ?int, item_tax_category: string, sku: ?string, unit: ?string, base_unit: ?string,
     *     base_decimals: ?int, description: string, quantity: int, quantity_decimals: int, base_quantity: ?int, base_delivered: int,
     *     delivered: int, invoiced: int, needs_delivery: bool, price_minor: int, discount_bp: int, tax_category: string, tax_bp: int,
     *     line_total_minor: int}>
     */
    private function lineRows(int $tenantId, int $orderId): array
    {
        $rows = $this->db->all(
            'SELECT l.id, l.variant_id, l.unit_id, l.description, l.quantity, l.quantity_decimals, l.base_quantity, l.delivered_quantity,
                    l.invoiced_quantity, l.needs_delivery, l.price_minor, l.discount_bp, l.tax_category, l.tax_bp, l.line_total_minor,
                    v.item_id, v.sku, i.tax_category AS item_tax_category, u.code AS unit, bu.code AS base_unit, bu.decimals AS base_decimals,
                    (SELECT SUM(dl.base_quantity) FROM sales_delivery_lines dl WHERE dl.tenant_id = l.tenant_id AND dl.order_line_id = l.id) AS base_delivered
               FROM sales_order_lines l
               LEFT JOIN inv_variants v ON v.tenant_id = l.tenant_id AND v.id = l.variant_id
               LEFT JOIN inv_items i ON i.tenant_id = v.tenant_id AND i.id = v.item_id
               LEFT JOIN inv_units bu ON bu.tenant_id = i.tenant_id AND bu.id = i.base_unit_id
               LEFT JOIN inv_units u ON u.tenant_id = l.tenant_id AND u.id = l.unit_id
              WHERE l.tenant_id = :tenant_id AND l.order_id = :order_id
              ORDER BY l.position, l.id',
            [':tenant_id' => $tenantId, ':order_id' => $orderId]
        );

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'], 'variant_id' => InventoryDb::int($r['variant_id']), 'unit_id' => InventoryDb::int($r['unit_id']),
            'item_id' => InventoryDb::int($r['item_id']), 'item_tax_category' => (string) $r['item_tax_category'], 'sku' => is_string($r['sku']) ? $r['sku'] : null,
            'unit' => is_string($r['unit']) ? $r['unit'] : null, 'base_unit' => is_string($r['base_unit']) ? $r['base_unit'] : null,
            'base_decimals' => InventoryDb::int($r['base_decimals']), 'description' => (string) $r['description'],
            'quantity' => (int) $r['quantity'], 'quantity_decimals' => (int) $r['quantity_decimals'],
            'base_quantity' => InventoryDb::int($r['base_quantity']), 'base_delivered' => (int) ($r['base_delivered'] ?? 0),
            'delivered' => (int) $r['delivered_quantity'], 'invoiced' => (int) $r['invoiced_quantity'],
            'needs_delivery' => DbBool::of($r['needs_delivery']),
            'price_minor' => (int) $r['price_minor'], 'discount_bp' => (int) $r['discount_bp'], 'tax_category' => (string) $r['tax_category'],
            'tax_bp' => (int) $r['tax_bp'], 'line_total_minor' => (int) $r['line_total_minor'],
        ], $rows);
    }

    /**
     * The order row, locked for the rest of the transaction on Postgres, so
     * two deliveries or invoices of one order cannot overlap.
     *
     * @return array<string, mixed>
     */
    private function locked(int $tenantId, int $id): array
    {
        if ($this->db->isPostgres()) {
            $this->db->one('SELECT id FROM sales_orders WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE', [':tenant_id' => $tenantId, ':id' => $id]);
        }

        return $this->row($tenantId, $id) ?? throw SalesRejectedException::notFound('Sales order');
    }

    /** A quantity typed in a line's unit as whole steps; 0 allowed (skipped), negative refused. */
    private function steps(mixed $raw, int $decimals, string $field, string $name): int
    {
        $text = is_string($raw) || is_int($raw) ? trim((string) $raw) : '';
        try {
            $q = Quantity::parse($text, $decimals);
        } catch (\InvalidArgumentException) {
            throw SalesRejectedException::field($field, $field . ' is a number with up to ' . $decimals . ' decimals', 422, 'quantity_decimals', ['name' => $name, 'limit' => $decimals]);
        }
        if ($q->steps < 0) {
            throw SalesRejectedException::field($field, $field . ' must be 0 or more', 422, 'quantity_negative', ['name' => $name]);
        }

        return $q->steps;
    }

    private function date(mixed $raw, string $field): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        if (!is_string($raw) || \DateTimeImmutable::createFromFormat('!Y-m-d', substr($raw, 0, 10)) === false) {
            throw SalesRejectedException::field($field, $field . ' is a date such as 2026-12-21', 422, 'date_invalid');
        }

        return substr($raw, 0, 10);
    }

    private function today(int $tenantId): string
    {
        return ($this->clock !== null ? ($this->clock)($tenantId) : new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');
    }

    /** The workspace's place when it keeps exactly one, else null (the person picks). */
    private function onlyPlace(int $tenantId): ?int
    {
        $rows = $this->db->all(
            "SELECT id FROM inv_locations WHERE tenant_id = :tenant_id AND kind <> 'virtual' AND is_active = TRUE ORDER BY id LIMIT 2",
            [':tenant_id' => $tenantId]
        );

        return count($rows) === 1 ? (int) $rows[0]['id'] : null;
    }

    private function customerPlace(int $tenantId): int
    {
        return $this->workspace->virtualId($tenantId, 'customer');
    }

    private function placeName(int $tenantId, int $locationId): ?string
    {
        $row = $this->db->one('SELECT name FROM inv_locations WHERE tenant_id = :tenant_id AND id = :id', [':tenant_id' => $tenantId, ':id' => $locationId]);

        return is_string($row['name'] ?? null) ? $row['name'] : null;
    }

    private function idByKey(int $tenantId, string $key): ?int
    {
        return InventoryDb::int($this->db->one(
            'SELECT id FROM sales_orders WHERE tenant_id = :tenant_id AND idempotency_key = :key',
            [':tenant_id' => $tenantId, ':key' => $key]
        )['id'] ?? null);
    }

    /** @param array<string, mixed> $extra */
    private function event(string $event, int $tenantId, int $id, ?int $actor, array $extra = []): void
    {
        $row = $this->row($tenantId, $id);
        if ($row === null) {
            return;
        }
        $payload = [
            'tenant_id' => $tenantId, 'order_id' => $id, 'number' => (string) $row['number'], 'contact_id' => (int) $row['contact_id'],
            'deal_id' => InventoryDb::int($row['deal_id']), 'quote_id' => InventoryDb::int($row['quote_id']), 'status' => (string) $row['status'],
            'total_minor' => (int) $row['total_minor'], 'currency' => (string) $row['currency'], 'acting_profile_id' => $actor,
        ] + $extra;
        $this->hooks?->dispatch($event, $payload);
        try {
            $this->hooks?->dispatchAsync($event . '.async', $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[sales] ' . $event . '.async could not be queued', $e);
        }
    }

    /**
     * @param array<string, mixed> $r
     * @return array<string, mixed>
     */
    private function present(array $r): array
    {
        $name = function (mixed $profileId): ?string {
            if (!is_numeric($profileId)) {
                return null;
            }
            $row = $this->db->one('SELECT display_name FROM profiles WHERE id = :id', [':id' => (int) $profileId]);

            return is_string($row['display_name'] ?? null) ? $row['display_name'] : null;
        };
        $date = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? substr($v, 0, 10) : null;
        $at = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'id' => (int) $r['id'],
            'number' => (string) $r['number'],
            'status' => (string) $r['status'],
            'contact_id' => (int) $r['contact_id'],
            'contact_name' => (string) ($r['contact_name'] ?? ''),
            'deal_id' => InventoryDb::int($r['deal_id']),
            'quote_id' => InventoryDb::int($r['quote_id']),
            'location_id' => InventoryDb::int($r['location_id']),
            'order_date' => (string) $date($r['order_date']),
            'expected_on' => $date($r['expected_on']),
            'currency' => (string) $r['currency'],
            'prices_include_tax' => DbBool::of($r['prices_include_tax']),
            'subtotal_minor' => (int) $r['subtotal_minor'],
            'tax_minor' => (int) $r['tax_minor'],
            'total_minor' => (int) $r['total_minor'],
            'customer_ref' => (string) $r['customer_ref'],
            'notes' => (string) $r['notes'],
            'source_plugin' => is_string($r['source_plugin']) ? $r['source_plugin'] : null,
            'created_by_profile_id' => InventoryDb::int($r['created_by_profile_id']),
            'created_by_name' => $name($r['created_by_profile_id']),
            'agent_id' => InventoryDb::int($r['agent_id']),
            'on_behalf_of_profile_id' => InventoryDb::int($r['on_behalf_of_profile_id']),
            'cancelled_by_name' => $name($r['cancelled_by_profile_id']),
            'cancel_reason' => (string) $r['cancel_reason'],
            'delivered_at' => $at($r['delivered_at']),
            'invoiced_at' => $at($r['invoiced_at']),
            'cancelled_at' => $at($r['cancelled_at']),
            'created_at' => (string) $r['created_at'],
            'updated_at' => (string) $r['updated_at'],
        ];
    }
}
