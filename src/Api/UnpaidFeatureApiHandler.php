<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Core\i18n\ServerLabels;
use Whity\Core\Plugin\Workspace\UnpaidPluginNotice;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * GET /api/frontend/features/{id}/unpaid (WHIT-1960): what to tell a person
 * whose link leads to a screen of a paid plugin that is off in their workspace
 * because it is not paid for. `data` is null for any other id, known or not.
 */
final class UnpaidFeatureApiHandler
{
    public function __construct(
        private readonly UnpaidPluginNotice $notice,
        private readonly ServerLabels $labels,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        $profileId = $request->user->profile_id ?? null;
        if ($tenantId === null || !is_int($profileId)) {
            return Response::error('Authentication required', 403);
        }

        return Response::json(['data' => $this->notice->forFeature($params['id'] ?? '', $tenantId, $profileId, $this->labels->languageCode())]);
    }
}
