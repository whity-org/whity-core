<?php

declare(strict_types=1);

namespace Whity\Core\Agent;

use PDO;
use Throwable;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Money\Currency;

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
 *  - `mismatch`: the total isn't what the lines add up to. Never approved.
 *
 * Drafts and cancelled records don't count as having happened.
 */
final class ProposalAmounts
{
    public const FIRST_TIME  = 'first_time';
    public const MUCH_LARGER = 'much_larger';

    /** Proposed with the design; the owner may set another. */
    public const MUCH_LARGER_THAN = 2;

    /**
     * What each route acts on. `happened`: which rows count as earlier ones, and
     * `on`: the day they did. `same`: what else makes two of them the same kind.
     */
    private const RECORDS = [
        'invoice' => [
            'table' => 'acc_invoices', 'amount' => 'total_minor', 'number' => 'COALESCE(r.number, r.supplier_number)', 'same' => 'kind',
            'on' => 'issue_date', 'happened' => "r.status NOT IN ('draft', 'waiting_approval', 'cancelled')",
            'lines' => ['acc_invoice_lines', 'invoice_id', 'total_minor'],
        ],
        'payment' => [
            'table' => 'acc_payments', 'amount' => 'amount_minor', 'number' => 'r.number', 'same' => 'direction',
            'on' => 'paid_on', 'happened' => "r.status = 'posted'", 'lines' => null,
        ],
        'quote' => [
            'table' => 'sales_quotes', 'amount' => 'total_minor', 'number' => 'r.number', 'same' => null,
            'on' => 'sent_at', 'happened' => 'r.sent_at IS NOT NULL',
            'lines' => ['sales_quote_lines', 'quote_id', 'line_total_minor'],
        ],
        'order' => [
            'table' => 'inv_orders', 'amount' => 'total_minor', 'number' => 'r.number', 'same' => 'kind',
            'on' => 'submitted_at', 'happened' => "r.submitted_at IS NOT NULL AND r.status <> 'cancelled'",
            'lines' => ['inv_order_lines', 'order_id', 'line_total_minor'],
        ],
    ];

    private const ROUTES = [
        '/api/accounting/invoices/{id}'        => 'invoice',
        '/api/accounting/bills/{id}'           => 'invoice',
        '/api/accounting/payments/{id}'        => 'payment',
        '/api/sales/quotes/{id}'               => 'quote',
        '/api/inventory/purchase-orders/{id}'  => 'order',
    ];

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * What is known about the amount of one call, or null when core can't say.
     *
     * @param array<string, mixed> $arguments
     * @return array{text: string, contact: ?string, unusual: list<array{code: string, times?: int, largest?: string}>, mismatch: ?array{total: string, lines: string}}|null
     */
    public function of(int $tenantId, ?string $path, array $arguments): ?array
    {
        $kind = $path === null ? null : self::recordFor($path);
        $id   = ProposalSubjects::idOf($arguments);
        if ($kind === null || $id === null) {
            return null;
        }
        try {
            return $this->look($tenantId, $kind, $id);
        } catch (Throwable $e) {
            // No answer is "not checked", which is what a client then says.
            ScrubbedErrorLog::failure("[ProposalAmounts] tenant {$tenantId}", $e);

            return null;
        }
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
    private function look(int $tenantId, string $kind, int $id): ?array
    {
        $spec = self::RECORDS[$kind];
        $row  = $this->one(
            "SELECT r.*, {$spec['number']} AS shown_number, c.name AS contact_name
               FROM {$spec['table']} r
               LEFT JOIN contacts c ON c.id = r.contact_id AND c.tenant_id = r.tenant_id
              WHERE r.tenant_id = :tenant_id AND r.id = :id",
            [':tenant_id' => $tenantId, ':id' => $id],
        );
        if ($row === null) {
            return null;
        }
        $amount   = (int) $row[$spec['amount']];
        $currency = (string) $row['currency'];
        $contact  = is_string($row['contact_name']) && trim($row['contact_name']) !== '' ? trim($row['contact_name']) : null;

        return [
            'text'     => Currency::display($amount, $currency),
            'contact'  => $contact,
            'unusual'  => $this->unusual($tenantId, $spec, $row, $amount, $currency),
            'mismatch' => $spec['lines'] === null ? null : $this->mismatch($tenantId, $spec['lines'], $row, $amount, $currency),
        ];
    }

    /**
     * @param array{table: string, amount: string, number: string, same: ?string, on: string, happened: string, lines: ?array{0: string, 1: string, 2: string}} $spec
     * @param array<string, mixed> $row
     * @return list<array{code: string, times?: int, largest?: string}>
     */
    private function unusual(int $tenantId, array $spec, array $row, int $amount, string $currency): array
    {
        $earlier = "FROM {$spec['table']} r WHERE r.tenant_id = :tenant_id AND r.id <> :id AND {$spec['happened']}";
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

        $found = [];
        if ($row['contact_id'] !== null) {
            $known = $this->one("SELECT COUNT(*) AS n {$earlier} AND r.contact_id = :contact", $params + [':contact' => (int) $row['contact_id']]);
            if ((int) ($known['n'] ?? 0) === 0) {
                $found[] = ['code' => self::FIRST_TIME];
            }
        }
        $year    = gmdate('Y-m-d', strtotime('-12 months'));
        $largest = $this->one(
            "SELECT MAX(r.{$spec['amount']}) AS largest {$earlier} AND r.currency = :currency AND r.{$spec['on']} >= :since",
            $params + [':currency' => $currency, ':since' => $year],
        );
        $most = (int) ($largest['largest'] ?? 0);
        if ($most > 0 && $amount > self::MUCH_LARGER_THAN * $most) {
            $found[] = ['code' => self::MUCH_LARGER, 'times' => intdiv($amount, $most), 'largest' => Currency::display($most, $currency)];
        }

        return $found;
    }

    /**
     * The total beside what the lines and the tax add up to, when they differ.
     *
     * @param array{0: string, 1: string, 2: string} $lines table, its column naming the record, a line's amount
     * @param array<string, mixed> $row
     * @return array{total: string, lines: string}|null
     */
    private function mismatch(int $tenantId, array $lines, array $row, int $amount, string $currency): ?array
    {
        [$table, $owner, $column] = $lines;
        $sum = $this->one(
            "SELECT COUNT(*) AS n, SUM({$column}) AS amount FROM {$table} WHERE tenant_id = :tenant_id AND {$owner} = :id",
            [':tenant_id' => $tenantId, ':id' => (int) $row['id']],
        );
        $added = (int) ($sum['amount'] ?? 0);
        // An invoice's line amounts hold their tax; a quote's do when its prices do; an order's never.
        $holdsTax = $table === 'acc_invoice_lines'
            || ($table === 'sales_quote_lines' && in_array($row['prices_include_tax'], [true, 1, '1', 't', 'true'], true));
        if (!$holdsTax) {
            $added += (int) $row['tax_minor'];
        }

        return $added === $amount
            ? null
            : ['total' => Currency::display($amount, $currency), 'lines' => Currency::display($added, $currency)];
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
