<?php

declare(strict_types=1);

namespace Whity\Core\Plugin;

use Whity\Core\Document\PersonDocuments;
use Whity\Sdk\Documents\DocumentFiles;
use Whity\Sdk\Documents\ReadableDocument;
use Whity\Sdk\Http\Request;

/** {@see PersonDocuments} pinned to the workspace the call runs in (SDK 1.284). */
final class HostDocumentFiles implements DocumentFiles
{
    use PinnedWorkspace;

    private const SERVICE = 'Reading documents';

    /**
     * @param string $name the name the plugin was loaded under
     * @param \Closure(): ?int $workspace
     */
    public function __construct(private readonly PersonDocuments $documents, private readonly string $plugin, private readonly string $name, \Closure $workspace)
    {
        $this->workspace = $workspace;
    }

    public function has(int $profileId): bool
    {
        return $this->documents->has($this->workspace(), $this->plugin, $profileId);
    }

    public function switchOn(Request $request): void
    {
        $this->documents->switchOn($this->workspace(), $this->plugin, $request);
    }

    public function switchOff(int $profileId): void
    {
        $this->documents->switchOff($this->workspace(), $this->plugin, $profileId);
    }

    public function list(int $profileId, string $search = '', int $limit = 50): array
    {
        return $this->documents->list($this->workspace(), $this->plugin, $profileId, $search, $limit);
    }

    public function find(int $profileId, int $documentId): ?ReadableDocument
    {
        return $this->documents->find($this->workspace(), $this->plugin, $profileId, $documentId);
    }

    public function pdf(int $profileId, int $documentId): ?string
    {
        return $this->documents->pdf($this->workspace(), $this->plugin, $this->name, $profileId, $documentId);
    }
}
