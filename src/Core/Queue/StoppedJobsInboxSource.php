<?php

declare(strict_types=1);

namespace Whity\Core\Queue;

use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Settings\SettingsService;
use Whity\Sdk\Inbox\InboxItem;
use Whity\Sdk\Inbox\InboxSource;

/**
 * Jobs that were cut off or failed on every try, in the Waiting for me of the operator (WHIT-2033).
 * One line for each workspace and kind of job: the same one again adds to it.
 */
final class StoppedJobsInboxSource implements InboxSource
{
    public const KEY = 'stopped_jobs';

    /** @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace */
    public function __construct(private readonly StoppedJobs $stopped, private readonly \Closure $hasPermission)
    {
    }

    public function label(): string
    {
        return 'Stopped jobs';
    }

    public function list(int $tenantId, int $profileId, bool $openOnly, int $limit, int $offset): array
    {
        return array_slice($this->items($tenantId, $profileId), $offset, $limit);
    }

    public function count(int $tenantId, int $profileId, bool $openOnly): int
    {
        return count($this->items($tenantId, $profileId));
    }

    /** @return list<InboxItem> */
    private function items(int $tenantId, int $profileId): array
    {
        if ($tenantId !== SettingsService::SYSTEM_TENANT_ID || !($this->hasPermission)($profileId, CorePermissions::SETTINGS_MANAGE, $tenantId)) {
            return [];
        }

        return array_map(static function (array $job): InboxItem {
            $label = StoppedJobWords::of($job['name'])['label'];

            return new InboxItem(
                id: (string) $job['id'],
                title: ($job['failed'] ? 'Failed each time: ' : 'Stopped before it finished: ') . $label['en'],
                subtitle: $job['workspace'],
                timestamp: $job['stopped_at'],
                status: 'waiting',
                resourceType: 'job',
                resourceId: (string) $job['id'],
                meta: ['text' => $job['failed'] ? 'job_failed' : 'job_stopped', 'names' => $label, 'workspace' => $job['workspace'], 'times' => $job['times'], 'url' => '/admin/stats'],
            );
        }, $this->stopped->list());
    }
}
