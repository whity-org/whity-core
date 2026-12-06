<?php

declare(strict_types=1);

namespace Whity\Sdk\States;

/**
 * The state of a record and how it changes, for a plugin (SDK 1.195,
 * WHIT-1520, design section 45 §6.4, register MK.10).
 *
 * A host service, resolved from the container:
 *
 *     $states = \Whity\app(\Whity\Sdk\States\StateMachines::class);
 *     $states?->take('order', $orderId, 'delivery.on_the_way', $courierProfileId);
 *
 * THE WORKSPACE is the one the call runs in, never an argument, and the
 * machine is the one that workspace has: core's, with the states of the
 * plugins that are on there.
 *
 * EVERY STEP goes one way: the step must exist, the person must hold its
 * permission, the record's own rules may refuse it, a listener to
 * `<event>.transitioning` may veto it, and then the state and one line of
 * history are written together. `<event>.transitioned` and its `.async` twin
 * follow. Two people taking a step at once: one wins, the other gets
 * `conflict`.
 *
 * In tests use {@see \Whity\Sdk\Testing\FakeStateMachines}. Absent (null from
 * the container) on a host older than 1.195.
 */
interface StateMachines
{
    /**
     * The machine as it is in this workspace.
     *
     * @throws StateRejected `unknown_subject`
     */
    public function machine(string $subject): Machine;

    /**
     * The state a record is in.
     *
     * @throws StateRejected `not_found`, `unknown_subject`
     */
    public function state(string $subject, int $recordId): string;

    /**
     * The steps this person may take now, for buttons; without a person, the
     * automatic ones. The record's own rules are only asked when it is taken.
     *
     * @return list<Step>
     * @throws StateRejected
     */
    public function available(string $subject, int $recordId, ?int $actingProfileId = null): array;

    /**
     * Takes one step.
     *
     * @param int|null $actingProfileId the person doing it, or null for a job, which may only take an automatic step
     * @throws StateRejected
     */
    public function take(string $subject, int $recordId, string $to, ?int $actingProfileId = null, string $reason = ''): StateChange;

    /**
     * What happened, oldest first.
     *
     * @return list<StateChange>
     * @throws StateRejected
     */
    public function history(string $subject, int $recordId): array;
}
