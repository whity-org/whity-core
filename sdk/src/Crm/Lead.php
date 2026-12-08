<?php

declare(strict_types=1);

namespace Whity\Sdk\Crm;

/**
 * One lead (SDK 1.181, WHIT-1457, register CR.3-CR.5): interest that is not a
 * customer yet. `status` is `new`, `contacted`, `converted` or
 * `disqualified`; once converted, `contactId` and `dealId` say what it
 * became. `estimatedValueMinor` is in `currency`'s smallest unit. Times are
 * UTC, `YYYY-MM-DD HH:MM:SS`.
 */
final class Lead
{
    /**
     * @param list<array{type: string, id: int, name: string, match: string}> $duplicates contacts and open leads with the same email or mobile
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly string $companyName,
        public readonly string $email,
        public readonly string $mobile,
        public readonly string $interest,
        public readonly int $estimatedValueMinor,
        public readonly string $currency,
        public readonly string $source,
        public readonly ?string $sourceRef,
        public readonly string $status,
        public readonly ?int $ownerProfileId,
        public readonly string $disqualifyReason,
        public readonly ?int $contactId,
        public readonly ?int $dealId,
        public readonly ?string $externalRef,
        public readonly string $createdAt,
        public readonly array $duplicates = [],
    ) {
    }

    /** @param array<string, mixed> $data the API's `CrmLead` */
    public static function fromArray(array $data): self
    {
        $int = static fn (string $key): ?int => is_int($data[$key] ?? null) ? $data[$key] : null;
        $text = static fn (string $key): ?string => is_string($data[$key] ?? null) ? $data[$key] : null;
        $duplicates = [];
        foreach (is_array($data['duplicates'] ?? null) ? $data['duplicates'] : [] as $d) {
            if (is_array($d) && is_int($d['id'] ?? null)) {
                $duplicates[] = ['type' => (string) ($d['type'] ?? ''), 'id' => $d['id'], 'name' => (string) ($d['name'] ?? ''), 'match' => (string) ($d['match'] ?? '')];
            }
        }

        return new self(
            id: $int('id') ?? 0,
            name: $text('name') ?? '',
            companyName: $text('company_name') ?? '',
            email: $text('email') ?? '',
            mobile: $text('mobile') ?? '',
            interest: $text('interest') ?? '',
            estimatedValueMinor: $int('estimated_value_minor') ?? 0,
            currency: $text('currency') ?? '',
            source: $text('source') ?? 'manual',
            sourceRef: $text('source_ref'),
            status: $text('status') ?? 'new',
            ownerProfileId: $int('owner_profile_id'),
            disqualifyReason: $text('disqualify_reason') ?? '',
            contactId: $int('contact_id'),
            dealId: $int('deal_id'),
            externalRef: $text('external_ref'),
            createdAt: $text('created_at') ?? '',
            duplicates: $duplicates,
        );
    }
}
