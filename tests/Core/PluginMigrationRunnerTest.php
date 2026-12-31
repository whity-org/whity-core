<?php

declare(strict_types=1);

namespace Tests\Core;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Whity\Core\PluginMigrationRunner;
use Whity\Sdk\PluginInterface;
use Whity\Sdk\Testing\RealEnginePdo;

/** WHIT-2199: a migration that can't be used was skipped, and the plugin ran without its table. */
final class PluginMigrationRunnerTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function unusable(): iterable
    {
        yield 'a class that is not there' => ['Example\\CreateNotes', 'Example\\CreateNotes was not found'];
        yield 'a class that is no migration' => [self::class, self::class . ' does not implement MigrationInterface'];
    }

    #[DataProvider('unusable')]
    public function testAPluginWithAMigrationThatCannotBeUsedIsRefusedByName(string $class, string $message): void
    {
        $plugin = $this->createStub(PluginInterface::class);
        $plugin->method('getName')->willReturn('Notes');
        $plugin->method('getMigrations')->willReturn([$class]);
        $runner = new PluginMigrationRunner(RealEnginePdo::make());

        self::assertSame([], $runner->rollBackForPlugin($plugin), 'removing it still works');
        $this->expectExceptionMessage($message);
        $runner->applyForPlugin($plugin);
    }
}
