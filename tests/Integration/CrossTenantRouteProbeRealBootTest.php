<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\CrossTenantProbe\ProbeTestCase;
use Tests\Support\CrossTenantProbe\RouteProbe;

/**
 * Every route, as one workspace's administrator, aimed at another workspace.
 * What it proves and how is on {@see ProbeTestCase}, whose checks run here too.
 */
final class CrossTenantRouteProbeRealBootTest extends ProbeTestCase
{
    protected static function part(): string
    {
        return RouteProbe::PART_ROUTES;
    }

    public function testTheProbeReachesTheWholeRouteTable(): void
    {
        $report = $this->report();
        $stats = $report['stats'];

        self::assertGreaterThanOrEqual(500, $report['routes'], 'The booted app registered implausibly few routes.');
        // A route counts once a handler ran under the attacker's tenant for it.
        // Below this, most requests are being refused before any handler runs and
        // a clean result would say little.
        self::assertGreaterThanOrEqual(
            (int) floor($report['routes'] * 0.85),
            $stats['routes_reaching_a_handler'],
            'Too few routes reached a handler; the probe is mostly testing the middleware.'
        );
        self::assertGreaterThanOrEqual(30, count($report['victim_tables']), 'The victim workspace holds too little to aim at.');
        self::assertGreaterThanOrEqual(50, $report['needles'], 'Too few victim-only values to recognise a leak by.');
    }

    public function testTheProbeCatchesEveryKindOfLeak(): void
    {
        $caught = [];
        foreach ($this->report()['findings'] as $finding) {
            if (str_contains((string) ($finding['route'] ?? ''), '/probe-decoys/')) {
                $caught[$finding['kind']] = true;
            }
        }

        foreach (['read', 'write', 'reference', 'token', 'scope'] as $kind) {
            self::assertArrayHasKey($kind, $caught, "The probe missed the decoy that leaks by {$kind}; a clean result would prove nothing.");
        }
    }

    public function testEveryTableInTheBootedSchemaHasATenantScope(): void
    {
        // Core and plugin tables alike, as the migrations actually left them.
        self::assertSame([], $this->report()['unscoped_tables'], 'These tables have no tenant_id column and no reasoned entry in '
            . 'Whity\Core\Tenant\IndirectlyScopedTables or SanctionedGlobalTables.');
    }

    public function testEveryHandlerRunsAsTheCallersWorkspaceWithSystemModeOff(): void
    {
        self::assertSame([], $this->real('scope'));
    }
}
