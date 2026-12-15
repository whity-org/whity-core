<?php

declare(strict_types=1);

namespace Whity\Core\Import\Sources;

use PDO;

/**
 * Data access for `import_source_links` (WHIT-1585, migration 430): which
 * Whity record each row of another tool's export became. TENANT-OWNED: every
 * statement binds `tenant_id`.
 */
final class SourceLinks
{
    public function __construct(private readonly PDO $db)
    {
    }

    /** The record a row became, or null. */
    public function find(int $tenantId, string $source, string $file, string $externalId): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT entity_id FROM import_source_links WHERE tenant_id = :tenant_id AND source = :source AND file = :file AND external_id = :external_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':source' => $source, ':file' => $file, ':external_id' => $externalId]);
        $id = $stmt->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    /** Remembers a row's record, in place of a link to one deleted since. */
    public function put(int $tenantId, string $source, string $file, string $externalId, string $entityType, int $entityId, int $jobId): void
    {
        $this->forget($tenantId, $source, $file, $externalId);
        $stmt = $this->db->prepare(
            'INSERT INTO import_source_links (tenant_id, source, file, external_id, entity_type, entity_id, job_id, created_at)
             VALUES (:tenant_id, :source, :file, :external_id, :entity_type, :entity_id, :job_id, CURRENT_TIMESTAMP)'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId, ':source' => $source, ':file' => $file, ':external_id' => $externalId,
            ':entity_type' => $entityType, ':entity_id' => $entityId, ':job_id' => $jobId,
        ]);
    }

    public function forget(int $tenantId, string $source, string $file, string $externalId): void
    {
        $stmt = $this->db->prepare(
            'DELETE FROM import_source_links WHERE tenant_id = :tenant_id AND source = :source AND file = :file AND external_id = :external_id'
        );
        $stmt->execute([':tenant_id' => $tenantId, ':source' => $source, ':file' => $file, ':external_id' => $externalId]);
    }

    /** The links one import made. */
    public function countForJob(int $tenantId, int $jobId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM import_source_links WHERE tenant_id = :tenant_id AND job_id = :job_id');
        $stmt->execute([':tenant_id' => $tenantId, ':job_id' => $jobId]);

        return (int) $stmt->fetchColumn();
    }
}
