<?php

declare(strict_types=1);

namespace Whity\Sdk\States;

/**
 * One line of a record's history (SDK 1.195, WHIT-1520): append-only, never
 * changed after it is written.
 */
final class StateChange
{
    public const PERSON = 'person';
    public const CUSTOMER = 'customer';
    public const SYSTEM = 'system';

    /**
     * @param string $by {@see self::PERSON}, {@see self::CUSTOMER} or {@see self::SYSTEM}
     * @param int|null $profileId who did it; null for the system, or a guest
     * @param int|null $agentId the agent that proposed it, when a person accepted a proposal
     * @param string $at UTC, `Y-m-d H:i:s`
     */
    public function __construct(
        public readonly int $id,
        public readonly string $subject,
        public readonly int $recordId,
        public readonly string $from,
        public readonly string $to,
        public readonly string $by,
        public readonly ?int $profileId,
        public readonly ?int $agentId,
        public readonly string $reason,
        public readonly string $at,
    ) {
    }
}
