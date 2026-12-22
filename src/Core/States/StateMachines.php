<?php

declare(strict_types=1);

namespace Whity\Core\States;

use Whity\Core\Hooks\HookManager;
use Whity\Core\Inventory\InventoryDb;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Sdk\Hooks\HookVetoException;
use Whity\Sdk\States\Machine;
use Whity\Sdk\States\State;
use Whity\Sdk\States\StateChange;
use Whity\Sdk\States\StateRejected;
use Whity\Sdk\States\Step;

/**
 * One service for every kind of record that goes through states (WHIT-1520,
 * design section 45 §6.4, register MK.10): its definition, the states plugins
 * add, who may take a step, the record's own rules, vetoes and the history.
 *
 * A STEP, in order: it exists from here (see {@see Machine} for what a
 * plugin's states allow), this actor may take it, the record's own rule
 * allows it, no listener to `<event>.transitioning` refuses it. Then, in one
 * transaction with the row locked, the state is read again, written by its
 * {@see StateSubject} and one line goes into `state_changes`. After that
 * `<event>.transitioned` and its `.async` twin go out.
 *
 * The listeners run before the lock, so a slow plugin never holds a row; the
 * state is compared again under the lock, so of two people taking a step at
 * once one wins and the other gets `conflict`.
 *
 * TENANT-OWNED: every statement binds `tenant_id`.
 */
final class StateMachines
{
    public const REASON_MAX = 500;

    /** @var array<string, StateSubject> */
    private array $subjects = [];

    /**
     * @param \Closure(int, string, int): bool $hasPermission profile, permission, workspace
     * @param (\Closure(int): list<array{plugin: string, permissions: list<string>, subjects: array<string, array<string, mixed>>}>)|null $extensions what the plugins that are on in a workspace add
     */
    public function __construct(
        private readonly InventoryDb $db,
        private readonly \Closure $hasPermission,
        private readonly ?HookManager $hooks = null,
        private readonly ?\Closure $extensions = null,
    ) {
    }

    public function register(StateSubject $subject): void
    {
        $this->subjects[$subject->machine()->subject] = $subject;
    }

    /** Core's own machine for a subject, or null when core has none. */
    public function coreMachine(string $subject): ?Machine
    {
        return isset($this->subjects[$subject]) ? $this->subjects[$subject]->machine() : null;
    }

    /** The machine as this workspace has it, with the states of the plugins that are on there. */
    public function machine(int $tenantId, string $subject): Machine
    {
        $machine = $this->subject($subject)->machine();
        foreach ($this->extensions !== null ? ($this->extensions)($tenantId) : [] as $extension) {
            $adds = $extension['subjects'][$subject] ?? null;
            // Checked when the plugin loaded; a machine core registered later is checked here.
            if ($adds !== null && $machine->problemsWith($adds, $extension['plugin'], $extension['permissions']) === []) {
                $machine = $machine->extendedBy($adds, $extension['plugin'], $extension['permissions']);
            }
        }

        return $machine;
    }

    public function state(int $tenantId, string $subject, int $id): string
    {
        return $this->subject($subject)->state($tenantId, $id)
            ?? throw new StateRejected('Not found.', 404, StateRejected::NOT_FOUND);
    }

    /** @return list<Step> what this actor may take now; the record's own rules are only asked in {@see take()} */
    public function available(int $tenantId, string $subject, int $id, StateActor $actor): array
    {
        $state = $this->state($tenantId, $subject, $id);

        return array_values(array_filter(
            $this->machine($tenantId, $subject)->stepsFrom($state, $this->anchor($tenantId, $subject, $id, $state)),
            fn (Step $step): bool => $this->mayTake($tenantId, $step, $actor)
        ));
    }

