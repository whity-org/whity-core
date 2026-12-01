<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * One deal in the sales pipeline (SDK 1.179, WHIT-1451, register CR.9).
 *
 * `valueMinor` is in the smallest unit of `currency` (cents, fils), as every
 * amount in Whity. `probability` is the deal's own chance or, when it has
 * none, its stage's, as a whole percentage; `weightedMinor` is value times
 * chance. `status` is `open`, `won` or `lost`.
 */
final class Deal
{
    public function __construct(
        public readonly int $id,
        public readonly string $number,
        public readonly string $title,
        public readonly int $pipelineId,
        public readonly int $stageId,
        public readonly string $status,
        public readonly int $valueMinor,
        public readonly string $currency,
        public readonly int $probability,
        public readonly int $weightedMinor,
        public readonly ?string $expectedCloseOn,
        public readonly ?int $ownerProfileId,
        public readonly ?int $contactId,
        public readonly ?int $companyId,
        public readonly string $source,
        public readonly ?int $lostReasonId,
        public readonly ?string $closedAt,
        public readonly ?string $externalRef,
        public readonly string $createdAt,
    ) {
    }

    /** @param array<string, mixed> $data the API's `CrmDeal` */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): ?int => is_int($data[$key] ?? null) ? $data[$key] : null;
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;

        return new self(
            id: $int('id') ?? 0,
            number: $text('number') ?? '',
            title: $text('title') ?? '',
            pipelineId: $int('pipeline_id') ?? 0,
            stageId: $int('stage_id') ?? 0,
            status: $text('status') ?? 'open',
            valueMinor: $int('value_minor') ?? 0,
            currency: $text('currency') ?? '',
            probability: $int('probability') ?? 0,
            weightedMinor: $int('weighted_minor') ?? 0,
            expectedCloseOn: $text('expected_close_on'),
            ownerProfileId: $int('owner_profile_id'),
            contactId: $int('contact_id'),
            companyId: $int('company_id'),
            source: $text('source') ?? 'manual',
            lostReasonId: $int('lost_reason_id'),
            closedAt: $text('closed_at'),
            externalRef: $text('external_ref'),
            createdAt: $text('created_at') ?? '',
        );
    }
}
