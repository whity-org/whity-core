<?php

declare(strict_types=1);

namespace Whity\Core\Crm\Host;

use Whity\Core\Crm\Pipelines as CorePipelines;
use Whity\Sdk\Crm\Pipeline;
use Whity\Sdk\Crm\Pipelines;

/** The workspace's pipelines for plugins (SDK 1.179, WHIT-1451), in the workspace the call runs in. */
final class HostPipelines implements Pipelines
{
    public function __construct(
        private readonly CorePipelines $pipelines,
        private readonly HostCrmGuard $guard,
    ) {
    }

    public function list(bool $includeArchived = false): array
    {
        $tenantId = $this->guard->workspace();

        return array_map(static fn (array $row): Pipeline => Pipeline::fromArray($row), $this->pipelines->list($tenantId, $includeArchived));
    }

    public function get(int $pipelineId): Pipeline
    {
        $tenantId = $this->guard->workspace();

        return Pipeline::fromArray(HostCrmGuard::run(fn (): array => $this->pipelines->get($tenantId, $pipelineId)));
    }

    public function defaultPipeline(): Pipeline
    {
        $tenantId = $this->guard->workspace();

        return Pipeline::fromArray(HostCrmGuard::run(fn (): array => $this->pipelines->get($tenantId, $this->pipelines->defaultId($tenantId))));
    }

    public function lostReasons(): array
    {
        $tenantId = $this->guard->workspace();

        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'name' => (string) $r['name'],
            'names' => Pipeline::names($r['names']),
        ], $this->pipelines->lostReasons($tenantId));
    }
}
