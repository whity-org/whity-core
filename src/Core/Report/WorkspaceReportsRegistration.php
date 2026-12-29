<?php

declare(strict_types=1);

namespace Whity\Core\Report;

use Whity\Sdk\Contribute\WorkspaceReports;

/**
 * Lists a plugin's {@see WorkspaceReports} beside core's money reports
 * (WHIT-1461). A plugin adds and never replaces: a key that is not a slug,
 * clashes with a report already listed, or names no permission is left out,
 * and the rest still register.
 */
final class WorkspaceReportsRegistration
{
    /**
     * @param (\Closure(int, int): bool)|null $branchExists
     * @return list<string> why each left-out report was left out
     */
    public static function register(ReportSourceRegistry $registry, WorkspaceReports $reports, BranchedReports $branched, ?\Closure $branchExists = null): array
    {
        $refused = [];
        try {
            $keys = $reports->keys();
        } catch (\Throwable $e) {
            return ['keys() failed: ' . $e->getMessage()];
        }
        foreach ($keys as $key) {
            try {
                $registry->registerContributedSource($key, new WorkspaceReportSource($reports, $key, $key, $branched, $branchExists));
            } catch (\Throwable $e) {
                $refused[] = $key . ': ' . $e->getMessage();
            }
        }

        return $refused;
    }
}
