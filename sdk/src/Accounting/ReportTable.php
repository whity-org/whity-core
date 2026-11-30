<?php

declare(strict_types=1);

namespace Whity\Sdk\Accounting;

/**
 * A money report (SDK 1.178, WHIT-1318 A5, design section 32 §8): profit and
 * loss, the balance sheet or the simple cash flow, in the books' base
 * currency.
 *
 * - `kind`: `profit_and_loss`, `balance_sheet` or `cash_flow`.
 * - `from` and `to`: the dates; a balance sheet has `to` only (its date).
 * - `sections`: section key => rows. Profit and loss: `income`,
 *   `cost_of_sales`, `running_costs`. Balance sheet: `assets`, `liabilities`,
 *   `equity`. Cash flow: `months`, one row a month with its net.
 * - `totals`: profit and loss `income_minor`, `cost_of_sales_minor`,
 *   `gross_profit_minor`, `running_costs_minor`, `net_profit_minor`; balance
 *   sheet `assets`, `liabilities`, `equity`, `liabilities_and_equity`; cash
 *   flow `opening_minor`, `in_minor`, `out_minor`, `closing_minor`.
 */
final class ReportTable
{
    /**
     * @param array<string, list<ReportRow>> $sections
     * @param array<string, int> $totals
     */
    public function __construct(
        public readonly string $kind,
        public readonly ?string $from,
        public readonly string $to,
        public readonly string $currency,
        public readonly array $sections,
        public readonly array $totals,
    ) {
    }

    /**
     * @param string $kind `profit_and_loss`, `balance_sheet` or `cash_flow`
     * @param array<string, mixed> $data the API's report body
     */
    public static function fromArray(string $kind, array $data): self
    {
        $sections = [];
        if ($kind === 'cash_flow') {
            $rows = [];
            foreach (is_array($data['months'] ?? null) ? $data['months'] : [] as $m) {
                if (is_array($m)) {
                    $month = is_string($m['month'] ?? null) ? $m['month'] : '';
                    $rows[] = new ReportRow(null, $month, $month, is_int($m['net_minor'] ?? null) ? $m['net_minor'] : 0, null, $month);
                }
            }
            $sections['months'] = $rows;
            $totals = [];
            foreach (['opening_minor', 'in_minor', 'out_minor', 'closing_minor'] as $k) {
                $totals[$k] = is_int($data[$k] ?? null) ? $data[$k] : 0;
            }
        } else {
            foreach (is_array($data['sections'] ?? null) ? $data['sections'] : [] as $section) {
                if (!is_array($section) || !is_string($section['key'] ?? null)) {
                    continue;
                }
                $rows = [];
                foreach (is_array($section['rows'] ?? null) ? $section['rows'] : [] as $row) {
                    if (is_array($row)) {
                        $rows[] = ReportRow::fromArray($row);
                    }
                }
                $sections[$section['key']] = $rows;
            }
            $totals = [];
            foreach (is_array($data['totals'] ?? null) ? $data['totals'] : [] as $k => $v) {
                if (is_string($k) && is_int($v)) {
                    $totals[$k] = $v;
                }
            }
        }

        return new self(
            kind: $kind,
            from: is_string($data['from'] ?? null) ? $data['from'] : null,
            to: is_string($data['to'] ?? null) ? $data['to'] : (is_string($data['as_of'] ?? null) ? $data['as_of'] : ''),
            currency: is_string($data['currency'] ?? null) ? $data['currency'] : '',
            sections: $sections,
            totals: $totals,
        );
    }
}
