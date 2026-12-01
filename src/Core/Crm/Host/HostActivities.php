<?php

declare(strict_types=1);

namespace Whity\Core\Crm\Host;

use Whity\Core\Crm\Activities as CoreActivities;
use Whity\Core\Crm\DealViewer;
use Whity\Sdk\Crm\Activities;
use Whity\Sdk\Crm\Activity;

/**
 * Activities for plugins (SDK 1.180, WHIT-1455), in the workspace the call
 * runs in. Reads see every deal's; writes act as a person through
 * {@see HostCrmGuard::writer()}, exactly as the routes do.
 */
final class HostActivities implements Activities
{
    public function __construct(
        private readonly CoreActivities $activities,
        private readonly HostCrmGuard $guard,
    ) {
    }

    public function log(int $actingProfileId, array $data): Activity
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Activity::fromArray(HostCrmGuard::run(fn (): array => $this->activities->log($tenantId, $viewer, $actingProfileId, $data)));
    }

    public function complete(int $actingProfileId, int $activityId, string $outcome = ''): Activity
    {
        $tenantId = $this->guard->workspace();
        $viewer = $this->guard->writer($tenantId, $actingProfileId);

        return Activity::fromArray(HostCrmGuard::run(fn (): array => $this->activities->complete($tenantId, $viewer, $activityId, ['outcome' => $outcome], $actingProfileId)));
    }

    public function get(int $activityId): Activity
    {
        $tenantId = $this->guard->workspace();

        return Activity::fromArray(HostCrmGuard::run(fn (): array => $this->activities->get($tenantId, $activityId)));
    }

    public function forDeal(int $dealId): array
    {
        $tenantId = $this->guard->workspace();
        $timeline = HostCrmGuard::run(fn (): array => $this->activities->timeline(
            $tenantId,
            DealViewer::everyone(),
            'deal',
            $dealId,
            static fn (string $permission): bool => false,
        ));
        $done = array_values(array_filter(array_map(static fn (array $i): ?array => $i['activity'] ?? null, $timeline['items'])));

        return array_map(static fn (array $a): Activity => Activity::fromArray($a), array_merge($timeline['next'], $done));
    }
}
