<?php

declare(strict_types=1);

namespace Tests\Unit\Mcp\Tools;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Audit\AuditContext;
use Whity\Core\Audit\AuditLoggerInterface;
use Whity\Core\Router;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\ConnectedApps;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\JsonRpc\ErrorCode;
use Whity\Mcp\JsonRpc\McpException;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
// Core route handlers type-hint the narrower Whity\Core\Request (not the SDK
// base), so the test doubles do too — a synthesized SDK request would TypeError
// on every real handler (WC-mcp-toolcall regression guard).
use Whity\Core\Request;
use Whity\Sdk\Http\Response;
use Whity\Sdk\Mcp\CallingApp;

/**
 * TDD tests for ToolsCallHandler (WC-2e6944d5).
 *
 * Verifies per-call execution: principal resolution, TenantContext setup,
 * RoleChecker enforcement, HTTP Request synthesis, and MCP result wrapping.
 */
final class ToolsCallHandlerTest extends TestCase
{
    private const BEARER    = 'test.bearer.token';
    private const USER_ID   = 7;
    private const TENANT_ID = 3;

    private Router $router;
    private ToolDeriver $toolDeriver;
    /** @var MockObject&RoleChecker */
    private RoleChecker $roleChecker;
    /** @var MockObject&TokenValidator */
    private TokenValidator $tokenValidator;
    private ToolsCallHandler $handler;
    private ?Request $lastRequest = null;

    protected function setUp(): void
    {
        ToolDeriver::clearCache();

        $this->router = new Router(''); // no version prefix in unit tests

        // Handlers capture the last synthesized request for assertion
        $this->lastRequest = null;
        $captureAndOk = function (Request $req, array $params): Response {
            $this->lastRequest = $req;
            return Response::json(['ok' => true, 'params' => $params]);
        };
        $echoBody = function (Request $req, array $params): Response {
            $this->lastRequest = $req;
            return Response::json((array) json_decode($req->getBody(), true));
        };

        $this->router->registerUnversioned('GET', '/api/things', function (): Response {
            return Response::json(['items' => []]);
        });
        $this->router->registerUnversioned('PATCH', '/api/things/{id:\d+}', $captureAndOk, null, null, 'things:write');
        $this->router->registerUnversioned('DELETE', '/api/things/{id:\d+}', $captureAndOk, 'admin');
        $this->router->registerUnversioned('POST', '/api/things', $echoBody);
        $this->router->registerUnversioned('GET', '/api/bad', function (): Response {
            return Response::error('Something went wrong', 500);
        });

        $this->router->registerUnversioned('GET', '/api/things/{id:\d+}/file', static fn (Request $req, array $params): Response => new Response(
            200,
            "%PDF-1.7\n\xE2\xE3\xCF\xD3" . ((string) $params['id'] === '9' ? str_repeat("\xFF", 5 * 1024 * 1024) : ''),
            ['Content-Type' => 'application/pdf; charset=binary', 'Content-Disposition' => 'inline; filename="report.pdf"'],
        ));

        $declarations = [
            ['method' => 'GET',    'path' => '/api/things/{id:\d+}/file', 'schema' => ['summary' => 'Download a file', 'operationId' => 'downloadThingFile', 'mcp' => true]],
            ['method' => 'GET',    'path' => '/api/things',          'schema' => ['summary' => 'List things', 'mcp' => true]],
            ['method' => 'PATCH',  'path' => '/api/things/{id:\d+}', 'schema' => ['summary' => 'Update thing']],
            ['method' => 'DELETE', 'path' => '/api/things/{id:\d+}', 'schema' => ['summary' => 'Delete thing']],
            ['method' => 'POST',   'path' => '/api/things',          'schema' => [
                'summary' => 'Create thing',
                'mcp'     => true,
                'request' => [
                    'type'       => 'object',
                    'required'   => ['name'],
                    'properties' => ['name' => ['type' => 'string']],
                ],
            ]],
            ['method' => 'GET',    'path' => '/api/bad',             'schema' => ['summary' => 'Bad route', 'mcp' => true]],
        ];

        // The Router is passed so the deriver sees the gates registered there,
        // as it does in production: the declarations carry only schemas.
        $this->toolDeriver = new ToolDeriver($declarations, [], $this->router);

        $this->roleChecker    = $this->createMock(RoleChecker::class);
        $this->tokenValidator = $this->createMock(TokenValidator::class);

        $principal = new McpPrincipal(self::USER_ID, self::USER_ID, self::TENANT_ID, 'user', ['tools:call'], 'jti-abc');
        $this->tokenValidator->method('validateBearerForMcp')->willReturn($principal);

        $this->handler = new ToolsCallHandler(
            $this->toolDeriver,
            $this->router,
            $this->roleChecker,
            $this->tokenValidator,
        );

        TenantContext::setTenantId(self::TENANT_ID);
    }

