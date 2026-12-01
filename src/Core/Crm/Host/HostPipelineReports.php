<?php

declare(strict_types=1);

namespace Whity\Core\Crm\Host;

use Whity\Core\Crm\PipelineReports as CoreReports;
use Whity\Sdk\Crm\PipelineReports;

/**
 * The pipeline's figures for plugins (SDK 1.182, WHIT-1459), in the
 * workspace the call runs in. Reads only.
 */
final class HostPipelineReports implements PipelineReports
{
    public function __construct(
        private readonly CoreReports $reports,
        private readonly HostCrmGuard $guard,
    ) {
    }

    public function byStage(?int $pipelineId = null, ?int $ownerProfileId = null): array
    {
        return $this->build('by_stage', 'this_month', ['pipeline_id' => $pipelineId, 'owner_profile_id' => $ownerProfileId]);
    }

    public function forecast(?int $pipelineId = null, ?int $ownerProfileId = null): array
    {
        return $this->build('forecast', 'this_month', ['pipeline_id' => $pipelineId, 'owner_profile_id' => $ownerProfileId]);
    }

    public function winRate(string $period = 'this_month', string $by = 'owner', ?int $ownerProfileId = null): array
    {
        return $this->build('win_rate', $period, ['by' => $by, 'owner_profile_id' => $ownerProfileId]);
    }

    /**
     * @param array{owner_profile_id?: ?int, pipeline_id?: ?int, by?: ?string} $filters
     * @return array<string, mixed>
     */
    private function build(string $key, string $period, array $filters): array
    {
        $tenantId = $this->guard->workspace();

        return HostCrmGuard::run(function () use ($tenantId, $key, $period, $filters): array {
            [$from, $to, $previousFrom] = $this->reports->period($tenantId, $period);

            return $this->reports->build($tenantId, $key, $from, $to, $previousFrom, $filters);
        });
    }
}
