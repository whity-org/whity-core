<?php

declare(strict_types=1);

namespace Tests\Support;

use Whity\Sdk\States\Machine;
use Whity\Sdk\States\State;
use Whity\Sdk\States\StateChange;
use Whity\Sdk\States\StateMachines;
use Whity\Sdk\States\StateRejected;
use Whity\Sdk\States\Step;

/**
 * What `Whity\Sdk\States\StateMachines` promises a plugin (SDK 1.195,
 * WHIT-1520), run against core's own service and against the fake plugins use
 * in their tests, so the two can't drift apart. The machine is section 45
 * §6.4's order, with a delivery plugin's detour.
 */
trait StateMachinesContract
{
    protected const STAFF = 11;
    protected const COURIER = 12;
    protected const STRANGER = 13;
    protected const ORDER = 7;

    /** The service, with one order in this state. STAFF holds orders:write, COURIER delivery:drive. */
    abstract protected function statesWithOrder(string $state): StateMachines;

    public static function orderMachine(): Machine
    {
        $word = static fn (string $en): array => ['en' => $en, 'ar' => 'ن ' . $en];
        $step = static fn (string $from, string $to, bool $customer = false, bool $automatic = false, bool $reason = false): Step
            => new Step($from, $to, $word("To {$to}"), 'orders:write', $customer, $automatic, $reason);

        return new Machine('order', 'order', [
            new State('draft', $word('Draft')),
            new State('placed', $word('Placed')),
            new State('accepted', $word('Accepted')),
            new State('preparing', $word('Preparing')),
            new State('ready', $word('Ready')),
            new State('completed', $word('Completed'), State::DONE),
            new State('rejected', $word('Rejected'), State::STOPPED),
            new State('cancelled', $word('Cancelled'), State::STOPPED),
        ], [
            $step('draft', 'placed', customer: true),
            $step('placed', 'accepted', automatic: true),
            $step('placed', 'rejected', reason: true),
            $step('placed', 'cancelled', customer: true),
            $step('accepted', 'preparing'),
            $step('accepted', 'cancelled', customer: true),
            $step('preparing', 'ready'),
            $step('preparing', 'cancelled', reason: true),
            $step('ready', 'completed'),
        ]);
    }

    /** @return array<string, mixed> */
    public static function delivery(): array
    {
        $word = static fn (string $en): array => ['en' => $en, 'ar' => 'ن ' . $en];

        return [
            'states' => [
                ['key' => 'delivery.assigned', 'label' => $word('Courier assigned')],
                ['key' => 'delivery.on_the_way', 'label' => $word('On the way')],
            ],
            'steps' => [
                ['from' => 'ready', 'to' => 'delivery.assigned', 'label' => $word('Assign'), 'permission' => 'delivery:drive'],
                ['from' => 'delivery.assigned', 'to' => 'ready', 'label' => $word('Take back'), 'permission' => 'delivery:drive'],
                ['from' => 'delivery.assigned', 'to' => 'delivery.on_the_way', 'label' => $word('Picked up'), 'permission' => 'delivery:drive', 'automatic' => true],
                ['from' => 'delivery.on_the_way', 'to' => 'completed', 'label' => $word('Delivered'), 'permission' => 'delivery:drive'],
            ],
        ];
    }

    public function testTheMachineHasCoresStatesAndThePlugins(): void
    {
        $states = $this->statesWithOrder('draft');
        $machine = $states->machine('order');

        self::assertSame('draft', $machine->initial());
        self::assertSame(State::DONE, $machine->state('completed')?->kind);
        self::assertSame('On the way', $machine->state('delivery.on_the_way')?->label['en']);
        $this->refused(StateRejected::UNKNOWN_SUBJECT, static fn () => $states->machine('spaceship'));
    }

