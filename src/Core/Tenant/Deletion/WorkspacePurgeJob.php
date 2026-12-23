<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use Whity\Sdk\JobInterface;

/**
 * Deletes workspaces whose 14 days are over (WHIT-1368). Queued every hour by
 * `schedule:run`: an hour is the pause between the last two looks, and a large
 * workspace is deleted over several runs so the worker's other jobs get a turn.
 */
final class WorkspacePurgeJob implements JobInterface
{
    public const NAME = 'core.workspace.purge';

    /** Seconds for one run, well under the queue's lease. */
    private const SECONDS = 120;

    /** @param \Closure(): WorkspacePurge $purge */
    public function __construct(private readonly \Closure $purge)
    {
    }

    public function handle(array $payload): array
    {
        $purge = ($this->purge)();
        $purge->lookAhead();
        $until = time() + self::SECONDS;
        $states = [];
        foreach ($purge->due() as $tenantId) {
            if (($left = $until - time()) <= 0) {
                break;
            }
            try {
                $states[$tenantId] = $purge->run($tenantId, $left)->state;
            } catch (PurgeRefused) {
                // Kept since we asked, which is what the owner wants.
                $states[$tenantId] = 'kept';
            }
        }

        return ['reminded' => $purge->remind(), 'workspaces' => $states, 'handles_freed' => $purge->forgetOldHandles()];
    }
}
