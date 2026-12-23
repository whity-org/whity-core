<?php

declare(strict_types=1);

namespace Whity\Api;

use Closure;
use Whity\Auth\RoleChecker;
use Whity\Core\PluginLoader;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Tenant\TenantContext;

/**
 * What the caller's apps add to easy mode's Home (SDK 1.252, WHIT-1820).
 *
 *   GET /api/me/easy-mode   big actions, and the routes that say what is next
 *
 * Each is listed only when the caller holds its permission in this workspace
 * and its plugin is on here. It carries no data: the browser asks each `next`
 * route itself, which applies its own permission and the person's scope, so a
 * slow or failing app never holds up Home.
 */
final class EasyModeApiHandler
{
    /** @param Closure(): string $language the reader's language code */
    public function __construct(
        private readonly RoleChecker $roleChecker,
        private readonly PluginLoader $loader,
        private readonly Closure $language,
    ) {
    }

    /** @param array<string, string> $params */
    public function show(Request $request, array $params = []): Response
    {
        $tenantId = TenantContext::getTenantId();
        $actor = $request->user;
        $profileId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id) ? $actor->profile_id : null;
        if ($tenantId === null || $profileId === null) {
            return Response::error('Unauthenticated', 401);
        }
        $language = ($this->language)() === 'ar' ? 'ar' : 'en';
        $may = fn (string $permission): bool => $this->roleChecker->hasPermissionForProfile($profileId, $permission, $tenantId);

        $actions = [];
        $next = [];
        foreach ($this->loader->getEasyModes() as $part) {
            foreach ($part['actions'] as $action) {
                if ($may($action['permission'])) {
                    $actions[] = [
                        'key' => $part['plugin'] . ':' . $action['id'],
                        'plugin' => $part['plugin'],
                        'label' => $action['label'][$language],
                        'line' => $action['line'][$language] ?? null,
                        'icon' => $action['icon'],
                        'href' => $action['href'],
                    ];
                }
            }
            if ($part['next'] !== null && $may($part['next']['permission'])) {
                $next[] = ['plugin' => $part['plugin'], 'source' => $part['next']['source']];
            }
        }

        return Response::json(['data' => ['actions' => $actions, 'next' => $next]], 200);
    }
}
