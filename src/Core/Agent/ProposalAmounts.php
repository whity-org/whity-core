<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use Closure;
use PDO;
use Throwable;
use Whity\Core\Accounting\BranchedInvoices;
use Whity\Core\Accounting\Taxes;
use Whity\Core\Db\DbBool;
use Whity\Core\Document\Routing\RouteSubjectVersionRepository;
use Whity\Core\Inventory\BranchedPlaces;
use Whity\Core\Inventory\InventoryRejectedException;
use Whity\Core\Inventory\PurchaseOrders;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Money\Currency;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Sales\Quotes;

/**
 * What core can say about the amount of a proposal before a person approves it
 * (WHIT-2154): how much and to whom, whether that is unusual, and whether the
 * total is what its lines add up to.
 *
 * It looks at the record the operation acts on, in the workspace's own rows:
 * invoices, bills, payments, quotes and purchase orders. For anything else there
 * is no answer (null), and nobody may say the amount was checked.
 *
 *  - `first_time`: nothing of this kind ever went to this contact before.
 *  - `much_larger`: more than {@see self::MUCH_LARGER_THAN} times the largest of this
 *    kind in the 12 months before, whoever it was with, in the same currency.
 *  - `mismatch`: the total isn't what the lines come to when they are worked out
 *    again the way the record itself does it. Never approved.
 *
 * The first two compare with earlier records, so they are said only with at least
 * {@see self::ENOUGH_EARLIER} of them in that currency, and only to somebody who
 * may read those records: "the largest was $100" tells what the others were.
 *
 * Drafts and cancelled records don't count as having happened.
 */
final class ProposalAmounts
{
    public const FIRST_TIME  = 'first_time';
    public const MUCH_LARGER = 'much_larger';

    /** Proposed with the design; the owner may set another. */
    public const MUCH_LARGER_THAN = 2;

    /** With fewer earlier records in that currency there is nothing to be unlike. */
    public const ENOUGH_EARLIER = 3;

    /** Who may be told how a record compares with the others of its kind. */
    private const READ = [
        'invoice' => CorePermissions::INVOICES_READ,
        'bill'    => CorePermissions::BILLS_READ,
        'payment' => CorePermissions::PAYMENTS_READ,
        'quote'   => CorePermissions::QUOTES_READ,
        'order'   => CorePermissions::PURCHASES_READ,
    ];

    /**
     * What a record says to the person who approves it: who it is for and what it
     * comes to. Not how far it got: issuing an invoice doesn't change what sending
     * it was approved for.
     */
    private const SAYS = [
        'kind', 'direction', 'contact_id', 'contact_name', 'contact_email', 'location_id', 'supplier_number', 'currency',
        'prices_include_tax', 'subtotal_minor', 'discount_minor', 'tax_minor', 'total_minor', 'amount_minor', 'due_date',
        'valid_until', 'expected_on', 'paid_on', 'notes', 'terms',
    ];

    private const LINE_SAYS = [
        'variant_id', 'unit_id', 'description', 'quantity', 'quantity_decimals', 'entered_quantity', 'unit_price_minor', 'price_minor',
        'discount_bp', 'tax_code_id', 'tax_bp', 'tax_minor', 'total_minor', 'line_total_minor', 'note',
    ];

    /**
     * What each route acts on. `happened`: which rows count as earlier ones, and
     * `on`: the day they did. `same`: what else makes two of them the same kind.
     */
    private const RECORDS = [
        'invoice' => [
            'table' => 'acc_invoices', 'amount' => 'total_minor', 'number' => 'COALESCE(r.number, r.supplier_number)', 'same' => 'kind',
            'on' => 'issue_date', 'happened' => "r.status NOT IN ('draft', 'waiting_approval', 'cancelled')",
            'lines' => ['acc_invoice_lines', 'invoice_id', 'line_no'],
        ],
        'payment' => [
            'table' => 'acc_payments', 'amount' => 'amount_minor', 'number' => 'r.number', 'same' => 'direction',
            'on' => 'paid_on', 'happened' => "r.status = 'posted'", 'lines' => null,
        ],
        'quote' => [
            'table' => 'sales_quotes', 'amount' => 'total_minor', 'number' => 'r.number', 'same' => null,
            'on' => 'sent_at', 'happened' => 'r.sent_at IS NOT NULL',
            'lines' => ['sales_quote_lines', 'quote_id', 'position'],
        ],
        'order' => [
            'table' => 'inv_orders', 'amount' => 'total_minor', 'number' => 'r.number', 'same' => 'kind',
            'on' => 'submitted_at', 'happened' => "r.submitted_at IS NOT NULL AND r.status <> 'cancelled'",
            'lines' => ['inv_order_lines', 'order_id', 'sort_order'],
        ],
    ];

