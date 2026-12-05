<?php

declare(strict_types=1);

namespace Whity\Core\States;

use Whity\Sdk\States\Machine;
use Whity\Sdk\States\StateRejected;

/**
 * A kind of core record that goes through states (WHIT-1520, design section 45
 * §6.4, register MK.10). The record keeps its state in its own table; this is
 * how {@see StateMachines} reads and writes it. Every statement behind it
 * binds `tenant_id`.
 */
interface StateSubject
{
    /** Core's own states and steps, before any plugin adds to them. */
    public function machine(): Machine;

    /**
     * The state the record is in, or null when the workspace has no such
     * record.
     *
     * @param bool $lock hold the row until the transaction ends (PostgreSQL)
     */
    public function state(int $tenantId, int $id, bool $lock = false): ?string;

    /**
     * The record's own rule about a step, before it is taken: null to allow,
     * or a sentence for the person saying why not. It writes nothing.
     */
    public function guard(int $tenantId, int $id, string $from, string $to, StateActor $actor): ?string;

    /**
     * Writes the new state and whatever belongs with it. Runs in the
     * transaction that also writes the history, with the row locked, so
     * throwing undoes both.
     *
     * @throws StateRejected `guarded`, when only the locked row could tell
     */
    public function write(int $tenantId, int $id, string $from, string $to, StateActor $actor): void;

    /**
     * What its events say besides the step itself. `platform_id` is kept with
     * the history too.
     *
     * @return array<string, int|string|bool|null>
     */
    public function facts(int $tenantId, int $id): array;
}
