<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use Whity\Mcp\Auth\AgentScopeGrant;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\McpExposure;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolSurface;
use Whity\OpenAPI\CoreApiSchemas;

/**
 * Which routes the MCP server offers agents (ADR-0006 §4, WHIT-695).
 */
final class McpExposureTest extends TestCase
{
    public function testGatedRoutesAreExposed(): void
    {
        self::assertTrue(McpExposure::exposes(['requiredPermission' => 'users:read', 'requiredRole' => null, 'schema' => []]));
        self::assertTrue(McpExposure::exposes(['requiredPermission' => null, 'requiredRole' => 'admin', 'schema' => []]));
    }

    public function testUngatedRoutesAreNotExposed(): void
    {
        self::assertFalse(McpExposure::exposes(['requiredPermission' => null, 'requiredRole' => null, 'schema' => ['summary' => 'x']]));
        self::assertFalse(McpExposure::exposes(['requiredPermission' => '', 'requiredRole' => '', 'schema' => null]));
        self::assertFalse(McpExposure::exposes([]));
    }

    public function testUngatedRoutesMayOptIn(): void
    {
        self::assertTrue(McpExposure::exposes(['requiredPermission' => null, 'requiredRole' => null, 'schema' => ['mcp' => true]]));
        // Only a real true opts in; a truthy string is a typo, not a decision.
        self::assertFalse(McpExposure::exposes(['requiredPermission' => null, 'requiredRole' => null, 'schema' => ['mcp' => 'yes']]));
    }

