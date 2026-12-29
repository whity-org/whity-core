<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use Whity\Core\Branch\BranchScope;
use Whity\Sdk\Accounting\ReportQuery;
use Whity\Sdk\Accounting\ReportSheet;
use Whity\Sdk\Contribute\WorkspaceReports;

/** Workspace reports that can cover several branches at once and say which (WHIT-2181). */
interface BranchAwareReports extends WorkspaceReports
{
    public function sheetFor(string $key, ReportQuery $query, string $language, BranchScope $branches): ReportSheet;
}
