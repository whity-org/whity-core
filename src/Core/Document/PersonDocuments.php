<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use DateTimeImmutable;
use DateTimeZone;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\Actor;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Document\Organizer\DocumentCriteria;
use Whity\Core\Plugin\SignedInPerson;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\RBAC\ScopedPermissionSet;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\DocumentsRefused;
use Whity\Sdk\Documents\DocumentTooLarge;
use Whity\Sdk\Documents\ReadableDocument;
use Whity\Sdk\Http\Request;

/**
 * The work behind {@see \Whity\Sdk\Documents\DocumentFiles} (SDK 1.284), with
 * the workspace as an argument, which only the host passes.
 *
 * The plugin names the person, so naming an administrator would open every
 * document. That person must therefore have let this plugin read for them
 * ({@see DocumentReaders}). Then it asks what the web routes ask:
 * `documents:read` first, as the router does, and {@see DocumentVisibilityPolicy}
 * for the row or the list. The web has already made sure that the person may be
 * here; a job hasn't, so this asks that too. All of it at every call: somebody
 * who switched it off, or was suspended, removed or switched off since the job
 * was queued, gets nothing.
 */
final class PersonDocuments
{
    /** @param (\Closure(string): string)|null $displayName what people call a plugin, by the name it was loaded under */
    public function __construct(
        private readonly DocumentRepository $documents,
        private readonly DocumentArtifactRepository $artifacts,
        private readonly DocumentArtifactStore $store,
        private readonly DocumentVisibilityPolicy $visibility,
        private readonly RoleChecker $roles,
        private readonly DocumentReaders $readers,
        private readonly ?AuditLoggerInterface $audit = null,
        private readonly ?\Closure $displayName = null,
    ) {
    }

    public function has(int $tenantId, string $plugin, int $profileId): bool
    {
        return $this->permissions($tenantId, $plugin, $profileId) !== null;
    }

    /** The person signed in to this request lets the plugin read for them ({@see SignedInPerson}). */
    public function switchOn(int $tenantId, string $plugin, Request $request): void
    {
        $profileId = SignedInPerson::of($request);
        if ($profileId === null || $this->own($tenantId, $profileId) === null) {
            throw new DocumentsRefused('Only the person themself can let a plugin read their documents, signed in to this workspace.');
        }
        $this->readers->switchOn($tenantId, $profileId, $plugin);
    }

    /** Works for somebody who has left too. */
    public function switchOff(int $tenantId, string $plugin, int $profileId): void
    {
        $this->readers->switchOff($tenantId, $profileId, $plugin);
    }

    /** @return list<ReadableDocument> */
    public function list(int $tenantId, string $plugin, int $profileId, string $search, int $limit): array
    {
        $may = $this->permissions($tenantId, $plugin, $profileId);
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

    public function find(int $tenantId, string $plugin, int $profileId, int $documentId): ?ReadableDocument
    {
        $row = $this->visible($tenantId, $plugin, $profileId, $documentId);

        return $row === null ? null : $this->present($row, $this->artifacts->findLatestForDocument($documentId, $tenantId));
    }

    /** @param string $name the name the plugin was loaded under, for the activity log */
    public function pdf(int $tenantId, string $plugin, string $name, int $profileId, int $documentId): ?string
    {
        $row = $this->visible($tenantId, $plugin, $profileId, $documentId);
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
        // The plugin did it, for this person: it must not look as if they opened the
        // document. Never its title or what is in it.
        $this->audit?->record('documents.document.read_by_plugin', [
            'tenant_id' => $tenantId,
            'actor' => Actor::pluginFor($plugin, $this->displayName !== null ? ($this->displayName)($name) : $name, $profileId),
            'target_type' => 'document',
            'target_id' => $documentId,
            'metadata' => ['number' => (string) ($row['number'] ?? '')],
        ]);

        return $bytes;
    }

    /** @return array<string, mixed>|null */
    private function visible(int $tenantId, string $plugin, int $profileId, int $documentId): ?array
    {
        $may = $this->permissions($tenantId, $plugin, $profileId);
        if ($may === null) {
            return null;
        }
        $row = $this->documents->findById($documentId, $tenantId);

        return $row !== null && $this->visibility->canView($row, $profileId, $may) ? $row : null;
    }

    /** @return (callable(string, int|null=): bool)|null null when the plugin may not read for them */
    private function permissions(int $tenantId, string $plugin, int $profileId): ?callable
    {
        return $this->readers->on($tenantId, $profileId, $plugin) ? $this->own($tenantId, $profileId) : null;
    }

    /** @return (callable(string, int|null=): bool)|null null when they may not read documents here at all */
    private function own(int $tenantId, int $profileId): ?callable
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
