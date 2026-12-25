<?php

declare(strict_types=1);

namespace Whity\Http\Middleware;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Whity\Core\Subscription\SubscriptionDecision;
use Whity\Core\Subscription\SubscriptionService;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * The payment wall (WC-billing).
 *
 * Runs AFTER EnforceTenantIsolation (so TenantContext is populated) and asks
 * {@see SubscriptionService::decide()} whether a LAPSED tenant's request may
 * proceed. On a block it short-circuits with 402 Payment Required + an
 * `X-Subscription-Status` header (and an optional `Link` to the billing page);
 * on a warn it lets the request through but stamps the same status header so the
 * UI can nudge; otherwise it is transparent.
 *
 * Never-block invariants (all belt-and-suspenders on top of the ones baked into
 * SubscriptionService::decide):
 *   - Public / unauthenticated routes: TenantContext is unresolved (null) → pass.
 *   - The SYSTEM tenant (0): pass — the operator is never walled.
 *   - The billing / subscription-management routes ($exemptPrefixes): pass, so an
 *     admin can always reach the page to pay / upgrade even when lapsed. Payment
 *     can happen externally, so the upgrade path must never be behind the wall.
 *
 * A master `$enabled` flag (env BILLING_WALL_ENABLED) makes the whole layer a
 * pass-through — an operator emergency off switch. Worker-safe: holds only
 * boot-scoped config; all state is read per request from the subscription store.
 */
final class PaymentWall
{
    /** What an AI app is told instead of a 402. */
    public const CALL_REFUSED = 'This workspace\'s plan has ended, so this can\'t run. Someone who manages billing can renew it on the website, in Billing.';

    private const WRITE_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

    /**
     * The paths a LOCKED tenant must still reach, or the wall is a deadlock.
     *
     * Named here rather than written inline at the composition root because
     * every entry is a deliberate hole in an access control, and a list nobody
     * can point at is a list nobody reviews. The test that pins it is the only
     * thing standing between this and a fourth entry added in passing.
     *
     * Each one exists because WITHOUT IT THE TENANT CAN NEVER STOP BEING
     * LOCKED:
     *
     *  - `/api/v1/subscription`, `/api/v1/billing` — where paying happens. Wall
     *    these and the payment that would lift the wall can never be made.
     *  - `/api/v1/payments/webhook/` — where a provider tells us they were paid.
     *    Wall it and a tenant who HAS paid stays locked, having paid.
     *  - `/api/v1/payments/intents/` — payments the tenant's own customers have
     *    already started: capture, check, cancel, refund. Not a deadlock, but it
     *    is the customers' money. The slash keeps a NEW payment walled, like the
     *    tenant's other work ({@see self::isExempt()}).
     *  - `/api/v1/me/capabilities` — what the caller may do. This one is subtler
     *    and it is the one that actually shipped broken: the billing screen asks
     *    it to decide whether to show a "pay" button, so walling it produced a
     *    reachable billing page telling the workspace owner they did not have
     *    permission to pay. Read-only, and about the caller themselves.
     *  - `/api/v1/auth/switch-tenant` — how a person gets INTO (or out of) a
     *    lapsed workspace at all. It is a session call, not workspace data: the
     *    handler re-checks the active membership in the target itself. Walled,
     *    the owner of an expired workspace could never open it to reach
     *    Billing, and someone sitting in one could never leave (2026-11-22,
     *    Sunrise Org. on app.whity.dev).
     *  - `/api/v1/me/workspaces` — My workspaces (WHIT-1365): which workspaces
     *    the person has, and how to open one's Billing. These routes act in the
     *    workspace their PATH names, not the active one, so each applies this
     *    wall to that workspace itself ({@see self::refusalFor()}). A lapsed
     *    active workspace must not lock a person out of their others.
     *
     * NARROW ON PURPOSE. These are matched as PREFIXES, so `/api/v1/me` would
     * unwall notifications, emails, inbox and preferences in one stroke.
     *
     * @var list<string>
     */
    public const DEADLOCK_EXEMPT_PREFIXES = [
        '/api/v1/subscription',
        '/api/v1/billing',
        '/api/v1/payments/webhook/',
        '/api/v1/payments/intents/',
        '/api/v1/me/capabilities',
        '/api/v1/auth/switch-tenant',
        '/api/v1/me/workspaces',
    ];

    private SubscriptionService $subscriptions;
    private bool $enabled;
    /** @var list<string> Path prefixes (full versioned, e.g. /api/v1/subscription) never walled. */
    private array $exemptPrefixes;
    private ?string $billingUrl;
    private LoggerInterface $logger;

