<?php

declare(strict_types=1);

namespace Whity\Core\Report\Feed;

use Whity\Core\Branch\BranchRefusedException;
use Whity\Core\Report\BranchedReports;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Accounting\ReportQuery;
use Whity\Sdk\Contribute\WorkspaceReports;

/**
 * An aggregated report in the feed, flattened (WHIT-1554, design section 43
 * §4.3, DF.3): core's money reports (`MoneyProfitAndLoss`, …) and the reports
 * a plugin adds through `WorkspaceReports` (`ReportSubscriptions`, …), the same
 * figures the Reports screen prints.
 *
 * ONE ROW PER CELL
 * ----------------
 * A report's columns are known only once it has run, and differ between
 * reports, while `$metadata` has to be the same for every request. So each
 * cell of the report is a row: `line` (the report's row, from 1), `row_label`
 * (that row's first text), `figure` and `figure_label` (the report's column),
 * and its value in `amount` (a decimal, with `currency`), `number`, `date` or
 * `text`, by the column's type. A tool pivots `figure` back into columns.
 * The key is `line × 1000 + the column's position`.
 *
 * THE REPORT'S QUERY
 * ------------------
 * `from` and `to`, or `as_of`, are REQUIRED when the report reads them; a
 * request without them answers 400 naming them. `branch_id` and `basis` are
 * optional. They are given as `$filter` with `eq` (`from eq 2026-01-01`) or as
 * plain parameters (`?from=2026-01-01&to=2026-12-31`), which the handler folds
 * into the filter. Each row echoes them. `updated_at` is when the report ran:
 * a report is worked out from the books each time, so incremental refresh
 * has nothing to save here; load it whole.
 */
final class ReportFeedDataset extends MemoryFeedDataset
{
    /** The query keys a report may read, as the feed's columns. */
    private const QUERY = ['from' => 'from', 'to' => 'to', 'as_of' => 'as_of', 'ou_id' => 'branch_id', 'basis' => 'basis'];

    /** Plain parameters the handler folds into `$filter` for a report. */
    public const PARAMETERS = ['from', 'to', 'as_of', 'branch_id', 'basis'];

    /** @var list<FeedColumn>|null */
    private ?array $columns = null;

    /**
     * @param (\Closure(int, int): bool)|null $branchExists whether a unit id is a unit of a workspace
     */
    public function __construct(
        private readonly WorkspaceReports $reports,
        private readonly string $reportKey,
        private readonly string $entitySet,
        private readonly BranchedReports $branched,
        private readonly ?\Closure $branchExists = null,
    ) {
    }

    /** `profit_and_loss` → `ProfitAndLoss`. */
    public static function pascal(string $key): string
    {
        return str_replace(' ', '', ucwords(str_replace('_', ' ', $key)));
    }

    public function entitySet(): string
    {
        return $this->entitySet;
    }

    public function entityType(): string
    {
        return $this->entitySet . 'Cell';
    }

    public function requiredPermission(): string
    {
        return $this->reports->permission($this->reportKey);
    }

    protected function titles(): array
    {
        return ['en' => $this->reports->label($this->reportKey, 'en'), 'ar' => $this->reports->label($this->reportKey, 'ar')];
    }

    public function feedColumns(): array
    {
        if ($this->columns !== null) {
            return $this->columns;
        }
        $reads = $this->reads();
        $columns = [FeedColumn::key('id', 'Cell', 'الخلية', 'id')];
        if (in_array('from', $reads, true)) {
            $columns[] = FeedColumn::date('from', 'From', 'من', 'from', true);
        }
        if (in_array('to', $reads, true)) {
            $columns[] = FeedColumn::date('to', 'To', 'إلى', 'to', true);
        }
        if (in_array('as_of', $reads, true)) {
            $columns[] = FeedColumn::date('as_of', 'As of', 'حتى تاريخ', 'as_of', true);
        }
        if (in_array('ou_id', $reads, true)) {
            $columns[] = FeedColumn::int('branch_id', 'Branch', 'الفرع', 'branch_id', true);
        }
        if (in_array('basis', $reads, true)) {
            $columns[] = FeedColumn::string('basis', 'Aged by (due_date or invoice_date)', 'الأعمار حسب (تاريخ الاستحقاق أو تاريخ الفاتورة)', 'basis', true);
        }

        return $this->columns = array_merge($columns, [
            FeedColumn::int('line', 'Line', 'السطر', 'line', true),
            FeedColumn::string('row_label', 'Row', 'السطر (النص)'),
            FeedColumn::string('figure', 'Figure', 'الرقم', 'figure', true),
            FeedColumn::string('figure_label', 'Figure (label)', 'الرقم (الوصف)'),
            FeedColumn::string('currency', 'Currency', 'العملة'),
            FeedColumn::decimal('amount', 'Amount', 'المبلغ'),
            FeedColumn::decimal('number', 'Number', 'العدد'),
            FeedColumn::date('date', 'Date', 'التاريخ'),
            FeedColumn::string('text', 'Text', 'النص'),
            FeedColumn::changed('updated_at'),
            FeedColumn::deleted(),
        ]);
    }

