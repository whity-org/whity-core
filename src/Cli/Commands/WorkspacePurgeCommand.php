<?php

declare(strict_types=1);

namespace Whity\Cli\Commands;

use Whity\Core\Audit\AuditLogger;
use Whity\Core\Audit\AuditOrigin;
use Whity\Core\Kernel\HostKernel;
use Whity\Core\Tenant\Deletion\DeletionNotifier;
use Whity\Core\Tenant\Deletion\PurgeRefused;
use Whity\Core\Tenant\Deletion\PurgeResult;
use Whity\Core\Tenant\Deletion\WorkspacePurge;

/**
 * Deleting workspaces, for the operator (WHIT-1368, design section 36, MW.6).
 *
 *   whity-cli workspace:purge
 *       What is waiting, and why.
 *   whity-cli workspace:purge --workspace=<id> --dry-run
 *       Counts what deleting this workspace would delete. Changes nothing.
 *   whity-cli workspace:purge --due
 *       Deletes the workspaces whose 14 days are over, as the hourly job does.
 *   whity-cli workspace:purge --again [--yes]
 *       After restoring a backup: deletes again the workspaces that had been
 *       deleted since. Without --yes it only lists them. It also names those
 *       that an owner has kept since; they are closed again, and not deleted.
 */
final class WorkspacePurgeCommand implements CliCommand, CommandHelp
{
    public function printHelp(string $commandName): bool
    {
        $this->showHelp();

        return true;
    }

    /** @return list<string> */
    public function knownFlags(): array
    {
        return ['--workspace', '--dry-run', '--due', '--again', '--yes'];
    }

    /** @param array<int, string> $argv */
    public function execute(array $argv): int
    {
        $workspace = null;
        foreach ($argv as $arg) {
            if (str_starts_with($arg, '--workspace=')) {
                $workspace = (int) substr($arg, strlen('--workspace='));
            } elseif ($arg === 'help' || $arg === '--help' || $arg === '-h') {
                $this->showHelp();

                return 0;
            }
        }
        $has = static fn (string $flag): bool => in_array($flag, $argv, true);
        if (count(array_filter([$has('--dry-run'), $has('--due'), $has('--again')])) > 1
            || $has('--dry-run') !== ($workspace !== null) || ($has('--yes') && !$has('--again'))) {
            $this->showHelp();

            return 2;
        }

        $purge = $this->purge($has('--again') ? 0 : null);
        try {
            return match (true) {
                $workspace !== null => $this->preview($purge, $workspace),
                $has('--due') => $this->runAll($purge, $purge->due()),
                $has('--again') => $this->again($purge, $has('--yes')),
                default => $this->waiting($purge),
            };
        } catch (PurgeRefused $e) {
            fwrite(STDERR, $e->getMessage() . "\n");

            return 1;
        }
    }

    private function purge(?int $lookAgain): WorkspacePurge
    {
        // The web app's own wiring: every plugin that may refuse, or cleans up, is asked.
        $host = HostKernel::boot();
        $hooks = $host['hookManager'];
        $loader = $host['pluginLoader'];
        $pdo = $host['db']->getPdo();
        $audit = new AuditLogger($pdo, null, AuditOrigin::cli('workspace:purge'));

        // What --again deletes was deleted before, and its people were told then.
        $notifier = $lookAgain === null ? \Whity\app(DeletionNotifier::class) : null;

        return $lookAgain === null
            ? WorkspacePurge::forInstallation($pdo, $hooks, $loader->getPlugins(...), $audit, notifier: $notifier instanceof DeletionNotifier ? $notifier : null)
            : WorkspacePurge::forInstallation($pdo, $hooks, $loader->getPlugins(...), $audit, null, $lookAgain);
    }

    private function waiting(WorkspacePurge $purge): int
    {
        $due = $purge->due();
        foreach ($due as $id) {
            $held = $purge->heldBy($id);
            echo "workspace {$id}: " . ($held === [] ? 'ready' : implode(' ', $held)) . "\n";
        }
        echo count($due) . " workspace(s) to delete.\n";

        return 0;
    }

    private function preview(WorkspacePurge $purge, int $workspace): int
    {
        $what = $purge->preview($workspace);
        foreach (['Would delete' => $what['rows'], 'Would keep' => $what['kept']] as $title => $tables) {
            echo $title . ":\n";
            foreach ($tables as $table => $count) {
                printf("%10d  %s\n", $count, $table);
            }
        }
        printf("%10d  files\n", $what['files']);
        foreach ($purge->heldBy($workspace) as $reason) {
            echo "Waits: {$reason}\n";
        }
        echo "Nothing was changed.\n";

        return 0;
    }

    private function again(WorkspacePurge $purge, bool $yes): int
    {
        $kept = $purge->keptBefore();
        if ($kept !== []) {
            echo 'Kept by an owner since, and closed again now: ' . implode(', ', $kept) . ". They are not deleted. An owner opens each one again with \"Keep the workspace\".\n";
        }
        $back = $purge->cameBack();
        if ($back === []) {
            echo "No deleted workspace is back.\n";

            return 0;
        }
        if (!$yes) {
            echo 'Deleted before and back now: ' . implode(', ', $back) . ". Run it with --yes to delete them again.\n";

            return 1;
        }
        foreach ($back as $id) {
            $purge->closeAgain($id);
        }

        return $this->runAll($purge, $back);
    }

    /** @param list<int> $ids */
    private function runAll(WorkspacePurge $purge, array $ids): int
    {
        $waiting = 0;
        foreach ($ids as $id) {
            $result = $purge->run($id);
            echo "workspace {$id}: {$result->state}" . ($result->reasons === [] ? '' : '. ' . implode(' ', $result->reasons)) . "\n";
            $waiting += in_array($result->state, [PurgeResult::HELD, PurgeResult::STUCK], true) ? 1 : 0;
        }
        echo count($ids) . " workspace(s), {$waiting} waiting.\n";

        return $waiting > 0 ? 1 : 0;
    }

    private function showHelp(): void
    {
        echo "Usage: whity-cli workspace:purge\n";
        echo "       whity-cli workspace:purge --workspace=<id> --dry-run\n";
        echo "       whity-cli workspace:purge --due\n";
        echo "       whity-cli workspace:purge --again [--yes]\n\n";
        echo "Deletes workspaces whose owners asked for it 14 days ago. The hourly job does the same.\n";
        echo "Alone, it says what is waiting and why. --dry-run counts what would go.\n";
        echo "--again is for after a restored backup: workspaces deleted since it was made are back.\n";
    }
}
