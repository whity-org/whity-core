<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Catalogue\IssuedCoupons;
use Whity\Core\Catalogue\Listings;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;
use Whity\Sdk\Promotions\IssuedCoupon;
use Whity\Sdk\Promotions\NewCoupon;

/**
 * Coupons given to one customer by a plugin or a core feature (WHIT-1552, SDK
 * 1.203), for the people who keep coupons: who has which, what earned it, and
 * whether it was used. Reading only, on `promotions:issued:read`; pausing or
 * removing one is the coupon's own PATCH and DELETE. Ids from another
 * workspace answer 404.
 *
 * AGENTS: the routes are MCP tools in `core.catalogue`.
 */
final class IssuedCouponsApiHandler
{
    private const STATES = [IssuedCoupon::LIVE, IssuedCoupon::USED, IssuedCoupon::EXPIRED, IssuedCoupon::REVOKED];

    public function __construct(private readonly IssuedCoupons $coupons)
    {
    }

    public function list(Request $request): Response
    {
        return $this->run(function (int $tenantId) use ($request): Response {
            parse_str((string) parse_url($request->getPath(), PHP_URL_QUERY), $query);
            $q = $query + $_GET;
            $page = max(1, (int) ($q['page'] ?? 1));
            $perPage = min(Listings::MAX_PER_PAGE, max(1, (int) ($q['per_page'] ?? 50)));
            $profile = $q['profile_id'] ?? null;
            $type = $q['source_type'] ?? null;
            $state = $q['state'] ?? null;
            if ($profile !== null && (!is_string($profile) || preg_match('/^[1-9]\d{0,9}$/D', $profile) !== 1)) {
                return Response::error('profile_id is a person\'s id', 422);
            }
            if ($type !== null && (!is_string($type) || !NewCoupon::isSourceType($type))) {
                return Response::error('source_type is a type such as referrals.attribution', 422);
            }
            if ($state !== null && !in_array($state, self::STATES, true)) {
                return Response::error('state is one of ' . implode(', ', self::STATES), 422);
            }
            $found = $this->coupons->list(
                $tenantId,
                ['profile_id' => $profile === null ? null : (int) $profile, 'source_type' => $type, 'state' => $state],
                $perPage,
                ($page - 1) * $perPage
            );

            return Response::json([
                'data' => $found['data'],
                'pagination' => ['page' => $page, 'perPage' => $perPage, 'total' => $found['total'], 'totalPages' => (int) ceil($found['total'] / $perPage)],
            ]);
        });
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params): Response
    {
        return $this->run(function (int $tenantId) use ($params): Response {
            $coupon = $this->coupons->show($tenantId, (int) $params['id']);

            return $coupon === null ? Response::error('Coupon not found', 404) : Response::json(['data' => $coupon]);
        });
    }

    /** @param callable(int): Response $work */
    private function run(callable $work): Response
    {
        try {
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null || $tenantId === 0) {
                return Response::error('A workspace is needed for coupons', 403);
            }

            return $work($tenantId);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[IssuedCouponsApiHandler] failed', $e);

            return Response::error('Something went wrong with the coupons. Try again.', 500);
        }
    }
}
