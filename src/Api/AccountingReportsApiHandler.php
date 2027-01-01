<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Accounting\AccountingDb;
use Whity\Core\Accounting\AccountingRejectedException;
use Whity\Core\Accounting\AccountingReports;
use Whity\Core\Accounting\AccountingWorkspace;
use Whity\Core\Accounting\BooksClosing;
use Whity\Core\Accounting\FinancialReports;
use Whity\Core\Accounting\Periods;
use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchRefusedException;
use Whity\Core\Branch\BranchScope;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Money\Currency;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\CsvCell;
use Whity\Http\JsonBody;
use Whity\Http\Validation\Field;
use Whity\Http\Validation\FieldValidator;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * The money reports and closing of phase A5 (WHIT-1318, design section 32
 * §3.4, §8), for Money › Overview, Reports, close a month and close a year.
 *
 * Routes (permissions on the router):
 * - GET  /api/accounting/overview                      accounting:read (the customers to ask with invoices:read, the bills to pay with bills:read)
 * - GET  /api/accounting/branches                      accounting:read (the branch picker; WHIT-1461)
 * - GET  /api/accounting/reports/profit-and-loss       accounting:read
 * - GET  /api/accounting/reports/balance-sheet         accounting:read
 * - GET  /api/accounting/reports/cash-flow             accounting:read
 * - GET  /api/accounting/periods/{id}/checklist        accounting:read
 * - POST /api/accounting/periods/{id}/close            accounting:close (reads the checklist first)
 * - GET  /api/accounting/years                         accounting:read
 * - GET  /api/accounting/years/{id}/checklist          accounting:read
 * - POST /api/accounting/years/{id}/close              accounting:close
 * - POST /api/accounting/years/{id}/reopen             accounting:close, and an owner of the workspace (WHIT-1462)
 * - GET  /api/accounting/export/entries                accounting:read (CSV for your accountant)
 * - GET  /api/accounting/export/trial-balance          accounting:read (CSV)
 *
 * Every read and write is the caller's workspace only: rows of another
 * workspace are never found (404), and the system tenant has no books.
 */
final class AccountingReportsApiHandler
{
    /** Lines in one export; a longer period is asked for in parts. */
    public const MAX_EXPORT_LINES = 100000;

    public function __construct(
        private readonly FinancialReports $financial,
        private readonly BooksClosing $closing,
        private readonly AccountingReports $reports,
        private readonly AccountingDb $db,
        private readonly AccountingWorkspace $workspace,
        private readonly BranchAccess $branches,
        private readonly ?\Closure $isOwner = null,
        /** `fn (int $tenantId, int $profileId, string $permission): bool`; without it the Overview names no invoice and no bill. */
        private readonly ?\Closure $mayRead = null,
    ) {
    }

    public function overview(Request $request): Response
    {
        return $this->run($request, 'overview', function (int $tenantId, ?int $actor) use ($request): Response {
            // Money in the bank, what is owed and the tax have no branch.
            $this->branches->requireAll($tenantId, $actor, CorePermissions::ACCOUNTING_READ);
            // The route asks for accounting:read only; the documents need their own right.
            $may = fn (string $permission): bool => $actor !== null && $this->mayRead !== null
                && McpCallerScope::permits($request->user ?? McpCallerScope::active(), $permission, true)
                && ($this->mayRead)($tenantId, $actor, $permission) === true
                && $this->branches->seesAll($tenantId, $actor, $permission);

            return Response::json(['data' => $this->financial->overview(
                $tenantId,
                gmdate('Y-m-d'),
                $may(CorePermissions::INVOICES_READ),
                $may(CorePermissions::BILLS_READ),
            )]);
        });
    }

    public function branches(Request $request): Response
    {
        return $this->run($request, 'branches', function (int $tenantId, ?int $actor): Response {
            $scope = $this->branches->scope($tenantId, $actor, CorePermissions::ACCOUNTING_READ);

            // `limited` tells the picker that no branch named is not the whole company.
            return Response::json(['data' => $this->financial->branches($tenantId, $scope)] + ($scope->isLimited() ? ['limited' => true] : []));
        });
    }

