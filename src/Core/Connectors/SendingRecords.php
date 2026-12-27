<?php

declare(strict_types=1);

namespace Whity\Core\Connectors;

use PDO;

/**
 * New records on their way to a connected product (WHIT-2036, migration 502):
 * noted before the call, forgotten together with keeping the link. After a cut
 * it says which record may have arrived, so it is never made twice by itself.
 *
 * @phpstan-type Sending array{id: int, job: string, record_type: string, whity_id: int, whity_version: ?string, reference: string, state: string, found_id: ?string, found_name: ?string, created_at: string}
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
    /** A person said not to send it: no edit sends it either. */
    public const LEFT = 'left';
    /** A change to a linked record that got no answer three times: a person tries again, or its next edit does. */
    public const NOT_SENT = 'not_sent';
    /** It may be there already: nothing but a person or our own reference moves it. */
    public const HELD = [self::SENDING, self::UNSURE, self::TWICE, self::GONE, self::LEFT];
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
            $this->db->prepare("UPDATE connection_sync_sending SET tries = CASE WHEN state = 'again' THEN tries ELSE 0 END, state = :state, whity_version = :version, updated_at = :now WHERE tenant_id = :tid AND id = :id")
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

    /** @return list<Sending> new records that wait for a person, oldest first */
    public function unsure(int $tenantId, int $connectionId, int $limit): array
    {
        return $this->rows("state IN ('unsure', 'twice')", [':tid' => $tenantId, ':cid' => $connectionId], $limit);
    }

    /** @return Sending|null one that waits for a person and may be there already */
    public function unsureOne(int $tenantId, int $connectionId, int $id): ?array
    {
        return $this->rows("state = 'unsure' AND id = :id", [':tid' => $tenantId, ':cid' => $connectionId, ':id' => $id])[0] ?? null;
    }

    /** @return list<Sending> changes that were set aside, oldest first */
    public function notSent(int $tenantId, int $connectionId, int $limit): array
    {
        return $this->rows("state = 'not_sent'", [':tid' => $tenantId, ':cid' => $connectionId], $limit);
    }

    /**
     * A change to a linked record got no answer: noted, and sent first at the
     * next run. A new change starts counting from nothing.
     *
     * @return int the note's id
     */
    public function change(int $tenantId, int $connectionId, string $job, string $recordType, int $whityId, string $whityVersion, string $now): int
    {
        $held = $this->of($tenantId, $connectionId, $recordType, $whityId);
        if ($held === null || $held['state'] !== self::AGAIN) {
            $this->start($tenantId, $connectionId, $job, $recordType, $whityId, $whityVersion, $now);
            $held = $this->of($tenantId, $connectionId, $recordType, $whityId);
        }
        $id = (int) ($held['id'] ?? 0);
        $this->db->prepare("UPDATE connection_sync_sending SET state = 'again', whity_version = :version, updated_at = :now WHERE tenant_id = :tid AND id = :id")
            ->execute([':version' => $whityVersion, ':now' => $now, ':tid' => $tenantId, ':id' => $id]);

        return $id;
    }

    /**
     * A record there looks like this one. Its name is a person's, kept only
     * while a person is asked about it ({@see forgetFound()}).
     */
    public function found(int $tenantId, int $id, string $externalId, ?string $name, string $now): void
    {
        $this->db->prepare("UPDATE connection_sync_sending SET found_id = :xid, found_name = :name, updated_at = :now WHERE tenant_id = :tid AND id = :id AND state IN ('sending', 'unsure')")
            ->execute([':xid' => $externalId, ':name' => $name === null ? null : mb_substr($name, 0, 255), ':now' => $now, ':tid' => $tenantId, ':id' => $id]);
    }

    /**
     * A contact changed its name or email, so the name found for it may not be
     * the right one to show, or to keep: what was found stays, by its id. One
     * that was archived isn't asked about any more, and one that is gone for
     * good leaves nothing.
     */
    public static function contactChanged(PDO $db, int $tenantId, int $contactId): void
    {
        $db->prepare("UPDATE connection_sync_sending SET found_name = NULL WHERE tenant_id = :tid AND record_type = 'contact' AND whity_id = :wid AND found_name IS NOT NULL")
            ->execute([':tid' => $tenantId, ':wid' => $contactId]);
    }

    public static function contactArchived(PDO $db, int $tenantId, int $contactId): void
    {
        $db->prepare("UPDATE connection_sync_sending SET found_id = NULL, found_name = NULL WHERE tenant_id = :tid AND record_type = 'contact' AND whity_id = :wid")
            ->execute([':tid' => $tenantId, ':wid' => $contactId]);
    }

    public static function contactDeleted(PDO $db, int $tenantId, int $contactId): void
    {
        $db->prepare("DELETE FROM connection_sync_sending WHERE tenant_id = :tid AND record_type = 'contact' AND whity_id = :wid")
            ->execute([':tid' => $tenantId, ':wid' => $contactId]);
    }

    /** Nothing is linked for this connection any more. */
    public static function forgetFound(PDO $db, int $tenantId, int $connectionId): void
    {
        $db->prepare('UPDATE connection_sync_sending SET found_id = NULL, found_name = NULL WHERE tenant_id = :tid AND connection_id = :cid')
            ->execute([':tid' => $tenantId, ':cid' => $connectionId]);
    }

    /** That record isn't there any more. */
    public function notFound(int $tenantId, int $connectionId, string $recordType, string $externalId): void
    {
        $this->db->prepare('UPDATE connection_sync_sending SET found_id = NULL, found_name = NULL WHERE tenant_id = :tid AND connection_id = :cid AND record_type = :rt AND found_id = :xid')
            ->execute([':tid' => $tenantId, ':cid' => $connectionId, ':rt' => $recordType, ':xid' => $externalId]);
    }

    /**
     * A person decided about an unsure one. False when somebody, or our own
     * reference coming back, was first.
     *
     * @param self::AGAIN|self::LINKED $state
     */
    public function decided(int $tenantId, int $id, string $state, string $now): bool
    {
        $stmt = $this->db->prepare("UPDATE connection_sync_sending SET state = :state, found_id = NULL, found_name = NULL, tries = 0, updated_at = :now WHERE tenant_id = :tid AND id = :id AND state = 'unsure'");
        $stmt->execute([':state' => $state, ':now' => $now, ':tid' => $tenantId, ':id' => $id]);

        return $stmt->rowCount() === 1;
    }

    /**
     * A person said not to send it. A new record is never sent then, a change is
     * dropped. Null when it isn't waiting any more.
     *
     * @return int|null the record's id in Whity
     */
    public function leave(int $tenantId, int $connectionId, int $id, string $now): ?int
    {
        $stmt = $this->db->prepare(
            "UPDATE connection_sync_sending SET state = CASE WHEN state = 'not_sent' THEN 'linked' ELSE 'left' END, found_id = NULL, found_name = NULL, updated_at = :now
              WHERE tenant_id = :tid AND connection_id = :cid AND id = :id AND state IN ('unsure', 'twice', 'not_sent') RETURNING whity_id"
        );
        $stmt->execute([':now' => $now, ':tid' => $tenantId, ':cid' => $connectionId, ':id' => $id]);
        $whityId = $stmt->fetchColumn();

        return $whityId === false ? null : (int) $whityId;
    }

    /** One more try without an answer. Returns how many there were. */
    public function noAnswer(int $tenantId, int $id, string $now): int
    {
        $stmt = $this->db->prepare('UPDATE connection_sync_sending SET tries = tries + 1, updated_at = :now WHERE tenant_id = :tid AND id = :id RETURNING tries');
        $stmt->execute([':now' => $now, ':tid' => $tenantId, ':id' => $id]);

        return (int) $stmt->fetchColumn();
    }

    /** @param self::AGAIN|self::LINKED|self::TWICE|self::UNSURE|self::GONE|self::NOT_SENT $state */
    public function become(int $tenantId, int $id, string $state, string $now): void
    {
        $found = $state === self::UNSURE ? '' : ', found_id = NULL, found_name = NULL';
        $this->db->prepare("UPDATE connection_sync_sending SET state = :state{$found}, updated_at = :now WHERE tenant_id = :tid AND id = :id")
            ->execute([':state' => $state, ':now' => $now, ':tid' => $tenantId, ':id' => $id]);
    }

    /**
     * A person asked for it. Null when it isn't waiting any more: it was linked, or somebody else asked first.
     *
     * @return int|null the record's id in Whity
     */
    public function askedAgain(int $tenantId, int $connectionId, int $id, string $now): ?int
    {
        $stmt = $this->db->prepare(
            "UPDATE connection_sync_sending SET state = 'again', tries = 0, found_id = NULL, found_name = NULL, updated_at = :now
              WHERE tenant_id = :tid AND connection_id = :cid AND id = :id AND state IN ('unsure', 'not_sent') RETURNING whity_id"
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
            'found_id' => is_string($r['found_id'] ?? null) ? $r['found_id'] : null,
            'found_name' => is_string($r['found_name'] ?? null) ? $r['found_name'] : null,
            'created_at' => (string) $r['created_at'],
        ], array_values($stmt->fetchAll(PDO::FETCH_ASSOC)));
    }
}