    protected function candidates(int $tenantId, int $callerId, callable $hasPermission, FeedQuery $query, int $limit): array
    {
        unset($limit);
        $asked = $this->asked($query);
        if (in_array(['deleted', 'eq', true], array_map(static fn (FeedFilter $f): array => [$f->column, $f->operator, $f->value], $query->filters), true)) {
            return [];
        }
        $reportQuery = new ReportQuery($asked['from'], $asked['to'], $asked['as_of'], $asked['ou_id'], $asked['basis'] ?? ReportQuery::BASIS_DUE_DATE);
        if ($reportQuery->ouId !== null) {
            $exists = $this->branchExists === null || ($this->branchExists)($tenantId, $reportQuery->ouId);
            if (!$exists || !$hasPermission($this->requiredPermission(), $reportQuery->ouId)) {
                throw FeedQueryException::badRequest('That branch is not one you can read.');
            }
        }
        if ($tenantId < 1 || TenantContext::getTenantId() !== $tenantId) {
            throw new \RuntimeException('A report runs in the workspace of the call');
        }
        try {
            // Rows of part of the company always carry the branch they cover.
            $reportQuery = $this->branched->namingItsBranch($this->reports, $this->reportKey, $reportQuery, $tenantId, $callerId);
            $sheet = $this->branched->sheet($this->reports, $this->reportKey, $reportQuery, 'en', $tenantId, $callerId);
        } catch (BranchRefusedException $e) {
            throw FeedQueryException::badRequest($e->clientMessage . '.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $echo = ['from' => $asked['from'], 'to' => $asked['to'], 'as_of' => $asked['as_of'], 'branch_id' => $reportQuery->ouId, 'basis' => $asked['basis']];
        $textKey = null;
        foreach ($sheet->columns as $column) {
            if ($column['type'] === 'text') {
                $textKey = $column['key'];
                break;
            }
        }
        $rows = [];
        foreach ($sheet->rows as $i => $values) {
            $line = $i + 1;
            foreach ($sheet->columns as $c => $column) {
                $value = $values[$column['key']] ?? null;
                $rows[] = $echo + [
                    'id' => $line * 1000 + $c + 1,
                    'updated_at' => $now,
                    'deleted' => false,
                    'line' => $line,
                    'row_label' => $textKey !== null && isset($values[$textKey]) ? (string) $values[$textKey] : null,
                    'figure' => $column['key'],
                    'figure_label' => $column['label'],
                    'currency' => $column['type'] === 'amount' && $sheet->currency !== '' ? $sheet->currency : null,
                    'amount' => $column['type'] === 'amount' && $value !== null && $value !== '' ? (string) $value : null,
                    'number' => $column['type'] === 'number' && $value !== null && $value !== '' ? (string) $value : null,
                    'date' => $column['type'] === 'date' && is_string($value) ? $value : null,
                    'text' => $column['type'] === 'text' && $value !== null ? (string) $value : null,
                ];
            }
        }

        return $rows;
    }

    /** @return list<string> the report's query keys the feed knows */
    private function reads(): array
    {
        return array_values(array_intersect(array_keys(self::QUERY), $this->reports->queryKeys($this->reportKey)));
    }

    /**
     * The report's query from the request's `eq` filters on its keys. Those
     * filters then match every row, which echoes them.
     *
     * @return array{from: ?string, to: ?string, as_of: ?string, ou_id: ?int, basis: ?string}
     * @throws FeedQueryException
     */
    private function asked(FeedQuery $query): array
    {
        $reads = $this->reads();
        $byColumn = array_flip(self::QUERY);
        $asked = ['from' => null, 'to' => null, 'as_of' => null, 'ou_id' => null, 'basis' => null];
        foreach ($query->filters as $filter) {
            $key = $byColumn[$filter->column] ?? null;
            if ($key === null) {
                continue;
            }
            if ($filter->operator !== 'eq' || $filter->value === null) {
                throw FeedQueryException::notImplemented(sprintf('%s takes %s with eq only, such as %s eq 2026-01-01.', $this->entitySet, $filter->column, $filter->column));
            }
            if ($asked[$key] !== null && $asked[$key] !== $filter->value) {
                throw FeedQueryException::badRequest(sprintf('%s is given twice.', $filter->column));
            }
            $asked[$key] = $key === 'ou_id' ? (int) $filter->value : (string) $filter->value;
        }
        if ($asked['basis'] !== null && !in_array($asked['basis'], [ReportQuery::BASIS_DUE_DATE, ReportQuery::BASIS_INVOICE_DATE], true)) {
            throw FeedQueryException::badRequest('basis is due_date or invoice_date.');
        }
        $missing = array_values(array_filter(['from', 'to', 'as_of'], static fn (string $k): bool => in_array($k, $reads, true) && $asked[$k] === null));
        if ($missing !== []) {
            throw FeedQueryException::badRequest(sprintf(
                '%s needs %s, such as ?%s. Add %s to the feed address.',
                $this->entitySet,
                implode(' and ', $missing),
                implode('&', array_map(static fn (string $k): string => $k . '=2026-01-01', $missing)),
                count($missing) === 1 ? 'it' : 'them'
            ));
        }
        if ($asked['from'] !== null && $asked['to'] !== null && $asked['from'] > $asked['to']) {
            throw FeedQueryException::badRequest('from is on or before to.');
        }

        return [
            'from' => $asked['from'] === null ? null : (string) $asked['from'],
            'to' => $asked['to'] === null ? null : (string) $asked['to'],
            'as_of' => $asked['as_of'] === null ? null : (string) $asked['as_of'],
            'ou_id' => $asked['ou_id'] === null ? null : (int) $asked['ou_id'],
            'basis' => $asked['basis'],
        ];
    }
}
