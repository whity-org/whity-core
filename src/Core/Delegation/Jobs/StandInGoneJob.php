<?php

declare(strict_types=1);

namespace Whity\Core\Delegation\Jobs;

use PDO;
use Throwable;
use Whity\Core\Delegation\AwayService;
use Whity\Core\Delegation\StandInNotice;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\JobInterface;

/**
 * Finds people whose stand-in can't act any more (WHIT-2134) while they are away or
 * about to be: suspended, removed, switched off. Told once for each stand-in chosen.
 *
 * Like {@see \Whity\Core\Document\Routing\Jobs\WaitingForNobodyJob}, it asks who is
 * there now, because there are many ways to leave. Queued hourly.
 */
final class StandInGoneJob implements JobInterface
{
    public const NAME = 'core.delegation.stand_in_gone';

    public function __construct(
        private readonly PDO $db,
        private readonly StandInNotice $notice,
        private readonly SharedStoreInterface $store,
        private readonly int $page = 500,
    ) {
    }

    public function handle(array $payload): array
    {
        // A platform job over every workspace: each row carries its own tenant_id, and only that workspace is told
        $stmt = $this->db->prepare(
            "SELECT a.id, a.tenant_id, a.profile_id, a.delegate_profile_id, a.starts_on, a.back_on FROM away_periods a
              WHERE a.id > :after AND a.ended_at IS NULL AND a.back_on > :until
                AND EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = a.tenant_id AND m.profile_id = a.profile_id AND m.status = 'active' AND m.kind <> 'customer')
                AND NOT EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                             WHERE m.tenant_id = a.tenant_id AND m.profile_id = a.delegate_profile_id AND m.status = 'active' AND m.kind <> 'customer')
              ORDER BY a.id LIMIT :page"
        );
        $away = new AwayService($this->db);
        $told = 0;
        $after = 0;
        do {
            $stmt->bindValue(':after', $after, PDO::PARAM_INT);
            // No zone is more than a day from UTC; the workspace's own day is asked below.
            $stmt->bindValue(':until', gmdate('Y-m-d', time() - 86400));
            $stmt->bindValue(':page', $this->page, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $after = (int) $row['id'];
                $tenantId = (int) $row['tenant_id'];
                $startsOn = substr((string) $row['starts_on'], 0, 10);
                $backOn = substr((string) $row['back_on'], 0, 10);
                $key = "stand-in-gone:{$tenantId}:{$after}";
                $counted = false;
                try {
                    $today = $away->dayIn($tenantId);
                    // Counted before telling, so two runs at once never tell anybody twice.
                    if ($backOn <= $today || $this->store->increment($key, self::until($backOn)) > 1) {
                        continue;
                    }
                    $counted = true;
                    $heard = $this->notice->gone($tenantId, $after, (int) $row['profile_id'], (int) $row['delegate_profile_id'], $startsOn, $backOn, $startsOn <= $today);
                    $told += $heard;
                    if ($heard === 0) {
                        // Nobody could be told: the next run tries again.
                        $this->store->delete($key);
                    }
                } catch (Throwable $e) {
                    if ($counted) {
                        $this->store->delete($key);
                    }
                    ScrubbedErrorLog::failure('[away] telling that a stand-in can not act any more failed', $e);
                }
            }
        } while (count($rows) === $this->page);

        return ['told' => $told];
    }

    /** Seconds until the period is over in every time zone: how long "told" is remembered. A period may start long after today. */
    private static function until(string $backOn): int
    {
        return max(0, (int) strtotime($backOn . ' UTC') - time()) + 2 * 86400;
    }
}
