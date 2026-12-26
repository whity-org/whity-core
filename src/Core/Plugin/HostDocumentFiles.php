<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\Document\PersonDocuments;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\ReadableDocument;

/** {@see PersonDocuments} pinned to the workspace the call runs in (SDK 1.285). */
final class HostDocumentFiles implements DocumentFiles
{
    use PinnedWorkspace;

    private const SERVICE = 'Reading documents';

    /** @param \Closure(): ?int $workspace */
    public function __construct(private readonly PersonDocuments $documents, private readonly string $plugin, \Closure $workspace)
    {
        $this->workspace = $workspace;
    }

    public function list(int $profileId, string $search = '', int $limit = 50): array
    {
        return $this->documents->list($this->workspace(), $profileId, $search, $limit);
    }

    public function find(int $profileId, int $documentId): ?ReadableDocument
    {
        return $this->documents->find($this->workspace(), $profileId, $documentId);
    }

    public function pdf(int $profileId, int $documentId): ?string
    {
        return $this->documents->pdf($this->workspace(), $this->plugin, $profileId, $documentId);
    }
}