    /**
     * @param list<string> $exemptPrefixes Billing/subscription-management route prefixes always allowed.
     * @param string|null  $billingUrl     Optional deployment billing URL for the 402 `Link` header.
     */
    public function __construct(
        SubscriptionService $subscriptions,
        bool $enabled = true,
        array $exemptPrefixes = [],
        ?string $billingUrl = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->subscriptions = $subscriptions;
        $this->enabled = $enabled;
        $this->exemptPrefixes = $exemptPrefixes;
        $this->billingUrl = ($billingUrl !== null && $billingUrl !== '') ? $billingUrl : null;
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param callable(Request): Response $next
     */
    public function handle(Request $request, callable $next): Response
    {
        if (!$this->enabled) {
            return $next($request);
        }

        $tenantId = TenantContext::getTenantId();
        // Public / unauthenticated (tenant unresolved) or the system tenant → never wall.
        if ($tenantId === null || $tenantId === SubscriptionService::SYSTEM_TENANT_ID) {
            return $next($request);
        }
        // Billing / subscription-management routes are always reachable so an admin
        // can pay / upgrade even when the tenant is lapsed.
        if ($this->isExempt($request)) {
            return $next($request);
        }

        $isWrite = in_array(strtoupper($request->getMethod()), self::WRITE_METHODS, true);
        $decision = $this->subscriptions->decide($tenantId, $isWrite);

        if (!$decision->allowed) {
            return $this->refuse($request, $tenantId, $decision);
        }

        $response = $next($request);

        // Allowed-but-lapsed → stamp an advisory header so the UI can nudge.
        if ($decision->warn && $decision->status !== null) {
            return $response->withHeaders(['X-Subscription-Status' => $decision->status]);
        }

        return $response;
    }

    /**
     * The wall for a workspace a route names in its path, rather than the
     * active one (WHIT-1365). Null when the request may go on.
     */
    public function refusalFor(Request $request, int $tenantId, bool $isWrite): ?Response
    {
        if (!$this->enabled || $tenantId === SubscriptionService::SYSTEM_TENANT_ID) {
            return null;
        }
        $decision = $this->subscriptions->decide($tenantId, $isWrite);

        return $decision->allowed ? null : $this->refuse($request, $tenantId, $decision);
    }

    /**
     * Whether an AI app's call may go on in this workspace. A call at the MCP
     * endpoint is one request whose workspace is known only after this
     * middleware ran, so the tool and resource handlers ask here, per call:
     * the same decision and the same exempt paths as the website's. `$path` is
     * null for a tool that has no route.
     */
    public function allowsCall(int $tenantId, bool $isWrite, ?string $path = null): bool
    {
        if ($path !== null && $this->isExempt(new Request('GET', $path))) {
            return true;
        }

        return $this->refusalFor(new Request($isWrite ? 'POST' : 'GET', $path ?? '/mcp'), $tenantId, $isWrite) === null;
    }

    private function refuse(Request $request, int $tenantId, SubscriptionDecision $decision): Response
    {
        $this->logBlock($request, $tenantId, $decision);

        return Response::error('Payment Required', 402, ['status' => $decision->status])
            ->withHeaders($this->blockHeaders($decision));
    }

    private function isExempt(Request $request): bool
    {
        if ($this->exemptPrefixes === []) {
            return false;
        }
        $path = parse_url($request->getPath(), PHP_URL_PATH);
        $path = is_string($path) ? $path : $request->getPath();

        foreach ($this->exemptPrefixes as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
            // A prefix that ends in a slash names what already exists: its list may be read, nothing may be added to it.
            if ($path . '/' === $prefix && !in_array(strtoupper($request->getMethod()), self::WRITE_METHODS, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, string>
     */
    private function blockHeaders(SubscriptionDecision $decision): array
    {
        $headers = [];
        if ($decision->status !== null) {
            $headers['X-Subscription-Status'] = $decision->status;
        }
        if ($this->billingUrl !== null) {
            $headers['Link'] = '<' . $this->billingUrl . '>; rel="payment"';
        }

        return $headers;
    }

    private function logBlock(Request $request, int $tenantId, SubscriptionDecision $decision): void
    {
        $path = parse_url($request->getPath(), PHP_URL_PATH);

        $this->logger->warning('Payment wall blocked request', [
            'event'     => 'payment_wall.blocked',
            'tenant_id' => $tenantId,
            'status'    => $decision->status,
            'mode'      => $decision->mode,
            'method'    => $request->getMethod(),
            'path'      => is_string($path) ? $path : $request->getPath(),
        ]);
    }
}
