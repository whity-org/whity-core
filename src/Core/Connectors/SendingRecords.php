<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use PDO;

/**
 * New records on their way to a connected product (WHIT-2036, migration 502):
 * noted before the call, forgotten together with keeping the link. After a cut
 * it says which record may have arrived, so it is never made twice by itself.
 *
 * @phpstan-type Sending array{id: int, job: string, record_type: string, whity_id: int, whity_version: ?string, reference: string, state: string, created_at: string}
 */
final class SendingRecords
{
    public const SENDING = 'sending';
    /** Cut off on its way, or no answer three times: only a person, or our own reference coming back, settles it. */
    public const UNSURE = 'unsure';
    /** To be sent at the next run, under the same reference. */
    public const AGAIN = 'again';
    /** Settled after more than one try: kept, so a second one there is still recognised. */
    public const LINKED = 'linked';
    /** Two came back with the same reference: neither is linked, a person keeps one. */
    public const TWICE = 'twice';
    /** Archived in Whity while nobody knew: not shown, and unsure again when it returns. */
    public const GONE = 'gone';
    /** It may be there already: nothing but a person or our own reference moves it. */
    public const HELD = [self::SENDING, self::UNSURE, self::TWICE, self::GONE];
    /** After this many tries without an answer a person decides. */
    public const MOST_TRIES = 3;

    public function __construct(private readonly PDO $db)
    {
    }

    /** Note the record before the call goes out. Returns its reference, the one it had where it was tried before. */
    public function start(int $tenantId, int $connectionId, string $job, string $recordType, int $whityId, ?string $whityVersion, string $now): string
    {
        $held = $this->of($tenantId, $connectionId, $recordType, $whityId);
        if ($held !== null) {
            $this->db->prepare('UPDATE connection_sync_sending SET state = :state, whity_version = :version, updated_at = :now WHERE tenant_id = :tid AND id = :id')
                ->execute([':state' => self::SENDING, ':version' => $whityVersion, ':now' => $now, ':tid' => $tenantId, ':id' => $held['id']]);

            return $held['reference'];
        }
        $reference = bin2hex(random_bytes(16));
        $this->db->prepare(
            'INSERT INTO connection_sync_sending (tenant_id, connection_id, job, record_type, whity_id, whity_version, reference, state, created_at, updated_at)
             VALUES (:tid, :cid, :job, :rt, :wid, :version, :reference, :state, :now, :now2)'
        )->execute([
            ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job, ':rt' => $recordType, ':wid' => $whityId, ':version' => $whityVersion,
            ':reference' => $reference, ':state' => self::SENDING, ':now' => $now, ':now2' => $now,
        ]);

        return $reference;
    }

    /**
     * What an earlier run was still sending when it was cut off. Unsure from now on.
     *
     * @return list<int> the records' ids in Whity
     */
    public function cutOff(int $tenantId, int $connectionId, string $job, string $now): array
    {
        $stmt = $this->db->prepare(
            "UPDATE connection_sync_sending SET state = 'unsure', updated_at = :now
              WHERE tenant_id = :tid AND connection_id = :cid AND job = :job AND state = 'sending' RETURNING whity_id"
        );
        $stmt->execute([':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job]);

        return array_values(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
    }

    /** @return Sending|null */
    public function of(int $tenantId, int $connectionId, string $recordType, int $whityId): ?array
    {
        return $this->rows('record_type = :rt AND whity_id = :wid', [':tid' => $tenantId, ':cid' => $connectionId, ':rt' => $recordType, ':wid' => $whityId])[0] ?? null;
    }

    /** @return Sending|null */
    public function byReference(int $tenantId, int $connectionId, string $recordType, string $reference): ?array
    {
        return $this->rows('record_type = :rt AND reference = :ref', [':tid' => $tenantId, ':cid' => $connectionId, ':rt' => $recordType, ':ref' => $reference])[0] ?? null;
    }

    /** @return list<Sending> */
    public function again(int $tenantId, int $connectionId, string $job, int $limit): array
    {
        return $this->rows("job = :job AND state = 'again'", [':tid' => $tenantId, ':cid' => $connectionId, ':job' => $job], $limit);
    }

    /** @return list<Sending> what waits for a person, oldest first */
    public function unsure(int $tenantId, int $connectionId, int $limit): array
    {
        return $this->rows("state IN ('unsure', 'twice')", [':tid' => $tenantId, ':cid' => $connectionId], $limit);
    }

    /** One more try without an answer. Returns how many there were. */
    public function noAnswer(int $tenantId, int $id, string $now): int
    {
        $stmt = $this->db->prepare('UPDATE connection_sync_sending SET tries = tries + 1, updated_at = :now WHERE tenant_id = :tid AND id = :id RETURNING tries');
        $stmt->execute([':now' => $now, ':tid' => $tenantId, ':id' => $id]);

        return (int) $stmt->fetchColumn();
    }

    /** @param self::AGAIN|self::LINKED|self::TWICE|self::UNSURE|self::GONE $state */
    public function become(int $tenantId, int $id, string $state, string $now): void
    {
        $this->db->prepare('UPDATE connection_sync_sending SET state = :state, updated_at = :now WHERE tenant_id = :tid AND id = :id')
            ->execute([':state' => $state, ':now' => $now, ':tid' => $tenantId, ':id' => $id]);
    }

    /**
     * A person asked for it. Null when it isn't unsure any more: it was linked, or somebody else asked first.
     *
     * @return int|null the record's id in Whity
     */
    public function askedAgain(int $tenantId, int $connectionId, int $id, string $now): ?int
    {
        $stmt = $this->db->prepare(
            "UPDATE connection_sync_sending SET state = 'again', tries = 0, updated_at = :now
              WHERE tenant_id = :tid AND connection_id = :cid AND id = :id AND state = 'unsure' RETURNING whity_id"
        );
        $stmt->execute([':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':id' => $id]);
        $whityId = $stmt->fetchColumn();

        return $whityId === false ? null : (int) $whityId;
    }

    public function settled(int $tenantId, int $connectionId, string $recordType, int $whityId): void
    {
        $this->db->prepare('DELETE FROM connection_sync_sending WHERE tenant_id = :tid AND connection_id = :cid AND record_type = :rt AND whity_id = :wid')
            ->execute([':tid' => $tenantId, ':cid' => $connectionId, ':rt' => $recordType, ':wid' => $whityId]);
    }

    /**
     * @param array<string, int|string> $params
     * @return list<Sending>
     */
    private function rows(string $where, array $params, int $limit = 1): array
    {
        $stmt = $this->db->prepare('SELECT * FROM connection_sync_sending WHERE tenant_id = :tid AND connection_id = :cid AND ' . $where . ' ORDER BY id LIMIT ' . max(1, $limit));
        $stmt->execute($params);

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'job' => (string) $r['job'],
            'record_type' => (string) $r['record_type'],
            'whity_id' => (int) $r['whity_id'],
            'whity_version' => is_string($r['whity_version']) ? $r['whity_version'] : null,
            'reference' => (string) $r['reference'],
            'state' => (string) $r['state'],
            'created_at' => (string) $r['created_at'],
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }
}