    public function testAnOrderGoesThroughAPluginsStatesAndItsHistorySaysSo(): void
    {
        $states = $this->statesWithOrder('preparing');
        $states->take('order', self::ORDER, 'ready', self::STAFF);
        $states->take('order', self::ORDER, 'delivery.assigned', self::COURIER);
        $states->take('order', self::ORDER, 'delivery.on_the_way');
        $last = $states->take('order', self::ORDER, 'completed', self::COURIER, '  Left at the door ');

        self::assertSame('completed', $states->state('order', self::ORDER));
        self::assertSame(['delivery.on_the_way', 'completed', StateChange::PERSON, self::COURIER, 'Left at the door'], [$last->from, $last->to, $last->by, $last->profileId, $last->reason]);
        $history = $states->history('order', self::ORDER);
        self::assertSame(['ready', 'delivery.assigned', 'delivery.on_the_way', 'completed'], array_map(static fn (StateChange $c): string => $c->to, $history));
        self::assertSame([StateChange::SYSTEM, null], [$history[2]->by, $history[2]->profileId]);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $history[0]->at);
    }

    public function testOnlyStepsThatExistCanBeTaken(): void
    {
        $states = $this->statesWithOrder('placed');

        $this->refused(StateRejected::NO_SUCH_STEP, static fn () => $states->take('order', self::ORDER, 'ready', self::STAFF));
        $this->refused(StateRejected::NO_SUCH_STEP, static fn () => $states->take('order', self::ORDER, 'nowhere', self::STAFF));
        $this->refused(StateRejected::NO_SUCH_STEP, static fn () => $states->take('order', self::ORDER, 'delivery.assigned', self::COURIER));
        self::assertSame('placed', $states->state('order', self::ORDER));
        self::assertSame([], $states->history('order', self::ORDER));
    }

    public function testEachStepHasItsOwnPeople(): void
    {
        $states = $this->statesWithOrder('placed');
        $to = static fn (?int $profileId): array => array_map(static fn (Step $s): string => $s->to, $states->available('order', self::ORDER, $profileId));

        self::assertSame(['accepted', 'rejected', 'cancelled'], $to(self::STAFF));
        self::assertSame([], $to(self::STRANGER));
        self::assertSame(['accepted'], $to(null), 'a job takes only automatic steps');
        $this->refused(StateRejected::FORBIDDEN, static fn () => $states->take('order', self::ORDER, 'accepted', self::STRANGER));
        $this->refused(StateRejected::FORBIDDEN, static fn () => $states->take('order', self::ORDER, 'cancelled'));
        self::assertSame(StateChange::SYSTEM, $states->take('order', self::ORDER, 'accepted')->by);
    }

    public function testAStepThatNeedsAReasonAsksForOne(): void
    {
        $states = $this->statesWithOrder('placed');

        $this->refused(StateRejected::NEEDS_REASON, static fn () => $states->take('order', self::ORDER, 'rejected', self::STAFF, '  '));
        self::assertSame('No dough left', $states->take('order', self::ORDER, 'rejected', self::STAFF, 'No dough left')->reason);
    }

    public function testCoresOwnStepsStayOpenInAPluginsState(): void
    {
        $states = $this->statesWithOrder('ready');
        $states->take('order', self::ORDER, 'delivery.assigned', self::COURIER);

        self::assertSame(['completed'], array_map(static fn (Step $s): string => $s->to, $states->available('order', self::ORDER, self::STAFF)), 'staff can still complete it by hand');
        self::assertSame('completed', $states->take('order', self::ORDER, 'completed', self::STAFF)->to);
    }

    public function testAMissingRecordIsNotFound(): void
    {
        $states = $this->statesWithOrder('placed');

        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->state('order', 999));
        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->take('order', 999, 'accepted', self::STAFF));
        $this->refused(StateRejected::NOT_FOUND, static fn () => $states->history('order', 999));
    }

    /** @param callable(): mixed $work */
    private function refused(string $reason, callable $work): StateRejected
    {
        try {
            $work();
        } catch (StateRejected $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());

            return $e;
        }
        self::fail("Expected it to be refused: {$reason}");
    }
}
