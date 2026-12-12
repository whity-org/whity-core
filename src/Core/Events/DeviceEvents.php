<?php

declare(strict_types=1);

namespace Whity\Core\Events;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;

/**
 * The public events the phone and desktop apps pull (WHIT-1600, table
 * `device_events`, migration 442).
 *
 * The outbox gives each public event to {@see happened()}, which keeps what it
 * is about for {@see KEEP_DAYS} days. {@see page()} reads them back after a
 * cursor, in order. Who may see which event is decided by the caller
 * ({@see \Whity\Api\MeEventsApiHandler}); this only stores and reads.
 *
 * The cursor is the row id as a string. Apps treat it as opaque.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`, except the prune, which
 * deletes by age alone.
 */
final class DeviceEvents
{
    public const KEEP_DAYS = 7;

    public const MAX_PAGE = 200;

    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * One of the public events happened: keep it for the apps. Never throws;
     * the apps missing one event never stops anyone else listening.
     *
     * @param array<string, mixed> $payload what the hook carried
     * @param string $eventId the same each time the outbox delivers this event
     */
    public function happened(string $name, array $payload, string $eventId): void
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        if ($tenantId <= 0 || !isset(PublicEvents::ALL[$name]) || PublicEvents::about($name, $payload) === null) {
            return;
        }
        try {
            $record = (new EventRecords($this->db))->of($tenantId, $name, $payload);
            if ($record === null) {
                return;
            }
            $stmt = $this->db->prepare(
                "INSERT INTO device_events (tenant_id, event, record, record_id, event_key, happened_at)
                 VALUES (:tid, :event, :record, :record_id, :event_key, :at)
                 ON CONFLICT (tenant_id, event, event_key) WHERE event_key <> '' DO NOTHING"
            );
            $stmt->execute([
                ':tid' => $tenantId,
                ':event' => $name,
                ':record' => PublicEvents::ALL[$name]['record'],
                ':record_id' => $record,
                ':event_key' => substr($eventId, 0, 128),
                ':at' => gmdate('Y-m-d H:i:s'),
            ]);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[DeviceEvents] ' . $name . ' was not kept for the apps', $e);
        }
    }

    /** Where the feed stands now: the newest row's id, or 0. */
    public function head(int $tenantId): int
    {
        $stmt = $this->db->prepare('SELECT MAX(id) FROM device_events WHERE tenant_id = :tid');
        $stmt->execute([':tid' => $tenantId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * The events named, after `$after`, up to `$head`, oldest first.
     *
     * @param list<string> $names
     * @return list<array{id: int, event: string, record: string, record_id: int, happened_at: string}>
     */
    public function page(int $tenantId, int $after, int $head, array $names, int $limit): array
    {
        if ($names === [] || $head <= $after) {
            return [];
        }
        $limit = max(1, min(self::MAX_PAGE + 1, $limit));
        $params = [':tid' => $tenantId, ':after' => $after, ':head' => $head];
        $in = [];
        foreach ($names as $i => $name) {
            $in[] = ':n' . $i;
            $params[':n' . $i] = $name;
        }
        $stmt = $this->db->prepare(
            'SELECT id, event, record, record_id, happened_at FROM device_events
              WHERE tenant_id = :tid AND id > :after AND id <= :head AND event IN (' . implode(', ', $in) . ')
              ORDER BY id LIMIT ' . $limit
        );
        $stmt->execute($params);
        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[] = [
                'id' => (int) $row['id'],
                'event' => (string) $row['event'],
                'record' => (string) $row['record'],
                'record_id' => (int) $row['record_id'],
                'happened_at' => (string) $row['happened_at'],
            ];
        }

        return $out;
    }

    /** Delete what is older than {@see KEEP_DAYS} days. */
    public function prune(int $now): int
    {
        // @tenant-guard-ignore: events are kept a week everywhere; this deletes by age alone
        $stmt = $this->db->prepare('DELETE FROM device_events WHERE happened_at < :before');
        $stmt->execute([':before' => gmdate('Y-m-d H:i:s', $now - self::KEEP_DAYS * 86400)]);

        return $stmt->rowCount();
    }
}
