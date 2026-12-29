<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Export;

use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\JobInterface;
use Whity\Storage\StorageDriverInterface;

/**
 * Removes copies of workspaces after their week, and gives up on those whose
 * worker is gone (WHIT-1367). Queued every hour by `schedule:run`.
 */
final class WorkspaceExportsSweepJob implements JobInterface
{
    public const NAME = 'core.workspace.exports-sweep';

    /** @param \Closure(): StorageDriverInterface $storage */
    public function __construct(
        private readonly WorkspaceExports $exports,
        private readonly \Closure $storage,
        private readonly ?WorkspaceExportNotifier $notifier = null,
    ) {
    }

    public function handle(array $payload): array
    {
        $removed = 0;
        foreach ($this->exports->past() as $export) {
            try {
                ($this->storage)()->delete($export['storage_key']);
            } catch (\Throwable $e) {
                // Still there, so the row stays as it is and the next hour tries again.
                ScrubbedErrorLog::failure('[workspace-export] could not remove export ' . $export['id'], $e);
                continue;
            }
            $this->exports->expire($export['tenant_id'], $export['id']);
            $removed++;
        }
        $silent = $this->exports->giveUpOnSilent();
        foreach ($silent as $export) {
            $this->notifier?->failed($export['tenant_id'], $export['id']);
        }
        // After giving up, so what a stopped worker had stored goes in the same hour.
        foreach ($this->exports->leftBehind() as $export) {
            try {
                ($this->storage)()->delete($export['storage_key']);
            } catch (\Throwable $e) {
                ScrubbedErrorLog::failure('[workspace-export] could not remove export ' . $export['id'], $e);
                continue;
            }
            $this->exports->cleared($export['tenant_id'], $export['id']);
        }

        return ['removed' => $removed, 'given_up' => count($silent)];
    }
}
