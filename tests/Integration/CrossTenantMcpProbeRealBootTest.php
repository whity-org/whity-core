<?php

declare(strict_types=1);

namespace Tests\Integration;

use Tests\Support\CrossTenantProbe\ProbeTestCase;
use Tests\Support\CrossTenantProbe\RouteProbe;

/**
 * Every MCP tool, resource and prompt, as one workspace's administrator, aimed at
 * another workspace (WHIT-1586). What it proves and how is on
 * {@see ProbeTestCase}, whose checks run here too.
 */
final class CrossTenantMcpProbeRealBootTest extends ProbeTestCase
{
    protected static function part(): string
    {
        return RouteProbe::PART_MCP;
    }

    public function testTheProbeReachesTheWholeMcpSurface(): void
    {
        $mcp = $this->report()['mcp'];

        self::assertNull($mcp['list_error'], 'MCP tools/list failed, so no MCP tool was tried.');
        self::assertGreaterThanOrEqual(200, $mcp['tools'], 'The attacker saw implausibly few MCP tools.');
        // A tool counts once one of its calls got past the argument and permission
        // checks to the handler (a handler's 404 for the victim's id counts).
        self::assertGreaterThanOrEqual((int) floor($mcp['tools'] * 0.85), $mcp['tools_answering'], 'Too few MCP tools reached a handler; the MCP pass is mostly testing the argument and permission checks.');
    }

    public function testTheProbeCatchesTheMcpDecoy(): void
    {
        $caught = array_filter(
            $this->report()['findings'],
            static fn(array $f): bool => $f['kind'] === 'read' && str_contains((string) $f['route'], RouteProbe::MCP_DECOY)
        );

        self::assertNotSame([], $caught, 'The MCP pass missed the tool that leaks on purpose; a clean MCP result would prove nothing.');
    }
}