    public function profitAndLoss(Request $request): Response
    {
        return $this->run($request, 'profit and loss', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $compare = $q['compare'] ?? null;
            if ($compare !== null && !in_array($compare, ['previous_period', 'previous_year'], true)) {
                return Response::error('compare is previous_period or previous_year', 422, ['field' => 'compare']);
            }

            return Response::json(['data' => $this->financial->profitAndLoss(
                $tenantId,
                $q['from'] ?? gmdate('Y-m-01'),
                $q['to'] ?? gmdate('Y-m-d'),
                $this->readable($tenantId, $actor, $q),
                $compare,
                ($q['months'] ?? '') === 'true'
            )]);
        });
    }

    public function balanceSheet(Request $request): Response
    {
        return $this->run($request, 'balance sheet', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $compare = $q['compare'] ?? null;
            if ($compare !== null && $compare !== 'previous_year') {
                return Response::error('compare is previous_year', 422, ['field' => 'compare']);
            }

            return Response::json(['data' => $this->financial->balanceSheet($tenantId, $q['as_of'] ?? gmdate('Y-m-d'), $this->readable($tenantId, $actor, $q), $compare)]);
        });
    }

    public function cashFlow(Request $request): Response
    {
        return $this->run($request, 'cash flow', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $to = $q['to'] ?? gmdate('Y-m-d');
            $from = $q['from'] ?? (new \DateTimeImmutable(substr($to, 0, 8) . '01'))->modify('-5 months')->format('Y-m-d');

            return Response::json(['data' => $this->financial->cashFlow($tenantId, $from, $to, $this->readable($tenantId, $actor, $q))]);
        });
    }

    /** @param array<string, string> $params */
    public function monthChecklist(Request $request, array $params): Response
    {
        return $this->run($request, 'month checklist', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->branches->requireAll($tenantId, $actor, CorePermissions::ACCOUNTING_READ);

            return Response::json(['data' => $this->closing->monthChecklist($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function closeMonth(Request $request, array $params): Response
    {
        return $this->run($request, 'close month', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->branches->requireAll($tenantId, $actor, CorePermissions::ACCOUNTING_CLOSE);

            return Response::json(['data' => $this->closing->closeMonth($tenantId, (int) $params['id'], $actor)]);
        });
    }

    public function years(Request $request): Response
    {
        return $this->run($request, 'years', fn (int $tenantId): Response => Response::json(['data' => $this->closing->years($tenantId)]));
    }

    /** @param array<string, string> $params */
    public function yearChecklist(Request $request, array $params): Response
    {
        return $this->run($request, 'year checklist', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->branches->requireAll($tenantId, $actor, CorePermissions::ACCOUNTING_READ);

            return Response::json(['data' => $this->closing->yearChecklist($tenantId, (int) $params['id'])]);
        });
    }

    /** @param array<string, string> $params */
    public function closeYear(Request $request, array $params): Response
    {
        return $this->run($request, 'close year', function (int $tenantId, ?int $actor) use ($params): Response {
            $this->branches->requireAll($tenantId, $actor, CorePermissions::ACCOUNTING_CLOSE);

            return Response::json(['data' => $this->closing->closeYear($tenantId, (int) $params['id'], $actor)]);
        });
    }

    /**
     * Reopen a closed year (WHIT-1462): owners only, with a reason, which
     * goes to the audit log. A manager who may close years still may not
     * reopen one: it changes figures an accountant may already have filed.
     *
     * @param array<string, string> $params
     */
    public function reopenYear(Request $request, array $params): Response
    {
        return $this->run($request, 'reopen year', function (int $tenantId, ?int $actor) use ($request, $params): Response {
            if ($actor === null || $this->isOwner === null || ($this->isOwner)($tenantId, $actor) !== true) {
                return Response::error('Only an owner of the workspace can reopen a closed year', 403, ['code' => 'owner_only']);
            }
            $checked = FieldValidator::check(JsonBody::parsed($request), ['reason' => Field::text()->required()->max(500)]);
            if (!$checked->ok()) {
                return $checked->refusal('Say why the year is reopened');
            }

            $this->branches->requireAll($tenantId, $actor, CorePermissions::ACCOUNTING_CLOSE);

            return Response::json(['data' => $this->closing->reopenYear($tenantId, (int) $params['id'], $actor, $checked->value('reason'))]);
        });
    }

    /**
     * The entries of a period as CSV, one row a line, in the layout
     * docs/wiki/Accounting-Export.md describes: date, entry number, journal,
     * account code and name, debit, credit (decimal, in the books' currency),
     * the line's note, the entry's note, and where it came from.
     */
    public function exportEntries(Request $request): Response
    {
        return $this->run($request, 'export entries', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $from = Periods::date($q['from'] ?? gmdate('Y-m-01'), 'from');
            $to = Periods::date($q['to'] ?? gmdate('Y-m-d'), 'to');
            if ($from > $to) {
                throw AccountingRejectedException::field('from', 'from is on or before to')->because('dates_order');
            }
            $scope = $this->readable($tenantId, $actor, $q);
            $this->workspace->ensure($tenantId);
            $currency = (string) $this->workspace->books($tenantId)['base_currency'];
            $rows = $this->db->all(
                'SELECT l.entry_date, e.number, j.code AS journal, a.code AS account_code, a.name AS account_name,
                        l.debit_minor, l.credit_minor, l.description, e.memo, e.source_type, e.source_id
                   FROM acc_lines l
                   JOIN acc_entries e ON e.id = l.entry_id AND e.tenant_id = l.tenant_id
                   JOIN acc_journals j ON j.id = e.journal_id AND j.tenant_id = e.tenant_id
                   JOIN acc_accounts a ON a.id = l.account_id AND a.tenant_id = l.tenant_id
                  WHERE l.tenant_id = :tenant_id AND l.entry_date >= :from AND l.entry_date <= :to' . $scope->sql('l.ou_id') . '
                  ORDER BY l.entry_date, e.id, l.line_no
                  LIMIT ' . (self::MAX_EXPORT_LINES + 1),
                [':tenant_id' => $tenantId, ':from' => $from, ':to' => $to]
            );
            if (count($rows) > self::MAX_EXPORT_LINES) {
                throw AccountingRejectedException::field('to', 'More than ' . self::MAX_EXPORT_LINES . ' lines: export a shorter period')->because('export_long', ['limit' => self::MAX_EXPORT_LINES]);
            }
            $out = self::csvStart(['date', 'entry', 'journal', 'account_code', 'account_name', 'debit', 'credit', 'currency', 'line_note', 'entry_note', 'source', 'source_id']);
            foreach ($rows as $r) {
                CsvCell::writeRow($out, [
                    substr((string) $r['entry_date'], 0, 10), (string) $r['number'], (string) $r['journal'], (string) $r['account_code'],
                    (string) $r['account_name'], self::decimal((int) $r['debit_minor'], $currency), self::decimal((int) $r['credit_minor'], $currency),
                    $currency, (string) $r['description'], (string) $r['memo'], (string) $r['source_type'],
                    $r['source_id'] === null ? '' : (string) $r['source_id'],
                ]);
            }

            return self::csvResponse($out, 'entries-' . $from . '-to-' . $to . self::covering($scope) . '.csv');
        });
    }

    public function exportTrialBalance(Request $request): Response
    {
        return $this->run($request, 'export trial balance', function (int $tenantId, ?int $actor) use ($request): Response {
            $q = self::query($request);
            $scope = $this->readable($tenantId, $actor, $q);
            $tb = $this->reports->trialBalance($tenantId, $q['from'] ?? gmdate('Y-m-01'), $q['to'] ?? gmdate('Y-m-d'), $scope);
            $currency = (string) $tb['currency'];
            $out = self::csvStart(['account_code', 'account_name', 'opening_debit', 'opening_credit', 'debit', 'credit', 'closing_debit', 'closing_credit', 'currency']);
            foreach ($tb['rows'] as $r) {
                CsvCell::writeRow($out, [
                    (string) $r['code'], (string) $r['name'],
                    self::decimal($r['opening_debit_minor'], $currency), self::decimal($r['opening_credit_minor'], $currency),
                    self::decimal($r['debit_minor'], $currency), self::decimal($r['credit_minor'], $currency),
                    self::decimal($r['closing_debit_minor'], $currency), self::decimal($r['closing_credit_minor'], $currency),
                    $currency,
                ]);
            }

            return self::csvResponse($out, 'trial-balance-' . $tb['from'] . '-to-' . $tb['to'] . self::covering($scope) . '.csv');
        });
    }

    // ── plumbing ────────────────────────────────────────────────────────

    /**
     * @param list<string> $header
     * @return resource
     */
    private static function csvStart(array $header)
    {
        $out = fopen('php://temp', 'w+') ?: throw new \RuntimeException('No temporary stream');
        // A byte-order mark so spreadsheet apps read Arabic names as UTF-8.
        fwrite($out, "\u{FEFF}");
        CsvCell::writeRow($out, $header);

        return $out;
    }

    /** @param resource $out */
    private static function csvResponse($out, string $name): Response
    {
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return new Response(200, $csv, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', $name) . '"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Minor units as a decimal in the currency's own decimals: 116000 JOD as 116.000. */
    private static function decimal(int $minor, string $currency): string
    {
        $exponent = Currency::exponentFor($currency);
        if ($exponent === 0) {
            return (string) $minor;
        }
        $sign = $minor < 0 ? '-' : '';
        $abs = (string) abs($minor);
        $abs = str_pad($abs, $exponent + 1, '0', STR_PAD_LEFT);

        return $sign . substr($abs, 0, -$exponent) . '.' . substr($abs, -$exponent);
    }

    /**
     * What the caller's report covers: the branch asked for, or all of theirs.
     *
     * @param array<string, string> $q
     */
    private function readable(int $tenantId, ?int $actor, array $q): BranchScope
    {
        return $this->branches->scope($tenantId, $actor, CorePermissions::ACCOUNTING_READ, isset($q['ou_id']) && ctype_digit($q['ou_id']) ? (int) $q['ou_id'] : null);
    }

    /** What a partial file's name adds, so it is never taken for the whole company's. */
    private static function covering(BranchScope $scope): string
    {
        $covers = $scope->covers();

        return $covers === null ? '' : '-only-branches-' . implode('-', array_column($covers, 'id'));
    }

    /** @return array<string, string> */
    private static function query(Request $request): array
    {
        $query = [];
        foreach ($_GET as $k => $v) {
            if (is_string($k) && is_string($v)) {
                $query[$k] = $v;
            }
        }
        $qs = parse_url($request->getPath(), PHP_URL_QUERY);
        if (is_string($qs) && $qs !== '') {
            parse_str($qs, $parsed);
            foreach ($parsed as $k => $v) {
                if (is_string($k) && is_string($v)) {
                    $query[$k] = $v;
                }
            }
        }

        return $query;
    }

    private function run(Request $request, string $area, callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for accounting', 403);
            }
            $user = $request->user;
            $actor = is_object($user) && isset($user->profile_id) && is_int($user->profile_id) ? $user->profile_id : null;

            return $work($tenantId, $actor);
        } catch (AccountingRejectedException | BranchRefusedException $e) {
            return Response::error($e->clientMessage, $e->status, $e->extra);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[AccountingReportsApiHandler] ' . $area . ' failed', $e);

            return Response::error('The ' . $area . ' could not be loaded', 500);
        }
    }
}
