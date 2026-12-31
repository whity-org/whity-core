<?php

declare(strict_types=1);

namespace Whity\Storage;

use PDO;

/**
 * Where each file of a workspace is (`stored_file_places`, issue 3473): the
 * number of a storage connection, or {@see WorkspaceStorageDriver::INSTALLATION}.
 *
 * TENANT-OWNED: every statement names the workspace, so the same file path in
 * two workspaces is two files.
 */
final class StoredFilePlaces
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** Null when nobody wrote it down. */
    public function of(int $tenantId, string $key): ?int
    {
        $stmt = $this->db->prepare('SELECT COALESCE(connection_id, 0) FROM stored_file_places WHERE tenant_id = :tenant_id AND storage_key = :key');
        $stmt->execute([':tenant_id' => $tenantId, ':key' => $key]);
        $place = $stmt->fetchColumn();
        $stmt->closeCursor();

        return $place === false ? null : (int) $place;
    }

    /** A file was written there just now. */
    public function written(int $tenantId, string $key, int $place): void
    {
        // From `tenants`, so a file of no workspace is no error here.
        $this->db->prepare(
            'INSERT INTO stored_file_places (tenant_id, storage_key, connection_id, noted_at)
             SELECT t.id, CAST(:key AS TEXT), CAST(:place AS BIGINT), CURRENT_TIMESTAMP FROM tenants t WHERE t.id = :tenant_id
             ON CONFLICT (tenant_id, storage_key) DO UPDATE SET connection_id = EXCLUDED.connection_id, noted_at = EXCLUDED.noted_at'
        )->execute([':tenant_id' => $tenantId, ':key' => $key, ':place' => self::connection($place)]);
    }

    /**
     * An older file was found there; `$was` is what was written down before.
     * If that changed since, somebody just wrote the file anew, and theirs
     * stays. Not while a transaction is open: that one may only read (an
     * export), and opening a file must never hold up others. The next time it
     * is opened it is found again.
     */
    public function found(int $tenantId, string $key, int $place, ?int $was): void
    {
        if ($this->db->inTransaction() || $place === $was) {
            return;
        }
        if ($was === null) {
            $this->db->prepare(
                'INSERT INTO stored_file_places (tenant_id, storage_key, connection_id, noted_at)
                 SELECT t.id, CAST(:key AS TEXT), CAST(:place AS BIGINT), CURRENT_TIMESTAMP FROM tenants t WHERE t.id = :tenant_id
                 ON CONFLICT (tenant_id, storage_key) DO NOTHING'
            )->execute([':tenant_id' => $tenantId, ':key' => $key, ':place' => self::connection($place)]);

            return;
        }
        $this->db->prepare(
            'UPDATE stored_file_places SET connection_id = CAST(:place AS BIGINT), noted_at = CURRENT_TIMESTAMP
              WHERE tenant_id = :tenant_id AND storage_key = :key AND COALESCE(connection_id, 0) = CAST(:was AS BIGINT)'
        )->execute([':tenant_id' => $tenantId, ':key' => $key, ':place' => self::connection($place), ':was' => $was]);
    }

    public function forget(int $tenantId, string $key): void
    {
        $this->db->prepare('DELETE FROM stored_file_places WHERE tenant_id = :tenant_id AND storage_key = :key')
            ->execute([':tenant_id' => $tenantId, ':key' => $key]);
    }

    /** @return array<string, int> each file with a place written down => the place */
    public function all(int $tenantId): array
    {
        $stmt = $this->db->prepare('SELECT storage_key, COALESCE(connection_id, 0) AS place FROM stored_file_places WHERE tenant_id = :tenant_id');
        $stmt->execute([':tenant_id' => $tenantId]);

        return array_map(intval(...), $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    private static function connection(int $place): ?int
    {
        return $place === WorkspaceStorageDriver::INSTALLATION ? null : $place;
    }
}
