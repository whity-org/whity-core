<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Identity\AiAppMatch;
use Whity\Core\RBAC\CorePermissions;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;
use Whity\Mcp\Auth\McpCallerScope;
use Whity\Mcp\Auth\OAuth\OAuthIssuer;

/**
 * GET /api/v1/settings/ai-app-match (WHIT-2340): what matching people by email
 * for their AI apps would do here, in numbers, for members only and with
 * customers, whether or not it is on. Never a name or an address. For
 * whoever may change the choice: `settings:manage` in the System workspace.
 */
final class AiAppMatchApiHandler
{
    public function __construct(
        private readonly AiAppMatch $match,
        private readonly RoleChecker $roleChecker,
        private readonly OAuthIssuer $issuer,
    ) {
    }

    public function counts(Request $request): Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && is_int($actor->profile_id ?? null) ? $actor->profile_id : null;
        if ($tenantId === null || $profileId === null
            || !McpCallerScope::permits($actor, CorePermissions::SETTINGS_MANAGE, true)
            || !$this->roleChecker->hasPermissionForProfile($profileId, CorePermissions::SETTINGS_MANAGE, $tenantId)) {
            return Response::error('Insufficient permissions', 403, ['required' => CorePermissions::SETTINGS_MANAGE]);
        }
        if ($tenantId !== SettingsService::SYSTEM_TENANT_ID) {
            return Response::error('Global settings are managed by the system tenant only', 403, ['code' => 'operator_only']);
        }

        $issuer = $this->issuer->current();

        return Response::json(['data' => ['provider' => $issuer !== null] + $this->match->counts($issuer ?? '')])
            ->withHeaders(['Cache-Control' => 'no-store']);
    }
}
