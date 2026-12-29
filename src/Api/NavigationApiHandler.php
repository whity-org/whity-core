<?php

declare(strict_types=1);

namespace Whity\Api;

use Whity\Auth\RoleChecker;
use Whity\Core\Hooks\HookManager;
use Whity\Core\Navigation\HiddenNavIds;
use Whity\Core\Request;
use Whity\Core\Response;
use Whity\Core\Settings\SettingsService;
use Whity\Core\Tenant\TenantContext;

/**
 * Navigation API Handler.
 *
 * Exposes the registered navigation items at `GET /api/navigation` so a
 * schema-driven admin UI can render the menu without hardcoding it. Items are
 * contributed by core and plugins via the `navigation.register` hook.
 *
 * Authorization
 * -------------
 * The route registers with NO required role/permission (any authenticated
 * caller may ask "which menu items may I see?"), so this handler fails closed
 * itself, mirroring {@see FrontendFeaturesApiHandler}: an unresolved
 * {@see TenantContext} or a missing/invalid authenticated user is refused with
 * 403 before any item is considered.
 *
 * Server-side filtering (WC-175, #191)
 * ------------------------------------
 * Each item is included ONLY when the caller actually satisfies any RBAC gate
 * it declares, checked against the authoritative {@see RoleChecker} (tenant
 * scoped). An item may carry `requiredRole` (string), `requiredPermission` (string)
 * and/or `requiredAnyPermission` (list, one must be held); when several are present
 * ALL must pass, mirroring RbacMiddleware. An
 * item with neither gate is always included (a public item). The client is
 * never trusted to filter — nav items are UI metadata only and grant nothing;
 * data access remains enforced by the route-level RBAC of the linked page's
 * API.
 */
final class NavigationApiHandler
{
    private HookManager $hookManager;
    private RoleChecker $roleChecker;

    /**
     * Named checks an item may ask for with `visibleIf`, for what a permission can't
     * say. Registered by the host only: an item naming one that isn't here is hidden.
     *
     * @var array<string, callable(int, int): bool>
     */
    private array $conditions;

    /** Where the operator's hidden ids are stored (#2386); null reads the environment only. */
    private ?SettingsService $settings;

    /**
     * @param HookManager $hookManager Collects items via the navigation.register hook.
     * @param RoleChecker $roleChecker Authoritative RBAC resolver for per-caller filtering.
     * @param array<string, callable(int, int): bool> $conditions Named checks, given the profile and tenant.
     * @param SettingsService|null $settings Holds `navigation.hidden_ids` (#2386).
     */
    public function __construct(HookManager $hookManager, RoleChecker $roleChecker, array $conditions = [], ?SettingsService $settings = null)
    {
        $this->hookManager = $hookManager;
        $this->roleChecker = $roleChecker;
        $this->conditions = $conditions;
        $this->settings = $settings;
    }

    /**
     * GET /api/navigation/hidden — the ids the operator hid on this instance
     * (#2386), split into menu ids and Settings page ids.
     *
     * Public, like /api/health: the web server's route guard asks before
     * anyone is signed in, so a hidden page answers 404 to everyone. The list
     * says no more than which pages this installation does not offer.
     */
    public function hidden(Request $request): Response
    {
        return Response::json(['data' => HiddenNavIds::split(HiddenNavIds::all($this->settings))], 200)->withHeaders(['Cache-Control' => 'public, no-cache']);
    }