    /**
     * The core surface, end to end: session and credential machinery,
     * public endpoints and webhooks stay off; the self-authorizing opt-ins
     * stay on.
     */
    public function testCoreRoutesKeepCredentialMachineryOffTheAgentSurface(): void
    {
        $exposed = [];
        foreach (CoreApiSchemas::routes() as $route) {
            $exposed[$route['method'] . ' ' . $route['path']] = McpExposure::exposes($route);
        }

        foreach ([
            'POST /api/login',
            'POST /api/auth/refresh',
            'POST /api/auth/2fa/disable',
            'PATCH /api/me',
            'POST /api/me/emails',
            'DELETE /api/me/identities/{id:\d+}',
            'POST /api/auth/password/reset',
            'POST /api/payments/webhook/{provider}',
            'POST /api/billing/webhook',
            'GET /api/public/forms/{slug}',
            'POST /api/public/chat-webhooks/{secret}',
            'GET /api/health',
            // WHIT-1505: agents look at a webhook's state and log, and change nothing.
            'POST /api/connections/webhooks',
            'PATCH /api/connections/webhooks/{id:\d+}',
            'POST /api/connections/webhooks/{id:\d+}/secret',
            'POST /api/connections/webhooks/{id:\d+}/test',
            // WHIT-1518: agents read payments, and never move money.
            'POST /api/payments/intents',
            'POST /api/payments/intents/{id:\d+}/capture',
            'POST /api/payments/intents/{id:\d+}/void',
            'POST /api/payments/intents/{id:\d+}/refunds',
            'POST /api/payments/intents/{id:\d+}/refunds/{refund:\d+}/settle',
            'PATCH /api/payments/gateways/{gateway}',
            'POST /api/webhooks/payments/{gateway}',
            // WHIT-2060: a channel's credentials are a person's to type.
            'PUT /api/notification-settings/{channel}/credentials',
            // A calendar feed address is a credential of its own.
            'POST /api/calendar/staff/{profileId:\d+}/feed',
            'DELETE /api/calendar/staff/{profileId:\d+}/feed',
            // WHIT-1778: only a person lets a role read visit records.
            'GET /api/roles/{id:\d+}/given-permissions',
            'POST /api/roles/{id:\d+}/given-permissions/identity-check',
            'POST /api/roles/{id:\d+}/given-permissions',
            'POST /api/roles/{id:\d+}/given-permissions/people/identity-check',
            'POST /api/roles/{id:\d+}/given-permissions/people',
            // WHIT-1365: people manage their own workspaces; agents don't.
            'GET /api/me/workspaces',
            'PATCH /api/me/workspaces/{workspaceId:\d+}',
            'POST /api/me/workspaces/invitations/{id:\d+}/accept',
            'POST /api/me/workspaces/{workspaceId:\d+}/invitations',
            'GET /api/me/workspaces/{workspaceId:\d+}/leave',
            'POST /api/me/workspaces/{workspaceId:\d+}/leave/identity-check',
            'POST /api/me/workspaces/{workspaceId:\d+}/leave',
            'GET /api/me/workspaces/{workspaceId:\d+}/export',
            'POST /api/me/workspaces/{workspaceId:\d+}/export',
            'GET /api/me/workspaces/{workspaceId:\d+}/export/{id:\d+}/file',
            'POST /api/me/workspaces/{workspaceId:\d+}/owners/offers',
            'DELETE /api/me/workspaces/{workspaceId:\d+}/owners/{profileId:\d+}',
            // WHIT-802: the authorization server's workspace lookup.
            'GET /api/oauth/workspaces',
            // WHIT-2340: the sign-in provider's own calls, and the operator's counts.
            'POST /api/oauth/link',
            'GET /api/identity/people',
            'GET /api/settings/ai-app-match',
            // WHIT-1519: only a person signs a workspace up to a platform, or takes it off one.
            'POST /api/platform/signup/{handle:[a-z0-9-]+}',
            'POST /api/platform/signup/{handle:[a-z0-9-]+}/uploads',
            'POST /api/platform/membership/{id:\d+}/accept',
            'POST /api/platform/membership/{id:\d+}/decline',
            'POST /api/platform/leave',
            'POST /api/platform/membership/payment',
            'POST /api/platform/membership/payment/refresh',
            'GET /api/public/platforms/{handle}',
            // WHIT-2071: they know only the browser's sign-in, and hold more than an app may see.
            'GET /api/me',
            'GET /api/me/notifications',
            'GET /api/me/notifications/unread-count',
            'POST /api/me/notifications/read-all',
            'POST /api/me/notifications/{id:\d+}/read',
            'GET /api/me/notification-preferences',
            'PUT /api/me/notification-preferences',
            'GET /api/me/notification-summary',
            'GET /api/me/inbox',
            'GET /api/me/inbox/sources',
            // WHIT-2357: a reviewer's own answer, the decision, and the whole form of everybody's.
            'POST /api/route-opinions/{id:\d+}/answer',
            'GET /api/routes/{routeId:\d+}/decide',
            'POST /api/routes/{routeId:\d+}/move-to',
            'POST /api/routes/{routeId:\d+}/remind',
            'GET /api/routes/{routeId:\d+}/notes',
        ] as $hidden) {
            self::assertArrayHasKey($hidden, $exposed, "route moved: {$hidden}");
            self::assertFalse($exposed[$hidden], "should not be offered to agents: {$hidden}");
        }

        foreach ([
            'GET /api/me/capabilities',
            'GET /api/platform/vendors',
            'POST /api/platform/vendors/{id:\d+}/approve',
            'GET /api/platform/membership',
            'POST /api/data-types/{type}/{id}/trash',
            'POST /api/documents/{id:\d+}/routes/{routeId:\d+}/actions',
            // WHIT-2357: reviewing applications.
            'GET /api/me/reviews/queue',
            'GET /api/routes/{routeId:\d+}/opinions',
            'POST /api/routes/{routeId:\d+}/opinions',
            'POST /api/routes/{routeId:\d+}/opinion-notes',
            'GET /api/routes/{routeId:\d+}/ask',
            'GET /api/routes/{routeId:\d+}/send-back',
            'GET /api/routes/{routeId:\d+}/pass-on',
            'GET /api/users',
            'GET /api/connections/webhooks',
            'GET /api/payments/intents',
            'GET /api/connections/webhooks/{id:\d+}/deliveries',
        ] as $shown) {
            self::assertTrue($exposed[$shown] ?? false, "should be offered to agents: {$shown}");
        }
    }

