<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\Customers\PlatformCustomers;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Platform\Platforms;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * A platform's customers, for its owner (WHIT-1593, design section 45 §5.3):
 * their names and contact details, for support. Behind `platform:read`. The
 * platform is the one the request's workspace owns, never an id it sent.
 */
final class PlatformCustomersApiHandler
{
    public function __construct(
        private readonly Platforms $platforms,
        private readonly PlatformCustomers $customers,
    ) {
    }

    /** GET /api/platform/customers?status=&limit=&offset= */
    public function list(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        if ($tenantId === null || $tenantId <= 0) {
            return Response::error('A platform belongs to a workspace. Open one first.', 403);
        }
        try {
            $platform = $this->platforms->owned($tenantId);
            if ($platform === null) {
                return Response::error('Platform not found', 404);
            }
            $q = PublicBookingApiHandler::query($request);
            $status = $q['status'] ?? '';
            if (!in_array($status, ['', 'active', 'blocked'], true)) {
                return Response::error('Choose a status from the list.', 422, ['field' => 'status']);
            }
            $limit = preg_match('/^\d{1,3}$/', $q['limit'] ?? '50') === 1 ? (int) ($q['limit'] ?? 50) : 50;
            $offset = preg_match('/^\d{1,7}$/', $q['offset'] ?? '0') === 1 ? (int) ($q['offset'] ?? 0) : 0;

            return Response::json([
                'data' => $this->customers->ofPlatform($platform, $status, $limit, $offset),
                'meta' => ['total' => $this->customers->countOf($platform, $status)],
            ])->withHeaders(['Cache-Control' => 'private, no-store']);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[PlatformCustomersApiHandler] failed', $e);

            return Response::error('Something went wrong with the platform. Try again.', 500);
        }
    }
}
