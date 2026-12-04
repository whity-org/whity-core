<?php

declare(strict_types=1);

namespace Whity\Core\Events;

use PDO;

/**
 * Which record a public event is shown and sent as (WHIT-1504, WHIT-1505): the
 * one with a screen and an address, not always the one the hook carried.
 *
 * TENANT-OWNED. Every statement binds `tenant_id`.
 */
final class EventRecords
{
    public function __construct(private readonly PDO $db)
    {
    }

    /**
     * The record's id, or null when this isn't one of these events after all, or
     * another event says it better.
     *
     * @param array<string, mixed> $payload what the hook carried
     */
    public function of(int $tenantId, string $name, array $payload): ?int
    {
        $id = PublicEvents::about($name, $payload);
        if ($id === null) {
            return null;
        }
        if ($name === 'item.low') {
            $stmt = $this->db->prepare('SELECT item_id FROM inv_variants WHERE tenant_id = :tid AND id = :id');
            $stmt->execute([':tid' => $tenantId, ':id' => $id]);
            $item = $stmt->fetchColumn();

            return $item === false ? null : (int) $item;
        }
        if (PublicEvents::ALL[$name]['record'] === 'quote') {
            // Each phase of a proposal is a quote underneath; the proposal's own events are about those.
            $stmt = $this->db->prepare('SELECT 1 FROM prop_phase_quotes WHERE tenant_id = :tid AND quote_id = :id');
            $stmt->execute([':tid' => $tenantId, ':id' => $id]);

            return $stmt->fetchColumn() === false ? $id : null;
        }

        return $id;
    }
}
