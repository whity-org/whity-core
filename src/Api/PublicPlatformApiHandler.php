<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Http\RequestHost;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\PlatformCategories;
use Whity\Core\Platform\PlatformInput;
use Whity\Core\Platform\Platforms;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;

/**
 * `GET /api/public/platforms/{handle}`, unauthenticated: a platform as anyone may
 * see it (WHIT-1519, design section 45 §4.2, SU.1): its name, its workspace's
 * brand, what it says about itself, its categories, and whether it takes
 * applications. Nothing of its vendors, rules or plans.
 *
 * The workspace comes from the path alone and is checked against the Host, as on
 * the booking page. An unknown handle, a workspace without a platform, a draft
 * and a paused one are the same 404.
 */
final class PublicPlatformApiHandler
{
    public function __construct(
        private readonly Platforms $platforms,
        private readonly PlatformCategories $categories,
        private readonly TenantHostRepository $tenants,
        private readonly HostResolver $hosts,
        private readonly SharedStoreInterface $store,
        private readonly ?BrandingService $branding = null,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        $ip = ClientIp::fromRequest($request);
        $limited = $ip === null || $ip === '' ? null : RateLimits::publicPlatformPerAddress()->take($this->store, 'platform:page:' . ClientIp::countingKey($ip));
        if ($limited !== null) {
            return $limited;
        }
        try {
            $tenantId = $this->tenants->findIdBySlug(strtolower($params['handle'] ?? ''));
            $host = $this->hosts->resolveTenantIdByHost(RequestHost::fromRequest($request));
            $platform = $tenantId === null || $tenantId <= 0 || ($host !== null && $host !== $tenantId) ? null : $this->platforms->live($tenantId);
            if ($tenantId === null || $platform === null) {
                return Response::error('This page is not available', 404);
            }
            if (TenantContext::getTenantId() !== $tenantId) {
                TenantContext::setTenantId($tenantId);
            }

            return Response::json(['data' => PlatformInput::answer([
                'handle' => $platform['handle'],
                'name' => $platform['name'],
                'about' => $platform['about'],
                'takes_applications' => $platform['join_mode'] !== 'closed',
                'joins_at_once' => $platform['join_mode'] === 'open',
                'categories' => array_map(
                    static fn (array $c): array => ['key' => $c['key'], 'name' => $c['name'], 'level' => $c['level']],
                    $this->categories->list($platform['id'])
                ),
                'brand' => $this->branding?->forPublicPage($tenantId, $this->tenants->findNameById($tenantId) ?? $platform['handle']),
            ])])->withHeaders(['Cache-Control' => 'public, no-cache']);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PublicPlatformApiHandler] failed', $e);

            return Response::error('Something went wrong. Please try again.', 500);
        }
    }
}