    protected function tearDown(): void
    {
        TenantContext::reset();
        ToolDeriver::clearCache();
    }

    // ── Param validation ──────────────────────────────────────────────────────

    public function testInvoke_throwsInvalidParams_whenParamsNull(): void
    {
        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::INVALID_PARAMS);

        ($this->handler)(null, self::BEARER);
    }

    public function testInvoke_throwsInvalidParams_whenNameKeyMissing(): void
    {
        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::INVALID_PARAMS);

        ($this->handler)(['arguments' => []], self::BEARER);
    }

    public function testInvoke_throwsInvalidParams_whenNameIsEmpty(): void
    {
        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::INVALID_PARAMS);

        ($this->handler)(['name' => '', 'arguments' => []], self::BEARER);
    }

    // ── Tool lookup ───────────────────────────────────────────────────────────

    public function testInvoke_throwsMethodNotFound_forUnknownToolName(): void
    {
        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::METHOD_NOT_FOUND);

        ($this->handler)(['name' => 'nonexistent_tool', 'arguments' => []], self::BEARER);
    }

    // ── Permission enforcement ────────────────────────────────────────────────

    public function testInvoke_throwsForbidden_whenRequiredPermissionNotGranted(): void
    {
        $this->roleChecker->expects($this->once())
            ->method('hasPermissionForProfile')
            ->with(self::USER_ID, 'things:write', self::TENANT_ID)
            ->willReturn(false);

        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::FORBIDDEN);

        ($this->handler)(['name' => 'patch_api_things_id', 'arguments' => ['id' => 5]], self::BEARER);
    }

    public function testInvoke_throwsForbidden_whenRequiredRoleNotGranted(): void
    {
        $this->roleChecker->expects($this->once())
            ->method('hasRoleForProfile')
            ->with(self::USER_ID, 'admin', self::TENANT_ID)
            ->willReturn(false);

        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::FORBIDDEN);

        ($this->handler)(['name' => 'delete_api_things_id', 'arguments' => ['id' => 5]], self::BEARER);
    }

    public function testInvoke_doesNotCallRoleChecker_whenNoPermissionRequired(): void
    {
        $this->roleChecker->expects($this->never())->method('hasPermissionForProfile');
        $this->roleChecker->expects($this->never())->method('hasRoleForProfile');

        ($this->handler)(['name' => 'get_api_things', 'arguments' => []], self::BEARER);
    }

    // ── Successful invocation ─────────────────────────────────────────────────

    public function testInvoke_callsHandler_andReturnsMcpResultFormat(): void
    {
        $result = ($this->handler)(['name' => 'get_api_things', 'arguments' => []], self::BEARER);

        self::assertIsArray($result);
        self::assertFalse($result['isError']);
        self::assertCount(1, $result['content']);
        self::assertSame('text', $result['content'][0]['type']);
        self::assertIsString($result['content'][0]['text']);
    }

    public function testInvoke_callsHandler_whenPermissionGranted(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        $result = ($this->handler)([
            'name'      => 'patch_api_things_id',
            'arguments' => ['id' => 9],
        ], self::BEARER);

        self::assertFalse($result['isError']);
    }

    public function testInvoke_callsHandler_whenRoleGranted(): void
    {
        $this->roleChecker->method('hasRoleForProfile')->willReturn(true);

        $result = ($this->handler)([
            'name'      => 'delete_api_things_id',
            'arguments' => ['id' => 2],
        ], self::BEARER);

        self::assertFalse($result['isError']);
    }

    // ── Request synthesis ─────────────────────────────────────────────────────

    public function testInvoke_substitutesPathParam_inSynthesizedRequestPath(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        ($this->handler)([
            'name'      => 'patch_api_things_id',
            'arguments' => ['id' => 42],
        ], self::BEARER);

        self::assertNotNull($this->lastRequest);
        self::assertStringContainsString('/42', $this->lastRequest->getPath());
    }

    public function testInvoke_putsRemainingArgs_inJsonBody_forPostRequest(): void
    {
        ($this->handler)([
            'name'      => 'post_api_things',
            'arguments' => ['name' => 'Widget'],
        ], self::BEARER);

        self::assertNotNull($this->lastRequest);
        self::assertStringContainsString('"name"', $this->lastRequest->getBody());
        self::assertStringContainsString('Widget', $this->lastRequest->getBody());
    }

    public function testInvoke_doesNotIncludePathParam_inBody(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        ($this->handler)([
            'name'      => 'patch_api_things_id',
            'arguments' => ['id' => 7, 'name' => 'Updated'],
        ], self::BEARER);

        self::assertNotNull($this->lastRequest);
        // Path param 'id' must not appear in the request body
        $body = (array) json_decode($this->lastRequest->getBody(), true);
        self::assertArrayNotHasKey('id', $body);
        self::assertArrayHasKey('name', $body);
    }

    public function testInvoke_setsJwtClaims_onSynthesizedRequest(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        ($this->handler)([
            'name'      => 'patch_api_things_id',
            'arguments' => ['id' => 1],
        ], self::BEARER);

        self::assertNotNull($this->lastRequest);
        // The synthesized request must be the core subclass every handler expects,
        // not the SDK base (WC-mcp-toolcall).
        self::assertInstanceOf(Request::class, $this->lastRequest);
        $claims = $this->lastRequest->getAttribute(Request::ATTR_JWT_CLAIMS);
        self::assertIsArray($claims);
        // Canonical, post-identity-cutover claims handlers read the caller from.
        self::assertSame(self::USER_ID, $claims['profile_id']);
        self::assertSame(self::TENANT_ID, $claims['active_tenant_id']);
        // Legacy aliases retained for back-compat.
        self::assertSame(self::USER_ID, $claims['user_id']);
        self::assertSame(self::TENANT_ID, $claims['tenant_id']);
    }

    public function testInvoke_namesNoAppWhenTheHostDoesNotKnowIt(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);
        $call = ['name' => 'patch_api_things_id', 'arguments' => ['id' => 1]];

        ($this->handler)($call, self::BEARER);
        self::assertNotNull($this->lastRequest);
        self::assertNull(CallingApp::of($this->lastRequest));
    }

    public function testInvoke_tellsTheRouteWhichAppIsCalling(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        $db = new \PDO('sqlite::memory:', null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE mcp_connected_apps (id INTEGER PRIMARY KEY, tenant_id INT, profile_id INT, app_key TEXT, name TEXT, kind TEXT, address TEXT,
                   first_used_at TEXT, last_used_at TEXT, revoked_at TEXT, revoked_by TEXT, refused_at TEXT, asks_first BOOLEAN NOT NULL DEFAULT TRUE, scope TEXT, scope_issued_at INT, UNIQUE (tenant_id, profile_id, app_key))');
        $apps = new ConnectedApps($db);
        $apps->admit(new McpPrincipal(self::USER_ID, self::USER_ID, self::TENANT_ID, 'user', ['tools:call'], 'jti-abc'), 'Claude', null);
        $handler = new ToolsCallHandler($this->toolDeriver, $this->router, $this->roleChecker, $this->tokenValidator, connectedApps: $apps);
        $handler(['name' => 'patch_api_things_id', 'arguments' => ['id' => 1]], self::BEARER);

        self::assertNotNull($this->lastRequest);
        $app = CallingApp::of($this->lastRequest);
        self::assertSame([1, 'Claude', 'user'], [$app?->id, $app?->name, $app?->kind]);

        // A person's own request never names an app, whatever its claims hold.
        $web = new Request('GET', '/api/things', [], '');
        $web->setAttribute(Request::ATTR_JWT_CLAIMS, ['type' => 'access', CallingApp::CLAIM => $app]);
        self::assertNull(CallingApp::of($web));
    }

    public function testInvoke_setsUserObject_onSynthesizedRequest(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        ($this->handler)([
            'name'      => 'patch_api_things_id',
            'arguments' => ['id' => 1],
        ], self::BEARER);

        self::assertNotNull($this->lastRequest);
        self::assertNotNull($this->lastRequest->user);
        $userVars = get_object_vars($this->lastRequest->user);
        // Handlers read the caller off the canonical profile_id (post-cutover);
        // the legacy user_id alias is retained.
        self::assertSame(self::USER_ID, $userVars['profile_id']);
        self::assertSame(self::USER_ID, $userVars['user_id']);
    }

    // ── Argument schema validation (WC-b570dccd) ─────────────────────────────

    // WHIT-710: a bad argument is a tool execution error the model can read
    // and fix, not a protocol error a client may never show it.

    public function testInvoke_returnsToolError_whenRequiredArgMissing(): void
    {
        // POST /api/things declares 'name' as required in its request schema
        $result = ($this->handler)(['name' => 'post_api_things', 'arguments' => []], self::BEARER);

        self::assertTrue($result['isError']);
        self::assertStringContainsString('Invalid arguments for post_api_things: Missing required argument: name.', $result['content'][0]['text']);
        self::assertStringContainsString('name (string, required)', $result['content'][0]['text'], 'the expected arguments are listed');
        self::assertNull($this->lastRequest, 'the route handler never runs');
    }

    public function testInvoke_returnsToolError_whenIntegerPathArgIsNonNumericString(): void
    {
        // PATCH /api/things/{id:\d+} declares 'id' as type integer (from path constraint)
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        $result = ($this->handler)(['name' => 'patch_api_things_id', 'arguments' => ['id' => 'not-a-number']], self::BEARER);

        self::assertTrue($result['isError']);
        self::assertStringContainsString("Argument 'id' must be an integer", $result['content'][0]['text']);
        self::assertNull($this->lastRequest);
    }

    public function testInvoke_coercesDigitString_toIntegerForPathParam(): void
    {
        // "42" as a string should be coerced to int 42 before path substitution
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(true);

        $result = ($this->handler)([
            'name'      => 'patch_api_things_id',
            'arguments' => ['id' => '42'],
        ], self::BEARER);

        self::assertFalse($result['isError']);
        self::assertNotNull($this->lastRequest);
        self::assertStringContainsString('/42', $this->lastRequest->getPath());
    }

    public function testInvoke_returnsToolError_whenArrayPassedForScalarField(): void
    {
        // POST /api/things: 'name' is type string — passing an array is invalid
        $result = ($this->handler)(['name' => 'post_api_things', 'arguments' => ['name' => ['evil']]], self::BEARER);

        self::assertTrue($result['isError']);
        self::assertStringContainsString("Argument 'name' must be a string, got array", $result['content'][0]['text']);
        self::assertNull($this->lastRequest);
    }

    public function testInvoke_authoredToolArgumentsAreToolErrorsToo(): void
    {
        $ran = false;
        $registry = new \Whity\Mcp\Tools\AuthoredToolRegistry();
        self::assertNull($registry->register([
            'name'        => 'close_period',
            'description' => 'Close a period.',
            'inputSchema' => ['type' => 'object', 'required' => ['period_id'], 'properties' => ['period_id' => ['type' => 'integer']]],
            'handler'     => static function () use (&$ran): array {
                $ran = true;
                return [];
            },
            'open'        => true,
        ], 'Periods'));
        $handler = new ToolsCallHandler($this->toolDeriver, $this->router, $this->roleChecker, $this->tokenValidator, authoredTools: $registry);

        $result = ($handler)(['name' => 'close_period', 'arguments' => ['period_id' => 'last']], self::BEARER);

        self::assertTrue($result['isError']);
        self::assertSame(
            "Invalid arguments for close_period: Argument 'period_id' must be an integer. Expected: period_id (integer, required).",
            $result['content'][0]['text'],
        );
        self::assertFalse($ran);
    }

    public function testInvoke_authoredToolIsToldItsTenantAndCaller(): void
    {
        // #1419: without this a plugin's tool could only scope its queries by
        // reaching into TenantContext, a core internal.
        $seen = null;
        $registry = new \Whity\Mcp\Tools\AuthoredToolRegistry();
        self::assertNull($registry->register([
            'name'        => 'list_periods',
            'description' => 'List periods.',
            'inputSchema' => ['type' => 'object'],
            'handler'     => static function (array $arguments, \Whity\Sdk\Mcp\McpToolContext $context) use (&$seen): array {
                $seen = $context;
                return ['tenant' => $context->tenantId];
            },
            'open'        => true,
        ], 'Periods'));
        $handler = new ToolsCallHandler($this->toolDeriver, $this->router, $this->roleChecker, $this->tokenValidator, authoredTools: $registry);

        $result = ($handler)(['name' => 'list_periods', 'arguments' => []], self::BEARER);

        self::assertArrayNotHasKey('isError', $result);
        self::assertInstanceOf(\Whity\Sdk\Mcp\McpToolContext::class, $seen);
        self::assertSame(self::TENANT_ID, $seen->tenantId);
        self::assertSame(self::USER_ID, $seen->profileId);
    }

    public function testInvoke_aPersonsCallSaysAPersonIsCalling(): void
    {
        $seen = $this->contextFor(null);

        self::assertSame(\Whity\Sdk\Mcp\McpToolContext::ACTOR_PERSON, $seen->actorKind);
        self::assertFalse($seen->isAgent());
        self::assertSame('user', $seen->principalKind);
        self::assertNull($seen->agentId);
        self::assertNull($seen->agentName);
        self::assertNull($seen->subject);
    }

    public function testInvoke_anAgentsCallSaysWhichAgentForWhichPerson(): void
    {
        // SDK 1.59 (WHIT-837): so a tool can record "agent X for person Y".
        // An authored tool is a write for agents (WHIT-912), so the call runs
        // as one a person approved.
        $seen = $this->contextFor(new McpPrincipal(
            self::USER_ID, self::USER_ID, self::TENANT_ID, 'ai-agent', ['tools:call'], 'oauth-agent:abc',
            agentName: 'Whity Builder', subject: 'wid-sub-42',
        ), approved: true);

        self::assertTrue($seen->isAgent());
        self::assertSame(self::USER_ID, $seen->profileId, 'the person it acts for');
        self::assertSame('ai-agent', $seen->principalKind);
        self::assertSame('oauth-agent:abc', $seen->agentId);
        self::assertSame('Whity Builder', $seen->agentName);
        self::assertSame('wid-sub-42', $seen->subject);
    }

    private function contextFor(?McpPrincipal $principal, bool $approved = false): \Whity\Sdk\Mcp\McpToolContext
    {
        $seen     = null;
        $registry = new \Whity\Mcp\Tools\AuthoredToolRegistry();
        self::assertNull($registry->register([
            'name'        => 'who_calls',
            'description' => 'Say who calls.',
            'inputSchema' => ['type' => 'object'],
            'handler'     => static function (array $arguments, \Whity\Sdk\Mcp\McpToolContext $context) use (&$seen): array {
                $seen = $context;
                return [];
            },
            'open'        => true,
            'annotations' => ['readOnlyHint' => true],
        ], 'Periods'));
        $tokens = $this->tokenValidator;
        if ($principal !== null) {
            $tokens = $this->createMock(TokenValidator::class);
            $tokens->method('validateBearerForMcp')->willReturn($principal);
        }
        $handler = new ToolsCallHandler($this->toolDeriver, $this->router, $this->roleChecker, $tokens, authoredTools: $registry);

        $result = $approved && $principal !== null
            ? $handler->runApproved($principal, 'who_calls', [])
            : ($handler)(['name' => 'who_calls', 'arguments' => []], self::BEARER);

        self::assertIsArray($result);
        self::assertArrayNotHasKey('isError', $result);
        self::assertInstanceOf(\Whity\Sdk\Mcp\McpToolContext::class, $seen);
        return $seen;
    }

    public function testInvoke_authoredHandlerWrittenForAnOlderSdkStillRuns(): void
    {
        // Handlers written for SDK 1.43-1.45 take only the arguments.
        $registry = new \Whity\Mcp\Tools\AuthoredToolRegistry();
        self::assertNull($registry->register([
            'name'        => 'close_period',
            'description' => 'Close a period.',
            'inputSchema' => ['type' => 'object'],
            'handler'     => static fn (array $arguments): array => ['closed' => true],
            'open'        => true,
        ], 'Periods'));
        $handler = new ToolsCallHandler($this->toolDeriver, $this->router, $this->roleChecker, $this->tokenValidator, authoredTools: $registry);

        $result = ($handler)(['name' => 'close_period', 'arguments' => []], self::BEARER);

        self::assertArrayNotHasKey('isError', $result);
        self::assertSame(['closed' => true], json_decode($result['content'][0]['text'], true));
    }

    public function testInvoke_unknownToolStaysAProtocolError(): void
    {
        // The spec keeps an unknown tool a protocol error at the top level.
        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::METHOD_NOT_FOUND);

        ($this->handler)(['name' => 'no_such_tool', 'arguments' => []], self::BEARER);
    }

    // ── Error result wrapping ─────────────────────────────────────────────────

    public function testInvoke_returnsIsErrorTrue_whenHandlerReturnsErrorResponse(): void
    {
        $result = ($this->handler)(['name' => 'get_api_bad', 'arguments' => []], self::BEARER);

        self::assertIsArray($result);
        self::assertTrue($result['isError']);
        self::assertCount(1, $result['content']);
    }

    /** Its bytes in a text block could not be encoded, and the caller got a 502. */
    public function testInvoke_returnsAFileAsAnEmbeddedResource(): void
    {
        $result = ($this->handler)(['name' => 'downloadThingFile', 'arguments' => ['id' => 5]], self::BEARER);

        $this->assertFalse($result['isError']);
        $this->assertStringContainsString('report.pdf', $result['content'][0]['text']);
        $resource = $result['content'][1]['resource'];
        $this->assertSame('application/pdf', $resource['mimeType']);
        $this->assertSame("%PDF-1.7\n\xE2\xE3\xCF\xD3", base64_decode($resource['blob'], true));
    }

    public function testInvoke_saysSoWhenAFileIsTooLargeToHandOver(): void
    {
        $result = ($this->handler)(['name' => 'downloadThingFile', 'arguments' => ['id' => 9]], self::BEARER);

        $this->assertCount(1, $result['content']);
        $this->assertStringContainsString('too large', $result['content'][0]['text']);
    }

    public function testInvoke_returnsIsErrorFalse_forSuccessfulCall(): void
    {
        $result = ($this->handler)(['name' => 'get_api_things', 'arguments' => []], self::BEARER);

        self::assertFalse($result['isError']);
    }

    // ── Audit logging (WC-94526f65) ───────────────────────────────────────────

    public function testSuccessfulCall_recordsAuditLog(): void
    {
        /** @var MockObject&AuditLoggerInterface $audit */
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->expects($this->once())
            ->method('record')
            ->with(
                'mcp.tools.call',
                $this->callback(function (array $opts): bool {
                    return ($opts['tenant_id'] ?? null) === self::TENANT_ID
                        && ($opts['actor_user_id'] ?? null) === self::USER_ID
                        && ($opts['target_type'] ?? null) === 'tool'
                        && ($opts['metadata']['tool'] ?? null) === 'get_api_things';
                }),
            );

        $handler = new ToolsCallHandler(
            $this->toolDeriver,
            $this->router,
            $this->roleChecker,
            $this->tokenValidator,
            auditLogger: $audit,
        );

        ($handler)(['name' => 'get_api_things', 'arguments' => []], self::BEARER);
    }

    public function testAuditLog_keepsWhichFieldsWereSent_neverTheirValues(): void
    {
        $recorded = [];
        /** @var MockObject&AuditLoggerInterface $audit */
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(
            function (string $action, array $opts) use (&$recorded): void {
                $recorded[] = ['action' => $action, 'opts' => $opts];
            }
        );

        $handler = new ToolsCallHandler(
            $this->toolDeriver,
            $this->router,
            $this->roleChecker,
            $this->tokenValidator,
            auditLogger: $audit,
        );

        ($handler)(['name' => 'post_api_things', 'arguments' => ['id' => 5, 'name' => 'made-up', 'password' => 'made-up', 'credentials' => 'made-up', 'made-up@example.test' => 1, 'config' => ['api_key' => 'made-up', 'host' => 'mail.example.test']]], self::BEARER);

        self::assertCount(1, $recorded);
        self::assertStringNotContainsString('made-up', (string) json_encode($recorded));
        $kept = $recorded[0]['opts']['metadata'];
        self::assertSame('post_api_things', $kept['tool']);
        self::assertSame(5, $kept['record']);
        self::assertSame(['name'], $kept['fields'], 'only what the operation declares');
        self::assertSame(5, $kept['other_fields'], 'the rest is counted: a made-up name is the caller\'s text');
    }

    public function testAuditContext_setsActorUserId_afterTokenValidation(): void
    {
        AuditContext::reset();

        $capturedUserId = null;
        $this->router->registerUnversioned('GET', '/api/audit-check', function () use (&$capturedUserId): Response {
            $capturedUserId = AuditContext::getActorUserId();
            return Response::json(['ok' => true]);
        });

        $declarations = [['method' => 'GET', 'path' => '/api/audit-check', 'schema' => ['summary' => 'Audit check', 'mcp' => true]]];
        $deriver = new ToolDeriver($declarations);

        $handler = new ToolsCallHandler($deriver, $this->router, $this->roleChecker, $this->tokenValidator);
        ($handler)(['name' => 'get_api_audit_check', 'arguments' => []], self::BEARER);

        self::assertSame(self::USER_ID, $capturedUserId);

        AuditContext::reset();
    }

    public function testHandlerThrows_stillRecordsAuditLog(): void
    {
        $this->router->registerUnversioned('GET', '/api/throws', static function (): never {
            throw new \RuntimeException('Boom');
        });
        $declarations = [['method' => 'GET', 'path' => '/api/throws', 'schema' => ['summary' => 'Throws', 'mcp' => true]]];
        $deriver = new ToolDeriver($declarations);

        /** @var MockObject&AuditLoggerInterface $audit */
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->expects($this->once())->method('record');

        $handler = new ToolsCallHandler($deriver, $this->router, $this->roleChecker, $this->tokenValidator, auditLogger: $audit);
        $result  = ($handler)(['name' => 'get_api_throws', 'arguments' => []], self::BEARER);

        self::assertTrue($result['isError']);
    }

    /** WHIT-2049: an app that reads `outcome: unknown` doesn't repeat the call by itself. */
    public function testAToolTheDatabaseStoppedAfterASaveSaysTheOutcomeIsUnknown(): void
    {
        foreach ([true, false] as $caught) {
            $router = new Router('');
            $router->registerUnversioned('POST', '/api/stops', static function () use ($caught): Response {
                \Whity\Core\Http\Outcome::done();
                $e = new \PDOException('stopped');
                $e->errorInfo = ['57014', 7, 'stopped'];
                \Whity\Database\QueryLimits::note($e, new \Whity\Database\QueryLimits(25_000, 5_000));
                if ($caught) {
                    return Response::error('Database error', 500);
                }
                throw $e;
            });
            $deriver = new ToolDeriver([['method' => 'POST', 'path' => '/api/stops', 'schema' => ['summary' => 'Stops', 'mcp' => true]]]);
            $handler = new ToolsCallHandler($deriver, $router, $this->roleChecker, $this->tokenValidator);

            $result = ($handler)(['name' => 'post_api_stops', 'arguments' => []], self::BEARER);

            self::assertTrue($result['isError']);
            self::assertStringContainsString('Check whether it was saved', $result['content'][0]['text']);
            self::assertStringContainsString('"outcome":"unknown"', $result['content'][0]['text']);
            \Whity\Database\QueryLimits::takeStopped();
        }
    }

    public function testUnknownTool_doesNotRecordAuditLog(): void
    {
        /** @var MockObject&AuditLoggerInterface $audit */
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->expects($this->never())->method('record');

        $handler = new ToolsCallHandler(
            $this->toolDeriver,
            $this->router,
            $this->roleChecker,
            $this->tokenValidator,
            auditLogger: $audit,
        );

        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::METHOD_NOT_FOUND);
        ($handler)(['name' => 'nonexistent_tool', 'arguments' => []], self::BEARER);
    }

    public function testRbacDenied_stillRecordsAuditLog(): void
    {
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(false);

        /** @var MockObject&AuditLoggerInterface $audit */
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->expects($this->once())->method('record')->with('mcp.tools.call', $this->anything());

        $handler = new ToolsCallHandler(
            $this->toolDeriver,
            $this->router,
            $this->roleChecker,
            $this->tokenValidator,
            auditLogger: $audit,
        );

        $this->expectException(McpException::class);
        $this->expectExceptionCode(ErrorCode::FORBIDDEN);
        ($handler)(['name' => 'patch_api_things_id', 'arguments' => ['id' => 1]], self::BEARER);
    }

    /**
     * WHIT-1763: the entry says how the call ended, how long it took, and nothing it answered.
     *
     * @param array<string, mixed> $expected
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('endings')]
    public function testTheAuditEntrySaysHowTheCallEnded(string $path, array $expected): void
    {
        $this->router->registerUnversioned('GET', '/api/ends-ok', static fn (): Response => Response::json(['said' => 'private words']));
        $this->router->registerUnversioned('GET', '/api/ends-refused', static fn (): Response => Response::json(['error' => 'private words'], 409));
        $this->router->registerUnversioned('GET', '/api/ends-broken', static fn (): Response => Response::json(['error' => 'private words'], 503));
        $this->router->registerUnversioned('GET', '/api/ends-thrown', static function (): never {
            throw new \RuntimeException('private words');
        });
        $this->router->registerUnversioned('GET', '/api/ends-closed', static fn (): Response => Response::json([]), null, null, 'things:never');
        $this->roleChecker->method('hasPermissionForProfile')->willReturn(false);
        $deriver = new ToolDeriver([['method' => 'GET', 'path' => $path, 'schema' => ['summary' => 'Ends', 'mcp' => true]]]);

        $entries = [];
        $audit = $this->createMock(AuditLoggerInterface::class);
        $audit->method('record')->willReturnCallback(static function (string $action, array $opts) use (&$entries): void {
            $entries[] = $opts['metadata'];
        });
        $handler = new ToolsCallHandler($deriver, $this->router, $this->roleChecker, $this->tokenValidator, auditLogger: $audit);
        try {
            ($handler)(['name' => 'get_' . str_replace(['/', '-'], '_', ltrim($path, '/')), 'arguments' => []], self::BEARER);
        } catch (McpException $e) {
            self::assertSame(ErrorCode::FORBIDDEN, $e->errorCode);
        }

        self::assertCount(1, $entries);
        self::assertSame($expected, array_intersect_key($entries[0], ['outcome' => 1, 'status' => 1]));
        self::assertGreaterThanOrEqual(0, $entries[0]['duration_ms']);
        self::assertStringNotContainsString('private words', (string) json_encode($entries));
    }

    /** @return iterable<string, array{string, array<string, mixed>}> */
    public static function endings(): iterable
    {
        yield 'worked' => ['/api/ends-ok', ['outcome' => 'ok', 'status' => 200]];
        yield 'the operation said no' => ['/api/ends-refused', ['outcome' => 'refused', 'status' => 409]];
        yield 'the operation broke' => ['/api/ends-broken', ['outcome' => 'error', 'status' => 503]];
        yield 'it threw' => ['/api/ends-thrown', ['outcome' => 'error', 'status' => 500]];
        yield 'not allowed' => ['/api/ends-closed', ['outcome' => 'refused']];
    }
}
