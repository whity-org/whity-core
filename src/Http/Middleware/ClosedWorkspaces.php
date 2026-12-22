<?php

declare(strict_types=1);

namespace Whity\Http\Middleware;

use Whity\Core\ApiKeys\ActiveApiKey;
use Whity\Core\Tenant\TenantContext;
use Whity\Core\Tenant\WorkspaceClosedException;
use Whity\Core\Tenant\WorkspaceLifecycle;
use Whity\Core\Tenant\WorkspaceOwners;
use Whity\Sdk\Http\Request;
use Whity\Sdk\Http\Response;

/**
 * Refuses every way into a workspace that is closing or deleted (WHIT-1368).
 *
 * Every entry point (a session, an API key, a connected app, the data feed, a
 * public page or link) says which workspace it is for with
 * {@see TenantContext::setTenantId()}. This middleware puts a gate there while
 * the request runs, so an entry point added later is refused without knowing
 * about any of this. An entry point that never sets the context asks with
 * {@see TenantContext::assertOpen()}.
 *
 * What still passes while it is closing:
 *
 *  - an owner's session, for reading;
 *  - any member's session on {@see self::ALWAYS}: who they are, their other
 *    workspaces, switching, signing out. These don't touch the workspace's
 *    data, and a route under /me/workspaces checks the workspace in its path.
 *
 * The refusal is remembered as well as thrown: several public handlers turn any
 * exception into a general answer, and this one has to be the right one.
 *
 * Outermost, so nothing runs before it is in place. What it holds is the
 * request's and is cleared after each one, as a worker serves many.
 */
final class ClosedWorkspaces
{
    /** Path prefixes, matched on whole segments. */
    private const ALWAYS = [
        '/api/v1/auth',
        '/api/v1/me/workspaces',
        '/api/v1/me/capabilities',
    ];

    /** Senders that try again later, so they are told to. */
    private const TRY_LATER = '~^/api/v1/(public/messages/inbound|public/chat-webhooks|public/wallet-cards)/|/webhooks?(/|$)~';

    private ?Request $request = null;
    private ?int $refused = null;

    public function __construct(private readonly WorkspaceLifecycle $lifecycle, private readonly WorkspaceOwners $owners)
    {
    }

    /** @param callable(Request): Response $next */
    public function handle(Request $request, callable $next): Response
    {
        $this->request = $request;
        $this->refused = null;
        TenantContext::useGate($this->ask(...));
        try {
            $response = $next($request);
            $refused = $this->refused();

            return $refused === null ? $response : $this->answer($request, $refused);
        } catch (WorkspaceClosedException $e) {
            return $this->answer($request, $e->tenantId);
        } finally {
            TenantContext::useGate(null);
            $this->request = null;
            $this->refused = null;
        }
    }

    /** The workspace {@see self::ask()} refused while the request ran. */
    private function refused(): ?int
    {
        return $this->refused;
    }

    /** @throws WorkspaceClosedException */
    private function ask(int $tenantId): void
    {
        $state = $this->lifecycle->stateOf($tenantId)['state'];
        if ($state === WorkspaceLifecycle::ACTIVE || $this->passes($tenantId, $state)) {
            return;
        }
        $this->refused = $tenantId;

        throw new WorkspaceClosedException($tenantId);
    }

    private function passes(int $tenantId, string $state): bool
    {
        $profileId = $this->sessionIn($tenantId);
        if ($profileId === null || $this->request === null) {
            return false;
        }
        $path = self::path($this->request);
        if ($path === '/api/v1/me') {
            return $this->isRead();
        }
        foreach (self::ALWAYS as $prefix) {
            if ($path === $prefix || str_starts_with($path, $prefix . '/')) {
                return true;
            }
        }

        return $state === WorkspaceLifecycle::CLOSING && $this->isRead() && $this->owners->isOwner($tenantId, $profileId);
    }

    private function isRead(): bool
    {
        return in_array(strtoupper((string) $this->request?->getMethod()), ['GET', 'HEAD'], true);
    }

    /** The person, when this is their own session and it is in this workspace. Never an API key. */
    private function sessionIn(int $tenantId): ?int
    {
        $claims = $this->request?->getAttribute(Request::ATTR_JWT_CLAIMS);
        if (!is_array($claims) || ActiveApiKey::current() !== null || (int) ($claims['active_tenant_id'] ?? -1) !== $tenantId) {
            return null;
        }
        $profileId = $claims['profile_id'] ?? null;

        return is_int($profileId) || (is_string($profileId) && ctype_digit($profileId)) ? (int) $profileId : null;
    }

    private function answer(Request $request, int $tenantId): Response
    {
        $claims = $request->getAttribute(Request::ATTR_JWT_CLAIMS);
        $profileId = is_array($claims) ? (int) ($claims['profile_id'] ?? 0) : 0;
        if ($profileId > 0) {
            $told = $this->lifecycle->refusalFor($tenantId, $profileId);
            if ($told !== null) {
                return Response::error($told['message'], 403, $told['more'])->withHeaders(['Cache-Control' => 'no-store']);
            }
        }
        $path = self::path($request);
        if (preg_match(self::TRY_LATER, $path) === 1) {
            return Response::error('This workspace is not taking messages right now', 503)->withHeaders(['Retry-After' => '3600', 'Cache-Control' => 'no-store']);
        }
        if ($path === '/mcp' || str_starts_with($path, '/mcp/')) {
            return Response::error('This workspace is closed to connected apps', 403)->withHeaders(['Cache-Control' => 'no-store']);
        }

        return Response::error('This page is no longer available', 404)->withHeaders(['Cache-Control' => 'no-store']);
    }

    private static function path(Request $request): string
    {
        $path = parse_url($request->getPath(), PHP_URL_PATH);

        return is_string($path) ? $path : $request->getPath();
    }
}
