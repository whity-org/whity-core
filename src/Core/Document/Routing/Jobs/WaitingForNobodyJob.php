<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing\Jobs;

use PDO;
use Throwable;
use Whity\Core\Document\Routing\NobodyAtStepNotice;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\JobInterface;

/**
 * Finds what waits at a step whose people have all left (WHIT-1373), and tells the
 * workspace's administrators, at most once a week for each. The item itself stays
 * open where it is: nothing is decided for anybody.
 *
 * It asks who is there now instead of listening for people leaving, because there
 * are many ways to leave (removed, suspended, deactivated). Queued hourly.
 */
final class WaitingForNobodyJob implements JobInterface
{
    public const NAME = 'core.documents.waiting_for_nobody';

    private const WEEK = 604800;

    public function __construct(
        private readonly PDO $db,
        private readonly NobodyAtStepNotice $notice,
        private readonly SharedStoreInterface $store,
        private readonly int $page = 500,
    ) {
    }

    public function handle(array $payload): array
    {
        // A platform job over every workspace: each row carries its own tenant_id, and only that workspace is told
        $stmt = $this->db->prepare(
            "SELECT r.tenant_id, r.route_id, r.step_id, r.created_by_event_id, dr.subject_type, dr.subject_id, dr.title, st.label
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               JOIN document_route_steps st ON st.id = r.step_id AND st.tenant_id = r.tenant_id
               LEFT JOIN documents d ON d.id = r.document_id AND d.tenant_id = r.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = 'form_submission' AND fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
              WHERE r.role = :role AND r.closed_by_event_id IS NULL AND dr.superseded_by_route_id IS NULL
                AND d.withdrawn_at IS NULL AND fs.withdrawn_at IS NULL
              GROUP BY r.tenant_id, r.route_id, r.step_id, r.created_by_event_id, dr.subject_type, dr.subject_id, dr.title, st.label
             HAVING MAX(CASE WHEN EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                                           WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
                             THEN 1 ELSE 0 END) = 0
              ORDER BY r.tenant_id, r.route_id, r.step_id, r.created_by_event_id LIMIT :page OFFSET :skip"
        );
        // Page by page through all of them: those already told stay in the answer for a week.
        $told = 0;
        for ($skip = 0; ; $skip += $this->page) {
            $stmt->bindValue(':role', RouteRecipientRepository::ROLE_STEP);
            $stmt->bindValue(':page', $this->page, PDO::PARAM_INT);
            $stmt->bindValue(':skip', $skip, PDO::PARAM_INT);
            $stmt->execute();
            $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
            $told += $this->tell($rows);
            if (count($rows) < $this->page) {
                return ['told' => $told];
            }
        }
    }

    /** @param list<array<string, mixed>> $rows */
    private function tell(array $rows): int
    {
        $told = 0;
        foreach ($rows as $row) {
            $key = "waiting-for-nobody:{$row['tenant_id']}:{$row['route_id']}:{$row['step_id']}:{$row['created_by_event_id']}";
            try {
                // Counted first, so two runs at once never tell anybody twice.
                if ($this->store->increment($key, self::WEEK) > 1) {
                    continue;
                }
                $told += $this->notice->tell(
                    (int) $row['tenant_id'],
                    (string) $row['subject_type'],
                    (int) $row['subject_id'],
                    (string) $row['title'],
                    trim((string) ($row['label'] ?? '')),
                    true,
                );
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[routing] telling administrators that a step has nobody failed', $e);
            }
        }

        return $told;
    }
}
