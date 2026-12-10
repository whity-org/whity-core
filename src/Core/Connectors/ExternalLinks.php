<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use PDO;

/**
 * Which Whity record is which record in an outside product, per connection
 * (WHIT-1583, migration 425, design section 46 §5). Unique both ways for each
 * connection and record type.
 *
 * @phpstan-type Link array{id: int, connection_id: int, record_type: string, whity_id: int, external_id: string, external_version: ?string, whity_version: ?string, last_direction: ?string, last_seen_at: ?string}
 */
final class ExternalLinks
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** @return Link|null */
    public function byExternal(int $tenantId, int $connectionId, string $recordType, string $externalId): ?array
    {
        return $this->one(
            'SELECT * FROM external_links WHERE tenant_id = :tid AND connection_id = :cid AND record_type = :rt AND external_id = :xid',
            [':tid' => $tenantId, ':cid' => $connectionId, ':rt' => $recordType, ':xid' => $externalId]
        );
    }

    /** @return Link|null */
    public function byWhity(int $tenantId, int $connectionId, string $recordType, int $whityId): ?array
    {
        return $this->one(
            'SELECT * FROM external_links WHERE tenant_id = :tid AND connection_id = :cid AND record_type = :rt AND whity_id = :wid',
            [':tid' => $tenantId, ':cid' => $connectionId, ':rt' => $recordType, ':wid' => $whityId]
        );
    }

    /**
     * Every connection a Whity record is linked through, for "Also in …".
     *
     * @return list<Link>
     */
    public function forRecord(int $tenantId, string $recordType, int $whityId): array
    {
        $stmt = $this->db->prepare('SELECT * FROM external_links WHERE tenant_id = :tid AND record_type = :rt AND whity_id = :wid ORDER BY connection_id');
        $stmt->execute([':tid' => $tenantId, ':rt' => $recordType, ':wid' => $whityId]);

        return array_map(self::row(...), array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    /**
     * Link the two, or move the link to what was said now. A link that holds
     * either side already is replaced, so both stay unique.
     */
    public function link(
        int $tenantId,
        int $connectionId,
        string $recordType,
        int $whityId,
        string $externalId,
        ?string $externalVersion,
        ?string $whityVersion,
        string $direction,
        string $now,
    ): void {
        $existing = $this->byWhity($tenantId, $connectionId, $recordType, $whityId);
        $other = $this->byExternal($tenantId, $connectionId, $recordType, $externalId);
        if ($other !== null && ($existing === null || $other['id'] !== $existing['id'])) {
            $this->remove($tenantId, $other['id']);
        }
        $params = [
            ':xid' => $externalId, ':xv' => $externalVersion, ':wv' => $whityVersion, ':dir' => $direction, ':seen' => $now, ':now' => $now,
            ':tid' => $tenantId,
        ];
        if ($existing !== null) {
            $this->db->prepare(
                'UPDATE external_links SET external_id = :xid, external_version = :xv, whity_version = :wv, last_direction = :dir, last_seen_at = :seen, updated_at = :now
                  WHERE tenant_id = :tid AND id = :id'
            )->execute($params + [':id' => $existing['id']]);

            return;
        }
        $this->db->prepare(
            'INSERT INTO external_links (tenant_id, connection_id, record_type, whity_id, external_id, external_version, whity_version, last_direction, last_seen_at, created_at, updated_at)
             VALUES (:tid, :cid, :rt, :wid, :xid, :xv, :wv, :dir, :seen, :now, :now2)'
        )->execute($params + [':cid' => $connectionId, ':rt' => $recordType, ':wid' => $whityId, ':now2' => $now]);
    }

    public function remove(int $tenantId, int $id): void
    {
        $this->db->prepare('DELETE FROM external_links WHERE tenant_id = :tid AND id = :id')->execute([':tid' => $tenantId, ':id' => $id]);
    }

    public function count(int $tenantId, int $connectionId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM external_links WHERE tenant_id = :tid AND connection_id = :cid');
        $stmt->execute([':tid' => $tenantId, ':cid' => $connectionId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $params
     * @return Link|null
     */
    private function one(string $sql, array $params): ?array
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::row($row) : null;
    }

    /**
     * @param array<string, mixed> $r
     * @return Link
     */
    private static function row(array $r): array
    {
        $text = static fn (mixed $v): ?string => is_string($v) && $v !== '' ? $v : null;

        return [
            'id' => (int) $r['id'],
            'connection_id' => (int) $r['connection_id'],
            'record_type' => (string) $r['record_type'],
            'whity_id' => (int) $r['whity_id'],
            'external_id' => (string) $r['external_id'],
            'external_version' => $text($r['external_version']),
            'whity_version' => $text($r['whity_version']),
            'last_direction' => $text($r['last_direction']),
            'last_seen_at' => $text($r['last_seen_at']),
        ];
    }
}
