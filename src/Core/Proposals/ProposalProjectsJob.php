<?php

declare(strict_types=1);

namespace Whity\Core\Proposals;

use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\JobInterface;

/**
 * Keeps accepted proposals and Taskaat together (WHIT-1486, design section 44
 * §11). With a proposal, it makes that proposal's project and tasks: queued
 * when a customer accepts a phase. Without one, the hourly look: it closes the
 * time codes of finished tasks, and tries again what could not be made in the
 * last days. Internal: never submitted from outside.
 */
final class ProposalProjectsJob implements JobInterface
{
    public const NAME = 'core.proposals.projects';
    /** Older ones wait for a person to press the button. */
    private const RETRY_DAYS = 3;

    /** @param \Closure(): array{0: InventoryDb, 1: ProposalProjects} $services built on the first run */
    public function __construct(private readonly \Closure $services)
    {
    }

    /**
     * @param array<string, mixed> $payload `tenant_id` and `proposal_id`, or neither for the hourly look
     * @return array<string, mixed>
     */
    public function handle(array $payload): array
    {
        [$db, $projects] = ($this->services)();
        if (is_int($payload['tenant_id'] ?? null) && is_int($payload['proposal_id'] ?? null)) {
            return $projects->make($payload['tenant_id'], $payload['proposal_id']);
        }

        return self::sweep($db, $projects, new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /** @return array{made: int, closed: int} */
    public static function sweep(InventoryDb $db, ProposalProjects $projects, \DateTimeImmutable $now): array
    {
        $done = ['made' => 0, 'closed' => 0];
        // The hourly look finds every workspace's accepted phases without tasks; each proposal is then read and written with its own tenant_id bound
        foreach ($db->all(
            'SELECT DISTINCT f.tenant_id, f.proposal_id FROM prop_phase_quotes f
               JOIN prop_proposal_items i ON i.tenant_id = f.tenant_id AND i.phase_quote_id = f.id
               JOIN time_codes c ON c.tenant_id = i.tenant_id AND c.proposal_item_id = i.id
              WHERE f.accepted_at >= :since AND c.taskaat_task_ref IS NULL AND c.closed_at IS NULL ORDER BY f.proposal_id',
            [':since' => $now->modify('-' . self::RETRY_DAYS . ' days')->format('Y-m-d H:i:s')]
        ) as $r) {
            try {
                if ($projects->connected((int) $r['tenant_id'])) {
                    $done['made'] += $projects->make((int) $r['tenant_id'], (int) $r['proposal_id'])['missing'] === 0 ? 1 : 0;
                }
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[proposals] an accepted proposal\'s tasks could not be made', $e);
            }
        }
        // @tenant-guard-ignore: the hourly look finds workspaces with tasks to follow; each is then read with its own tenant_id bound
        foreach ($db->all('SELECT DISTINCT tenant_id FROM time_codes WHERE proposal_item_id IS NOT NULL AND taskaat_task_ref IS NOT NULL AND closed_at IS NULL ORDER BY tenant_id') as $r) {
            try {
                $done['closed'] += $projects->closeFinished((int) $r['tenant_id']);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[proposals] finished tasks could not be followed', $e);
            }
        }

        return $done;
    }
}
