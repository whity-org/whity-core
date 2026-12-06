<?php

declare(strict_types=1);

namespace Tests\Sdk\States;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Sdk\Testing\FakeStateMachinesTest as Example;
use Whity\Sdk\States\Machine;
use Whity\Sdk\States\State;
use Whity\Sdk\States\Step;

/**
 * What a plugin may and may not add to one of core's state machines (SDK
 * 1.195, WHIT-1520, MK.10): only its own namespaced states, as a detour on a
 * step core has.
 */
final class MachineTest extends TestCase
{
    public function testAnExtensionLeavesCoresMachineAsItWas(): void
    {
        $core = Example::orderMachine();
        $extended = $core->extendedBy(Example::delivery(), 'delivery', ['delivery:drive']);

        self::assertNull($core->state('delivery.assigned'));
        self::assertCount(count($core->states()) + 2, $extended->states());
        self::assertSame('order', $extended->event);
        foreach ($core->steps() as $step) {
            self::assertEquals($step, $extended->step($step->from, $step->to), 'nothing of core\'s is gone or changed');
        }
    }

    public function testTwoPluginsExtendTheSameRecordWithoutMeeting(): void
    {
        $label = ['en' => 'Wrapped', 'ar' => 'مغلّفة'];
        $gift = [
            'states' => [['key' => 'gift.wrapped', 'label' => $label]],
            'steps' => [
                ['from' => 'ready', 'to' => 'gift.wrapped', 'label' => $label, 'permission' => 'gift:wrap'],
                ['from' => 'gift.wrapped', 'to' => 'completed', 'label' => $label, 'permission' => 'gift:wrap'],
            ],
        ];
        $machine = Example::orderMachine()->extendedBy(Example::delivery(), 'delivery')->extendedBy($gift, 'gift');

        self::assertSame(['completed', 'delivery.assigned', 'gift.wrapped'], self::to($machine->stepsFrom('ready')));
        $gift['steps'][] = ['from' => 'gift.wrapped', 'to' => 'delivery.assigned', 'label' => $label, 'permission' => 'gift:wrap'];
        self::assertNotSame([], Example::orderMachine()->extendedBy(Example::delivery(), 'delivery')->problemsWith($gift, 'gift'), 'another plugin\'s state is not its to use');
    }

    public function testAPluginsStateLeadsOnlyWhereCoreGoesFromWhereTheDetourBegan(): void
    {
        $label = ['en' => 'Checking', 'ar' => 'قيد التدقيق'];
        $machine = Example::orderMachine()->extendedBy([
            'states' => [['key' => 'check.waiting', 'label' => $label]],
            'steps' => [
                ['from' => 'placed', 'to' => 'check.waiting', 'label' => $label, 'permission' => 'check:do'],
                ['from' => 'accepted', 'to' => 'check.waiting', 'label' => $label, 'permission' => 'check:do'],
                ['from' => 'check.waiting', 'to' => 'accepted', 'label' => $label, 'permission' => 'check:do'],
                ['from' => 'check.waiting', 'to' => 'preparing', 'label' => $label, 'permission' => 'check:do'],
            ],
        ], 'check');

        self::assertNotNull($machine->step('check.waiting', 'accepted', 'placed'));
        self::assertNull($machine->step('check.waiting', 'preparing', 'placed'), 'that would skip accepting it');
        self::assertNotNull($machine->step('check.waiting', 'preparing', 'accepted'));
        self::assertSame('check.waiting', $machine->step('check.waiting', 'rejected', 'placed')?->from, 'core\'s own ways out stay');
    }

    public function testAStateOfAPluginThatIsGoneStillHasCoresWaysOut(): void
    {
        self::assertSame(['completed'], self::to(Example::orderMachine()->stepsFrom('delivery.on_the_way', 'ready')));
    }

    /** @return array<string, array{0: callable(array<string, mixed>): mixed, 1: string}> */
    public static function mistakes(): array
    {
        $set = static fn (string $list, int $i, array $change): callable => static function (array $x) use ($list, $i, $change): array {
            $x[$list][$i] = array_filter($change + $x[$list][$i], static fn (mixed $v): bool => $v !== null);

            return $x;
        };

        return [
            'not an array' => [static fn (array $x): string => 'states', 'must be an array'],
            'no steps' => [static fn (array $x): array => ['states' => $x['states'], 'steps' => []], 'at least one of each'],
            'an unknown key' => [static fn (array $x): array => $x + ['remove' => ['ready']], 'remove: unknown key'],
            'a bare key' => [$set('states', 0, ['key' => 'assigned']), 'key is delivery.'],
            'another plugin\'s key' => [$set('states', 0, ['key' => 'gift.assigned']), 'key is delivery.'],
            'core\'s state again' => [$set('states', 0, ['key' => 'ready']), 'key is delivery.'],
            'the same state twice' => [$set('states', 1, ['key' => 'delivery.assigned']), 'there twice'],
            'no Arabic' => [$set('states', 0, ['label' => ['en' => 'Assigned']]), 'label needs en and ar'],
            'saying it is the end' => [$set('states', 0, ['kind' => 'done']), 'unknown key kind'],
            'a step between core\'s states' => [$set('steps', 0, ['from' => 'ready', 'to' => 'placed']), 'core\'s to add'],
            'a state nobody has' => [$set('steps', 0, ['from' => 'shipped']), 'shipped is neither'],
            'a step to itself' => [$set('steps', 0, ['from' => 'delivery.assigned']), 'goes nowhere'],
            'a step nobody may take' => [$set('steps', 0, ['permission' => null]), 'nobody may take it'],
            'core\'s permission' => [$set('steps', 0, ['permission' => 'orders:write']), 'permission is one of the plugin\'s own'],
            'a flag that isn\'t one' => [$set('steps', 0, ['customer' => 'yes']), 'customer is true or false'],
            'a state nothing leads to' => [static function (array $x): array {
                unset($x['steps'][0]);

                return $x;
            }, 'no step leads to it'],
            'skipping core\'s steps' => [$set('steps', 0, ['from' => 'placed']), 'core has no step to'],
        ];
    }

    /** @param callable(array<string, mixed>): mixed $change */
    #[DataProvider('mistakes')]
    public function testAMistakeIsNamed(callable $change, string $said): void
    {
        $problems = Example::orderMachine()->problemsWith($change(Example::delivery()), 'delivery', ['delivery:drive']);

        self::assertStringContainsString($said, implode("\n", $problems));
    }

    public function testACoreMachineMustHangTogether(): void
    {
        $word = ['en' => 'A', 'ar' => 'أ'];
        foreach ([
            static fn () => new Machine('x', 'x', [], []),
            static fn () => new Machine('x', 'x', [new State('a', $word), new State('a', $word)], []),
            static fn () => new Machine('x', 'x', [new State('a', $word)], [new Step('a', 'b', $word)]),
            static fn () => Example::orderMachine()->extendedBy(['states' => []], 'delivery'),
        ] as $i => $make) {
            try {
                $make();
            } catch (\InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage());
                continue;
            }
            self::fail("case {$i} should be refused");
        }
    }

    /**
     * @param list<Step> $steps
     * @return list<string>
     */
    private static function to(array $steps): array
    {
        return array_map(static fn (Step $s): string => $s->to, $steps);
    }
}
