<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use Whity\Core\Branch\BranchAccess;
use Whity\Core\Branch\BranchRefusedException;
use Whity\Sdk\Accounting\ReportQuery;
use Whity\Sdk\Accounting\ReportSheet;
use Whity\Sdk\Contribute\WorkspaceReports;

/**
 * Runs a workspace report for one reader (WHIT-2181): the one way the report
 * document, the workbook, the rows on a screen and the data feed get a sheet.
 *
 * A report that knows about branches is given the reader's. A plugin's that
 * takes a branch but not several runs for the reader's one branch, or asks
 * them to choose. One with no branch at all is its own plugin's to gate.
 */
final class BranchedReports
{
    public function __construct(private readonly BranchAccess $access)
    {
    }

    /** @throws BranchRefusedException */
    public function sheet(WorkspaceReports $reports, string $key, ReportQuery $query, string $language, int $tenantId, ?int $readerId): ReportSheet
    {
        $scope = $this->access->scope($tenantId, $readerId, $reports->permission($key), $query->ouId);
        if ($reports instanceof BranchAwareReports) {
            return $reports->sheetFor($key, $query, $language, $scope);
        }
        if ($scope->isLimited() && $query->ouId === null && in_array('ou_id', $reports->queryKeys($key), true)) {
            $query = $this->ofOneBranch($query, $scope->covers() ?? []);
        }

        return $reports->sheet($key, $query, $language);
    }

    /**
     * The branch a reader's report covers when they named none and its rows
     * have room for one: their only branch.
     *
     * @param list<array{id: int, name: string}> $covers
     * @throws BranchRefusedException
     */
    public function ofOneBranch(ReportQuery $query, array $covers): ReportQuery
    {
        if (count($covers) !== 1) {
            throw BranchRefusedException::choose();
        }

        return new ReportQuery($query->from, $query->to, $query->asOf, $covers[0]['id'], $query->basis);
    }

    /**
     * The same question for a table whose rows carry the one branch they
     * cover (the data feed), so rows of part of the company always say so.
     *
     * @throws BranchRefusedException
     */
    public function namingItsBranch(WorkspaceReports $reports, string $key, ReportQuery $query, int $tenantId, ?int $readerId): ReportQuery
    {
        $scope = $this->access->scope($tenantId, $readerId, $reports->permission($key), $query->ouId);
        if (!$scope->isLimited() || $query->ouId !== null) {
            return $query;
        }
        if (!in_array('ou_id', $reports->queryKeys($key), true)) {
            if ($reports instanceof BranchAwareReports) {
                throw BranchRefusedException::wholeCompany();
            }

            return $query;
        }

        return $this->ofOneBranch($query, $scope->covers() ?? []);
    }
}
