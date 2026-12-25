<?php

declare(strict_types=1);

namespace Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\SchemaFromMigrations;
use Whity\Auth\JwtParser;
use Whity\Auth\RoleChecker;
use Whity\Auth\TokenValidator;
use Whity\Core\Router;
use Whity\Core\Settings\GlobalSettingsRepository;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Settings\TenantSettingsRepository;
use Whity\Core\Subscription\SubscriptionRepository;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\TenantContext;
use Whity\Http\Middleware\EnforceTenantIsolation;
use Whity\Http\Middleware\PaymentWall;
use Whity\Mcp\Auth\McpPrincipal;
use Whity\Mcp\Auth\McpScope;
use Whity\Mcp\JsonRpc\Dispatcher;
use Whity\Mcp\Resources\ResourcesReadHandler;
use Whity\Mcp\Tools\AuthoredToolRegistry;
use Whity\Mcp\Tools\ToolDeriver;
use Whity\Mcp\Tools\ToolsCallHandler;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * Integration tests for {@see PaymentWall} (WC-billing) over a real subscription
 * store. Proves the never-block invariants (system tenant, public/unauth, billing
 * routes), the 402 short-circuit + headers, block_writes read/write asymmetry, the
 * warn header, and the master off switch.
 */
final class PaymentWallRealEngineTest extends TestCase
{
    private const TENANT = 1;
    private const BILLING_URL = 'https://app.example/billing';

    private PDO $pdo;
    private SubscriptionService $subscriptions;

    /** @var callable(Request): Response A spy $next that records whether it ran. */
    private $next;
    private bool $nextCalled = false;

    protected function setUp(): void
    {
        $this->pdo = SchemaFromMigrations::make(true);
        $this->pdo->exec("INSERT INTO tenants (id, name, slug) VALUES (1, 'a', 'a')");
        $settings = new SettingsService(new GlobalSettingsRepository($this->pdo), new TenantSettingsRepository($this->pdo));
        $this->subscriptions = new SubscriptionService(new SubscriptionRepository($this->pdo), $settings);

        $this->next = function (Request $r): Response {
            $this->nextCalled = true;
            return new Response(200, 'ok');
        };
    }

    protected function tearDown(): void
    {
        ToolDeriver::clearCache();
        TenantContext::reset();
    }

    private function wall(bool $enabled = true): PaymentWall
    {
        return new PaymentWall(
            $this->subscriptions,
            enabled: $enabled,
            exemptPrefixes: ['/api/v1/subscription'],
            billingUrl: self::BILLING_URL,
        );
    }

    private function dispatch(string $method, string $path, ?int $ctxTenant): Response
    {
        TenantContext::reset();
        if ($ctxTenant !== null) {
            TenantContext::setTenantId($ctxTenant);
        }
        $this->nextCalled = false;
        return $this->wall()->handle(new Request($method, $path), $this->next);
    }

    private function lapse(string $mode): void
    {
        $this->subscriptions->setSubscription(self::TENANT, [
            'status' => SubscriptionService::STATUS_EXPIRED,
            'enforcement_mode' => $mode,
        ]);
    }

    // ── the deadlock list, as the app actually wires it ─────────────────────

    /**
     * EVERY EXEMPT PATH IS A PATH A LOCKED TENANT MUST REACH.
     *
     * The tests below build a wall with their own exempt list, which means none
     * of them can see the list the APPLICATION uses. That gap shipped a bug: the
     * billing page was exempt and reachable, and the endpoint it asks "may this
     * caller pay?" was not — so the owner of a locked workspace was told they
     * did not have permission to pay.
     *
     * So this exercises the real constant, through the wall, on the harshest
     * enforcement mode there is.
     */
    public function testEveryDeadlockExemptPathSurvivesTheStrictestWall(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);

