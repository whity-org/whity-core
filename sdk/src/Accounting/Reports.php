<?php

declare(strict_types=1);

namespace Whity\Sdk\Accounting;

/**
 * Reports read from the ledger, for a plugin (SDK 1.154, WHIT-1318, register
 * AC.23). The trial balance arrives first; profit and loss, the balance sheet
 * and the aged reports arrive with phase A5.
 */
interface Reports
{
    /**
     * Every account's opening balance, debits, credits and closing balance
     * for a date range, `YYYY-MM-DD` to `YYYY-MM-DD`. `ouId` limits it to one
     * branch.
     *
     * @throws AccountingRejected
     */
    public function trialBalance(string $from, string $to, ?int $ouId = null): TrialBalance;

    /**
     * Income, cost of sales, gross profit, running costs and net profit for
     * the dates, by account (SDK 1.178, A5). Each year's closing entry is left
     * out, so a closed year still shows its income and costs.
     */
    public function profitAndLoss(string $from, string $to, ?int $ouId = null): ReportTable;

    /**
     * What we own, what we owe and owners' money at a date (SDK 1.178, A5),
     * with this year's profit until the year is closed.
     */
    public function balanceSheet(string $asOf, ?int $ouId = null): ReportTable;

    /** Money in and out of cash and bank by month (SDK 1.178, A5). */
    public function cashFlow(string $from, string $to): ReportTable;
}
