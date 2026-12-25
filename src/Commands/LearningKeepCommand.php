<?php

declare(strict_types=1);

namespace Whity\Commands;

use PDO;
use Whity\Core\Learning\LearnerData;

/**
 * Cron command: learning's keeping time (design 57, section 6). For every
 * workspace with learners, tests, answers, notes and states of enrolments
 * that ended longer ago than the workspace's `learning.keep_months` are
 * deleted. It runs whether learning is on or off, so turning learning off
 * never keeps anybody's answers longer.
 *
 * Usage:
 *   php public/index.php learning:keep [--dry-run]
 *
 * `--dry-run` counts what would go and deletes nothing. Only counts are
 * printed, never a name.
 */
final class LearningKeepCommand
{
    public function __construct(
        private readonly PDO $db,
        private readonly LearnerData $learners,
        private readonly ?\Closure $now = null,
    ) {
    }

    /** @param list<string> $argv Arguments AFTER the command name. */
    public function execute(array $argv = []): int
    {
        $dry = in_array('--dry-run', $argv, true);
        $now = $this->now !== null ? ($this->now)() : new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $failed = 0;
        $totals = ['responses' => 0, 'sessions' => 0, 'states' => 0, 'notes' => 0, 'removals' => 0];
        // @tenant-guard-ignore: the keeping job visits every workspace that holds learning data (enrolments, answers, tests or removal notes); each is then handled on its own.
        $tenants = $this->db->query('SELECT tenant_id FROM learn_enrolments UNION SELECT tenant_id FROM learn_responses UNION SELECT tenant_id FROM learn_sessions UNION SELECT tenant_id FROM learn_sync_removals ORDER BY tenant_id');
        foreach ($tenants === false ? [] : $tenants->fetchAll(PDO::FETCH_COLUMN) as $tenantId) {
            $tenantId = (int) $tenantId;
            try {
                $months = (new \Whity\Core\Learning\LearningSwitches($this->db))->of($tenantId)['keep_months'];
                foreach ($this->learners->keep($tenantId, $months, $now, $dry) as $k => $v) {
                    $totals[$k] += $v;
                }
            } catch (\Throwable $e) {
                $failed++;
                fwrite(STDERR, "Learning keeping failed for workspace {$tenantId}: " . get_class($e) . "\n");
            }
        }
        $verb = $dry ? 'Would delete' : 'Deleted';
        echo "{$verb} {$totals['responses']} answers, {$totals['sessions']} tests, {$totals['states']} question states, "
            . "{$totals['notes']} notes and {$totals['removals']} old sync removals; {$failed} workspaces failed\n";

        return $failed === 0 ? 0 : 1;
    }
}
