<?php

declare(strict_types=1);

namespace Tests\Core\Update;

use PHPUnit\Framework\TestCase;
use Whity\Core\Update\UpdatePreflight;

/**
 * WHIT-587: the update pre-flight replays the loader's core-version and
 * dependency gates against the TARGET version, so "this update will
 * quarantine Elmak" is known before the update rather than after it.
 */
final class UpdatePreflightTest extends TestCase
{
    public function testTheCaseThatBrokeARealUpdateIsForecast(): void
    {
        $forecast = UpdatePreflight::forecastPlugins([
            self::plugin('Elmak', '^0.1'),
        ], '0.2.0');

        $this->assertSame(UpdatePreflight::VERDICT_QUARANTINED, $forecast[0]['verdict']);
        $this->assertSame("requires core '^0.1', but 0.2.0 would be provided", $forecast[0]['reason']);
        $this->assertSame(1, UpdatePreflight::newlyQuarantined($forecast));
    }

    public function testAcceptingAndUndeclaredConstraintsAreUnaffected(): void
    {
        $forecast = UpdatePreflight::forecastPlugins([
            self::plugin('Wide', '>=0.1 <1.0'),
            self::plugin('Undeclared', ''),
        ], '0.3.0');

        foreach ($forecast as $plugin) {
            $this->assertSame(UpdatePreflight::VERDICT_UNAFFECTED, $plugin['verdict'], $plugin['name']);
            $this->assertNull($plugin['reason']);
        }
        $this->assertSame(0, UpdatePreflight::newlyQuarantined($forecast));
    }

    public function testAnUnparseableConstraintIsQuarantinedAsTheLoaderWould(): void
    {
        $forecast = UpdatePreflight::forecastPlugins([self::plugin('Garbage', 'not a constraint!!')], '0.3.0');

        $this->assertSame(UpdatePreflight::VERDICT_QUARANTINED, $forecast[0]['verdict']);
        $this->assertStringContainsString('unparseable', (string) $forecast[0]['reason']);
    }

    public function testQuarantineCascadesToDependentsThroughAChain(): void
    {
        // Listed leaf-first so a single pass would miss the cascade.
        $forecast = UpdatePreflight::forecastPlugins([
            self::plugin('Leaf', '', ['Middle' => '^1.0']),
            self::plugin('Middle', '', ['Root' => '^1.0']),
            self::plugin('Root', '^0.2'),
            self::plugin('Bystander', ''),
        ], '0.3.0');

        $byName = array_column($forecast, null, 'name');
        $this->assertSame(UpdatePreflight::VERDICT_QUARANTINED, $byName['Root']['verdict']);
        $this->assertSame("depends on plugin 'Root', which would be quarantined", $byName['Middle']['reason']);
        $this->assertSame("depends on plugin 'Middle', which would be quarantined", $byName['Leaf']['reason']);
        $this->assertSame(UpdatePreflight::CAUSE_DEPENDENCY, $byName['Leaf']['cause']);
        $this->assertSame('Middle', $byName['Leaf']['depends_on']);
        $this->assertSame(UpdatePreflight::CAUSE_CORE_CONSTRAINT, $byName['Root']['cause']);
        $this->assertNull($byName['Root']['depends_on']);
        $this->assertNull($byName['Bystander']['cause']);
        $this->assertSame(UpdatePreflight::VERDICT_UNAFFECTED, $byName['Bystander']['verdict']);
        $this->assertSame(3, UpdatePreflight::newlyQuarantined($forecast));
    }

    public function testAPluginThatDoesNotLoadTodayIsNotCountedAsBrokenByTheUpdate(): void
    {
        $forecast = UpdatePreflight::forecastPlugins([
            self::plugin('AlreadyOff', '^0.1', [], false),
        ], '0.3.0');

        $this->assertSame(UpdatePreflight::VERDICT_QUARANTINED, $forecast[0]['verdict']);
        $this->assertFalse($forecast[0]['currently_loaded']);
        $this->assertSame(0, UpdatePreflight::newlyQuarantined($forecast));
    }

    public function testVersionHelpers(): void
    {
        $this->assertTrue(UpdatePreflight::isVersion('0.3.0'));
        $this->assertTrue(UpdatePreflight::isVersion('v0.3.0'));
        $this->assertFalse(UpdatePreflight::isVersion('0.3'));
        $this->assertFalse(UpdatePreflight::isVersion('latest'));
        $this->assertFalse(UpdatePreflight::isVersion('0.3.0; rm -rf'));

        $this->assertSame('0.3.0', UpdatePreflight::normalise('v0.3.0'));
        $this->assertTrue(UpdatePreflight::isUpgrade('0.2.36', '0.3.0'));
        $this->assertTrue(UpdatePreflight::isUpgrade('0.2.9', '0.2.10'));
        $this->assertFalse(UpdatePreflight::isUpgrade('0.2.36', '0.2.36'));
        $this->assertFalse(UpdatePreflight::isUpgrade('0.2.36', '0.2.1'));
    }

    /**
     * @param array<string, string> $dependencies
     * @return array{name: string, version: string, core_constraint: string, dependencies: array<string, string>, currently_loaded: bool}
     */
    private static function plugin(string $name, string $core, array $dependencies = [], bool $loaded = true): array
    {
        return [
            'name' => $name,
            'version' => '1.0.0',
            'core_constraint' => $core,
            'dependencies' => $dependencies,
            'currently_loaded' => $loaded,
        ];
    }
}