    /**
     * WHIT-2071: a call through MCP carries no cookie and no session token, only the
     * caller on `$request->user`. A route offered without a gate whose handler never
     * looks there refuses every app, every time, as `get_api_me_inbox` did.
     */
    public function testARouteOfferedWithoutAGateCanKnowAnMcpCaller(): void
    {
        $root    = dirname(__DIR__, 3);
        $index   = (string) file_get_contents($root . '/public/index.php');
        $checked = 0;
        foreach (CoreApiSchemas::routes() as $route) {
            if (($route['schema']['mcp'] ?? null) !== true || $route['requiredPermission'] !== null || $route['requiredRole'] !== null) {
                continue;
            }
            $key  = $route['method'] . ' ' . $route['path'];
            $call = "/register\\('" . $route['method'] . "',\\s*'" . preg_quote($route['path'], '/') . "',\\s*\\[\\$(\\w+),/";
            self::assertSame(1, preg_match($call, $index, $handler), "no registration found for {$key}");
            self::assertSame(1, preg_match('/\\$' . $handler[1] . '\\s*=\\s*new\\s+\\\\?([\\w\\\\]+)\\(/', $index, $class), "no handler class found for {$key}");
            $name = str_contains($class[1], '\\') ? $class[1] : $this->importedAs($index, $class[1]);
            self::assertTrue(class_exists($name), "{$name} for {$key}");
            $source = (string) file_get_contents((string) (new \ReflectionClass($name))->getFileName());
            self::assertStringContainsString('->user', $source, "{$key} is offered to AI apps, but its handler never reads the caller an MCP call carries");
            $checked++;
        }
        self::assertGreaterThan(15, $checked);
    }

    private function importedAs(string $source, string $short): string
    {
        return preg_match('/^use ([\\w\\\\]+\\\\' . $short . ');/m', $source, $use) === 1 ? $use[1] : $short;
    }

    /** Q4: which version an agent reads is decided in document_read, so the editor's own read is a person's. */
    public function testAnAgentReadsADocumentOnlyThroughDocumentRead(): void
    {
        $deriver = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), null, static fn (string $m): null => null);
        $agent   = new McpPrincipal(1, 1, 1, AgentScopeGrant::AGENT_KIND, ['tools:call'], 'jti-writer');
        $reads   = static function (string $tool) use ($deriver, $agent): bool {
            $meta = $deriver->toolFor($tool)['_meta'] ?? [];

            return AgentScopeGrant::permitsRead($agent, 'documents:read', $meta[ToolSurface::META_AGENT_POLICY] ?? null);
        };

        self::assertTrue($reads('document_read'));
        self::assertFalse($reads('get_api_document_sources_id'));
        self::assertTrue($deriver->isExposed('get_api_document_sources_id'), 'a person\'s own app still reads it');
    }

    /**
     * WHIT-802: the workspace lookup is for the OAuth authorization server,
     * authorised by its signing key. It is derived like every declared route
     * but must never reach tools/list, which offers only exposed tools.
     */
    public function testTheOAuthWorkspaceLookupIsNeverAnMcpTool(): void
    {
        ToolDeriver::clearCache();
        $deriver = new ToolDeriver(CoreApiSchemas::routes(), CoreApiSchemas::components(), null, static fn (string $m): null => null);

        $found = 0;
        foreach ($deriver->deriveTools() as $tool) {
            $declaration = $deriver->findDeclarationByName((string) $tool['name']);
            if (($declaration['path'] ?? null) === '/api/oauth/workspaces') {
                $found++;
                self::assertFalse($deriver->isExposed((string) $tool['name']), 'the OAuth workspace lookup must not be an MCP tool');
            }
        }
        ToolDeriver::clearCache();

        self::assertSame(1, $found, 'the route is declared, so the check above is not vacuous');
    }
}