    private const ROUTES = [
        '/api/accounting/invoices/{id}'        => 'invoice',
        '/api/accounting/bills/{id}'           => 'invoice',
        '/api/accounting/payments/{id}'        => 'payment',
        '/api/sales/quotes/{id}'               => 'quote',
        '/api/inventory/purchase-orders/{id}'  => 'order',
    ];

    public function __construct(private readonly PDO $db, private readonly ?BranchedInvoices $invoices = null, private readonly ?BranchedPlaces $places = null)
    {
    }

    /**
     * What is known about the amount of one call, or null when core can't say.
     *
     * @param array<string, mixed>           $arguments
     * @param (Closure(string): bool)|null $may whether the reader has a permission; null: nothing is compared
     * @param int|null $reader whose card it is: nothing is said of another branch's record, nor compared with one
     * @return array{text: string, contact: ?string, unusual: list<array{code: string, times?: int, largest?: string}>, mismatch: ?array{total: string, lines: string}}|null
     */
    public function of(int $tenantId, ?string $path, array $arguments, ?Closure $may = null, ?int $reader = null): ?array
    {
        $kind = $path === null ? null : self::recordFor($path);
        $id   = ProposalSubjects::idOf($arguments);
        if ($kind === null || $id === null) {
            return null;
        }
        try {
            $theirs = '';
            if ($reader !== null && $this->invoices !== null && in_array($kind, ['invoice', 'payment'], true)) {
                if ($this->invoices->hidden($tenantId, $reader, $kind, $id)) {
                    return null;
                }
                $theirs = $this->invoices->filter($tenantId, $reader, $kind, $id, 'r');
            }

            if ($reader !== null && $this->places !== null && $kind === 'order') {
                $places = $this->places->scope($tenantId, $reader, CorePermissions::PURCHASES_READ);
                // Somebody who reads no purchase orders at all: the card says what it says, as before.
                if (!$places->isWhole() && $places->branches()->covers() !== []) {
                    $this->places->order($tenantId, $places, $id);
                    $theirs = $places->sql('r.location_id');
                }
            }

            return $this->look($tenantId, $kind, $id, $may, $theirs);
        } catch (InventoryRejectedException) {
            return null;
        } catch (Throwable $e) {
            // No answer is "not checked", which is what a client then says.
            ScrubbedErrorLog::failure("[ProposalAmounts] tenant {$tenantId}", $e);

            return null;
        }
    }

    /**
     * What the record a call acts on says now, as one value to compare with later;
     * null when core knows no such record.
     *
     * @param array<string, mixed> $arguments
     */
    public function state(int $tenantId, ?string $path, array $arguments): ?string
    {
        $kind = $path === null ? null : self::recordFor($path);
        $id   = ProposalSubjects::idOf($arguments);
        $row  = $kind === null || $id === null ? null : $this->row($tenantId, self::RECORDS[$kind], $id);
        if ($kind === null || $row === null) {
            return null;
        }
        $lines = [];
        $spec  = self::RECORDS[$kind]['lines'];
        if ($spec !== null) {
            foreach ($this->all("SELECT * FROM {$spec[0]} WHERE tenant_id = :tenant_id AND {$spec[1]} = :id ORDER BY {$spec[2]}, id", [':tenant_id' => $tenantId, ':id' => (int) $row['id']]) as $line) {
                $lines[] = self::said($line, self::LINE_SAYS);
            }
        }

        return RouteSubjectVersionRepository::hash(self::said($row, self::SAYS) + ['lines' => $lines]);
    }

