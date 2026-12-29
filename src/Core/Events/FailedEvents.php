<?php

declare(strict_types=1);

namespace Whity\Core\Events;

use PDO;

/**
 * Events whose listeners failed on every try, for the operator (WHIT-2143). They
 * stand in the list of {@see \Whity\Core\Queue\StoppedJobs}, one line for each
 * workspace and area ("accounting" of `accounting.invoice.paid.async`, or an
 * app's prefix). An event left as it is has no `last_error` any more.
 *
 * @phpstan-type Failed array{id: string, area: string, workspace: string, times: int, stopped_at: string}
 */
final class FailedEvents
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return list<Failed> newest first */
    public function list(string $since, int $most): array
    {
        // @tenant-guard-ignore: the operator's list over all workspaces; the callers check the system workspace.
        $stmt = $this->db->prepare(
            "SELECT MAX(o.event_id) AS id, o.tenant_id, e.event_name, t.name AS workspace, COUNT(*) AS times, MAX(o.updated_at) AS stopped_at
               FROM event_outbox o JOIN domain_events e ON e.id = o.event_id JOIN tenants t ON t.id = o.tenant_id
              WHERE o.status = 'dead' AND o.last_error IS NOT NULL AND o.updated_at > :since
              GROUP BY o.tenant_id, t.name, e.event_name
              ORDER BY MAX(o.updated_at) DESC, MAX(o.event_id) DESC"
        );
        $stmt->execute([':since' => $since]);
        $lines = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $area = self::area((string) $r['event_name']);
            $key = $r['tenant_id'] . ' ' . $area;
            $lines[$key] ??= ['id' => '', 'area' => $area, 'workspace' => (string) $r['workspace'], 'times' => 0, 'stopped_at' => (string) $r['stopped_at']];
            $lines[$key]['id'] = max($lines[$key]['id'], (string) $r['id']);
            $lines[$key]['times'] += (int) $r['times'];
        }

        return array_slice(array_values($lines), 0, $most);
    }

    /**
     * Settle all of the line the operator saw: up to this event, never one that failed since.
     *
     * @return array{area: string, tenant_id: int, times: int}|null null when it isn't there any more
     */
    public function settle(string $id, bool $run, string $since): ?array
    {
        // @tenant-guard-ignore: the operator settles a line of any workspace; the callers check the system workspace.
        $stmt = $this->db->prepare("SELECT o.tenant_id, e.event_name FROM event_outbox o JOIN domain_events e ON e.id = o.event_id WHERE o.event_id = :id AND o.status = 'dead' AND o.last_error IS NOT NULL AND o.updated_at > :since");
        $stmt->execute([':id' => $id, ':since' => $since]);
        $event = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($event)) {
            return null;
        }
        $area = self::area((string) $event['event_name']);
        // `attempts` goes on, never back, so the event gets as many tries as the first time.
        $set = $run ? "status = 'pending', max_attempts = max_attempts + attempts, reserved_at = NULL, available_at = NOW()" : 'last_error = NULL';
        $change = $this->db->prepare(
            "UPDATE event_outbox SET {$set}, updated_at = NOW()
              WHERE tenant_id = :tid AND event_id <= :id AND status = 'dead' AND last_error IS NOT NULL AND updated_at > :since
                AND event_id IN (SELECT id FROM domain_events WHERE tenant_id = :etid AND SUBSTR(event_name, 1, :length) IN (:dotted, :prefixed))"
        );
        $change->bindValue(':tid', (int) $event['tenant_id'], PDO::PARAM_INT);
        $change->bindValue(':etid', (int) $event['tenant_id'], PDO::PARAM_INT);
        $change->bindValue(':id', $id);
        $change->bindValue(':since', $since);
        $change->bindValue(':length', strlen($area) + 1, PDO::PARAM_INT);
        $change->bindValue(':dotted', $area . '.');
        $change->bindValue(':prefixed', $area . ':');
        $change->execute();

        return $change->rowCount() === 0 ? null : ['area' => $area, 'tenant_id' => (int) $event['tenant_id'], 'times' => $change->rowCount()];
    }

    private static function area(string $event): string
    {
        return substr($event, 0, strcspn($event, '.:'));
    }
}
