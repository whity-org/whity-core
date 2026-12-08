<?php

declare(strict_types=1);

namespace Tests\Security;

use PHPUnit\Framework\TestCase;
use Whity\Auth\RoleChecker;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Plugin\Workspace\HostWorkspaceSetup;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;

/**
 * Security regression tests for McpCallerScope enforcement across
 * HostWorkspaceSetup (#2573) and secondary handler permission checks
 * (#2512, #2549, #2560, #2561, #2562, #2572, #2580, #2587).
 */
final class McpCallerScopeRegressionTest extends TestCase
{
    protected function setUp(): void
    {
        TenantContext::reset();
        AuditContext::reset();
        McpCallerScope::reset();
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        AuditContext::reset();
        McpCallerScope::reset();
    }

    /** #2573: HostWorkspaceSetup must enforce McpCallerScope on sub-routes and preserve MCP claims. */
    public function testHostWorkspaceSetupEnforcesMcpCallerScopeAndPreservesMcpClaims(): void
    {
        $router = new Router();
        $seen = new class {
            public mixed $user = null;
        };
        $router->register('POST', '/api/calendar/services', function (Request $request) use ($seen): Response {
            $seen->user = $request->user;

            return Response::json(['data' => ['id' => 41]], 201);
        }, null, null, 'calendar:manage');
        $router->register('PUT', '/api/calendar/settings', static fn (): Response => Response::json(['data' => []]), null, null, 'calendar:settings');

        // Profile 4 holds both calendar:manage and calendar:settings in RBAC
        $roles = new class extends RoleChecker {
            public function __construct()
            {
            }

            public function hasPermissionForProfile(
                int $profileId,
                string $permission,
                int $tenantId,
                ?string $resourceType = null,
                ?int $resourceId = null,
            ): bool {
                return $profileId === 4 && in_array($permission, ['calendar:manage', 'calendar:settings'], true);
            }
        };

        $setup = new HostWorkspaceSetup($router, $roles);
        TenantContext::setTenantId(5);
        AuditContext::set(4, null);

        // Narrowed MCP token scoped ONLY to calendar:settings (NOT calendar:manage)
        $mcpUser = (object) [
            'type' => 'mcp',
            'profile_id' => 4,
            'tenant_id' => 5,
            'principal_kind' => \Whity\Mcp\Auth\AgentScopeGrant::AGENT_KIND,
            'agent_principal_id' => 'agent:7',
            'scope' => ['tools:call', 'calendar:settings', 'grant:calendar:settings=allow', 'grant:calendar:manage=off'],
        ];

        $denied = McpCallerScope::runAs($mcpUser, static fn (): array => $setup->call('POST', '/api/calendar/services', ['name' => ['en' => 'Haircut']]));
        self::assertSame(403, $denied['status']);
        self::assertNull($seen->user);

        $permitsDenied = McpCallerScope::runAs($mcpUser, static fn (): bool => $setup->permits('POST', '/api/calendar/services'));
        self::assertFalse($permitsDenied);

        // Active MCP caller must be restored to null after runAs() completes
        self::assertNull(McpCallerScope::active());

        // An MCP agent holding calendar:manage IS allowed, and downstream sees type='mcp' (not 'setup')
        $allowedMcpUser = (object) [
            'type' => 'mcp',
            'profile_id' => 4,
            'tenant_id' => 5,
            'principal_kind' => \Whity\Mcp\Auth\AgentScopeGrant::AGENT_KIND,
            'agent_principal_id' => 'agent:7',
            'scope' => ['tools:call', 'calendar:manage', 'grant:calendar:manage=allow', 'grant:calendar:settings=off'],
        ];
        $allowed = McpCallerScope::runAs($allowedMcpUser, static fn (): array => $setup->call('POST', '/api/calendar/services', ['name' => ['en' => 'Haircut']]));
        self::assertSame(201, $allowed['status']);
        self::assertIsObject($seen->user);
        self::assertSame('mcp', $seen->user->type ?? null);
        self::assertFalse(McpCallerScope::permits($seen->user, 'calendar:settings', false));
        self::assertTrue(McpCallerScope::permits($seen->user, 'calendar:manage', false));
    }

    /** McpCallerScope::runAs() must restore previous state even if the callback throws. */
    public function testRunAsRestoresPreviousCallerOnException(): void
    {
        $mcpUser = (object) ['type' => 'mcp', 'scope' => []];
        $caughtMsg = '';
        try {
            McpCallerScope::runAs($mcpUser, static function (): void {
                self::assertSame('mcp', McpCallerScope::active()->type ?? null);
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            $caughtMsg = $e->getMessage();
        }
        self::assertSame('boom', $caughtMsg);
        self::assertNull(McpCallerScope::active());
    }
}