    /**
     * As text, so the two databases and two reads of the same row say the same.
     *
     * @param array<string, mixed> $row
     * @param list<string>         $keys
     * @return array<string, ?string>
     */
    private static function said(array $row, array $keys): array
    {
        return array_map(
            static fn (mixed $value): ?string => $value === null ? null : (is_bool($value) ? ($value ? '1' : '0') : (string) $value),
            array_intersect_key($row, array_flip($keys)),
        );
    }

    private static function recordFor(string $path): ?string
    {
        $plain = ProposalSubjects::plainPath($path);
        foreach (self::ROUTES as $prefix => $record) {
            if ($plain === $prefix || str_starts_with($plain, $prefix . '/')) {
                return $record;
            }
        }

        return null;
    }

    /** @return array{text: string, contact: ?string, unusual: list<array{code: string, times?: int, largest?: string}>, mismatch: ?array{total: string, lines: string}}|null */
    private function look(int $tenantId, string $kind, int $id, ?Closure $may, string $theirs = ''): ?array
    {
        $spec = self::RECORDS[$kind];
        $row  = $this->row($tenantId, $spec, $id);
        if ($row === null) {
            return null;
        }
        $amount   = (int) $row[$spec['amount']];
        $currency = (string) $row['currency'];
        $contact  = is_string($row['contact_name']) && trim($row['contact_name']) !== '' ? trim($row['contact_name']) : null;

        return [
            'text'     => Currency::display($amount, $currency),
            'contact'  => $contact,
            'unusual'  => $may !== null && $may(self::READ[$kind === 'invoice' && str_starts_with((string) $row['kind'], 'purchase') ? 'bill' : $kind]) ? $this->unusual($tenantId, $spec, $row, $amount, $currency, $theirs) : [],
            'mismatch' => $spec['lines'] === null ? null : $this->mismatch($tenantId, $kind, $row, $amount, $currency),
        ];
    }

    /**
     * @param array{table: string, amount: string, number: string, same: ?string, on: string, happened: string, lines: ?array{0: string, 1: string, 2: string}} $spec
     * @param array<string, mixed> $row
     * @return list<array{code: string, times?: int, largest?: string}>
     */
    private function unusual(int $tenantId, array $spec, array $row, int $amount, string $currency, string $theirs = ''): array
    {
        $earlier = "FROM {$spec['table']} r WHERE r.tenant_id = :tenant_id AND r.id <> :id AND {$spec['happened']}{$theirs}";
        $params  = [':tenant_id' => $tenantId, ':id' => (int) $row['id']];
        if ($spec['same'] !== null) {
            $earlier .= " AND r.{$spec['same']} = :same";
            $params[':same'] = (string) $row[$spec['same']];
        }
        // A revised quote keeps its number: the first one isn't "an earlier quote".
        if (is_string($row['shown_number']) && $row['shown_number'] !== '') {
            $earlier .= " AND COALESCE({$spec['number']}, '') <> :number";
            $params[':number'] = $row['shown_number'];
        }

        $earlier .= ' AND r.currency = :currency';
        $params[':currency'] = $currency;

        $found = [];
        $before = $this->one("SELECT COUNT(*) AS n {$earlier}", $params);
        if ((int) ($before['n'] ?? 0) < self::ENOUGH_EARLIER) {
            return [];
        }
        if ($row['contact_id'] !== null) {
            // In any currency: a contact paid in dollars before is no stranger.
            $known = $this->one(
                'SELECT COUNT(*) AS n ' . str_replace(' AND r.currency = :currency', '', $earlier) . ' AND r.contact_id = :contact',
                array_diff_key($params, [':currency' => true]) + [':contact' => (int) $row['contact_id']],
            );
            if ((int) ($known['n'] ?? 0) === 0) {
                $found[] = ['code' => self::FIRST_TIME];
            }
        }
        $year = $this->one(
            "SELECT COUNT(*) AS n, MAX(r.{$spec['amount']}) AS largest {$earlier} AND r.{$spec['on']} >= :since",
            $params + [':since' => gmdate('Y-m-d', strtotime('-12 months'))],
        );
        $most = (int) ($year['largest'] ?? 0);
        if ((int) ($year['n'] ?? 0) >= self::ENOUGH_EARLIER && $most > 0 && $amount > self::MUCH_LARGER_THAN * $most) {
            $found[] = ['code' => self::MUCH_LARGER, 'times' => intdiv($amount, $most), 'largest' => Currency::display($most, $currency)];
        }

        return $found;
    }

