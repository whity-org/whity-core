<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use PDO;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\JobInterface;
use Whity\Storage\StorageDriverInterface;
use Whity\Storage\StorageKey;
use Whity\Storage\StreamingStorage;

/**
 * Makes one copy of a workspace (WHIT-1367). Queued by
 * {@see \Whity\Api\WorkspaceExportsApiHandler}; runs in the workspace it is of.
 *
 * It never throws: a copy that can't be made is marked failed and the owner is
 * told, so the queue doesn't make a large one again and again. A copy that
 * takes longer than the queue's lease is handed to a second worker, which finds
 * it taken ({@see WorkspaceExports::start()}) and does nothing.
 */
final class WorkspaceExportJob implements JobInterface
{
    public const NAME = 'core.workspace.export';

    /** Seconds between two signs of life. */
    private const HEARTBEAT = 30;

    /**
     * @param \Closure(): StorageDriverInterface    $storage
     * @param \Closure(int): iterable<ExportPlugin> $plugins
     * @param \Closure(int): string                 $language
     */
    public function __construct(
        private readonly PDO $db,
        private readonly \Closure $storage,
        private readonly \Closure $plugins,
        private readonly \Closure $language,
        private readonly ?WorkspaceExportNotifier $notifier = null,
        private readonly ?string $temporary = null,
    ) {
    }

    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $id = (int) ($payload['export_id'] ?? 0);
        $exports = new WorkspaceExports($this->db);
        if ($tenantId <= 0 || !$exports->start($tenantId, $id)) {
            return ['skipped' => true];
        }

        $package = null;
        $key = null;
        $storage = null;
        try {
            $storage = ($this->storage)();
            $beat = time();
            $exporter = new WorkspaceExporter($this->db, $storage, static function () use ($exports, $tenantId, $id, &$beat): void {
                if (time() - $beat >= self::HEARTBEAT) {
                    $beat = time();
                    $exports->alive($tenantId, $id);
                }
            });
            ExportPackage::clearLeftBehind($this->temporary);
            $package = new ExportPackage($this->temporary);
            if ($package->freeSpace() < $exporter->spaceNeeded($tenantId)) {
                return $this->failed($exports, $tenantId, $id, WorkspaceExports::FAILURE_NO_SPACE);
            }
            $result = $exporter->write($tenantId, $package, ($this->plugins)($tenantId), ($this->language)($tenantId));
            $exports->alive($tenantId, $id);
            $zip = $package->pack();
            $exports->alive($tenantId, $id);

            // The name can't be guessed, though the file is only ever served to an owner.
            $key = StorageKey::build($tenantId, 'exports', bin2hex(random_bytes(16)) . '.zip');
            if (!$exports->storingAt($tenantId, $id, $key)) {
                return ['given_up' => true];
            }
            $this->store($storage, $key, $zip);
            if (!$exports->finish($tenantId, $id, $key, (int) filesize($zip), $result)) {
                $storage->delete($key);

                return ['given_up' => true];
            }
            $this->notifier?->ready($tenantId, $id, $result->isComplete());

            return ['records' => $result->records, 'files' => $result->files, 'complete' => $result->isComplete()];
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-export] workspace ' . $tenantId, $e);
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->remove($storage, $key);

            return $this->failed($exports, $tenantId, $id, WorkspaceExports::FAILURE_ERROR);
        } finally {
            $package?->discard();
        }
    }

    /** @return array<string, mixed> */
    private function failed(WorkspaceExports $exports, int $tenantId, int $id, string $failure): array
    {
        if ($exports->fail($tenantId, $id, $failure)) {
            $this->notifier?->failed($tenantId, $id);
        }

        return ['failed' => $failure];
    }

    private function store(StorageDriverInterface $storage, string $key, string $file): void
    {
        if (!$storage instanceof StreamingStorage) {
            throw new \RuntimeException('This storage cannot hold a file larger than memory');
        }
        $stream = fopen($file, 'rb');
        if ($stream === false) {
            throw new \RuntimeException('The export could not be read back');
        }
        try {
            $storage->putStream($key, $stream, ['ContentType' => 'application/zip']);
        } finally {
            fclose($stream);
        }
    }

    private function remove(?StorageDriverInterface $storage, ?string $key): void
    {
        if ($storage === null || $key === null) {
            return;
        }
        try {
            $storage->delete($key);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[workspace-export] could not remove ' . $key, $e);
        }
    }
}