        foreach (PaymentWall::DEADLOCK_EXEMPT_PREFIXES as $prefix) {
            TenantContext::reset();
            TenantContext::setTenantId(self::TENANT);
            $this->nextCalled = false;

            $wall = new PaymentWall(
                $this->subscriptions,
                enabled: true,
                exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES,
                billingUrl: self::BILLING_URL,
            );
            $res = $wall->handle(new Request('GET', $prefix), $this->next);

            self::assertSame(
                200,
                $res->getStatusCode(),
                "a locked tenant must still reach {$prefix}, or the wall is a deadlock"
            );
        }
    }

    /**
     * In the order the app runs them: the workspace check, then the wall. A
     * provider's message names no workspace, so the wall lets it through.
     */
    public function testAProvidersMessagesArriveWhileEverythingElseIsBlocked(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);
        $jwt = new JwtParser('a-test-secret-of-at-least-32-chars');
        $workspace = new EnforceTenantIsolation($jwt);
        $wall = new PaymentWall($this->subscriptions, enabled: true, exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES, billingUrl: self::BILLING_URL);
        $status = function (string $path, array $headers = []) use ($workspace, $wall): int {
            TenantContext::reset();

            return $workspace->handle(new Request('POST', $path, $headers), fn (Request $r): Response => $wall->handle($r, $this->next))->getStatusCode();
        };

        self::assertSame(200, $status('/api/v1/webhooks/payments/example'));
        self::assertSame(200, $status('/api/v1/payments/webhook/example'));

        $signedIn = ['Authorization' => 'Bearer ' . $jwt->create(['profile_id' => 5, 'active_tenant_id' => self::TENANT])];
        self::assertSame(402, $status('/api/v1/payments/intents', $signedIn));
        self::assertSame(200, $status('/api/v1/payments/intents/7/refunds', $signedIn));
    }

    /** Money already due can still arrive or go back; a new payment waits for the plan. */
    public function testALockedWorkspaceFinishesItsPaymentsButStartsNone(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);
        $wall = new PaymentWall($this->subscriptions, enabled: true, exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES, billingUrl: self::BILLING_URL);
        $status = function (string $method, string $path) use ($wall): int {
            TenantContext::reset();
            TenantContext::setTenantId(self::TENANT);

            return $wall->handle(new Request($method, $path), $this->next)->getStatusCode();
        };

        foreach ([
            ['POST', '/api/v1/payments/webhook/example'],
            ['GET', '/api/v1/payments/intents'],
            ['GET', '/api/v1/payments/intents/7'],
            ['POST', '/api/v1/payments/intents/7/capture'],
            ['POST', '/api/v1/payments/intents/7/check'],
            ['POST', '/api/v1/payments/intents/7/void'],
            ['POST', '/api/v1/payments/intents/7/dealt-with'],
            ['POST', '/api/v1/payments/intents/7/refunds'],
            ['POST', '/api/v1/payments/intents/7/refunds/3/settle'],
        ] as [$method, $path]) {
            self::assertSame(200, $status($method, $path), $method . ' ' . $path);
        }
        foreach ([['POST', '/api/v1/payments/intents'], ['GET', '/api/v1/payments/gateways'], ['PATCH', '/api/v1/payments/gateways/example']] as [$method, $path]) {
            self::assertSame(402, $status($method, $path), $method . ' ' . $path);
        }
    }

    /**
     * AND THE ONE THAT SHIPPED BROKEN, NAMED. A regression here is not a failing
     * request — it is a billing page that loads, lists prices, and refuses to
     * let the workspace owner buy any of them.
     */
    public function testALockedTenantCanStillLearnWhatItMayDo(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);

        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->nextCalled = false;

        $wall = new PaymentWall(
            $this->subscriptions,
            enabled: true,
            exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES,
            billingUrl: self::BILLING_URL,
        );
        $res = $wall->handle(new Request('GET', '/api/v1/me/capabilities'), $this->next);

        self::assertSame(200, $res->getStatusCode());
        self::assertTrue($this->nextCalled, 'the request must actually reach the handler');
    }

    /**
     * THE LIST STAYS NARROW. These are matched as PREFIXES, so an entry of
     * `/api/v1/me` would unwall notifications, emails, inbox and preferences in
     * one stroke — a slice of the product nobody reviewed, opened by a string
     * that looks like a typo fix.
     */
    public function testTheExemptListDoesNotUnwallTheRestOfTheProduct(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);

        // `/api/v1/me` is deliberately NOT in this list. It looks like the
        // obvious sibling to check, and asserting it here would encode a false
        // belief about production: EnforceTenantIsolation treats that exact path
        // as public, so it never carries a tenant context and the wall passes it
        // regardless of what this list says. Verified against the deployment —
        // these three answer 402 for a walled tenant and `/api/v1/me` answers
        // 200.
        foreach (['/api/v1/me/notifications', '/api/v1/me/emails', '/api/v1/me/inbox', '/api/v1/documents'] as $path) {
            TenantContext::reset();
            TenantContext::setTenantId(self::TENANT);
            $this->nextCalled = false;

            $wall = new PaymentWall(
                $this->subscriptions,
                enabled: true,
                exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES,
                billingUrl: self::BILLING_URL,
            );
            $res = $wall->handle(new Request('GET', $path), $this->next);

            self::assertSame(402, $res->getStatusCode(), "{$path} must stay behind the wall");
        }
    }

    // ── never-block invariants ──────────────────────────────────────────────

    public function testSystemTenantIsNeverWalled(): void
    {
        // Even with a (hypothetical) lapsed state, ctx tenant 0 always passes.
        $res = $this->dispatch('POST', '/api/v1/things', 0);
        self::assertSame(200, $res->getStatusCode());
        self::assertTrue($this->nextCalled);
    }

    public function testPublicRouteWithUnresolvedTenantPasses(): void
    {
        $res = $this->dispatch('POST', '/api/v1/login', null);
        self::assertSame(200, $res->getStatusCode());
        self::assertTrue($this->nextCalled);
    }

    public function testNoSubscriptionPasses(): void
    {
        $res = $this->dispatch('POST', '/api/v1/things', self::TENANT);
        self::assertSame(200, $res->getStatusCode());
        self::assertTrue($this->nextCalled);
    }

    public function testBillingRouteAlwaysReachableEvenWhenBlocked(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);
        $res = $this->dispatch('POST', '/api/v1/subscription/upgrade', self::TENANT);
        self::assertSame(200, $res->getStatusCode(), 'the upgrade path must never be behind the wall');
        self::assertTrue($this->nextCalled);
    }

    // ── enforcement ─────────────────────────────────────────────────────────

    public function testBlockAllReturns402WithHeaders(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);
        $res = $this->dispatch('GET', '/api/v1/things', self::TENANT);

        self::assertSame(402, $res->getStatusCode());
        self::assertFalse($this->nextCalled, 'downstream handler must not run');
        $headers = $res->getHeaders();
        self::assertSame(SubscriptionService::STATUS_EXPIRED, $headers['x-subscription-status'] ?? null);
        self::assertStringContainsString(self::BILLING_URL, $headers['link'] ?? '');
    }

    public function testBlockWritesBlocksWritesButAllowsReads(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_WRITES);

        self::assertSame(402, $this->dispatch('POST', '/api/v1/things', self::TENANT)->getStatusCode());

        $read = $this->dispatch('GET', '/api/v1/things', self::TENANT);
        self::assertSame(200, $read->getStatusCode());
        self::assertTrue($this->nextCalled);
        self::assertSame(SubscriptionService::STATUS_EXPIRED, $read->getHeaders()['x-subscription-status'] ?? null);
    }

    public function testWarnModeAllowsAndStampsHeader(): void
    {
        $this->lapse(SubscriptionService::MODE_WARN);
        $res = $this->dispatch('POST', '/api/v1/things', self::TENANT);

        self::assertSame(200, $res->getStatusCode());
        self::assertTrue($this->nextCalled);
        self::assertSame(SubscriptionService::STATUS_EXPIRED, $res->getHeaders()['x-subscription-status'] ?? null);
    }

    public function testActiveSubscriptionPasses(): void
    {
        $this->subscriptions->setSubscription(self::TENANT, ['status' => SubscriptionService::STATUS_ACTIVE]);
        $res = $this->dispatch('POST', '/api/v1/things', self::TENANT);
        self::assertSame(200, $res->getStatusCode());
        self::assertArrayNotHasKey('x-subscription-status', $res->getHeaders());
    }

    // ── AI apps ─────────────────────────────────────────────────────────────

    /** A call at the MCP endpoint meets the same wall as the website's requests. */
    public function testAnAiAppsCallsMeetTheSameWall(): void
    {
        $ran = [];
        $call = $this->mcp($ran);

        $this->lapse(SubscriptionService::MODE_BLOCK_WRITES);
        self::assertArrayHasKey('result', $call('tools/call', ['name' => 'notes_list']));
        self::assertArrayHasKey('result', $call('tools/call', ['name' => 'stock_count']));
        self::assertSame(PaymentWall::CALL_REFUSED, $call('tools/call', ['name' => 'notes_create'])['error']['message'] ?? null);
        self::assertSame(PaymentWall::CALL_REFUSED, $call('tools/call', ['name' => 'stock_recount'])['error']['message'] ?? null);
        self::assertSame(['notes read', 'stock read'], $ran);

        $ran = [];
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);
        foreach (['notes_list', 'notes_create', 'stock_count', 'stock_recount'] as $tool) {
            self::assertSame(PaymentWall::CALL_REFUSED, $call('tools/call', ['name' => $tool])['error']['message'] ?? null, $tool);
        }
        self::assertSame(PaymentWall::CALL_REFUSED, $call('resources/read', ['uri' => 'whity-api:///api/v1/notes'])['error']['message'] ?? null);
        self::assertSame([], $ran);

        self::assertArrayHasKey('result', $call('tools/call', ['name' => 'plan_show']), 'a locked workspace can still see its plan');
        self::assertSame(['plan read'], $ran);
    }

    public function testAnAiAppsCallsRunWhileThePlanIsPaid(): void
    {
        $ran = [];
        $call = $this->mcp($ran);
        $call('tools/call', ['name' => 'notes_create']);
        $call('resources/read', ['uri' => 'whity-api:///api/v1/notes']);

        self::assertSame(['notes write', 'notes read'], $ran);
    }

    /** @return iterable<string, array{0: array{status: string, current_period_end?: string, grace_until?: string, enforcement_mode: string}|null, 1: list<string>}> the plan, and what is refused */
    public static function plans(): iterable
    {
        $changes = ['notes_create', 'notes_check', 'payment_start'];
        $expired = static fn (string $mode): array => ['status' => SubscriptionService::STATUS_EXPIRED, 'enforcement_mode' => $mode];
        yield 'free: no plan at all' => [null, []];
        yield 'paid' => [['status' => SubscriptionService::STATUS_ACTIVE, 'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL], []];
        yield 'trial still running' => [['status' => SubscriptionService::STATUS_TRIALING, 'current_period_end' => '2999-01-01 00:00:00', 'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL], []];
        yield 'trial over' => [['status' => SubscriptionService::STATUS_TRIALING, 'current_period_end' => '2020-01-01 00:00:00', 'enforcement_mode' => SubscriptionService::MODE_BLOCK_WRITES], $changes];
        yield 'late, still allowed' => [['status' => SubscriptionService::STATUS_PAST_DUE, 'grace_until' => '2999-01-01 00:00:00', 'enforcement_mode' => SubscriptionService::MODE_BLOCK_ALL], []];
        yield 'ended, only told' => [$expired(SubscriptionService::MODE_WARN), []];
        yield 'ended, limited to reading' => [$expired(SubscriptionService::MODE_BLOCK_WRITES), $changes];
        yield 'ended, locked' => [$expired(SubscriptionService::MODE_BLOCK_ALL), ['notes_list', ...$changes]];
    }

    /**
     * What the website refuses is refused to an AI app, and what it allows runs.
     *
     * @param array{status: string, current_period_end?: string, grace_until?: string, enforcement_mode: string}|null $plan
     * @param list<string> $refused
     */
    #[DataProvider('plans')]
    public function testAnAiAppGetsTheAnswerOfTheSamePressOnTheScreen(?array $plan, array $refused): void
    {
        if ($plan !== null) {
            $this->subscriptions->setSubscription(self::TENANT, $plan);
        }
        $ran  = [];
        $call = $this->mcp($ran);
        $wall = new PaymentWall($this->subscriptions, exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES);

        $web = $app = [];
        foreach ([
            'notes_list'      => ['GET', '/api/v1/notes'],
            'notes_create'    => ['POST', '/api/v1/notes'],
            // Labelled read-only, but the website counts every POST as a change.
            'notes_check'     => ['POST', '/api/v1/notes/check'],
            'plan_show'       => ['GET', '/api/v1/subscription'],
            'plan_renew'      => ['POST', '/api/v1/subscription/renew'],
            'payment_list'    => ['GET', '/api/v1/payments/intents'],
            'payment_start'   => ['POST', '/api/v1/payments/intents'],
            'payment_capture' => ['POST', '/api/v1/payments/intents/7/capture'],
        ] as $tool => [$method, $path]) {
            TenantContext::reset();
            TenantContext::setTenantId(self::TENANT);
            if ($wall->handle(new Request($method, $path), $this->next)->getStatusCode() === 402) {
                $web[] = $tool;
            }
            $ran    = [];
            $answer = $call('tools/call', ['name' => $tool, 'arguments' => $tool === 'payment_capture' ? ['id' => 7] : []]);
            if (($answer['error']['message'] ?? null) === PaymentWall::CALL_REFUSED) {
                $app[] = $tool;
                self::assertSame([], $ran, $tool);
            } else {
                self::assertArrayHasKey('result', $answer, $tool);
                self::assertCount(1, $ran, $tool);
            }
        }

        self::assertSame($refused, $web, 'the website');
        self::assertSame($web, $app, 'the AI app');
    }

    /**
     * The MCP endpoint as the application wires it, with a few tools.
     *
     * @param list<string> $ran what the handlers ran
     * @return \Closure(string, array<string, mixed>): array<string, mixed>
     */
    private function mcp(array &$ran): \Closure
    {
        ToolDeriver::clearCache();
        $does = static function (string $what) use (&$ran): \Closure {
            return static function () use (&$ran, $what): Response {
                $ran[] = $what;

                return Response::json(['data' => $what]);
            };
        };
        $router = new Router('/v1');
        $router->register('GET', '/api/notes', $does('notes read'), null, null, 'notes:read', ['operationId' => 'notes_list', 'summary' => 'List notes']);
        $router->register('POST', '/api/notes', $does('notes write'), null, null, 'notes:write', ['operationId' => 'notes_create', 'summary' => 'Add a note']);
        $router->register('GET', '/api/subscription', $does('plan read'), null, null, 'billing:view', ['operationId' => 'plan_show', 'summary' => 'The plan']);

        $router->register('POST', '/api/notes/check', $does('notes checked'), null, null, 'notes:read', ['operationId' => 'notes_check', 'summary' => 'Check the notes', 'mcp_annotations' => ['readOnlyHint' => true]]);
        $router->register('POST', '/api/subscription/renew', $does('plan renewed'), null, null, 'billing:manage', ['operationId' => 'plan_renew', 'summary' => 'Renew the plan']);
        $router->register('GET', '/api/payments/intents', $does('payments read'), null, null, 'payments:view', ['operationId' => 'payment_list', 'summary' => 'List payments']);
        $router->register('POST', '/api/payments/intents', $does('payment started'), null, null, 'payments:manage', ['operationId' => 'payment_start', 'summary' => 'Start a payment']);
        $router->register('POST', '/api/payments/intents/{id:\d+}/capture', $does('payment captured'), null, null, 'payments:manage', [
            'operationId' => 'payment_capture', 'summary' => 'Capture a payment',
            'parameters'  => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
        ]);

        $authored = new AuthoredToolRegistry();
        foreach (['stock_count' => 'stock read', 'stock_recount' => 'stock write'] as $name => $what) {
            self::assertNull($authored->register([
                'name' => $name, 'description' => 'Count a shelf.', 'inputSchema' => ['type' => 'object', 'properties' => []],
                'handler' => static function () use (&$ran, $what): array {
                    $ran[] = $what;

                    return ['ran' => $what];
                },
                'requiredPermission' => 'stock:read', 'annotations' => ['readOnlyHint' => $name === 'stock_count'],
            ], 'Stock'));
        }

        $roles = $this->createStub(RoleChecker::class);
        $roles->method('hasPermissionForProfile')->willReturn(true);
        $tokens = $this->createStub(TokenValidator::class);
        $tokens->method('validateBearerForMcp')->willReturn(new McpPrincipal(101, 101, self::TENANT, 'session', McpScope::CAPABILITIES, 'jti-app'));
        $wall  = new PaymentWall($this->subscriptions, exemptPrefixes: PaymentWall::DEADLOCK_EXEMPT_PREFIXES);
        $tools = new ToolsCallHandler(new ToolDeriver([], [], $router, static fn (string $m): null => null), $router, $roles, $tokens, authoredTools: $authored);
        $tools->setPaymentWall($wall);
        $dispatcher = new Dispatcher([
            'tools/call'     => $tools,
            'resources/read' => new ResourcesReadHandler($router, $roles, $tokens, paymentWall: $wall),
        ], $tokens);

        return static function (string $method, array $params) use ($dispatcher): array {
            TenantContext::reset();

            return (array) json_decode($dispatcher->handle((string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params]), 'bearer'), true);
        };
    }

    public function testDisabledWallPassesEverything(): void
    {
        $this->lapse(SubscriptionService::MODE_BLOCK_ALL);
        TenantContext::reset();
        TenantContext::setTenantId(self::TENANT);
        $this->nextCalled = false;

        $res = $this->wall(enabled: false)->handle(new Request('POST', '/api/v1/things'), $this->next);
        self::assertSame(200, $res->getStatusCode());
        self::assertTrue($this->nextCalled);
    }
}
