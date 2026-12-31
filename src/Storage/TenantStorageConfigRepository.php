<?php

declare(strict_types=1);

namespace Whity\Storage;

use PDO;
use Whity\Core\Db\DbBool;

/**
 * Data-access layer for `tenant_storage_config` — a tenant's own object-storage
 * backend (WC-storage).
 *
 * TENANT-OWNED (see {@see \Whity\Core\Tenant\TenantOwnedTables}): every row
 * belongs to one tenant and every SELECT/UPDATE/DELETE binds an explicit
 * `tenant_id` predicate, so a row written under one tenant can never be read or
 * mutated under another.
 *
 * The secret is WRITE-ONLY: {@see findForTenant()} omits `secret_encrypted` and
 * exposes only `has_secret`, mirroring IdentityProviderRepository. Only
 * {@see findSecretCiphertext()} returns the ciphertext, for the resolver to
 * decrypt when building the driver — it is never surfaced to any API.
 *
 * One connection is in use; the ones used before stay, with `retired_at`, while
 * files are in them (issue 3473).
 *
 * Values persist as-is; the caller encrypts the secret via EncryptedSecretStore
 * before {@see upsert()}.
 */
final class TenantStorageConfigRepository
{
    private PDO $db;

    public function __construct(PDO $db)
    {
        $this->db = $db;
    }

    /**
     * The tenant's storage config WITHOUT the secret (adds `has_secret`), or null
     * when the tenant has configured no custom backend.
     *
     * @return array<string, mixed>|null
     */
    public function findForTenant(int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, driver, endpoint, region, bucket, access_key,
                    secret_encrypted, path_style, public_base_url, created_at, updated_at
             FROM tenant_storage_config WHERE tenant_id = :tenant_id AND retired_at IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }

