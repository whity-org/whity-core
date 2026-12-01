<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * One open stage of a pipeline (SDK 1.179, WHIT-1451, register CR.7).
 *
 * `probability` is the chance, as a whole percentage, that a deal in this
 * stage is won. `staleAfterDays` is how long a deal may sit here without
 * activity before it is "going quiet"; null for never. Won and lost are a
 * deal's status, never a stage.
 */
final class Stage
{
    /** @param array<string, string> $names every language, `{en, ar}` */
    public function __construct(
        public readonly int $id,
        public readonly int $pipelineId,
        public readonly string $name,
        public readonly array $names,
        public readonly int $position,
        public readonly int $probability,
        public readonly ?int $staleAfterDays,
        public readonly bool $archived,
    ) {
    }

    /** @param array<string, mixed> $data the API's `CrmStage` */
    public static function fromArray(array $data): self
    {
        return new self(
            id: is_int($data['id'] ?? null) ? $data['id'] : 0,
            pipelineId: is_int($data['pipeline_id'] ?? null) ? $data['pipeline_id'] : 0,
            name: is_string($data['name'] ?? null) ? $data['name'] : '',
            names: Pipeline::names($data['names'] ?? null),
            position: is_int($data['position'] ?? null) ? $data['position'] : 0,
            probability: is_int($data['probability'] ?? null) ? $data['probability'] : 0,
            staleAfterDays: is_int($data['stale_after_days'] ?? null) ? $data['stale_after_days'] : null,
            archived: ($data['archived_at'] ?? null) !== null,
        );
    }
}