    /** @throws StateRejected */
    public function take(int $tenantId, string $subject, int $id, string $to, StateActor $actor, string $reason = ''): StateChange
    {
        $record = $this->subject($subject);
        $machine = $this->machine($tenantId, $subject);
        $from = $this->state($tenantId, $subject, $id);
        $step = $machine->step($from, $to, $this->anchor($tenantId, $subject, $id, $from));
        if ($step === null) {
            $name = static fn (string $key): string => $machine->state($key)->label['en'] ?? $key;

            throw new StateRejected('It is ' . $name($from) . ' and can\'t become ' . $name($to) . ' from there.', 409, StateRejected::NO_SUCH_STEP);
        }
        if (!$this->mayTake($tenantId, $step, $actor)) {
            throw new StateRejected('You can\'t do this here.', 403, StateRejected::FORBIDDEN);
        }
        $reason = trim($reason);
        if (($step->needsReason && $reason === '') || mb_strlen($reason) > self::REASON_MAX) {
            throw new StateRejected('Say in a few words why, up to ' . self::REASON_MAX . ' characters.', 422, StateRejected::NEEDS_REASON);
        }
        $refused = $record->guard($tenantId, $id, $from, $to, $actor);
        if ($refused !== null) {
            throw new StateRejected($refused, 409, StateRejected::GUARDED);
        }

        $facts = $record->facts($tenantId, $id);
        $payload = [
            'tenant_id' => $tenantId, 'id' => $id, 'subject' => $subject, 'from' => $from, 'to' => $to, 'reason' => $reason,
            'by' => $actor->by, 'acting_profile_id' => $actor->profileId, 'agent_id' => $actor->agentId,
        ] + $facts;
        try {
            $this->hooks?->dispatch($machine->event . '.transitioning', $payload);
        } catch (HookVetoException $e) {
            throw new StateRejected($e->reason(), 409, StateRejected::VETOED);
        }

        $platformId = InventoryDb::int($facts['platform_id'] ?? null);
        $change = $this->db->transaction(function () use ($record, $tenantId, $subject, $id, $from, $to, $actor, $reason, $platformId): StateChange {
            if ($record->state($tenantId, $id, true) !== $from) {
                throw new StateRejected('It changed while you were looking at it. Look again and try once more.', 409, StateRejected::CONFLICT);
            }
            $record->write($tenantId, $id, $from, $to, $actor);
            $at = gmdate('Y-m-d H:i:s');
            $changeId = $this->db->insert(
                'INSERT INTO state_changes (tenant_id, platform_id, subject, subject_id, from_state, to_state, by_kind, profile_id, agent_id, reason, created_at)
                 VALUES (:tenant_id, :platform_id, :subject, :subject_id, :from_state, :to_state, :by_kind, :profile_id, :agent_id, :reason, :created_at)',
                [
                    ':tenant_id' => $tenantId, ':platform_id' => $platformId, ':subject' => $subject, ':subject_id' => $id,
                    ':from_state' => $from, ':to_state' => $to, ':by_kind' => $actor->by, ':profile_id' => $actor->profileId,
                    ':agent_id' => $actor->agentId, ':reason' => $reason, ':created_at' => $at,
                ]
            );

            return new StateChange($changeId, $subject, $id, $from, $to, $actor->by, $actor->profileId, $actor->agentId, $reason, $at);
        });

        $payload = ['change_id' => $change->id] + $record->facts($tenantId, $id) + $payload;
        try {
            $this->hooks?->dispatch($machine->event . '.transitioned', $payload);
        } catch (\Throwable $e) {
            // The step is taken and written; a listener that fails can't undo it.
            ScrubbedErrorLog::failure("[states] a listener to {$machine->event}.transitioned failed", $e);
        }
        $this->hooks?->dispatchAsync($machine->event . '.transitioned.async', $payload);

        return $change;
    }

    /** @return list<StateChange> oldest first */
    public function history(int $tenantId, string $subject, int $id): array
    {
        $this->state($tenantId, $subject, $id);

        return array_map(static fn (array $r): StateChange => new StateChange(
            (int) $r['id'],
            (string) $r['subject'],
            (int) $r['subject_id'],
            (string) $r['from_state'],
            (string) $r['to_state'],
            (string) $r['by_kind'],
            InventoryDb::int($r['profile_id']),
            InventoryDb::int($r['agent_id']),
            (string) $r['reason'],
            substr((string) $r['created_at'], 0, 19),
        ), $this->db->all(
            'SELECT * FROM state_changes WHERE tenant_id = :tenant_id AND subject = :subject AND subject_id = :subject_id ORDER BY id',
            [':tenant_id' => $tenantId, ':subject' => $subject, ':subject_id' => $id]
        ));
    }

    /**
     * The names of the people in a history, by profile id.
     *
     * @param list<StateChange> $changes
     * @return array<int, string>
     */
    public function peopleIn(int $tenantId, array $changes): array
    {
        $ids = array_values(array_unique(array_filter(array_map(static fn (StateChange $c): int => $c->profileId ?? 0, $changes))));
        if ($ids === []) {
            return [];
        }
        $names = [];
        foreach ($this->db->all(
            'SELECT p.id, p.display_name FROM profiles p
              WHERE p.id IN (' . implode(',', $ids) . ') AND EXISTS (SELECT 1 FROM state_changes s WHERE s.tenant_id = :tenant_id AND s.profile_id = p.id)',
            [':tenant_id' => $tenantId]
        ) as $row) {
            $names[(int) $row['id']] = (string) $row['display_name'];
        }

        return \Whity\Core\Privacy\PrivatePeople::names($this->db->pdo, $names, $tenantId);
    }

    private function subject(string $subject): StateSubject
    {
        return $this->subjects[$subject] ?? throw new StateRejected("There are no states for {$subject}.", 404, StateRejected::UNKNOWN_SUBJECT);
    }

    private function mayTake(int $tenantId, Step $step, StateActor $actor): bool
    {
        return match ($actor->by) {
            StateChange::PERSON => $step->permission !== null && $actor->profileId !== null && ($this->hasPermission)($actor->profileId, $step->permission, $tenantId),
            StateChange::CUSTOMER => $step->customer,
            default => $step->automatic,
        };
    }

    /** The last core state the record was in, when it is in a plugin's now. */
    private function anchor(int $tenantId, string $subject, int $id, string $state): ?string
    {
        if (State::pluginOf($state) === null) {
            return null;
        }
        // A record enters a plugin's states from a core one, so the newest line that left a core state names it.
        $row = $this->db->one(
            "SELECT from_state FROM state_changes
              WHERE tenant_id = :tenant_id AND subject = :subject AND subject_id = :subject_id AND from_state NOT LIKE '%.%'
              ORDER BY id DESC LIMIT 1",
            [':tenant_id' => $tenantId, ':subject' => $subject, ':subject_id' => $id]
        );

        return $row === null ? null : (string) $row['from_state'];
    }
}