        return $this->normalizeRow($row);
    }

    /**
     * The encrypted secret ciphertext for the tenant's backend, or null when
     * absent. The ONLY path that returns the secret material — for the resolver.
     */
    public function findSecretCiphertext(int $tenantId): ?string
    {
        $stmt = $this->db->prepare(
            'SELECT secret_encrypted FROM tenant_storage_config WHERE tenant_id = :tenant_id AND retired_at IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId]);
        $value = $stmt->fetchColumn();

        return ($value === false || $value === null) ? null : (string) $value;
    }

    /**
     * Every connection of the workspace, WITH its encrypted secret: the one in
     * use now first, then the earlier ones, the latest first. For opening them;
     * no API gets these rows.
     *
     * @return list<array<string, mixed>>
     */
    public function connections(int $tenantId): array
    {
        $stmt = $this->db->prepare(
            'SELECT id, tenant_id, driver, endpoint, region, bucket, access_key,
                    secret_encrypted, path_style, public_base_url, created_at, updated_at, retired_at
               FROM tenant_storage_config WHERE tenant_id = :tenant_id
              ORDER BY CASE WHEN retired_at IS NULL THEN 0 ELSE 1 END, retired_at DESC, id DESC'
        );
        $stmt->execute([':tenant_id' => $tenantId]);

        return array_values($stmt->fetchAll(PDO::FETCH_ASSOC));
    }

    /**
     * The connections used earlier, WITHOUT their secrets, with how many files
     * are known to be in each.
     *
     * @return list<array<string, mixed>>
     */
    public function earlier(int $tenantId): array
    {
        $files = array_count_values($this->places()->all($tenantId));
        $out = [];
        foreach ($this->connections($tenantId) as $row) {
            if ($row['retired_at'] !== null) {
                $out[] = [...$this->normalizeRow($row), 'retired_at' => (string) $row['retired_at'], 'known_files' => $files[(int) $row['id']] ?? 0];
            }
        }

        return $out;
    }

    public function places(): StoredFilePlaces
    {
        return new StoredFilePlaces($this->db);
    }

    /**
     * Use this storage from now on. Another address or bucket is another
     * place: the one used until now is kept as an earlier one, since files are
     * in it. The same place with other keys keeps its row, and one that was
     * used before comes back.
     *
     * @param array{driver?: string, endpoint: string, region: string, bucket: string,
     *              access_key: string, secret_encrypted: string, path_style?: bool,
     *              public_base_url?: ?string} $data
     */
    public function upsert(int $tenantId, array $data): void
    {
        $same = null;
        foreach ($this->connections($tenantId) as $row) {
            if (rtrim((string) $row['endpoint'], '/') === rtrim($data['endpoint'], '/') && $row['bucket'] === $data['bucket'] && $row['driver'] === ($data['driver'] ?? 's3')) {
                $same = (int) $row['id'];
                break;
            }
        }
        $values = [
            ':tenant_id'        => $tenantId,
            ':driver'           => $data['driver'] ?? 's3',
            ':endpoint'         => $data['endpoint'],
            ':region'           => $data['region'],
            ':bucket'           => $data['bucket'],
            ':access_key'       => $data['access_key'],
            ':secret_encrypted' => $data['secret_encrypted'],
            ':path_style'       => ($data['path_style'] ?? true) ? 1 : 0,
            ':public_base_url'  => $data['public_base_url'] ?? null,
        ];
        $own = !$this->db->inTransaction();
        if ($own) {
            $this->db->beginTransaction();
        }
        try {
            $this->db->prepare('UPDATE tenant_storage_config SET retired_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND retired_at IS NULL AND id <> :same')
                ->execute([':tenant_id' => $tenantId, ':same' => $same ?? 0]);
            if ($same === null) {
                $this->db->prepare(
                    'INSERT INTO tenant_storage_config
                         (tenant_id, driver, endpoint, region, bucket, access_key,
                          secret_encrypted, path_style, public_base_url, created_at, updated_at)
                     VALUES
                         (:tenant_id, :driver, :endpoint, :region, :bucket, :access_key,
                          :secret_encrypted, :path_style, :public_base_url, NOW(), NOW())'
                )->execute($values);
            } else {
                $this->db->prepare(
                    'UPDATE tenant_storage_config
                        SET driver = :driver, endpoint = :endpoint, region = :region, bucket = :bucket, access_key = :access_key,
                            secret_encrypted = :secret_encrypted, path_style = :path_style, public_base_url = :public_base_url,
                            updated_at = NOW(), retired_at = NULL
                      WHERE tenant_id = :tenant_id AND id = :id'
                )->execute([...$values, ':id' => $same]);
            }
            if ($own) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Stop using the workspace's own storage for new files. The connection is
     * kept as an earlier one, so the files in it still open. Returns rows
     * changed (0 when none was in use).
     */
    public function retire(int $tenantId): int
    {
        $stmt = $this->db->prepare(
            'UPDATE tenant_storage_config SET retired_at = CURRENT_TIMESTAMP WHERE tenant_id = :tenant_id AND retired_at IS NULL'
        );
        $stmt->execute([':tenant_id' => $tenantId]);

        return $stmt->rowCount();
    }

    /** Forget an earlier connection, its keys and what was written down about files in it. The files stay where they are, out of reach. */
    public function remove(int $tenantId, int $id): int
    {
        $stmt = $this->db->prepare('DELETE FROM tenant_storage_config WHERE tenant_id = :tenant_id AND id = :id AND retired_at IS NOT NULL');
        $stmt->execute([':tenant_id' => $tenantId, ':id' => $id]);

        return $stmt->rowCount();
    }

    /**
     * How many of the workspace's files only this connection leads to. Asked
     * of the storage itself, less the files known to be elsewhere. When it
     * doesn't answer, `sure` is false and the number is the most it can be:
     * the files known to be there, and those nobody knows the place of.
     *
     * @return array{files: int, sure: bool}
     */
    public function filesIn(int $tenantId, int $id, \Closure $open): array
    {
        $places = $this->places()->all($tenantId);
        try {
            $files = 0;
            /** @var StorageDriverInterface $storage */
            $storage = $open();
            foreach ($storage->list("tenants/{$tenantId}/") as $key) {
                $files += ($places[$key] ?? $id) === $id ? 1 : 0;
            }

            return ['files' => $files, 'sure' => true];
        } catch (\RuntimeException) {
            $unknown = $this->db->prepare(
                'SELECT COUNT(*) FROM stored_files f WHERE f.tenant_id = :tenant_id
                    AND NOT EXISTS (SELECT 1 FROM stored_file_places p WHERE p.tenant_id = f.tenant_id AND p.storage_key = f.storage_key)'
            );
            $unknown->execute([':tenant_id' => $tenantId]);

            return ['files' => count(array_keys($places, $id, true)) + (int) $unknown->fetchColumn(), 'sure' => false];
        }
    }

    /**
     * Cast DB columns to proper PHP types and swap the secret for a `has_secret`
     * flag. `path_style` goes through {@see DbBool} so it reads the same way
     * whatever spelling the driver returns it in.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRow(array $row): array
    {
        return [
            'id'              => (int) $row['id'],
            'tenant_id'       => (int) $row['tenant_id'],
            'driver'          => (string) $row['driver'],
            'endpoint'        => (string) $row['endpoint'],
            'region'          => (string) $row['region'],
            'bucket'          => (string) $row['bucket'],
            'access_key'      => (string) $row['access_key'],
            'has_secret'      => isset($row['secret_encrypted']) && (string) $row['secret_encrypted'] !== '',
            'path_style'      => self::toBool($row['path_style']),
            'public_base_url' => $row['public_base_url'] !== null ? (string) $row['public_base_url'] : null,
            'created_at'      => (string) $row['created_at'],
            'updated_at'      => (string) $row['updated_at'],
        ];
    }

        /**
     * Coerce a DB boolean column to a real bool.
     *
     * Delegates to the canonical coercion (#891). {@see DbBool} records which
     * spellings each driver actually returns — measured on the PHP this
     * platform ships, not assumed — and why a bare `(bool)` cast is not an
     * equivalent substitute for it.
     */
    private static function toBool(mixed $value): bool
    {
        return DbBool::of($value);
    }
}