    /**
     * GET /api/navigation — list the navigation items the caller may see.
     *
     * @param Request $request The incoming request.
     * @return Response JSON `{ data: [...] }` (200; empty data is valid) or a 403.
     */
    public function list(Request $request): Response
    {
        try {
            // Fail closed when the tenant context is unresolved.
            $tenantId = TenantContext::getTenantId();
            if ($tenantId === null) {
                return Response::error('Tenant context is required', 403);
            }

            // Fail closed without an authenticated, well-typed acting user.
            $actor = $request->user;
            $userId = is_object($actor) && isset($actor->profile_id) && is_int($actor->profile_id)
                ? $actor->profile_id
                : null;
            if ($userId === null) {
                return Response::error('Authentication required', 403);
            }

            // Dispatch hook for core/plugins to register navigation items.
            $result = $this->hookManager->dispatch('navigation.register', [
                'items' => [],
            ]);
            $items = $result['items'] ?? [];

            // #2386: an id the operator hid leaves every menu at once, here,
            // before any client sees the list.
            $hidden = HiddenNavIds::split(HiddenNavIds::all($this->settings))['nav'];
            if ($hidden !== []) {
                $items = array_values(array_filter(
                    $items,
                    static fn (array $item): bool => !in_array((string) ($item['id'] ?? ''), $hidden, true)
                ));
            }

            // Server-side filtering against the authoritative store: keep an item
            // unless a declared RBAC gate excludes the caller.
            $items = array_values(array_filter(
                $items,
                fn (array $item): bool => $this->isVisibleTo($item, $userId, $tenantId)
            ));

            // Sort items by group then by order.
            usort($items, function ($a, $b) {
                $groupCompare = ($a['group'] ?? 'default') <=> ($b['group'] ?? 'default');
                if ($groupCompare !== 0) {
                    return $groupCompare;
                }
                return ($a['order'] ?? 999) <=> ($b['order'] ?? 999);
            });

            return Response::json(['data' => $items], 200);
        } catch (\Throwable) {
            // Never leak internal exception details to clients.
            return Response::error('Failed to fetch navigation', 500);
        }
    }

    /**
     * Whether the caller satisfies every RBAC gate the item declares.
     *
     * An item with neither gate is public. When multiple gates are present ALL
     * must pass, mirroring RbacMiddleware. A `systemTenantOnly` item is
     * additionally hidden outside the system tenant (id 0).
     *
     * @param array<string, mixed> $item     The navigation item descriptor.
     * @param int                  $userId   The resolved caller user id.
     * @param int                  $tenantId The resolved tenant id.
     * @return bool True when the item is visible to the caller.
     */
    private function isVisibleTo(array $item, int $userId, int $tenantId): bool
    {
        $requiredRole = $item['requiredRole'] ?? null;
        if (is_string($requiredRole) && $requiredRole !== ''
            && !$this->roleChecker->hasRoleForProfile($userId, $requiredRole, $tenantId)) {
            return false;
        }

        $requiredPermission = $item['requiredPermission'] ?? null;
        if (is_string($requiredPermission) && $requiredPermission !== ''
            && !$this->roleChecker->hasPermissionForProfile($userId, $requiredPermission, $tenantId)) {
            return false;
        }

        // Any-of: for an item that opens onto several things, each with its own
        // permission. The caller needs one of them to have a reason to see it.
        $requiredAny = $item['requiredAnyPermission'] ?? null;
        if (is_array($requiredAny) && $requiredAny !== []) {
            $holdsOne = false;
            foreach ($requiredAny as $permission) {
                if (is_string($permission) && $this->roleChecker->hasPermissionForProfile($userId, $permission, $tenantId)) {
                    $holdsOne = true;
                    break;
                }
            }
            if (!$holdsOne) {
                return false;
            }
        }

        // System-tenant-only items (e.g. platform governance surfaces) are
        // hidden for any caller not acting in the system tenant (id 0), even if
        // they hold the declared permission within their own tenant. Mirrors the
        // handler-side systemTenantOnly gates (WC-235).
        if (($item['systemTenantOnly'] ?? false) === true && $tenantId !== 0) {
            return false;
        }

        $visibleIf = $item['visibleIf'] ?? null;
        if (is_string($visibleIf)) {
            $condition = $this->conditions[$visibleIf] ?? null;

            return $condition !== null && $condition($userId, $tenantId);
        }

        return true;
    }
}
