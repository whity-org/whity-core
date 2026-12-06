<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Tests\Support\StateMachinesContract;
use Whity\Sdk\States\StateMachines;
use Whity\Sdk\States\StateRejected;
use Whity\Sdk\Testing\FakeStateMachines;

/** The fake a plugin tests with keeps the host's promises (SDK 1.195, WHIT-1520). */
final class FakeStateMachinesTest extends TestCase
{
    use StateMachinesContract;

    protected function statesWithOrder(string $state): StateMachines
    {
        return (new FakeStateMachines(self::orderMachine()))
            ->extend('order', self::delivery(), 'delivery')
            ->put('order', self::ORDER, $state)
            ->grant(self::STAFF, 'orders:write')
            ->grant(self::COURIER, 'delivery:drive');
    }

    public function testARefusalStandsInForAVeto(): void
    {
        $states = $this->statesWithOrder('ready');
        self::assertInstanceOf(FakeStateMachines::class, $states);
        $states->refuse('order', 'completed', 'Not paid yet.');

        $e = $this->refused(StateRejected::VETOED, static fn () => $states->take('order', self::ORDER, 'completed', self::STAFF));
        self::assertSame(['Not paid yet.', 409], [$e->getMessage(), $e->status]);
        self::assertSame('ready', $states->state('order', self::ORDER));
    }
}
