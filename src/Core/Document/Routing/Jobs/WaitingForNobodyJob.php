<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing\Jobs;

use PDO;
use Throwable;
use Whity\Core\Document\Routing\DocumentRouter;
use Whity\Core\Document\Routing\NobodyAtStepNotice;
use Whity\Core\Document\Routing\RouteRecipientRepository;
use Whity\Core\Document\Routing\RouteRepository;
use Whity\Core\Document\Routing\RoutingRejectedException;
use Whity\Core\Document\Routing\RoutingRuleRegistry;
use Whity\Core\Document\Routing\RouteVerdict;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Sdk\JobInterface;

/**
 * Finds what waits at a step whose people can all no longer answer (WHIT-1373).
 * The step's own rule is asked again, and whoever it names now gets it
 * (WHIT-2118). Where it names nobody, or the step names its people one by one, the
 * workspace's administrators are told, at most once a week for each. Nothing is
 * decided for anybody.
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
        /**
         * Null leaves asking the rule again out, and only tells administrators.
         *
         * @var (\Closure(): DocumentRouter)|null
         */
        private readonly ?\Closure $router = null,
        private readonly ?RouteRepository $routes = null,
    ) {
    }

    public function handle(array $payload): array
    {
        // A platform job over every workspace: each row carries its own tenant_id, and only that workspace is told
        $stmt = $this->db->prepare(
            "SELECT r.tenant_id, r.route_id, r.step_id, r.created_by_event_id, r.role, dr.subject_type, dr.subject_id, dr.title, st.label, st.rule_kind,
                    MAX(CASE WHEN r.document_id IS NOT NULL AND (fs.id IS NOT NULL OR EXISTS (SELECT 1 FROM form_submissions made WHERE made.tenant_id = r.tenant_id AND made.document_id = r.document_id))
                             THEN 1 ELSE 0 END) AS form_document
               FROM document_route_recipients r
               JOIN document_routes dr ON dr.id = r.route_id AND dr.tenant_id = r.tenant_id
               JOIN document_route_steps st ON st.id = r.step_id AND st.tenant_id = r.tenant_id
               LEFT JOIN documents d ON d.id = r.document_id AND d.tenant_id = r.tenant_id
               LEFT JOIN form_submissions fs ON dr.subject_type = 'form_submission' AND fs.id = dr.subject_id AND fs.tenant_id = r.tenant_id
              WHERE r.closed_by_event_id IS NULL AND dr.superseded_by_route_id IS NULL
                AND d.withdrawn_at IS NULL AND fs.withdrawn_at IS NULL
              GROUP BY r.tenant_id, r.route_id, r.step_id, r.created_by_event_id, r.role, dr.subject_type, dr.subject_id, dr.title, st.label, st.rule_kind
             HAVING MAX(CASE WHEN EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                                           WHERE m.tenant_id = r.tenant_id AND m.profile_id = r.profile_id AND m.status = 'active')
                             THEN 1 ELSE 0 END) = 0
              ORDER BY r.tenant_id, r.route_id, r.step_id, r.created_by_event_id LIMIT :page OFFSET :skip"
        );
        // Page by page through all of them: those already told stay in the answer for a week.
        $told = 0;
        $handed = 0;
        $skip = 0;
        while (true) {
            $stmt->bindValue(':page', $this->page, PDO::PARAM_INT);
            $stmt->bindValue(':skip', $skip, PDO::PARAM_INT);
            $stmt->execute();
            $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
            $left = array_values(array_filter($rows, fn (array $row): bool => !$this->askAgain($row)));
            $handed += count($rows) - count($left);
            $told += $this->tell($left);
            if (count($rows) < $this->page) {
                return ['told' => $told + $this->certificates(), 'handed_on' => $handed];
            }
            // Those given to somebody are no longer in the answer.
            $skip += count($left);
        }
    }

    /**
     * An approved form whose certificate nobody has said is signed, when whoever approved it
     * has left: no list has it any more, and the applicant hears nothing until somebody
     * finishes it (WHIT-2103).
     */
    private function certificates(): int
    {
        // A platform job over every workspace, like the one above
        $stmt = $this->db->prepare(
            "SELECT c.tenant_id, c.route_id, e.id AS created_by_event_id, dr.subject_id, dr.title
               FROM route_certificates c
               JOIN document_routes dr ON dr.id = c.route_id AND dr.tenant_id = c.tenant_id
               JOIN document_route_events e ON e.route_id = c.route_id AND e.tenant_id = c.tenant_id
                AND e.id = (SELECT MAX(v.id) FROM document_route_events v WHERE v.route_id = c.route_id AND v.tenant_id = c.tenant_id AND v.verdict IS NOT NULL)
               JOIN form_submissions fs ON fs.id = dr.subject_id AND fs.tenant_id = c.tenant_id
              WHERE c.told_at IS NULL AND e.verdict = :approved AND dr.subject_type = 'form_submission'
                AND dr.superseded_by_route_id IS NULL AND fs.withdrawn_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM document_route_recipients r
                                 WHERE r.route_id = c.route_id AND r.tenant_id = c.tenant_id AND r.closed_by_event_id IS NULL)
                AND NOT EXISTS (SELECT 1 FROM memberships m JOIN profiles p ON p.id = m.profile_id AND p.status <> 'inactive'
                                 WHERE m.tenant_id = c.tenant_id AND m.profile_id = e.actor_profile_id AND m.status = 'active')
              ORDER BY c.route_id LIMIT :page OFFSET :skip"
        );
        $told = 0;
        for ($skip = 0; ; $skip += $this->page) {
            $stmt->bindValue(':approved', RouteVerdict::APPROVED);
            $stmt->bindValue(':page', $this->page, PDO::PARAM_INT);
            $stmt->bindValue(':skip', $skip, PDO::PARAM_INT);
            $stmt->execute();
            $rows = array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
            foreach ($rows as $row) {
                try {
                    if ($this->store->increment("certificate-for-nobody:{$row['tenant_id']}:{$row['route_id']}:{$row['created_by_event_id']}", self::WEEK) === 1) {
                        $told += $this->notice->certificate((int) $row['tenant_id'], (int) $row['subject_id'], (string) $row['title']);
                    }
                } catch (Throwable $e) {
                    ScrubbedErrorLog::failure('[routing] telling administrators that a certificate has nobody failed', $e);
                }
            }
            if (count($rows) < $this->page) {
                return $told;
            }
        }
    }

    /** @param array<string, mixed> $row */
    private function askAgain(array $row): bool
    {
        if ($this->router === null || $this->routes === null || $row['rule_kind'] === RoutingRuleRegistry::KIND_EXPLICIT
            || $row['role'] !== RouteRecipientRepository::ROLE_STEP) {
            return false;
        }
        $tenantId = (int) $row['tenant_id'];
        try {
            $route = $this->routes->findById((int) $row['route_id'], $tenantId);

            return $route !== null && ($this->router)()->askAgain($tenantId, $route, (int) $row['step_id'], (int) $row['created_by_event_id']) !== [];
        } catch (RoutingRejectedException) {
            // Its rule can't be asked, or it was withdrawn just now: administrators hear of what still waits.
            return false;
        } catch (Throwable $e) {
            ScrubbedErrorLog::failure('[routing] asking the rule of a step nobody can answer again failed', $e);

            return false;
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
                    $row['rule_kind'] === RoutingRuleRegistry::KIND_EXPLICIT,
                    $row['role'] === RouteRecipientRepository::ROLE_AUTHOR,
                    (int) $row['form_document'] === 1,
                );
            } catch (Throwable $e) {
                ScrubbedErrorLog::failure('[routing] telling administrators that a step has nobody failed', $e);
            }
        }

        return $told;
    }
}
