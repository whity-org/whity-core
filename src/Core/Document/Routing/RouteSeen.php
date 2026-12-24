<?php

declare(strict_types=1);

namespace Whity\Core\Document\Routing;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * A decision is about what the person saw (WHIT-1856).
 *
 * A route is read with its `state`: the newest entry of its trail at that
 * moment. An act sends it back as `seen`. If the sender changed what they sent
 * after it, or took it back and sent it again, the act is refused and the person
 * looks first. A colleague's own act in between changes nothing they read, so it
 * never stops them.
 *
 * Ask while the route is held, or the change can still slip in between. Clients
 * that send no `seen` act as they always did.
 */
final class RouteSeen
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** What an act on this route has seen, read now. Read it BEFORE what is shown, never after. */
    public function state(int $tenantId, int $routeId): int
    {
        $stmt = $this->db->prepare('SELECT MAX(id) FROM document_route_events WHERE tenant_id = :tenant_id AND route_id = :route_id');
        $stmt->execute([':tenant_id' => $tenantId, ':route_id' => $routeId]);
        $state = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $state;
    }

    /**
     * @param int|null $openedBy the trail entry that gave the actor their item
     *
     * @throws RoutingRejectedException
     */
    public function assertCurrent(int $tenantId, int $routeId, int $actorId, ?int $openedBy, ?int $seen): void
    {
        if ($seen === null) {
            return;
        }
        $stmt = $this->db->prepare(
            'SELECT action, occurred_at FROM document_route_events
              WHERE tenant_id = :tenant_id AND route_id = :route_id AND id > :seen
                AND (id = :opened_by OR (action = :changed AND (actor_profile_id IS NULL OR actor_profile_id <> :actor_id)))
              ORDER BY id DESC LIMIT 1'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':route_id' => $routeId,
            ':seen' => $seen,
            ':opened_by' => $openedBy ?? 0,
            ':changed' => RouteAction::CHANGED,
            ':actor_id' => $actorId,
        ]);
        $since = $stmt->fetch(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
        if (!is_array($since)) {
            return;
        }
        $at = (string) $since['occurred_at'];
        $when = (new DateTimeImmutable($at, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('j M Y, H:i');
        throw RoutingRejectedException::changedSince(
            $since['action'] === RouteAction::CHANGED
                ? "This was changed at {$when} (UTC). Look at it first."
                : "This was sent to you again at {$when} (UTC). Look at it first.",
            $at,
        );
    }
}
