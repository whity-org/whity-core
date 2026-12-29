<?php

declare(strict_types=1);

namespace Whity\Core\Accounting\Host;

use Whity\Core\Accounting\AccountingReports;
use Whity\Core\Accounting\FinancialReports;
use Whity\Sdk\Accounting\ReportTable;
use Whity\Sdk\Accounting\Reports;
use Whity\Sdk\Accounting\TrialBalance;

/** Reports from the ledger for plugins, read-only (SDK 1.154, WHIT-1318). */
final class HostReports implements Reports
{
    public function __construct(
        private readonly AccountingReports $reports,
        private readonly HostAccountingGuard $guard,
        private readonly ?FinancialReports $financial = null,
    ) {
    }

    public function trialBalance(string $from, string $to, ?int $ouId = null): TrialBalance
    {
        $tenantId = $this->guard->workspace();
        $branches = $this->guard->reports($tenantId, $ouId);

        return TrialBalance::fromArray(HostAccountingGuard::run(fn (): array => $this->reports->trialBalance($tenantId, $from, $to, $branches)));
    }

    public function profitAndLoss(string $from, string $to, ?int $ouId = null): ReportTable
    {
        $tenantId = $this->guard->workspace();
        $branches = $this->guard->reports($tenantId, $ouId);

        return ReportTable::fromArray('profit_and_loss', HostAccountingGuard::run(fn (): array => $this->financial()->profitAndLoss($tenantId, $from, $to, $branches)));
    }

    public function balanceSheet(string $asOf, ?int $ouId = null): ReportTable
    {
        $tenantId = $this->guard->workspace();
        $branches = $this->guard->reports($tenantId, $ouId);

        return ReportTable::fromArray('balance_sheet', HostAccountingGuard::run(fn (): array => $this->financial()->balanceSheet($tenantId, $asOf, $branches)));
    }

    public function cashFlow(string $from, string $to): ReportTable
    {
        $tenantId = $this->guard->workspace();
        $branches = $this->guard->reports($tenantId, null);

        return ReportTable::fromArray('cash_flow', HostAccountingGuard::run(fn (): array => $this->financial()->cashFlow($tenantId, $from, $to, $branches)));
    }

    private function financial(): FinancialReports
    {
        return $this->financial ?? throw new \LogicException('The money reports are not wired on this host');
    }
}
