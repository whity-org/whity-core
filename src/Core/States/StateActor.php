<?php

declare(strict_types=1);

namespace Whity\Core\States;

use Whity\Sdk\States\StateChange;

/**
 * Who takes a step (WHIT-1520): a person on the team, the customer the record
 * belongs to, or the system (a job, a payment). An agent never takes one
 * itself: a person accepts its proposal, and the step is theirs with the
 * agent named.
 */
final class StateActor
{
    private function __construct(
        public readonly string $by,
        public readonly ?int $profileId,
        public readonly ?int $agentId = null,
    ) {
    }

    public static function person(int $profileId, ?int $agentId = null): self
    {
        return new self(StateChange::PERSON, $profileId, $agentId);
    }

    /** The caller has checked that the record is this customer's. A guest has no profile. */
    public static function customer(?int $profileId): self
    {
        return new self(StateChange::CUSTOMER, $profileId);
    }

    public static function system(): self
    {
        return new self(StateChange::SYSTEM, null);
    }
}
