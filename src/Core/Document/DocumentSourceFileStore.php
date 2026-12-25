<?php

declare(strict_types=1);

namespace Whity\Core\Document;

use PDO;
use Whity\Core\Form\FormUploadPolicy;
use Whity\Storage\StorageDriverInterface;
use Whity\Core\Storage\StoredFiles;
use Whity\Storage\StorageException;
use Whity\Storage\StorageKey;

/**
 * Images and files placed in an editor document (editor M3, E.13; migration
 * 161): writes the bytes to the tenant's storage and keeps the row that is the
 * only way back to them.
 *
 * It follows {@see \Whity\Core\Form\FormUploadStore}'s rules on purpose rather
 * than inventing a second storage story: keys come from {@see StorageKey::build()},
 * the file name is fresh randomness so no part of the address comes from the
 * client, an existing key is a loud refusal rather than an overwrite, the
 * content type is the SNIFFED one and is set at write time, and the row is
 * written after the bytes (an unreferenced object costs storage; a row with no
 * object is an image that silently never loads).
 *
 * What may be stored is {@see FormUploadPolicy}'s list (PDF, PNG, JPEG, sniffed
 * from the leading bytes, 10 MiB): one policy for every upload a person makes.
 * SVG is deliberately not on it, because an SVG served from our origin is a
 * script.
 */
final class DocumentSourceFileStore
{
    public const STORAGE_SEGMENT = 'document-sources';
    public function __construct(
        private readonly StorageDriverInterface $storage,
        private readonly PDO $db,
    ) {
    }

    /**
     * Store one upload into a document and return its row.
     *
     * @param string $contentType The SNIFFED type from FormUploadPolicy::assertAcceptable().
     * @return array{id: int, content_type: string, byte_size: int, checksum_sha256: string, filename: ?string}
     * @throws StorageException When the address is taken or the write fails; no row is written.
     */
    public function put(int $tenantId, int $sourceId, string $bytes, string $contentType, ?string $clientFilename, ?int $uploaderProfileId): array
    {
        // The one file store (WHIT-1159).
        $stored = StoredFiles::store($this->storage, $tenantId, self::STORAGE_SEGMENT, (string) $sourceId, $bytes, $contentType, FormUploadPolicy::extensionFor($contentType));
        $filename = StoredFiles::safeFilename($clientFilename);
        $checksum = $stored['checksum_sha256'];
        $storedFileId = StoredFiles::remember($this->db, $tenantId, StoredFiles::DOCUMENT_SOURCE, $stored, $filename, $uploaderProfileId);
        $stmt = $this->db->prepare(
            'INSERT INTO document_source_files
                 (tenant_id, source_id, uploaded_by_profile_id, stored_file_id, created_at)
             VALUES (:tenant_id, :source_id, :uploaded_by, :stored_file_id, CURRENT_TIMESTAMP)'
        );
        $stmt->execute([
            ':tenant_id' => $tenantId,
            ':source_id' => $sourceId,
            ':uploaded_by' => $uploaderProfileId,
            ':stored_file_id' => $storedFileId,
        ]);

        return [
            'id' => (int) $this->db->lastInsertId(),
            'content_type' => $contentType,
            'byte_size' => strlen($bytes),
            'checksum_sha256' => $checksum,
            'filename' => $filename,
        ];
    }

    /**
     * Delete a document. Other content that shows its files keeps them, and
     * the rest go within 30 days ({@see StoredFiles::deleteWith()}).
     *
     * @param \Closure(): bool $delete deletes the document, and says whether it went
     * @param callable(int): bool $couldOpen whether this person can open the document
     */
    public function deleteWith(int $tenantId, int $sourceId, \Closure $delete, callable $couldOpen): bool
    {
        return StoredFiles::deleteWith($this->db, $tenantId, StoredFiles::DOCUMENT_SOURCE, $sourceId, function () use ($tenantId, $sourceId, $delete, $couldOpen): bool {
            $this->contents()->release($tenantId, $sourceId, $couldOpen);

            return $delete();
        });
    }

    /** The files that content names, for content taken over from another document. */
    public function contents(): DocumentContentFiles
    {
        return new DocumentContentFiles($this->db);
    }

    /**
     * One file of one document of one tenant. A file id alone is never a
     * capability: it is bound to the document the caller was already allowed
     * to see.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $fileId, int $sourceId, int $tenantId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT s.id, f.storage_key, f.content_type, f.byte_size, f.checksum_sha256, f.filename
               FROM document_source_files s
               JOIN stored_files f ON f.id = s.stored_file_id AND f.tenant_id = s.tenant_id
              WHERE s.id = :id AND s.source_id = :source_id AND s.tenant_id = :tenant_id'
        );
        $stmt->execute([':id' => $fileId, ':source_id' => $sourceId, ':tenant_id' => $tenantId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * A file of a saved block this person may see: shared with the workspace,
     * or their own. Null for `$savedBlockId` finds it in any such block.
     *
     * @return array<string, mixed>|null
     */
    public function findInSavedBlock(int $fileId, ?int $savedBlockId, int $tenantId, int $callerId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT s.id, s.saved_block_id, f.storage_key, f.content_type, f.byte_size, f.checksum_sha256, f.filename
               FROM document_source_files s
               JOIN stored_files f ON f.id = s.stored_file_id AND f.tenant_id = s.tenant_id
               JOIN saved_blocks b ON b.id = s.saved_block_id AND b.tenant_id = s.tenant_id
              WHERE s.id = :id AND s.tenant_id = :tenant_id AND (b.sharing = 'workspace' OR b.owner_profile_id = :caller)"
        );
        $stmt->execute([':id' => $fileId, ':tenant_id' => $tenantId, ':caller' => $callerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && ($savedBlockId === null || (int) $row['saved_block_id'] === $savedBlockId) ? $row : null;
    }

    /**
     * @throws StorageException When the object is missing or unreadable.
     */
    public function bytes(string $storageKey): string
    {
        return $this->storage->get($storageKey);
    }
}
