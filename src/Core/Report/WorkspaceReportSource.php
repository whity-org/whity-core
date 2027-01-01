<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use Whity\Core\Branch\BranchRefusedException;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Accounting\ReportQuery;
use Whity\Sdk\Accounting\ReportSheet;
use Whity\Sdk\Contribute\WorkspaceReports;

/**
 * One report of a {@see WorkspaceReports} as a workspace report source
 * (WHIT-1461): listed by `GET /api/reports`, printed by
 * `POST /api/reports/{source}/document` through the same ReportAssembler as
 * every other report, and written to Excel by
 * `GET /api/reports/{source}/spreadsheet`.
 *
 * The registered instance carries no query and no results; the handler asks
 * {@see withQuery()} for a copy for each request, and only that copy runs the
 * report (once, then keeps the table for columns, rows and total). A worker
 * serves many workspaces, so nothing a run produced may outlive the request.
 *
 * A branch (`ou_id`) is checked twice: it has to be a unit of this workspace,
 * and the caller has to hold the report's permission in it. With no branch
 * named, a caller who holds it for some units gets those ({@see BranchedReports}).
 */
final class WorkspaceReportSource implements QueryableReportSource, TitledReportSource
{
    private ?ReportSheet $sheet = null;

    /** Who {@see $sheet} was run for. */
    private ?int $reader = null;

    /** @var (\Closure(int, int): bool)|null */
    private ?\Closure $branchExists;

    /**
     * @param (\Closure(int, int): bool)|null $branchExists whether a unit id is a unit of a workspace
     */
    public function __construct(
        private readonly WorkspaceReports $reports,
        private readonly string $reportKey,
        private readonly string $sourceKey,
        private readonly BranchedReports $branched,
        ?\Closure $branchExists = null,
        private readonly ?ReportQuery $query = null,
        private readonly string $language = 'en',
    ) {
        $this->branchExists = $branchExists;
    }

    public function key(): string
    {
        return $this->sourceKey;
    }

    /** The key the providing {@see WorkspaceReports} knows the report by. */
    public function reportKey(): string
    {
        return $this->reportKey;
    }

    public function label(string $language): string
    {
        return $this->reports->label($this->reportKey, $language);
    }

    public function requiredPermission(): string
    {
        return $this->reports->permission($this->reportKey);
    }

    public function queryKeys(): array
    {
        return array_values(array_intersect(['from', 'to', 'as_of', 'ou_id', 'basis'], $this->reports->queryKeys($this->reportKey)));
    }

    public function withQuery(array $query, string $language): ReportSourceInterface
    {
        $keys = $this->queryKeys();
        $date = static function (string $field) use ($query, $keys): ?string {
            if (!in_array($field, $keys, true) || !isset($query[$field]) || $query[$field] === '') {
                return null;
            }
            $value = $query[$field];
            $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($parsed === false || $parsed->format('Y-m-d') !== $value) {
                throw new InvalidReportQueryException($field . ' is a date written YYYY-MM-DD', $field, 'date_wrong');
            }

            return $value;
        };
        $from = $date('from');
        $to = $date('to');
        if ($from !== null && $to !== null && $from > $to) {
            throw new InvalidReportQueryException('from is on or before to', 'from', 'dates_order');
        }
        $ouId = null;
        if (in_array('ou_id', $keys, true) && isset($query['ou_id']) && $query['ou_id'] !== '') {
            if (!ctype_digit($query['ou_id']) || (int) $query['ou_id'] < 1) {
                throw new InvalidReportQueryException('ou_id is a branch id', 'ou_id', 'branch_refused');
            }
            $ouId = (int) $query['ou_id'];
        }
        $basis = ReportQuery::BASIS_DUE_DATE;
        if (in_array('basis', $keys, true) && isset($query['basis']) && $query['basis'] !== '') {
            if (!in_array($query['basis'], [ReportQuery::BASIS_DUE_DATE, ReportQuery::BASIS_INVOICE_DATE], true)) {
                throw new InvalidReportQueryException('basis is due_date or invoice_date', 'basis');
            }
            $basis = $query['basis'];
        }

        return new self(
            $this->reports,
            $this->reportKey,
            $this->sourceKey,
            $this->branched,
            $this->branchExists,
            new ReportQuery($from, $to, $date('as_of'), $ouId, $basis),
            $language,
        );
    }

    public function columns(string $language): array
    {
        $sheet = $this->sheet ?? $this->run(TenantContext::getTenantId() ?? 0, null);

        return array_map(static fn (array $c): ReportColumn => match ($c['type']) {
            'number' => ReportColumn::number($c['key'], $c['label']),
            'amount' => ReportColumn::amount($c['key'], $c['label']),
            'date' => ReportColumn::date($c['key'], $c['label']),
            default => ReportColumn::text($c['key'], $c['label']),
        }, $sheet->columns);
    }

    public function rows(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu, int $limit): array
    {
        unset($reachesOu);
        $this->checkBranch($tenantId, $hasPermission);

        return array_slice($this->sheetFor($tenantId, $callerId)->rows, 0, max(0, $limit));
    }

    public function total(int $tenantId, int $callerId, callable $hasPermission, callable $reachesOu): int
    {
        unset($reachesOu);
        $this->checkBranch($tenantId, $hasPermission);

        return count($this->sheetFor($tenantId, $callerId)->rows);
    }

    /** The report's own title (with its dates), once it has run. */
    public function title(string $language): string
    {
        unset($language);

        return ($this->sheet ?? $this->run(TenantContext::getTenantId() ?? 0, null))->title;
    }

    /** @param callable(string, int|null=): bool $hasPermission */
    private function checkBranch(int $tenantId, callable $hasPermission): void
    {
        $ouId = $this->query?->ouId;
        if ($ouId === null) {
            return;
        }
        $exists = $this->branchExists === null || ($this->branchExists)($tenantId, $ouId);
        if (!$exists || !$hasPermission($this->requiredPermission(), $ouId)) {
            // One answer for both, so the reply cannot tell a branch that is
            // not this workspace's from one the caller may not read.
            throw new InvalidReportQueryException('That branch is not one you can report on', 'ou_id', 'branch_refused');
        }
    }

    private function sheetFor(int $tenantId, int $callerId): ReportSheet
    {
        if ($this->sheet === null || $this->reader !== $callerId) {
            $this->sheet = $this->run($tenantId, $callerId);
            $this->reader = $callerId;
        }

        return $this->sheet;
    }

    /** With no reader (its columns asked for before any rows) the report covers nothing, and is not kept. */
    private function run(int $tenantId, ?int $callerId): ReportSheet
    {
        // The provider reads the workspace from the call; a mismatch would
        // mean a caller handing in another workspace's id, so it gets nothing.
        if ($tenantId === 0 || TenantContext::getTenantId() !== $tenantId) {
            throw new \RuntimeException('A report runs in the workspace of the call');
        }

        try {
            return $this->branched->sheet($this->reports, $this->reportKey, $this->query ?? new ReportQuery(), $this->language, $tenantId, $callerId);
        } catch (BranchRefusedException $e) {
            throw new InvalidReportQueryException($e->clientMessage, 'ou_id', 'branch_refused');
        }
    }
}
