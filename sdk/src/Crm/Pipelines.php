<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * The workspace's pipelines and lost reasons, for a plugin (SDK 1.179,
 * WHIT-1451, design section 42 §11.1).
 *
 * A host service, resolved from the container:
 *
 *     $pipelines = \Whity\app(\Whity\Sdk\Crm\Pipelines::class);
 *     $sales = $pipelines?->defaultPipeline();
 *
 * THE WORKSPACE is the one the call runs in (a route, an MCP tool, a job),
 * never an argument. A call with none throws {@see CrmRejected} with reason
 * `no_workspace`. Reads are not permission-checked: show a person only what
 * `deals:read` allows.
 *
 * Absent (null from the container) on a host older than 1.179.
 */
interface Pipelines
{
    /**
     * Every pipeline with its open stages, in order; archived ones too when asked.
     *
     * @return list<Pipeline>
     * @throws CrmRejected
     */
    public function list(bool $includeArchived = false): array;

    /** @throws CrmRejected `not_found` */
    public function get(int $pipelineId): Pipeline;

    /** The pipeline new deals go into when none is named. @throws CrmRejected */
    public function defaultPipeline(): Pipeline;

    /**
     * The reasons deals are lost, in order.
     *
     * @return list<array{id: int, name: string, names: array<string, string>}>
     * @throws CrmRejected
     */
    public function lostReasons(): array;
}
