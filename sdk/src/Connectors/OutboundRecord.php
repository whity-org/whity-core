<?php

declare(strict_types=1);

namespace Whity\Sdk\Connectors;

/** One Whity record for {@see Connector::push()} (SDK 1.214). */
final class OutboundRecord
{
    /**
     * @param string|null          $externalId the other side's id when it is linked; null to make it there
     * @param array<string, mixed> $fields     already turned into the other side's fields by the job's mapper
     */
    public function __construct(
        public readonly int $whityId,
        public readonly ?string $externalId,
        public readonly array $fields,
    ) {
    }
}
