<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Auth\RoleChecker;
use Whity\Core\Document\Organizer\DocumentCriteria;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Sdk\Documents\ReadableDocument;

/**
 * The work behind {@see \Whity\Sdk\Documents\DocumentFiles} (SDK 1.285), with
 * the workspace as an argument, which only the host passes.
 *
 * It asks what the web routes ask: `documents:read` first, as the router does,
 * then {@see DocumentVisibilityPolicy} for the row or the list.
 */
final class PersonDocuments
{
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentArtifactRepository $artifacts,
        private readonly DocumentArtifactStore $store,
        private readonly DocumentVisibilityPolicy $visibility,
        private readonly RoleChecker $roles,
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

    public function pdf(int $tenantId, int $profileId, int $documentId): ?string
    {
        if ($this->visible($tenantId, $profileId, $documentId) === null) {
            return null;
        }
        $artifact = $this->artifacts->findLatestForDocument($documentId, $tenantId);

        return $artifact === null ? null : $this->store->get((string) $artifact['storage_key']);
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
