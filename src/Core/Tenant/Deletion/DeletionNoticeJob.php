<?php

declare(strict_types=1);

namespace Whity\Core\Tenant\Deletion;

use PDO;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Sdk\JobInterface;

/**
 * Tells the people of a workspace that it is closing, or open again
 * (WHIT-1368). In the background: there can be hundreds of them. Queued under
 * the installation, because a closing workspace's own jobs wait.
 */
final class DeletionNoticeJob implements JobInterface
{
    public const NAME = 'core.workspace.deletion_notice';

    public const SCHEDULED = 'scheduled';
    public const KEPT = 'kept';

    public function __construct(private readonly PDO $db, private readonly DeletionNotifier $notifier)
    {
    }

    public function handle(array $payload): array
    {
        $tenantId = (int) ($payload['workspace'] ?? 0);
        $what = $payload['what'] ?? null;
        $by = is_int($payload['by'] ?? null) ? $payload['by'] : null;
        $state = $tenantId > 0 ? (new WorkspaceLifecycle($this->db))->stateOf($tenantId)['state'] : null;
        // Changed again since: that has its own notice.
        if ($what === self::SCHEDULED && $state === WorkspaceLifecycle::CLOSING) {
            $this->notifier->scheduled($tenantId, $by);
        } elseif ($what === self::KEPT && $state === WorkspaceLifecycle::ACTIVE) {
            $this->notifier->kept($tenantId, $by);
        } else {
            return ['skipped' => true];
        }

        return ['told' => $what];
    }
}