    /**
     * The total beside what the lines come to, when they differ. Each kind is worked
     * out by the same functions that wrote its total ({@see \Whity\Core\Accounting\Invoices},
     * {@see Quotes}, {@see PurchaseOrders}), so discount, tax and rounding agree. A record
     * without any line has nothing to compare with.
     *
     * @param array<string, mixed> $row
     * @return array{total: string, lines: string}|null
     */
    private function mismatch(int $tenantId, string $kind, array $row, int $amount, string $currency): ?array
    {
        $params    = [':tenant_id' => $tenantId, ':id' => (int) $row['id']];
        $inclusive = DbBool::of($row['prices_include_tax'] ?? false);
        $added     = 0;
        $lines     = self::RECORDS[$kind]['lines'];
        if ($lines === null || (int) ($this->one("SELECT COUNT(*) AS n FROM {$lines[0]} WHERE tenant_id = :tenant_id AND {$lines[1]} = :id", $params)['n'] ?? 0) === 0) {
            return null;
        }
        if ($kind === 'invoice') {
            foreach ($this->all(
                'SELECT l.quantity, l.quantity_decimals, l.unit_price_minor, l.discount_bp, t.rate_bp
                   FROM acc_invoice_lines l JOIN acc_tax_codes t ON t.id = l.tax_code_id AND t.tenant_id = l.tenant_id
                  WHERE l.tenant_id = :tenant_id AND l.invoice_id = :id',
                $params,
            ) as $l) {
                $line   = Taxes::lineAmount((int) $l['quantity'], (int) $l['quantity_decimals'], (int) $l['unit_price_minor'], (int) $l['discount_bp']);
                $added += Taxes::split($line, (int) $l['rate_bp'], $inclusive)['total'];
            }
        } elseif ($kind === 'quote') {
            $byRate = [];
            foreach ($this->all('SELECT quantity, quantity_decimals, price_minor, discount_bp, tax_bp FROM sales_quote_lines WHERE tenant_id = :tenant_id AND quote_id = :id', $params) as $l) {
                $rate          = (int) $l['tax_bp'];
                $byRate[$rate] = ($byRate[$rate] ?? 0) + Quotes::lineAmount((int) $l['quantity'], (int) $l['quantity_decimals'], (int) $l['price_minor'], (int) $l['discount_bp']);
            }
            $added = array_sum(Quotes::totals($byRate, $inclusive));
        } else {
            foreach ($this->all(
                'SELECT l.entered_quantity, l.price_minor, l.discount_bp, l.tax_bp, u.decimals
                   FROM inv_order_lines l JOIN inv_units u ON u.id = l.unit_id AND u.tenant_id = l.tenant_id
                  WHERE l.tenant_id = :tenant_id AND l.order_id = :id',
                $params,
            ) as $l) {
                $net    = PurchaseOrders::net((int) $l['entered_quantity'], (int) $l['decimals'], (int) $l['price_minor'], (int) $l['discount_bp']);
                $added += $net + PurchaseOrders::share($net, (int) $l['tax_bp']);
            }
        }

        return $added === $amount
            ? null
            : ['total' => Currency::display($amount, $currency), 'lines' => Currency::display($added, $currency)];
    }

    /**
     * @param array{table: string, number: string, ...} $spec
     * @return array<string, mixed>|null
     */
    private function row(int $tenantId, array $spec, int $id): ?array
    {
        return $this->one(
            "SELECT r.*, {$spec['number']} AS shown_number, c.name AS contact_name, c.email AS contact_email
               FROM {$spec['table']} r
               LEFT JOIN contacts c ON c.id = r.contact_id AND c.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.id = :id",
            [':tenant_id' => $tenantId, ':id' => $id],
        );
    }

    /**
     * @param array<string, int|string> $params
     * @return list<array<string, mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * @param array<string, int|string> $params
     * @return array<string, mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }
}
