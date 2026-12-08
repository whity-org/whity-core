<?php

declare(strict_types=1);

namespace Whity\Core\Webhooks;

use Whity\Auth\RoleChecker;
use Whity\Core\Events\PublicEvents;
use Whity\Core\i18n\LanguageRegistry;
use Whity\Core\Log\ScrubbedErrorLog;
use Whity\Core\Request;
use Whity\Core\Router;
use Whity\Http\RequestContext;

/**
 * The full record a webhook may ask for (design section 46 §4): what the API
 * answers when the webhook's owner reads that record now. It goes through the
 * record's own route, so it says the same and hides the same.
 */
final class WebhookRecords
{
    /** Past this a delivery carries the link only. */
    private const MAX_BYTES = 262144;

    public function __construct(private readonly Router $router, private readonly RoleChecker $roles)
    {
    }

    /** @return array<string, mixed>|null null when they can't read it now, or it is gone */
    public function read(int $tenantId, int $profileId, string $record, int $id): ?array
    {
        $path = PublicEvents::API_PATHS[$record] ?? null;
        if ($path === null) {
            return null;
        }
        $request = new Request('GET', '/api/v1' . $path . $id, ['accept' => 'application/json'], '');
        $route = $this->router->match($request);
        if ($route === null || $route['requiredPermission'] === null || $route['requiredRole'] !== null
            || !$this->roles->hasPermissionForProfile($profileId, $route['requiredPermission'], $tenantId)) {
            return null;
        }
        $claims = ['profile_id' => $profileId, 'active_tenant_id' => $tenantId, 'user_id' => $profileId, 'tenant_id' => $tenantId, 'type' => 'access'];
        $request->setAttribute(Request::ATTR_JWT_CLAIMS, $claims);
        $request->user = (object) $claims;
        RequestContext::stamp($request, $tenantId, LanguageRegistry::SOURCE_LANGUAGE, null);
        try {
            $response = ($route['handler'])($request, $route['params']);
        } catch (\Throwable $e) {
            ScrubbedErrorLog::failure('[webhooks] ' . $record . ' could not be read for a delivery', $e);

            return null;
        }
        if ($response->getStatusCode() !== 200 || strlen($response->getBody()) > self::MAX_BYTES) {
            return null;
        }
        // Objects stay objects: an empty one must not become a list.
        $answer = json_decode($response->getBody());
        $data = is_object($answer) ? ($answer->data ?? null) : null;

        return is_object($data) ? get_object_vars($data) : null;
    }
}
