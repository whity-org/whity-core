<?php

declare(strict_types=1);

namespace Whity\Sdk\Testing;

use Whity\Sdk\States\Machine;
use Whity\Sdk\States\State;
use Whity\Sdk\States\StateChange;
use Whity\Sdk\States\StateMachines;
use Whity\Sdk\States\StateRejected;

/**
 * State machines in memory, for a plugin's own tests (SDK 1.195, WHIT-1520).
 *
 * ```php
 * $states = new FakeStateMachines($orderMachine);
 * $states->extend('order', $plugin->getStateMachineExtensions()['order'], 'delivery');
 * $states->put('order', 7, 'ready');
 * $states->grant(3, 'delivery:dispatch');
 * $states->take('order', 7, 'delivery.assigned', 3);
 * ```
 *
 * The rules are the host's own ({@see Machine}), so an extension that works
 * here loads there. `refuse()` stands in for a record's own rule or another
 * plugin's veto.
 */
final class FakeStateMachines implements StateMachines
{
    /** @var array<string, Machine> */
    private array $machines = [];

    /** @var array<string, array<int, string>> */
    private array $states = [];

    /** @var array<int, array<string, true>> */
    private array $permissions = [];

    /** @var array<string, string> */
    private array $refusals = [];

    /** @var list<StateChange> */
    private array $changes = [];

    public function __construct(Machine ...$machines)
    {
        foreach ($machines as $machine) {
            $this->machines[$machine->subject] = $machine;
        }
    }

    /** @param array<string, mixed> $extension as {@see \Whity\Sdk\Contribute\StateMachineExtensions} declares it */
    public function extend(string $subject, array $extension, string $plugin): self
    {
        $this->machines[$subject] = $this->machine($subject)->extendedBy($extension, $plugin);

        return $this;
    }

    /** Puts a record there, at the beginning or in the state given. */
    public function put(string $subject, int $recordId, ?string $state = null): self
    {
        $this->states[$subject][$recordId] = $state ?? $this->machine($subject)->initial();

        return $this;
    }

    public function grant(int $profileId, string ...$permissions): self
    {
        foreach ($permissions as $permission) {
            $this->permissions[$profileId][$permission] = true;
        }

        return $this;
    }

    /** Refuse every step into this state, as a rule of the record or another plugin would. */
    public function refuse(string $subject, string $to, string $message): self
    {
        $this->refusals["{$subject} {$to}"] = $message;

        return $this;
    }

    public function machine(string $subject): Machine
    {
        return $this->machines[$subject] ?? throw new StateRejected("There are no states for {$subject}.", 404, StateRejected::UNKNOWN_SUBJECT);
    }

    public function state(string $subject, int $recordId): string
    {
        $this->machine($subject);

        return $this->states[$subject][$recordId] ?? throw new StateRejected('Not found.', 404, StateRejected::NOT_FOUND);
    }

    public function available(string $subject, int $recordId, ?int $actingProfileId = null): array
    {
        $out = [];
        foreach ($this->machine($subject)->stepsFrom($this->state($subject, $recordId), $this->anchor($subject, $recordId)) as $step) {
            if ($actingProfileId === null ? $step->automatic : ($step->permission !== null && isset($this->permissions[$actingProfileId][$step->permission]))) {
                $out[] = $step;
            }
        }

        return $out;
    }

    public function take(string $subject, int $recordId, string $to, ?int $actingProfileId = null, string $reason = ''): StateChange
    {
        $from = $this->state($subject, $recordId);
        $step = $this->machine($subject)->step($from, $to, $this->anchor($subject, $recordId))
            ?? throw new StateRejected("It can't go from {$from} to {$to}.", 409, StateRejected::NO_SUCH_STEP);
        $mayTake = array_filter($this->available($subject, $recordId, $actingProfileId), static fn ($s): bool => $s->to === $to);
        if ($mayTake === []) {
            throw new StateRejected('You can\'t do this here.', 403, StateRejected::FORBIDDEN);
        }
        if ($step->needsReason && trim($reason) === '') {
            throw new StateRejected('Say in a few words why.', 422, StateRejected::NEEDS_REASON);
        }
        if (isset($this->refusals["{$subject} {$to}"])) {
            throw new StateRejected($this->refusals["{$subject} {$to}"], 409, StateRejected::VETOED);
        }
        $this->states[$subject][$recordId] = $to;

        return $this->changes[] = new StateChange(
            count($this->changes) + 1,
            $subject,
            $recordId,
            $from,
            $to,
            $actingProfileId === null ? StateChange::SYSTEM : StateChange::PERSON,
            $actingProfileId,
            null,
            trim($reason),
            gmdate('Y-m-d H:i:s'),
        );
    }

    public function history(string $subject, int $recordId): array
    {
        $this->state($subject, $recordId);

        return array_values(array_filter($this->changes, static fn (StateChange $c): bool => $c->subject === $subject && $c->recordId === $recordId));
    }

    /** The last core state the record was in. */
    private function anchor(string $subject, int $recordId): ?string
    {
        $anchor = null;
        foreach ($this->changes as $change) {
            if ($change->subject === $subject && $change->recordId === $recordId) {
                foreach ([$change->from, $change->to] as $state) {
                    $anchor = State::pluginOf($state) === null ? $state : $anchor;
                }
            }
        }

        return $anchor;
    }
}
