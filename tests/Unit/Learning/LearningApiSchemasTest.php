<?php

declare(strict_types=1);

namespace Tests\Unit\Learning;

use PHPUnit\Framework\TestCase;
use Whity\Mcp\Tools\ToolSurface;
use Whity\OpenAPI\LearningApiSchemas;

/** What an AI app may do on the staff routes, as the tool surface reads it (design 57, section 4). */
final class LearningApiSchemasTest extends TestCase
{
    public function testPersonOnlyRoutesRefuseAgentsAndEnrolmentsWaitForAYes(): void
    {
        $policy = [];
        foreach (LearningApiSchemas::routes() as $r) {
            $policy[$r['method'] . ' ' . $r['path']] = ToolSurface::routeOptions($r['schema'])['agentPolicy'];
        }
        foreach (['POST /api/learn/items/{id:\d+}/approve', 'POST /api/learn/items/{id:\d+}/publish', 'POST /api/learn/learners/{contact:\d+}/forget', 'PATCH /api/learn/settings',
            'PUT /api/learn/courses/{id:\d+}/teachers/{profile:\d+}', 'DELETE /api/learn/courses/{id:\d+}/teachers/{profile:\d+}'] as $route) {
            self::assertSame(ToolSurface::AGENT_REFUSE, $policy[$route] ?? 'missing', $route);
        }
        foreach (['PUT /api/learn/courses/{id:\d+}/enrolments/{contact:\d+}', 'DELETE /api/learn/courses/{id:\d+}/enrolments/{contact:\d+}'] as $route) {
            self::assertSame(ToolSurface::AGENT_PROPOSE, $policy[$route] ?? 'missing', $route);
        }
    }
}
