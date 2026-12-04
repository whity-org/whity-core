<?php

declare(strict_types=1);

namespace Whity\Core\States;

use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\States\Machine;
use Whity\Sdk\States\StateChange;
use Whity\Sdk\States\StateMachines as SdkStateMachines;
use Whity\Sdk\States\StateRejected;

/**
 * State machines for plugins (SDK 1.195, WHIT-1520), in the workspace the call
 * runs in. A step is taken as a person who holds its permission, or with no
 * person when it is automatic, exactly as core takes it.
 */
final class HostStateMachines implements SdkStateMachines
{
    /** @var \Closure(): ?int */
    private readonly \Closure $workspace;

    /** @param (\Closure(): ?int)|null $workspace the call's workspace; {@see TenantContext} by default */
    public function __construct(private readonly StateMachines $states, ?\Closure $workspace = null)
    {
        $this->workspace = $workspace ?? static fn (): ?int => TenantContext::getTenantId();
    }

    public function machine(string $subject): Machine
    {
        return $this->states->machine($this->workspace(), $subject);
    }

    public function state(string $subject, int $recordId): string
    {
        return $this->states->state($this->workspace(), $subject, $recordId);
    }

    public function available(string $subject, int $recordId, ?int $actingProfileId = null): array
    {
        return $this->states->available($this->workspace(), $subject, $recordId, self::actor($actingProfileId));
    }

    public function take(string $subject, int $recordId, string $to, ?int $actingProfileId = null, string $reason = ''): StateChange
    {
        return $this->states->take($this->workspace(), $subject, $recordId, $to, self::actor($actingProfileId), $reason);
    }

    public function history(string $subject, int $recordId): array
    {
        return $this->states->history($this->workspace(), $subject, $recordId);
    }

    private static function actor(?int $profileId): StateActor
    {
        return $profileId === null ? StateActor::system() : StateActor::person($profileId);
    }

    private function workspace(): int
    {
        $id = ($this->workspace)();
        if ($id === null || $id <= 0) {
            throw new StateRejected('States need a workspace, and this call has none.', 403, StateRejected::NO_WORKSPACE);
        }

        return $id;
    }
}
