<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Document\Organizer\DocumentCriteria;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\DocumentTooLarge;
use Whity\Sdk\Documents\ReadableDocument;

/**
 * The work behind {@see \Whity\Sdk\Documents\DocumentFiles} (SDK 1.285), with
 * the workspace as an argument, which only the host passes.
 *
 * It asks what the web routes ask: `documents:read` first, as the router does,
 * then {@see DocumentVisibilityPolicy} for the row or the list. The web has
 * already made sure that the person may be here; a job hasn't, so this asks
 * that first, at every call: somebody suspended, removed or switched off since
 * the job was queued gets nothing.
 */
final class PersonDocuments
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentArtifactRepository $artifacts,
        private readonly DocumentArtifactStore $store,
        private readonly DocumentVisibilityPolicy $visibility,
        private readonly RoleChecker $roles,
        private readonly ?AuditLoggerInterface $audit = null,
    ) {
    }

    /** @return list<ReadableDocument> */
    public function list(int $tenantId, int $profileId, string $search, int $limit): array
    {
        $may = $this->permissions($tenantId, $profileId);
        if ($may === null) {
            return [];
        }
        $search = trim($search);
        $criteria = DocumentCriteria::unfiltered()->withRequestScope($this->visibility->restrictToCreator($profileId, $may), $search === '' ? null : $search);

        return array_map(
            fn (array $row): ReadableDocument => $this->present($row, $this->artifacts->findLatestForDocument((int) $row['id'], $tenantId)),
            $this->documents->listForCriteria($tenantId, $criteria, max(1, min(100, $limit)), 0)
        );
    }

    public function find(int $tenantId, int $profileId, int $documentId): ?ReadableDocument
    {
        $row = $this->visible($tenantId, $profileId, $documentId);

        return $row === null ? null : $this->present($row, $this->artifacts->findLatestForDocument($documentId, $tenantId));
    }

    /** @param string $plugin the slug the loader gave the plugin, for the activity log */
    public function pdf(int $tenantId, string $plugin, int $profileId, int $documentId): ?string
    {
        $row = $this->visible($tenantId, $profileId, $documentId);
        if ($row === null || ($row['withdrawn_at'] ?? null) !== null) {
            return null;
        }
        $artifact = $this->artifacts->findLatestForDocument($documentId, $tenantId);
        if ($artifact === null) {
            return null;
        }
        // Asked of the record, before a byte of the file is in memory.
        if ((int) $artifact['byte_size'] > DocumentFiles::MAX_BYTES) {
            throw new DocumentTooLarge((int) $artifact['byte_size']);
        }
        $bytes = $this->store->get((string) $artifact['storage_key']);
        // Which document, for whom, by which plugin: never its title or what is in it.
        $this->audit?->record('documents.document.read_by_plugin', [
            'tenant_id' => $tenantId,
            'actor_user_id' => $profileId,
            'target_type' => 'document',
            'target_id' => $documentId,
            'metadata' => ['plugin' => $plugin, 'number' => (string) ($row['number'] ?? '')],
        ]);

        return $bytes;
    }

    /** @return array<string, mixed>|null */
    private function visible(int $tenantId, int $profileId, int $documentId): ?array
    {
        $may = $this->permissions($tenantId, $profileId);
        if ($may === null) {
            return null;
        }
        $row = $this->documents->findById($documentId, $tenantId);

        return $row !== null && $this->visibility->canView($row, $profileId, $may) ? $row : null;
    }

    /** @return (callable(string, int|null=): bool)|null null when they may not read documents here at all */
    private function permissions(int $tenantId, int $profileId): ?callable
    {
        if (!$this->roles->isWorkingHere($profileId, $tenantId)) {
            return null;
        }
        $may = ScopedPermissionSet::forProfile($this->roles, $profileId, $tenantId);

        return $may(CorePermissions::DOCUMENTS_READ) ? $may : null;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $artifact
     */
    private function present(array $row, ?array $artifact): ReadableDocument
    {
        return new ReadableDocument(
            (int) $row['id'],
            (string) $row['title'],
            (string) ($row['number'] ?? ''),
            new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
            ($row['withdrawn_at'] ?? null) !== null,
            (string) ($artifact['checksum_sha256'] ?? ''),
            (int) ($artifact['byte_size'] ?? 0),
        );
    }
}
