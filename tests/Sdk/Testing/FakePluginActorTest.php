<?php

declare(strict_types=1);

namespace Tests\Sdk\Testing;

use PHPUnit\Framework\TestCase;
use Whity\Sdk\Jobs\PluginActorRefused;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Testing\FakePluginActor;

/** The fake acts as the host does (SDK 1.216, WHIT-1592): one id per role, and an unknown role refused. */
final class FakePluginActorTest extends TestCase
{
    public function testEachRoleActsAsItsOwnIdAndEveryActIsKept(): void
    {
        $actor = new FakePluginActor(['menu-sync', 'stock-sync']);
        $plugin = $this->createStub(PluginInterface::class);

        self::assertSame('wrote as 9000', $actor->act($plugin, 'menu-sync', static fn (int $me): string => "wrote as {$me}"));
        self::assertSame(9001, $actor->act($plugin, 'stock-sync', static fn (int $me): int => $me));
        self::assertSame([['role' => 'menu-sync', 'profileId' => 9000], ['role' => 'stock-sync', 'profileId' => 9001]], $actor->acted());
    }

    public function testARoleThePluginDidNotCreateIsRefusedAndNothingRuns(): void
    {
        $actor = new FakePluginActor(['menu-sync']);
        $ran = false;
        try {
            $actor->act($this->createStub(PluginInterface::class), 'admin', static function () use (&$ran): void {
                $ran = true;
            });
            self::fail('an unknown role must be refused');
        } catch (PluginActorRefused $e) {
            self::assertSame(PluginActorRefused::UNKNOWN_ROLE, $e->reason);
        }
        self::assertFalse($ran);
        self::assertSame([], $actor->acted());
    }
}
