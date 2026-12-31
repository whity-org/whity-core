<?php

declare(strict_types=1);

namespace Whity\Core\Accounting;

use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\Events;

/**
 * Closing a month and closing a year (WHIT-1318 A5, design section 32 §3.4).
 *
 * MONTH. Before a month closes, its checklist is read:
 * - drafts dated in it that are still waiting: invoices and bills in draft or
 *   waiting for approval, and manual entries in draft (blocks);
 * - the books balance up to its last day (blocks);
 * - cheques to collect whose date has come and that are still waiting, and
 *   stock moves in it that posted nothing for want of a cost (warnings: they
 *   are things to look at, not reasons to keep a month open).
 * Bank matching joins the list with phase A6. The close itself is
 * `Periods::close`, which this calls once nothing blocks.
 *
 * YEAR. A year closes once it has ended, every earlier year is closed, it has
 * no waiting drafts and its books balance. One closing entry in the general
 * journal, dated its last day, moves every income and cost account's balance
 * for the year to Profit kept from past years (`Ledger::postClosing`, which
 * may post into the last month even when it is already closed). Then every
 * month of the year is locked and the year is marked closed with its closing
 * entry. Reports leave that entry out of profit and loss, so the closed year
 * still shows its income and costs.
 */
final class BooksClosing
{
    public function __construct(
        private readonly AccountingDb $db,
        private readonly AccountingWorkspace $workspace,
        private readonly Periods $periods,
        private readonly Ledger $ledger,
        private readonly AccountingReports $reports,
        private readonly ?StockBooks $stock = null,
        private readonly ?HookManager $hooks = null,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /** The audit action recorded when a closed year is reopened (WHIT-1462). */
    public const AUDIT_YEAR_REOPENED = 'accounting.year.reopened';

    // ── months ─────────────────────────────────────────────────────────────

    /** @return array<string, mixed> */
    public function monthChecklist(int $tenantId, int $periodId): array
    {
        $period = $this->periods->get($tenantId, $periodId);
        $from = (string) $period['starts_on'];
        $to = (string) $period['ends_on'];
        $items = [
            $this->item('drafts', $this->draftsWaiting($tenantId, $from, $to), true),
            $this->item('trial_balance', $this->balanced($tenantId, $to) ? 0 : 1, true),
            $this->item('cheques_due', $this->chequesDue($tenantId, $to), false),
            $this->item('stock_without_cost', $this->stockWaiting($tenantId, $from, $to), false),
        ];

        return [
            'period' => $period,
            'items' => $items,
            'can_close' => $period['status'] === 'open' && array_filter($items, static fn (array $i): bool => $i['blocking'] && !$i['ok']) === [],
        ];
    }

    /** @return array<string, mixed> the closed period */
    public function closeMonth(int $tenantId, int $periodId, ?int $actor): array
    {
        $check = $this->monthChecklist($tenantId, $periodId);
        if ($check['period']['status'] === 'open' && !$check['can_close']) {
            $first = array_values(array_filter($check['items'], static fn (array $i): bool => $i['blocking'] && !$i['ok']))[0];
            throw AccountingRejectedException::coded(
                'checklist',
                $first['key'] === 'drafts'
                    ? 'There are ' . $first['count'] . ' drafts dated in this month still waiting. Issue, post or cancel them first.'
                    : 'The books do not balance up to the end of this month. Ask your accountant before closing it.',
                409,
                $first['key']
            );
        }

        return $this->periods->close($tenantId, $periodId, $actor);
    }

    // ── years ──────────────────────────────────────────────────────────────

    /** @return list<array<string, mixed>> newest first */
    public function years(int $tenantId): array
    {
        $this->workspace->ensure($tenantId);

        return array_map(fn (array $y): array => $this->yearShape($tenantId, $y), $this->db->all(
            'SELECT id, starts_on, ends_on, status, closing_entry_id FROM acc_fiscal_years WHERE tenant_id = :tenant_id ORDER BY starts_on DESC',
            [':tenant_id' => $tenantId]
        ));
    }

    /** @return array<string, mixed> */
    public function yearChecklist(int $tenantId, int $yearId, ?string $today = null): array
    {
        $year = $this->year($tenantId, $yearId);
        $today = $today ?? gmdate('Y-m-d');
        $from = $year['starts_on'];
        $to = $year['ends_on'];
        $earlierOpen = $this->db->one(
            "SELECT COUNT(*) AS n FROM acc_fiscal_years y
              WHERE y.tenant_id = :tenant_id AND y.ends_on < :from AND y.status <> 'closed'
                AND EXISTS (SELECT 1 FROM acc_lines l WHERE l.tenant_id = y.tenant_id AND l.entry_date >= y.starts_on AND l.entry_date <= y.ends_on)",
            [':tenant_id' => $tenantId, ':from' => $from]
        );
        $items = [
            $this->item('year_ended', $to < $today ? 0 : 1, true),
            $this->item('earlier_years', (int) ($earlierOpen['n'] ?? 0), true),
            $this->item('drafts', $this->draftsWaiting($tenantId, $from, $to), true),
            $this->item('trial_balance', $this->balanced($tenantId, $to) ? 0 : 1, true),
        ];

        return [
            'year' => $this->yearShape($tenantId, $year),
            'items' => $items,
            'profit_minor' => array_sum(array_map(static fn (array $l): int => $l['credit_minor'] - $l['debit_minor'], $this->profitLines($tenantId, $from, $to))),
            'can_close' => $year['status'] !== 'closed' && array_filter($items, static fn (array $i): bool => $i['blocking'] && !$i['ok']) === [],
        ];
    }

    /** @return array<string, mixed> the closed year */
    public function closeYear(int $tenantId, int $yearId, ?int $actor, ?string $today = null): array
    {
        [$year, $entryId, $profit] = $this->db->transaction(function () use ($tenantId, $yearId, $actor, $today): array {
            // Before the year is checked: an entry being written now is finished first, and the next one waits (#3469).
            $this->db->holdBooks($tenantId);
            if ($this->db->isPostgres()) {
                $this->db->run(
                    'SELECT id FROM acc_fiscal_years WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE',
                    [':tenant_id' => $tenantId, ':id' => $yearId]
                );
            }

            $check = $this->yearChecklist($tenantId, $yearId, $today);
            $year = $this->year($tenantId, $yearId);
            if ($year['status'] === 'closed') {
                throw (new AccountingRejectedException('This year is already closed', 409))->because('year_closed');
            }
            if (!$check['can_close']) {
                $first = array_values(array_filter($check['items'], static fn (array $i): bool => $i['blocking'] && !$i['ok']))[0];
                $why = match ($first['key']) {
                    'year_ended' => 'A year closes after its last day, ' . $year['ends_on'] . '.',
                    'earlier_years' => 'Close the earlier years first.',
                    'drafts' => 'There are ' . $first['count'] . ' drafts dated in this year still waiting. Issue, post or cancel them first.',
                    default => 'The books do not balance at the end of this year. Ask your accountant before closing it.',
                };
                throw AccountingRejectedException::coded('checklist', $why, 409, (string) $first['key']);
            }

            $lines = $this->profitLines($tenantId, $year['starts_on'], $year['ends_on']);
            $profit = array_sum(array_map(static fn (array $l): int => $l['credit_minor'] - $l['debit_minor'], $lines));
            $entryId = null;
            if ($lines !== []) {
                $retained = $this->db->one(
                    "SELECT id FROM acc_accounts WHERE tenant_id = :tenant_id AND role = 'retained_earnings'",
                    [':tenant_id' => $tenantId]
                ) ?? throw (new AccountingRejectedException('The books have no Profit kept from past years account', 409))->because('no_profit_account');
                // Each income and cost account back to nothing, the difference to retained earnings.
                $closing = [];
                foreach ($lines as $l) {
                    $closing[] = ['account_id' => $l['account_id'], 'debit_minor' => $l['credit_minor'], 'credit_minor' => $l['debit_minor'], 'description' => 'Year closed'];
                }
                if ($profit !== 0) {
                    $closing[] = [
                        'account_id' => (int) $retained['id'],
                        'debit_minor' => $profit < 0 ? -$profit : 0,
                        'credit_minor' => $profit > 0 ? $profit : 0,
                        'description' => $profit > 0 ? 'Profit for the year' : 'Loss for the year',
                    ];
                }
                $posted = $this->ledger->postClosing(
                    $tenantId,
                    $actor,
                    $yearId,
                    $year['ends_on'],
                    'Year ' . $year['starts_on'] . ' to ' . $year['ends_on'] . ' closed',
                    $closing
                );
                $entryId = (int) $posted['entry']['id'];
            }

            $this->db->run(
                "UPDATE acc_periods SET status = 'locked', closed_at = COALESCE(closed_at, CURRENT_TIMESTAMP)
                  WHERE tenant_id = :tenant_id AND fiscal_year_id = :year",
                [':tenant_id' => $tenantId, ':year' => $yearId]
            );
            $updated = $this->db->run(
                "UPDATE acc_fiscal_years SET status = 'closed', closing_entry_id = :entry WHERE tenant_id = :tenant_id AND id = :id AND status <> 'closed'",
                [':tenant_id' => $tenantId, ':id' => $yearId, ':entry' => $entryId]
            );
            if ($updated->rowCount() !== 1) {
                throw (new AccountingRejectedException('This year is already closed', 409))->because('year_closed');
            }

            return [$year, $entryId, $profit];
        });

        $payload = [
            'tenant_id' => $tenantId, 'fiscal_year_id' => $yearId, 'starts_on' => $year['starts_on'], 'ends_on' => $year['ends_on'],
            'closing_entry_id' => $entryId, 'profit_minor' => $profit, 'acting_profile_id' => $actor,
        ];
        $this->hooks?->dispatch(Events::ACCOUNTING_YEAR_CLOSED, $payload);
        try {
            $this->hooks?->dispatchAsync(Events::ACCOUNTING_YEAR_CLOSED_ASYNC, $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[accounting] ' . Events::ACCOUNTING_YEAR_CLOSED_ASYNC . ' could not be queued', $e);
        }

        return $this->yearShape($tenantId, $this->year($tenantId, $yearId));
    }

    /**
     * Reopens a closed year (WHIT-1462). Only an owner may, which the caller
     * checks; this needs the reason, writes it to the audit log and fires
     * `accounting.year.reopened`.
     *
     * The closing entry is reversed (never deleted: the ledger only grows),
     * the year is open again, and its months go from locked back to closed,
     * so posting into one still needs that month reopened, on purpose and
     * with its own reason. Closing the year again posts a new closing entry.
     *
     * Refused when a later year is closed (its opening rests on this one's
     * profit) and when the lock date covers the year.
     *
     * @return array<string, mixed> the reopened year
     */
    public function reopenYear(int $tenantId, int $yearId, ?int $actor, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 500) {
            throw AccountingRejectedException::field('reason', 'Say why the year is reopened, in up to 500 characters')->because('reason_missing', ['limit' => 500]);
        }

        [$year, $closingId, $reversalId] = $this->db->transaction(function () use ($tenantId, $yearId, $actor, $reason): array {
            if ($this->db->isPostgres()) {
                $this->db->run(
                    'SELECT id FROM acc_fiscal_years WHERE tenant_id = :tenant_id AND id = :id FOR UPDATE',
                    [':tenant_id' => $tenantId, ':id' => $yearId]
                );
            }

            $year = $this->year($tenantId, $yearId);
            if ($year['status'] !== 'closed') {
                throw (new AccountingRejectedException('This year is not closed', 409))->because('year_not_closed');
            }
            $later = $this->db->one(
                "SELECT COUNT(*) AS n FROM acc_fiscal_years WHERE tenant_id = :tenant_id AND starts_on > :ends AND status = 'closed'",
                [':tenant_id' => $tenantId, ':ends' => $year['ends_on']]
            );
            if ((int) ($later['n'] ?? 0) > 0) {
                throw AccountingRejectedException::coded('later_year_closed', 'A later year is closed. Reopen the later years first, newest first.', 409)->because('later_year_closed');
            }
            $lock = $this->workspace->books($tenantId)['lock_date'];
            if ($lock !== null && $lock >= $year['starts_on']) {
                throw AccountingRejectedException::coded('lock_date', 'The books are locked up to ' . $lock . '; move the lock date before reopening this year.', 409)->because('before_lock_date', ['date' => $lock]);
            }

            $closingId = $year['closing_entry_id'];
            // Locked months take no entry at all; the reversal goes in as the
            // closing entry did, into closed months.
            $this->db->run(
                "UPDATE acc_periods SET status = 'closed' WHERE tenant_id = :tenant_id AND fiscal_year_id = :year AND status = 'locked'",
                [':tenant_id' => $tenantId, ':year' => $yearId]
            );
            $reversal = null;
            if ($closingId !== null) {
                $posted = $this->ledger->reverseClosing(
                    $tenantId,
                    $actor,
                    $yearId,
                    $closingId,
                    'Year ' . $year['starts_on'] . ' to ' . $year['ends_on'] . ' reopened: ' . $reason
                );
                $reversal = (int) $posted['entry']['id'];
            }
            $updated = $this->db->run(
                "UPDATE acc_fiscal_years SET status = 'open', closing_entry_id = NULL WHERE tenant_id = :tenant_id AND id = :id AND status = 'closed'",
                [':tenant_id' => $tenantId, ':id' => $yearId]
            );
            if ($updated->rowCount() !== 1) {
                throw (new AccountingRejectedException('This year is not closed', 409))->because('year_not_closed');
            }

            return [$year, $closingId, $reversal];
        });

        $payload = [
            'tenant_id' => $tenantId, 'fiscal_year_id' => $yearId, 'starts_on' => $year['starts_on'], 'ends_on' => $year['ends_on'],
            'closing_entry_id' => $closingId, 'reversal_entry_id' => $reversalId, 'reason' => $reason, 'acting_profile_id' => $actor,
        ];
        $this->audit?->record(self::AUDIT_YEAR_REOPENED, [
            'tenant_id' => $tenantId,
            'actor_user_id' => $actor,
            'target_type' => 'accounting.fiscal_year',
            'target_id' => $yearId,
            'metadata' => [
                'starts_on' => $year['starts_on'], 'ends_on' => $year['ends_on'], 'reason' => $reason,
                'closing_entry_id' => $closingId, 'reversal_entry_id' => $reversalId,
            ],
        ]);
        $this->hooks?->dispatch(Events::ACCOUNTING_YEAR_REOPENED, $payload);
        try {
            $this->hooks?->dispatchAsync(Events::ACCOUNTING_YEAR_REOPENED_ASYNC, $payload);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[accounting] ' . Events::ACCOUNTING_YEAR_REOPENED_ASYNC . ' could not be queued', $e);
        }

        return $this->yearShape($tenantId, $this->year($tenantId, $yearId));
    }

    // ── the pieces ─────────────────────────────────────────────────────────

    /** @return array{key: string, ok: bool, blocking: bool, count: int} */
    private function item(string $key, int $count, bool $blocking): array
    {
        return ['key' => $key, 'ok' => $count === 0, 'blocking' => $blocking, 'count' => $count];
    }

    private function draftsWaiting(int $tenantId, string $from, string $to): int
    {
        $documents = $this->db->one(
            "SELECT COUNT(*) AS n FROM acc_invoices
              WHERE tenant_id = :tenant_id AND status IN ('draft', 'waiting_approval') AND issue_date >= :from AND issue_date <= :to",
            [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to]
        );
        $entries = $this->db->one(
            "SELECT COUNT(*) AS n FROM acc_manual_entries
              WHERE tenant_id = :tenant_id AND status IN ('draft', 'posting') AND entry_date >= :from AND entry_date <= :to",
            [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to]
        );

        return (int) ($documents['n'] ?? 0) + (int) ($entries['n'] ?? 0);
    }

    private function balanced(int $tenantId, string $to): bool
    {
        $tb = $this->reports->trialBalance($tenantId, $this->periods->yearStart($tenantId, $to), $to, BranchScope::whole());

        return $tb['balanced'] === true;
    }

    private function chequesDue(int $tenantId, string $to): int
    {
        $row = $this->db->one(
            "SELECT COUNT(*) AS n FROM acc_payments
              WHERE tenant_id = :tenant_id AND direction = 'in' AND cheque_status = 'waiting' AND cheque_due_on <= :to",
            [':tenant_id' => $tenantId, ':to' => $to]
        );

        return (int) ($row['n'] ?? 0);
    }

    private function stockWaiting(int $tenantId, string $from, string $to): int
    {
        if ($this->stock === null) {
            return 0;
        }
        $n = 0;
        foreach ($this->stock->waiting($tenantId, 1000) as $move) {
            $day = substr((string) $move['occurred_at'], 0, 10);
            if ($day >= $from && $day <= $to) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Each income and cost account's debits and credits for the year, closing
     * entries left out, for the ones that are not nothing.
     *
     * @return list<array{account_id: int, debit_minor: int, credit_minor: int}> netted to one side each
     */
    private function profitLines(int $tenantId, string $from, string $to): array
    {
        $out = [];
        foreach ($this->db->all(
            "SELECT l.account_id, SUM(l.debit_minor) AS debit, SUM(l.credit_minor) AS credit
               FROM acc_lines l JOIN acc_accounts a ON a.id = l.account_id AND a.tenant_id = l.tenant_id
              WHERE l.tenant_id = :tenant_id AND l.entry_date >= :from AND l.entry_date <= :to AND a.type IN ('income', 'expense')
                AND NOT EXISTS (SELECT 1 FROM acc_fiscal_years y WHERE y.tenant_id = l.tenant_id AND y.closing_entry_id = l.entry_id)
              GROUP BY l.account_id
              ORDER BY l.account_id",
            [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to]
        ) as $r) {
            $net = (int) $r['debit'] - (int) $r['credit'];
            if ($net !== 0) {
                $out[] = ['account_id' => (int) $r['account_id'], 'debit_minor' => max(0, $net), 'credit_minor' => max(0, -$net)];
            }
        }

        return $out;
    }

    /** @return array{id: int, starts_on: string, ends_on: string, status: string, closing_entry_id: ?int} */
    private function year(int $tenantId, int $yearId): array
    {
        $row = $this->db->one(
            'SELECT id, starts_on, ends_on, status, closing_entry_id FROM acc_fiscal_years WHERE tenant_id = :tenant_id AND id = :id',
            [':tenant_id' => $tenantId, ':id' => $yearId]
        ) ?? throw AccountingRejectedException::notFound('Year');

        return [
            'id' => (int) $row['id'],
            'starts_on' => substr((string) $row['starts_on'], 0, 10),
            'ends_on' => substr((string) $row['ends_on'], 0, 10),
            'status' => (string) $row['status'],
            'closing_entry_id' => AccountingDb::int($row['closing_entry_id']),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: int, starts_on: string, ends_on: string, status: string, closing_entry_id: ?int}
     */
    private function yearShape(int $tenantId, array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'starts_on' => substr((string) $row['starts_on'], 0, 10),
            'ends_on' => substr((string) $row['ends_on'], 0, 10),
            'status' => (string) $row['status'] === 'closed' ? 'closed' : 'open',
            'closing_entry_id' => AccountingDb::int($row['closing_entry_id'] ?? null),
        ];
    }
}
