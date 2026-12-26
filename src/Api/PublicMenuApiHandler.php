<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Branding\BrandingService;
use Whity\Core\Branding\HostResolver;
use Whity\Core\Branding\TenantHostRepository;
use Whity\Core\Catalogue\CatalogueRejectedException;
use Whity\Core\Catalogue\ListingMedia;
use Whity\Core\Catalogue\Menu;
use Whity\Core\Http\RequestHost;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\RateLimit\ClientIp;
use Whity\Core\RateLimit\RateLimitRule;
use Whity\Core\RateLimit\RateLimits;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsRegistry;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Store\SharedStoreInterface;
use Whity\Core\Tenant\TenantContext;

/**
 * A workspace's menu, for anyone (WHIT-1520, design section 45 §6.5).
 * Unauthenticated and read-only.
 *
 *   GET /api/v1/public/menu/{workspace}              the menu, the hours and the brand
 *   GET /api/v1/public/menu/{workspace}/photos/{id}  a photo of something on it
 *
 * The workspace comes only from the path, checked against the Host as the
 * booking page's is. An unknown workspace, one whose menu page is off and a
 * Host naming another workspace all get the same 404. Per-address limits are
 * counted before anything is looked up.
 */
final class PublicMenuApiHandler
{
    private const NOT_FOUND = 'This menu is not available';

    public function __construct(
        private readonly Menu $menu,
        private readonly ListingMedia $media,
        private readonly SettingsService $settings,
        private readonly TenantHostRepository $tenants,
        private readonly HostResolver $hosts,
        private readonly SharedStoreInterface $store,
        private readonly BrandingService $branding,
    ) {
    }

    /** @param array<string, string> $params */
    public function menu(Request $request, array $params): Response
    {
        return $this->guard($request, 'menu:page:', RateLimits::publicMenuPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params);

            return Response::json(['data' => [
                'workspace' => ['name' => $workspace['name'], 'slug' => $workspace['slug']],
                'brand' => $this->branding->forPublicPage($workspace['id'], $workspace['name']),
            ] + $this->menu->read($workspace['id'], new \DateTimeImmutable())])->withHeaders(['Cache-Control' => 'public, no-cache']);
        });
    }

    /** @param array<string, string> $params */
    public function photo(Request $request, array $params): Response
    {
        return $this->guard($request, 'menu:photo:', RateLimits::publicMenuPhotosPerAddress(), function () use ($request, $params): Response {
            $workspace = $this->workspace($request, $params);

            return CatalogueApiHandler::image($this->media->bytes($workspace['id'], (int) $params['id'], true), 'public, max-age=86400');
        });
    }

    /** @param callable(): Response $work */
    private function guard(Request $request, string $prefix, RateLimitRule $rule, callable $work): Response
    {
        try {
            // An address that isn't known shares one count: a limit is never skipped.
            return $rule->take($this->store, $prefix . (ClientIp::limitKey($request) ?? RateLimitRule::IP_UNKNOWN)) ?? $work();
        } catch (CatalogueRejectedException) {
            // Every "not here" answer is the same, so the page reveals nothing.
            return Response::error(self::NOT_FOUND, 404);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PublicMenuApiHandler] failed', $e);

            return Response::error('Something went wrong. Please try again.', 500);
        }
    }

    /**
     * @param array<string, string> $params
     * @return array{id: int, name: string, slug: string}
     */
    private function workspace(Request $request, array $params): array
    {
        $slug = strtolower(trim($params['workspace'] ?? ''));
        $tenantId = preg_match('/^[a-z0-9][a-z0-9-]{0,254}$/', $slug) === 1 ? $this->tenants->findIdBySlug($slug) : null;
        $hostTenant = $this->hosts->resolveTenantIdByHost(RequestHost::fromRequest($request));
        if ($tenantId === null || $tenantId === 0 || ($hostTenant !== null && $hostTenant !== $tenantId)
            || ($this->settings->effective($tenantId)[SettingsRegistry::CATALOGUE_MENU_PAGE_ENABLED] ?? 'false') !== 'true') {
            throw CatalogueRejectedException::notFound('Menu');
        }
        // A request already locked to another workspace throws, which is the point of the lock.
        if (TenantContext::getTenantId() !== $tenantId) {
            TenantContext::setTenantId($tenantId);
        }

        return ['id' => $tenantId, 'name' => $this->tenants->findNameById($tenantId) ?? $slug, 'slug' => $slug];
    }
}
